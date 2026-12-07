<?php
/**
 * The Requests tab: the approval queue and one request.
 *
 * @package AryanX\Axle\AgentGovernance
 */

namespace AryanX\Axle\AgentGovernance\Admin;

use AryanX\Axle\AgentGovernance\Log;
use AryanX\Axle\AgentGovernance\Notifier;
use AryanX\Axle\AgentGovernance\Requests;
use AryanX\Axle\AgentGovernance\Review;
use AryanX\Axle\AgentGovernance\Suggestions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists held requests by status, and shows one with its input, the dry-run
 * preview, and the Approve and Reject buttons.
 */
final class RequestsView {

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Allow rules the approvals suggest.
	 *
	 * @var Suggestions|null
	 */
	private ?Suggestions $suggestions;

	/**
	 * Sets up the tab.
	 *
	 * @param Requests         $requests    The approval queue.
	 * @param Suggestions|null $suggestions Allow rules the approvals suggest.
	 */
	public function __construct( Requests $requests, ?Suggestions $suggestions = null ) {
		$this->requests    = $requests;
		$this->suggestions = $suggestions;
	}

	/**
	 * Renders the list, or one request.
	 */
	public function render(): void {
		$id = Request::int( 'agent_governance_request' );
		if ( $id ) {
			$this->render_one( $id );
			return;
		}

		$this->render_list();
	}

	/**
	 * The list, filtered by status.
	 */
	private function render_list(): void {
		$status = Request::key( 'agent_governance_status' );
		$paged  = max( 1, Request::int( 'paged' ) );
		$status = 'all' === $status || in_array( $status, Requests::STATUSES, true ) ? $status : Requests::PENDING;
		$per    = Page::per_page();

		$filters = array(
			Requests::PENDING  => __( 'Waiting', 'agent-governance' ),
			Requests::EXECUTED => __( 'Executed', 'agent-governance' ),
			Requests::FAILED   => __( 'Failed', 'agent-governance' ),
			Requests::REJECTED => __( 'Rejected', 'agent-governance' ),
			Requests::EXPIRED  => __( 'Expired', 'agent-governance' ),
			'all'              => __( 'All', 'agent-governance' ),
		);
		echo '<ul class="subsubsub agent-governance-status-filter">';
		$last = array_key_last( $filters );
		foreach ( $filters as $key => $label ) {
			// As core's list tables: the bar inside the item, a space between items, so it reads "Waiting | Executed".
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a>%4$s</li>' . "\n",
				esc_url( Page::url( 'requests', array( 'agent_governance_status' => $key ) ) ),
				$key === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$key === $last ? '' : ' |'
			);
		}
		echo '</ul>';

		$found = $this->requests->query(
			array(
				'status' => 'all' === $status ? '' : $status,
				'limit'  => $per,
				'offset' => ( $paged - 1 ) * $per,
			)
		);

		$columns = array(
			'request' => __( 'Request', 'agent-governance' ),
			'agent'   => __( 'Agent', 'agent-governance' ),
			'preview' => __( 'What it does', 'agent-governance' ),
			'asked'   => __( 'Asked', 'agent-governance' ),
			'status'  => __( 'Status', 'agent-governance' ),
		);

		if ( Requests::PENDING === $status ) {
			$this->render_suggestions();
		}

