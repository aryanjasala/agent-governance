<?php
/**
 * The Sessions tab: review and roll back an agent session.
 *
 * @package AryanX\Axle\AgentGovernance
 */

namespace AryanX\Axle\AgentGovernance\Admin;

use AryanX\Axle\AgentGovernance\Log;
use AryanX\Axle\AgentGovernance\Rollback;

defined( 'ABSPATH' ) || exit;

/**
 * Lists sessions (one agent's calls close together in time, or one MCP
 * session) and shows what rolling one back would do before it does it.
 */
final class SessionsView {

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Session rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Sets up the tab.
	 *
	 * @param Log      $log      The audit log.
	 * @param Rollback $rollback Session rollback.
	 */
	public function __construct( Log $log, Rollback $rollback ) {
		$this->log      = $log;
		$this->rollback = $rollback;
	}

	/**
	 * Renders the list, or one session.
	 */
	public function render(): void {
		$session = Request::text( 'agent_governance_session' );
		if ( '' !== $session ) {
			$this->render_one( $session );
			return;
		}

		/* translators: %s: time span, such as "30 mins". */
		echo '<p class="axle-intro agent-governance-intro">' . esc_html( sprintf( __( 'A session is one agent\'s calls with no gap longer than %s, or one MCP session. Review a session to see what it changed and roll back its post edits.', 'agent-governance' ), human_time_diff( 0, Log::session_gap() ) ) ) . '</p>';

		$sessions = $this->log->sessions( array( 'limit' => Page::per_page() ) );

		$columns = array(
			'agent'       => __( 'Agent', 'agent-governance' ),
			'started'     => __( 'Started', 'agent-governance' ),
			'last'        => __( 'Last call', 'agent-governance' ),
			'calls'       => __( 'Calls', 'agent-governance' ),
			'writes'      => __( 'Writes', 'agent-governance' ),
			'rolled_back' => __( 'Rolled back', 'agent-governance' ),
		);

		if ( ! $sessions ) {
			echo '<div class="axle-empty agent-governance-empty"><p>' . esc_html__( 'No agent sessions yet. A session appears here once an agent has made a call.', 'agent-governance' ) . '</p></div>';
			return;
		}

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Agent sessions', 'agent-governance' ) );
		echo '<table class="widefat striped agent-governance-table agent-governance-stack agent-governance-sessions"><thead><tr>';
		foreach ( $columns as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		// The last column only holds the Review button, so its heading is for screen readers.
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'agent-governance' ) . '</span></th>';
		echo '</tr></thead><tbody>';

		foreach ( $sessions as $row ) {
			printf(
				'<tr><td data-colname="%9$s">%1$s</td><td data-colname="%10$s">%2$s</td><td data-colname="%11$s">%3$s</td><td data-colname="%12$s">%4$d</td><td data-colname="%13$s">%5$d</td><td data-colname="%14$s">%6$s</td><td><a class="button" href="%7$s">%8$s</a></td></tr>',
				esc_html( Log::identity_label( $row ) ),
				wp_kses( Display::time( (string) $row['first'] ), Display::allowed_html() ),
				wp_kses( Display::time( (string) $row['last'] ), Display::allowed_html() ),
				(int) $row['calls'],
				(int) $row['writes'],
				wp_kses( Display::time( (string) $row['rolled_back'], __( 'Not rolled back', 'agent-governance' ) ), Display::allowed_html() ),
				esc_url( Page::url( 'sessions', array( 'agent_governance_session' => (string) $row['session'] ) ) ),
				esc_html__( 'Review', 'agent-governance' ),
				esc_attr( $columns['agent'] ),
				esc_attr( $columns['started'] ),
				esc_attr( $columns['last'] ),
				esc_attr( $columns['calls'] ),
				esc_attr( $columns['writes'] ),
				esc_attr( $columns['rolled_back'] )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * One session: its calls and the rollback plan.
	 *
	 * @param string $session Session key.
	 */
	private function render_one( string $session ): void {
		$rows = $this->log->session_rows( $session );

		printf( '<p><a href="%1$s">%2$s %3$s</a></p>', esc_url( Page::url( 'sessions' ) ), esc_html( Display::back_arrow() ), esc_html__( 'All sessions', 'agent-governance' ) );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No calls in this session.', 'agent-governance' ) . '</p>';
			return;
		}

		$first = $rows[0];
		printf(
			'<h2 class="agent-governance-session-title">%1$s</h2><p class="axle-muted">%2$s</p>',
			esc_html( sprintf( /* translators: %s: agent name. */ __( 'Session of %s', 'agent-governance' ), Log::identity_label( $first ) ) ),
			esc_html( sprintf( /* translators: %d: number of calls. */ _n( '%d call in this session.', '%d calls in this session.', count( $rows ), 'agent-governance' ), count( $rows ) ) )
		);

		$plan = $this->rollback->plan( $rows );

		echo '<div class="agent-governance-columns"><div class="agent-governance-main">';
		echo '<div class="axle-card axle-card--danger agent-governance-card agent-governance-plan"><h3 class="axle-card__title">' . esc_html__( 'Roll back', 'agent-governance' ) . '</h3>';

		if ( ! $plan['posts'] && ! $plan['other'] ) {
			echo '<p>' . esc_html__( 'Nothing to roll back: this session only read, or was rolled back already.', 'agent-governance' ) . '</p>';
		}

		if ( $plan['posts'] ) {
			printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Posts this session changed', 'agent-governance' ) );
			echo '<table class="widefat agent-governance-plan-posts"><thead><tr><th scope="col">' . esc_html__( 'Post', 'agent-governance' ) . '</th><th scope="col">' . esc_html__( 'Rolling back', 'agent-governance' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['posts'] as $item ) {
				$link = get_edit_post_link( (int) $item['post_id'] );
				printf( '<tr class="%1$s"><td>', esc_attr( $item['possible'] ? 'agent-governance-plan-ok' : 'agent-governance-plan-skip' ) );
				if ( $link ) {
					printf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( (string) $item['title'] ) );
				} else {
					echo esc_html( (string) $item['title'] );
				}
				printf( '</td><td>%1$s</td></tr>', esc_html( (string) $item['note'] ) );
			}
			echo '</tbody></table></div>';
		}

		if ( $plan['other'] ) {
			echo '<h4>' . esc_html__( 'Not reversible here', 'agent-governance' ) . '</h4><ul class="agent-governance-other">';
			foreach ( $plan['other'] as $other ) {
				printf( '<li>%1$s <span class="agent-governance-sub">%2$s</span></li>', wp_kses( Display::call( $other + array( 'source' => 'rest' ) ), Display::allowed_html() ), esc_html( (string) $other['note'] ) );
			}
			echo '</ul>';
			$undo = Rollback::undo_url();
			if ( '' !== $undo ) {
				printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $undo ), esc_html__( 'Undo these in Activity Log with Undo', 'agent-governance' ) );
			}
		}

