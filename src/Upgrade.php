<?php
/**
 * One-time move of data stored under the plugin's earlier name.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Version 1.0.0 was published on GitHub as Agent Governance, and stored
 * everything under `agent_governance_`. This moves it to `axle_agent_approvals_`:
 * the three tables, the options, user meta and the approver capability. It
 * also clears the old scheduled events, which the new ones replace.
 *
 * It runs before the tables are installed, so the moved tables are kept rather
 * than created empty. Every step can run again: an old value never replaces a
 * new one, and a table is only renamed while the new name is free.
 */
final class Upgrade {

	private const OLD_PREFIX = 'agent_governance_';
	private const NEW_PREFIX = 'axle_agent_approvals_';

	/**
	 * Options to move, with whether WordPress loads them on every request.
	 *
	 * @var array<string, bool>
	 */
	public const OPTIONS = array(
		'settings'       => true,
		'rules'          => true,
		'db_version'     => false,
		'outbox'         => false,
		'last_notified'  => false,
		'reminded'       => false,
		'webhook_status' => false,
	);

	/**
	 * User meta keys to move.
	 *
	 * @var string[]
	 */
	public const USER_META = array( 'notify', 'dismissed_suggestions', 'steps_dismissed', 'tried_policy' );

	/**
	 * Tables to rename, by their name after the database prefix.
	 *
	 * @var string[]
	 */
	public const TABLES = array( 'log', 'requests', 'posts' );

	/**
	 * Scheduled events of the old name.
	 *
	 * @var string[]
	 */
	public const EVENTS = array( 'cleanup', 'flush_notifications' );

	/**
	 * Moves whatever is still under the old name, on the current site.
	 */
	public static function run(): void {
		self::move_tables();
		self::move_options();
		self::move_user_meta();
		self::move_capability();

		foreach ( self::EVENTS as $event ) {
			wp_clear_scheduled_hook( self::OLD_PREFIX . $event );
		}
		delete_transient( self::OLD_PREFIX . 'suggestions' );
	}

	/**
	 * The old name of something.
	 *
	 * @param string $name Name after the prefix.
	 * @return string
	 */
	public static function old( string $name ): string {
		return self::OLD_PREFIX . $name;
	}

	/**
	 * Renames the old tables while the new names are free, and moves the result
	 * and reason codes the log stored under the old prefix.
	 */
	private static function move_tables(): void {
		global $wpdb;

		foreach ( self::TABLES as $table ) {
			$old = $wpdb->prefix . self::OLD_PREFIX . $table;
			$new = $wpdb->prefix . self::NEW_PREFIX . $table;

			if ( ! self::table_exists( $old ) || self::table_exists( $new ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Renaming the plugin's own table, once.
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) );

			if ( 'log' === $table ) {
				foreach ( array( 'result', 'reason' ) as $column ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, once.
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = CONCAT( %s, SUBSTRING( %i, %d ) ) WHERE %i LIKE %s', $new, $column, self::NEW_PREFIX, $column, strlen( self::OLD_PREFIX ) + 1, $column, $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) );
				}
			}
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checked once, during the move.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Moves the options. An old value never replaces a new one.
	 */
	private static function move_options(): void {
		$missing = new \stdClass();

		foreach ( self::OPTIONS as $name => $autoload ) {
			$value = get_option( self::OLD_PREFIX . $name, $missing );
			if ( $missing === $value ) {
				continue;
			}
			if ( get_option( self::NEW_PREFIX . $name, $missing ) === $missing ) {
				update_option( self::NEW_PREFIX . $name, $value, $autoload );
			}
			delete_option( self::OLD_PREFIX . $name );
		}
	}

	/**
	 * Moves user meta, a batch of users at a time.
	 */
	private static function move_user_meta(): void {
		foreach ( self::USER_META as $key ) {
			$old = self::OLD_PREFIX . $key;
			$new = self::NEW_PREFIX . $key;

			for ( $round = 0; $round < 50; $round++ ) {
				$users = get_users(
					array(
						'meta_key' => $old, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, during the move.
						'fields'   => 'ids',
						'number'   => 200,
					)
				);
				if ( ! $users ) {
					break;
				}

				foreach ( $users as $user_id ) {
					$user_id = (int) $user_id;
					if ( '' === get_user_meta( $user_id, $new, true ) ) {
						update_user_meta( $user_id, $new, get_user_meta( $user_id, $old, true ) );
					}
					delete_user_meta( $user_id, $old );
				}
			}
		}
	}

	/**
	 * Gives the new approver capability to every role and user that had the old one.
	 */
	private static function move_capability(): void {
		$old = self::OLD_PREFIX . 'approve';

		foreach ( wp_roles()->role_objects as $role ) {
			if ( $role->has_cap( $old ) ) {
				$role->add_cap( Schema::CAPABILITY );
				$role->remove_cap( $old );
			}
		}

		// People who were given the capability on its own, not through a role.
		foreach ( get_users( array( 'capability' => $old ) ) as $user ) {
			if ( ! empty( $user->caps[ $old ] ) ) {
				$user->add_cap( Schema::CAPABILITY );
			}
			$user->remove_cap( $old );
		}
	}
}