		if ( ! $found['rows'] ) {
			echo '<div class="axle-empty agent-governance-empty"><p>' . esc_html( Requests::PENDING === $status ? __( 'No agent calls are waiting for approval. When a rule holds a call, it shows up here, and you can approve or reject it in one step. Rules decide which calls are held.', 'agent-governance' ) : __( 'No requests here. Pick another status above to see the rest.', 'agent-governance' ) ) . '</p>';
			if ( Requests::PENDING === $status && current_user_can( Page::settings_capability() ) ) {
				printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( Page::url( 'policies' ) ), esc_html__( 'Review the rules', 'agent-governance' ) );
			}
			echo '</div>';
			return;
		}

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Agent requests', 'agent-governance' ) );
		echo '<table class="widefat striped agent-governance-table agent-governance-stack agent-governance-requests"><thead><tr>';
		foreach ( $columns as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $found['rows'] as $row ) {
			$preview = json_decode( (string) $row['dry_run'], true );
			$status  = Requests::is_overdue( $row ) ? Requests::EXPIRED : (string) $row['status'];
			$summary = Review::can( $row ) ? self::summary( is_array( $preview ) ? $preview : array() ) : __( 'You are not allowed to open what this call touches.', 'agent-governance' );
			printf(
				'<tr data-request="%1$d"><td data-colname="%8$s"><a class="row-title" href="%2$s">#%1$d</a> %3$s</td><td data-colname="%9$s">%4$s</td><td data-colname="%10$s">%5$s</td><td data-colname="%11$s">%6$s</td><td data-colname="%12$s">%7$s</td></tr>',
				(int) $row['id'],
				esc_url( Page::request_url( (int) $row['id'] ) ),
				wp_kses( Display::call( $row ), Display::allowed_html() ),
				esc_html( Log::identity_label( $row ) ),
				esc_html( $summary ),
				wp_kses( Display::time( (string) $row['created'] ), Display::allowed_html() ),
				wp_kses( Display::badge( $status ), Display::allowed_html() ),
				esc_attr( $columns['request'] ),
				esc_attr( $columns['agent'] ),
				esc_attr( $columns['preview'] ),
				esc_attr( $columns['asked'] ),
				esc_attr( $columns['status'] )
			);
		}
		echo '</tbody></table></div>';

		self::pagination( $found['total'], $per, $paged );
	}

	/**
	 * One request.
	 *
	 * @param int $id Request ID.
	 */
	private function render_one( int $id ): void {
		$row = $this->requests->get( $id );
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'No request with that ID.', 'agent-governance' ) . '</p>';
			return;
		}

		$status  = Requests::is_overdue( $row ) ? Requests::EXPIRED : (string) $row['status'];
		$preview = json_decode( (string) $row['dry_run'], true );
		$decider = $row['decided_by'] ? get_userdata( (int) $row['decided_by'] ) : false;
		$user    = get_userdata( (int) $row['user_id'] );

		printf( '<p><a href="%1$s">%2$s %3$s</a></p>', esc_url( Page::url( 'requests' ) ), esc_html( Display::back_arrow() ), esc_html__( 'All requests', 'agent-governance' ) );
		printf( '<h2 class="agent-governance-request-title">%1$s %2$s</h2>', esc_html( sprintf( /* translators: %d: request ID. */ __( 'Request #%d', 'agent-governance' ), $id ) ), wp_kses( Display::badge( $status ), Display::allowed_html() ) );

		echo '<div class="agent-governance-columns"><div class="agent-governance-main">';

		$pending = Requests::PENDING === $status;
		$may     = Review::can( $row );
		if ( ! $may ) {
			echo '<div class="notice notice-warning inline agent-governance-no-access"><p>' . esc_html__( 'This call touches something you are not allowed to open, so its preview, input and result are hidden and you cannot decide it. Ask an administrator, or someone who can edit it.', 'agent-governance' ) . '</p></div>';
		}
		if ( $may ) {
			echo '<div class="axle-card agent-governance-card agent-governance-preview"><h3 class="axle-card__title">' . esc_html( $pending ? __( 'What it would change', 'agent-governance' ) : __( 'What it was asked to change', 'agent-governance' ) ) . '</h3>';
			$this->render_preview( is_array( $preview ) ? $preview : array(), $pending );
			echo '</div>';

			// Folded on phones and wherever the preview already says what changes; open when there is no preview to read instead.
			printf( '<details class="axle-card agent-governance-card agent-governance-input"%s><summary class="axle-card__title agent-governance-input__summary">%s</summary>', is_array( $preview ) && ! empty( $preview['supported'] ) ? '' : ' open', esc_html__( 'Input', 'agent-governance' ) );
			echo '<p class="description">' . esc_html__( 'What the agent sent. Passwords, tokens and keys are hidden here.', 'agent-governance' ) . '</p>';
			echo wp_kses( Display::json( \AryanX\Axle\AgentGovernance\Redactor::encode( json_decode( (string) $row['input'], true ), 'input' ) ), Display::allowed_html() );
			echo '</details>';

			if ( null !== $row['result'] && '' !== (string) $row['result'] ) {
				echo '<div class="axle-card agent-governance-card agent-governance-result"><h3 class="axle-card__title">' . esc_html__( 'Result', 'agent-governance' ) . '</h3>';
				echo wp_kses( Display::json( (string) $row['result'] ), Display::allowed_html() );
				echo '</div>';
			}
		}

		echo '</div><div class="agent-governance-side">';

		echo '<div class="axle-card agent-governance-card agent-governance-facts-card"><dl class="axle-facts agent-governance-facts">';
		$facts = array(
			__( 'Agent', 'agent-governance' )        => esc_html( Log::identity_label( $row ) ),
			__( 'Signed in as', 'agent-governance' ) => esc_html( $user ? $user->user_login : '#' . (int) $row['user_id'] ),
			__( 'Through', 'agent-governance' )      => esc_html( Display::via( (string) $row['via'] ) ),
			__( 'Call', 'agent-governance' )         => Display::call( $row ),
			__( 'Kind', 'agent-governance' )         => esc_html( Display::kind( (string) $row['kind'] ) ),
			__( 'Asked', 'agent-governance' )        => Display::time( (string) $row['created'] ),
		);
		if ( Requests::PENDING === $status ) {
			$facts[ __( 'Expires', 'agent-governance' ) ] = AxleUi::relative_time( Requests::expires_at( $row ) );
		}
		if ( $row['decided_at'] ) {
			$facts[ __( 'Decided', 'agent-governance' ) ] = Display::time( (string) $row['decided_at'] ) . ( $decider ? ' ' . esc_html( sprintf( /* translators: %s: user name. */ __( 'by %s', 'agent-governance' ), $decider->display_name ) ) : '' );
		}
		if ( '' !== (string) $row['reason'] ) {
			$facts[ __( 'Reason', 'agent-governance' ) ] = esc_html( (string) $row['reason'] );
		}
		$facts[ __( 'Session', 'agent-governance' ) ] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( Page::url( 'sessions', array( 'agent_governance_session' => (string) $row['session'] ) ) ), esc_html__( 'All calls in this session', 'agent-governance' ) );
		foreach ( $facts as $label => $value ) {
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( $label ), wp_kses( $value, Display::allowed_html() ) );
		}
		echo '</dl></div>';

		if ( Requests::PENDING === $status && $may && current_user_can( Notifier::capability() ) ) {
			$this->render_decision( $id );
		}

		echo '</div></div>';
	}

	/**
	 * Allow rules the approvals suggest, with what each would have done. Shown
	 * only to people who may change policies, and never applied by themselves.
	 */
	private function render_suggestions(): void {
		if ( ! $this->suggestions || ! current_user_can( Page::settings_capability() ) ) {
			return;
		}

		foreach ( $this->suggestions->for_user( get_current_user_id() ) as $suggestion ) {
			$result = $suggestion['result'] ?? array(
				'days'  => 0,
				'freed' => 0,
				'other' => 0,
			);
			$key    = (string) $suggestion['key'];

			echo '<section class="axle-card agent-governance-suggestion" aria-labelledby="agent-governance-suggest-' . esc_attr( $key ) . '">';
			printf(
				'<h2 class="axle-card__title" id="agent-governance-suggest-%1$s">%2$s</h2>',
				esc_attr( $key ),
				esc_html__( 'Suggested rule', 'agent-governance' )
			);
			printf(
				'<p>%s</p>',
				sprintf(
					/* translators: 1: the call as a pattern, 2: number of approvals, 3: agent name. */
					esc_html( _n( 'You approved %1$s %2$d time for %3$s and never rejected it. Always allow it for this agent?', 'You approved %1$s %2$d times for %3$s and never rejected it. Always allow it for this agent?', (int) $suggestion['approved'], 'agent-governance' ) ),
					'<code dir="ltr">' . esc_html( (string) $suggestion['pattern'] ) . '</code>',
					(int) $suggestion['approved'],
					esc_html( (string) $suggestion['agent'] )
				)
			);

			$days = (int) $result['days'];
			if ( $days > 0 ) {
				$text = sprintf(
					/* translators: 1: calls that would run at once, 2: days of history. */
					_n( 'Over the last %2$d days, this rule would have let %1$d held call run at once.', 'Over the last %2$d days, this rule would have let %1$d held calls run at once.', (int) $result['freed'], 'agent-governance' ),
					(int) $result['freed'],
					$days
				);
				$text .= ' ' . ( (int) $result['other']
					? sprintf(
						/* translators: %d: number of calls. */
						_n( 'It would also change %d other call.', 'It would also change %d other calls.', (int) $result['other'], 'agent-governance' ),
						(int) $result['other']
					)
					: __( 'Nothing else would change.', 'agent-governance' ) );
				echo '<p class="agent-governance-suggestion-result">' . esc_html( $text ) . '</p>';
			}

			echo '<div class="axle-actions">';
			$forms = array(
				'agent_governance_accept_suggestion'  => array( 'button', __( 'Always allow it', 'agent-governance' ) ),
				'agent_governance_dismiss_suggestion' => array( 'button-link', __( 'Not now', 'agent-governance' ) ),
			);
			foreach ( $forms as $form_action => $button ) {
				printf(
					'<form method="post" action="%1$s"><input type="hidden" name="action" value="%2$s"><input type="hidden" name="agent_governance_suggestion" value="%3$s">',
					esc_url( admin_url( 'admin-post.php' ) ),
					esc_attr( $form_action ),
					esc_attr( $key )
				);
				wp_nonce_field( 'agent_governance_suggestion_' . $key );
				printf( '<button type="submit" class="%1$s">%2$s</button></form>', esc_attr( $button[0] ), esc_html( $button[1] ) );
			}
			echo '</div></section>';
		}
	}

	/**
	 * The preview's summary, without the advice to check the input that requests
	 * held by version 1.0.0 stored in it.
	 *
	 * @param array $preview Stored preview.
	 * @return string
	 */
	public static function summary( array $preview ): string {
		$summary = (string) ( $preview['summary'] ?? '' );
		$advice  = ' ' . __( 'Check the input below before you approve it.', 'agent-governance' );

		return substr( $summary, -strlen( $advice ) ) === $advice ? substr( $summary, 0, -strlen( $advice ) ) : $summary;
	}

	/**
	 * The preview: summary, the object and the field changes.
	 *
	 * @param array $preview Stored preview.
	 * @param bool  $pending Whether the request still waits for a decision.
	 */
	private function render_preview( array $preview, bool $pending = true ): void {
		if ( ! empty( $preview['_truncated'] ) ) {
			echo '<p>' . esc_html__( 'The preview was too big to store.', 'agent-governance' ) . '</p>';
			return;
		}

		printf( '<p class="agent-governance-summary%1$s">%2$s</p>', empty( $preview['supported'] ) ? ' agent-governance-summary--none' : '', esc_html( self::summary( $preview ) ) );
		if ( empty( $preview['supported'] ) && $pending ) {
			echo '<p class="description agent-governance-check-input">' . esc_html__( 'Check the input below before you approve it.', 'agent-governance' ) . '</p>';
		}

		if ( ! empty( $preview['object']['url'] ) ) {
			printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( (string) $preview['object']['url'] ), esc_html( sprintf( /* translators: %s: item name. */ __( 'Open "%s"', 'agent-governance' ), (string) $preview['object']['label'] ) ) );
		}

		$changes = isset( $preview['changes'] ) && is_array( $preview['changes'] ) ? $preview['changes'] : array();
		if ( ! $changes ) {
			return;
		}

		// One block per field, each side labelled: reads the same on a phone as on a wide screen.
		printf( '<div class="agent-governance-diff" role="group" aria-label="%s">', esc_attr__( 'Fields this call would change', 'agent-governance' ) );
		foreach ( $changes as $change ) {
			$before = (string) ( $change['before'] ?? '' );
			$after  = (string) ( $change['after'] ?? '' );
			printf(
				'<div class="agent-governance-field"><h4 class="agent-governance-field__name">%1$s</h4><div class="axle-diff axle-diff--labelled agent-governance-field__diff" dir="auto"><del data-label="%4$s">%2$s</del><ins data-label="%5$s">%3$s</ins></div></div>',
				esc_html( (string) $change['field'] ),
				'' === $before ? '<em>' . esc_html__( 'empty', 'agent-governance' ) . '</em>' : esc_html( $before ),
				'' === $after ? '<em>' . esc_html__( 'empty', 'agent-governance' ) . '</em>' : esc_html( $after ),
				esc_attr__( 'Before', 'agent-governance' ),
				esc_attr__( 'After', 'agent-governance' )
			);
		}
		echo '</div>';
	}

	/**
	 * Approve and Reject.
	 *
	 * @param int $id Request ID.
	 */
	private function render_decision( int $id ): void {
		echo '<div class="axle-card agent-governance-card agent-governance-decide"><h3 class="axle-card__title">' . esc_html__( 'Decide', 'agent-governance' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Approving runs the call now, as the user the agent signed in as.', 'agent-governance' ) . '</p>';

		printf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="agent_governance_decide"><input type="hidden" name="agent_governance_request" value="%2$d"><input type="hidden" name="agent_governance_decision" value="approve">',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $id
		);
		wp_nonce_field( 'agent_governance_decide_' . $id );
		printf(
			'<p><button type="submit" class="button button-primary agent-governance-approve" data-agent-governance-confirm="%1$s" data-agent-governance-action="approve">%2$s</button></p></form>',
			esc_attr__( 'Approving runs this call now, as the user the agent signed in as. It cannot be undone from here.', 'agent-governance' ),
			esc_html__( 'Approve and run', 'agent-governance' )
		);

		printf(
			'<form method="post" action="%1$s" class="agent-governance-reject"><input type="hidden" name="action" value="agent_governance_decide"><input type="hidden" name="agent_governance_request" value="%2$d"><input type="hidden" name="agent_governance_decision" value="reject">',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $id
		);
		wp_nonce_field( 'agent_governance_decide_' . $id );
		printf(
			'<p><label for="agent-governance-reason">%1$s</label><textarea id="agent-governance-reason" name="agent_governance_reason" rows="3" class="large-text"></textarea></p><p><button type="submit" class="button axle-button--danger agent-governance-reject-button" data-agent-governance-confirm="%2$s" data-agent-governance-action="reject">%3$s</button></p></form>',
			esc_html__( 'Reason, shown to the agent', 'agent-governance' ),
			esc_attr__( 'Rejecting tells the agent your reason. A rejected call cannot be approved later.', 'agent-governance' ),
			esc_html__( 'Reject this call', 'agent-governance' )
		);

		echo '</div>';
	}

	/**
	 * Previous and next page links.
	 *
	 * @param int $total Rows.
	 * @param int $per   Rows per page.
	 * @param int $paged Current page.
	 */
	public static function pagination( int $total, int $per, int $paged ): void {
		$pages = (int) ceil( $total / $per );
		if ( $pages <= 1 ) {
			return;
		}

		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		/* translators: 1: current page, 2: number of pages. */
		echo '<span class="displaying-num">' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'agent-governance' ), $paged, $pages ) ) . '</span> ';
		if ( $paged > 1 ) {
			printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( add_query_arg( 'paged', $paged - 1 ) ), esc_html__( 'Newer', 'agent-governance' ) );
		}
		if ( $paged < $pages ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( add_query_arg( 'paged', $paged + 1 ) ), esc_html__( 'Older', 'agent-governance' ) );
		}
		echo '</div></div>';
	}
}
