<?php
/**
 * Read-only query arguments of the screen.
 *
 * @package AryanX\Axle\AgentGovernance
 */

namespace AryanX\Axle\AgentGovernance\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what the screen shows: the tab, the
 * filters, the page number, the request or session to open, and which notice
 * to print. They never change data, so they carry no nonce. Every handler that
 * changes data checks its own nonce with check_admin_referer() and the
 * capability instead, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * A query argument as a whole number of 0 or more.
	 *
	 * @param string $key Argument name.
	 * @return int
	 */
	public static function int( string $key ): int {
		return absint( self::text( $key ) );
	}

	/**
	 * Whether a query argument is there at all.
	 *
	 * @param string $key Argument name.
	 * @return bool
	 */
	public static function has( string $key ): bool {
		return '' !== self::text( $key );
	}
}
