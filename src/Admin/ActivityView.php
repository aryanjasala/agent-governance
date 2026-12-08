<?php
/**
 * The Activity tab: the audit log.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every agent call, newest first, filtered by agent, outcome and ability or route.
 */
final class ActivityView {

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Rules, to name the one behind a decision.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the tab.
	 *
	 * @param Log      $log      The audit log.
	 * @param Settings $settings Rules, to name the one behind a decision.
	 */
	public function __construct( Log $log, Settings $settings ) {
		$this->log      = $log;
		$this->settings = $settings;
	}

	/**
	 * Renders the filters and the table.
	 */
	public function render(): void {
		$identity = Request::text( 'axle_agent_approvals_agent' );
		$decision = Request::key( 'axle_agent_approvals_outcome' );
		$search   = Request::text( 'axle_agent_approvals_search' );
		$paged    = max( 1, Request::int( 'paged' ) );
		$per      = Page::per_page();
		$patterns = array_column( $this->settings->all_rules(), 'pattern', 'id' );

		$decisions = array(
			''         => __( 'Every outcome', 'axle-agent-approvals' ),
			'allowed'  => __( 'Allowed', 'axle-agent-approvals' ),
			'denied'   => __( 'Denied', 'axle-agent-approvals' ),
			'held'     => __( 'Held', 'axle-agent-approvals' ),
			'executed' => __( 'Executed', 'axle-agent-approvals' ),
			'failed'   => __( 'Failed', 'axle-agent-approvals' ),
			'refused'  => __( 'Refused by another plugin', 'axle-agent-approvals' ),
		);

		echo '<form method="get" class="axle-agent-approvals-filters axle-toolbar"><input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="activity">';
		echo '<label class="screen-reader-text" for="axle-agent-approvals-identity">' . esc_html__( 'Agent', 'axle-agent-approvals' ) . '</label><select id="axle-agent-approvals-identity" name="axle_agent_approvals_agent"><option value="">' . esc_html__( 'Every agent', 'axle-agent-approvals' ) . '</option>';
		foreach ( $this->log->identities() as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $key, $identity, false ), esc_html( $label ) );
		}
		echo '</select> ';
		echo '<label class="screen-reader-text" for="axle-agent-approvals-decision">' . esc_html__( 'Outcome', 'axle-agent-approvals' ) . '</label><select id="axle-agent-approvals-decision" name="axle_agent_approvals_outcome">';
		foreach ( $decisions as $key => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $key ), selected( $key, $decision, false ), esc_html( $label ) );
		}
		echo '</select> ';
		printf( '<label class="screen-reader-text" for="axle-agent-approvals-target">%1$s</label><input type="search" id="axle-agent-approvals-target" name="axle_agent_approvals_search" value="%2$s" placeholder="%3$s"> ', esc_html__( 'Ability or route', 'axle-agent-approvals' ), esc_attr( $search ), esc_attr__( 'Ability or route', 'axle-agent-approvals' ) );
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'axle-agent-approvals' ) . '</button></form>';

		$found = $this->log->query(
			array(
				'identity' => $identity,
				'decision' => $decision,
				'search'   => $search,
				'limit'    => $per,
				'offset'   => ( $paged - 1 ) * $per,
			)
		);

		$columns = array(
			'when'     => __( 'When', 'axle-agent-approvals' ),
			'agent'    => __( 'Agent', 'axle-agent-approvals' ),
			'call'     => __( 'Call', 'axle-agent-approvals' ),
			'kind'     => __( 'Kind', 'axle-agent-approvals' ),
			'outcome'  => __( 'Outcome', 'axle-agent-approvals' ),
			'why'      => __( 'Why', 'axle-agent-approvals' ),
			'result'   => __( 'Result', 'axle-agent-approvals' ),
			'duration' => __( 'Time', 'axle-agent-approvals' ),
		);

		if ( ! $found['rows'] ) {
			echo '<div class="axle-empty axle-agent-approvals-empty"><p>' . esc_html__( 'No agent calls yet. Every call an agent makes through an ability or the REST API is logged here. To get one, connect an agent with an application password in your profile, or through the MCP adapter.', 'axle-agent-approvals' ) . '</p></div>';
			return;
		}

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Agent calls', 'axle-agent-approvals' ) );
		echo '<table class="widefat striped axle-agent-approvals-table axle-agent-approvals-stack axle-agent-approvals-activity"><thead><tr>';
		foreach ( $columns as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $found['rows'] as $row ) {
			$outcome = Display::badge( (string) $row['decision'] );
			if ( (int) $row['request_id'] ) {
				$outcome .= sprintf(
					' <a class="axle-agent-approvals-link" href="%1$s">%2$s</a>',
					esc_url( Page::request_url( (int) $row['request_id'] ) ),
					/* translators: %d: request ID. */
					esc_html( sprintf( __( 'Request #%d', 'axle-agent-approvals' ), (int) $row['request_id'] ) )
				);
			}
			printf(
				'<tr data-log="%1$d"><td data-colname="%11$s">%2$s</td><td data-colname="%12$s">%3$s<div class="axle-agent-approvals-sub">%4$s</div></td><td data-colname="%13$s">%5$s</td><td data-colname="%14$s">%6$s</td><td data-colname="%15$s">%7$s</td><td data-colname="%16$s">%8$s</td><td data-colname="%17$s">%9$s</td><td data-colname="%18$s">%10$s</td></tr>',
				(int) $row['id'],
				wp_kses( Display::time( (string) $row['created'] ), Display::allowed_html() ),
				esc_html( Log::identity_label( $row ) ),
				esc_html( Display::via( (string) $row['via'] ) ),
				wp_kses( Display::call( $row ), Display::allowed_html() ),
				esc_html( Display::kind( (string) $row['kind'] ) ),
				wp_kses( $outcome, Display::allowed_html() ),
				esc_html( Display::reason( (string) $row['reason'], $patterns ) ),
				wp_kses( Display::result_html( (string) $row['result'] ), Display::allowed_html() ),
				esc_html( sprintf( /* translators: %d: milliseconds. */ __( '%d ms', 'axle-agent-approvals' ), (int) $row['duration_ms'] ) ),
				esc_attr( $columns['when'] ),
				esc_attr( $columns['agent'] ),
				esc_attr( $columns['call'] ),
				esc_attr( $columns['kind'] ),
				esc_attr( $columns['outcome'] ),
				esc_attr( $columns['why'] ),
				esc_attr( $columns['result'] ),
				esc_attr( $columns['duration'] )
			);
		}
		echo '</tbody></table></div>';

		RequestsView::pagination( $found['total'], $per, $paged );
	}
}