		$possible = array_filter(
			$plan['posts'],
			static function ( array $item ): bool {
				return $item['possible'];
			}
		);
		if ( $possible ) {
			printf(
				'<form method="post" action="%1$s"><input type="hidden" name="action" value="agent_governance_rollback"><input type="hidden" name="agent_governance_session" value="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $session )
			);
			wp_nonce_field( 'agent_governance_rollback_' . $session );
			printf(
				'<p><button type="submit" class="button axle-button--danger agent-governance-rollback" data-agent-governance-confirm="%1$s" data-agent-governance-action="rollback">%2$s</button></p></form>',
				esc_attr__( 'This restores or trashes the posts listed above. Restored posts go back to how they were before the agent changed them, and trashed posts can be restored from the trash. Rolling back again is not possible.', 'agent-governance' ),
				esc_html__( 'Roll back session', 'agent-governance' )
			);
		}
		echo '</div></div><div class="agent-governance-side">';

		echo '<div class="axle-card agent-governance-card"><h3 class="axle-card__title">' . esc_html__( 'Evidence', 'agent-governance' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'A JSON file of these calls, what was decided for each, who approved and how long it took. This site signs it, so it can check later that the file did not change. Inputs and results are not in it.', 'agent-governance' ) . '</p>';
		printf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="agent_governance_evidence"><input type="hidden" name="agent_governance_session" value="%2$s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $session )
		);
		wp_nonce_field( 'agent_governance_evidence_' . $session );
		printf( '<p><button type="submit" class="button">%1$s</button></p></form></div>', esc_html__( 'Download signed evidence', 'agent-governance' ) );

		echo '<div class="axle-card agent-governance-card"><h3 class="axle-card__title">' . esc_html__( 'Calls', 'agent-governance' ) . '</h3><ol class="agent-governance-calls">';
		foreach ( $rows as $row ) {
			printf( '<li>%1$s %2$s <span class="agent-governance-sub">%3$s</span></li>', wp_kses( Display::badge( (string) $row['decision'] ), Display::allowed_html() ), wp_kses( Display::call( $row ), Display::allowed_html() ), wp_kses( Display::time( (string) $row['created'] ), Display::allowed_html() ) );
		}
		echo '</ol></div>';

		echo '</div></div>';
	}
}
