<?php
/**
 * Tools > Agent Governance.
 *
 * @package AryanX\Axle\AgentGovernance
 */

namespace AryanX\Axle\AgentGovernance\Admin;

use AryanX\Axle\AgentGovernance\Approvals;
use AryanX\Axle\AgentGovernance\Evidence;
use AryanX\Axle\AgentGovernance\Log;
use AryanX\Axle\AgentGovernance\Notifier;
use AryanX\Axle\AgentGovernance\Requirements;
use AryanX\Axle\AgentGovernance\Requests;
use AryanX\Axle\AgentGovernance\Review;
use AryanX\Axle\AgentGovernance\Rollback;
use AryanX\Axle\AgentGovernance\Service;
use AryanX\Axle\AgentGovernance\Settings;
use AryanX\Axle\AgentGovernance\Simulator;
use AryanX\Axle\AgentGovernance\Suggestions;
use AryanX\Axle\AgentGovernance\Webhook;

use const AryanX\Axle\AgentGovernance\PLUGIN_FILE;
use const AryanX\Axle\AgentGovernance\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen, with four tabs: Requests (the approval queue), Activity (the
 * log), Sessions (review and roll back) and Policies. Forms post to
 * admin-post.php and come back with a message.
 */
final class Page implements Service {

	public const SLUG = 'agent-governance';

	/**
	 * Query argument with the code of the message to show after a form.
	 */
	public const NOTICE_ARG = 'agent_governance_notice';

	/**
	 * Query argument with the ID of the rule that was just added.
	 */
	public const RULE_ARG = 'agent_governance_rule';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Session rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Allow rules the approvals suggest.
	 *
	 * @var Suggestions
	 */
	private Suggestions $suggestions;

	/**
	 * Replays the log against a draft policy.
	 *
	 * @var Simulator
	 */
	private Simulator $simulator;

	/**
	 * Signed session evidence.
	 *
	 * @var Evidence
	 */
	private Evidence $evidence;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings    $settings  Settings.
	 * @param Log         $log       The audit log.
	 * @param Requests    $requests  The approval queue.
	 * @param Approvals   $approvals Approvals.
	 * @param Rollback    $rollback  Session rollback.
	 * @param Suggestions $suggestions Allow rules the approvals suggest.
	 * @param Simulator   $simulator Replays the log against a draft policy.
	 * @param Evidence    $evidence  Signed session evidence.
	 */
	public function __construct( Settings $settings, Log $log, Requests $requests, Approvals $approvals, Rollback $rollback, Suggestions $suggestions, Simulator $simulator, Evidence $evidence ) {
		$this->settings    = $settings;
		$this->log         = $log;
		$this->requests    = $requests;
		$this->approvals   = $approvals;
		$this->rollback    = $rollback;
		$this->suggestions = $suggestions;
		$this->simulator   = $simulator;
		$this->evidence    = $evidence;
	}

	/**
	 * Adds the menu and form handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_agent_governance_decide', array( $this, 'handle_decide' ) );
		add_action( 'admin_post_agent_governance_rollback', array( $this, 'handle_rollback' ) );
		add_action( 'admin_post_agent_governance_pause', array( $this, 'handle_pause' ) );
		add_action( 'admin_post_agent_governance_policies', array( $this, 'handle_policies' ) );
		add_action( 'admin_post_agent_governance_accept_suggestion', array( $this, 'handle_accept_suggestion' ) );
		add_action( 'admin_post_agent_governance_dismiss_suggestion', array( $this, 'handle_dismiss_suggestion' ) );
		add_action( 'admin_post_agent_governance_undo_rule', array( $this, 'handle_undo_rule' ) );
		add_action( 'admin_post_agent_governance_dismiss_steps', array( $this, 'handle_dismiss_steps' ) );
		add_action( 'admin_post_agent_governance_evidence', array( $this, 'handle_evidence' ) );
		add_action( 'agent_governance_rules_saved', array( Suggestions::class, 'flush' ) );
		add_action( 'agent_governance_request_executed', array( Suggestions::class, 'flush' ) );
		add_action( 'agent_governance_request_rejected', array( Suggestions::class, 'flush' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds a link to the screen in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Notifier::capability() ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Open', 'agent-governance' ) ) );
		}

		return $links;
	}

	/**
	 * Who may change policies.
	 *
	 * @return string
	 */
	public static function settings_capability(): string {
		/**
		 * Filters the capability that may change policies, the pause and the settings.
		 *
		 * @param string $capability Default manage_options.
		 */
		$cap = (string) apply_filters( 'agent_governance_settings_capability', 'manage_options' );

		return '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * Rows per page on the lists.
	 *
	 * @return int
	 */
	public static function per_page(): int {
		/**
		 * Filters the rows per page on the Requests, Activity and Sessions tabs.
		 *
		 * @param int $per_page Default 30. 5 to 200.
		 */
		return max( 5, min( 200, (int) apply_filters( 'agent_governance_list_per_page', 30 ) ) );
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  requests, activity, sessions or policies.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( string $tab = 'requests', array $args = array() ): string {
		$base = array(
			'page' => self::SLUG,
			'tab'  => $tab,
		);

		return add_query_arg( array_merge( $base, $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * URL of one request.
	 *
	 * @param int $id Request ID.
	 * @return string
	 */
	public static function request_url( int $id ): string {
		return self::url( 'requests', array( 'agent_governance_request' => $id ) );
	}

	/**
	 * Whether the current screen is this one.
	 *
	 * @return bool
	 */
	public static function is_current(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && 'tools_page_' . self::SLUG === $screen->id;
	}

	/**
	 * The label under Tools. Short, so it fits on one line with the count of
	 * waiting requests next to it.
	 *
	 * @return string Plain text.
	 */
	public static function menu_title(): string {
		/**
		 * Filters the menu label under Tools. The screen keeps its title, Agent Governance.
		 *
		 * @param string $title Default "AI Agents".
		 */
		$title = trim( (string) apply_filters( 'agent_governance_menu_title', __( 'AI Agents', 'agent-governance' ) ) );

		return '' !== $title ? $title : __( 'AI Agents', 'agent-governance' );
	}

	/**
	 * Adds Tools > AI Agents, with the count of waiting requests.
	 */
	public function add_page(): void {
		$count = current_user_can( Notifier::capability() ) ? $this->requests->pending_count_for( get_current_user_id() ) : 0;
		$title = __( 'Agent Governance', 'agent-governance' );
		$label = esc_html( self::menu_title() );
		$menu  = $count ? $label . sprintf( ' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>', $count ) : $label;

		$hook = add_management_page( $title, $menu, Notifier::capability(), self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue' ) );
			add_action( "load-{$hook}", array( $this, 'help' ) );
		}
	}

	/**
	 * Styles and the small script for confirmations and the rules table.
	 */
	public function enqueue(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'agent-governance-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		wp_enqueue_script( 'agent-governance-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-hooks', 'wp-a11y', 'heartbeat' ), VERSION, true );
	}

	/**
	 * The current tab.
	 *
	 * @return string
	 */
	private function tab(): string {
		$tab = Request::key( 'tab' );

		return in_array( $tab, array( 'requests', 'activity', 'sessions', 'policies' ), true ) ? $tab : 'requests';
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'agent-governance' ), 403 );
		}

		$tab   = $this->tab();
		$count = $this->requests->pending_count_for( get_current_user_id() );
		$tabs  = array(
			'requests' => $count
				/* translators: %d: number of waiting requests. */
				? sprintf( __( 'Requests (%d)', 'agent-governance' ), $count )
				: __( 'Requests', 'agent-governance' ),
			'activity' => __( 'Activity', 'agent-governance' ),
			'sessions' => __( 'Sessions', 'agent-governance' ),
		);
		if ( current_user_can( self::settings_capability() ) ) {
			$tabs['policies'] = __( 'Policies', 'agent-governance' );
		}

		echo '<div class="wrap axle-ui agent-governance-wrap" data-agent-governance-pending="' . (int) $count . '" data-agent-governance-tab="' . esc_attr( $tab ) . '" data-agent-governance-cancel="' . esc_attr__( 'Cancel', 'agent-governance' ) . '" data-agent-governance-busy="' . esc_attr__( 'Trying the policy on past calls.', 'agent-governance' ) . '">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Agent Governance', 'agent-governance' ) . '</h1>';
		$this->render_pause( false );
		echo '<hr class="wp-header-end">';
		$this->render_pause( true );
		$this->render_message();
		$this->render_requirements();

		echo '<nav class="nav-tab-wrapper agent-governance-tabs">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', $key === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';

		$intros = array(
			'requests' => __( 'Agent calls that wait for a person. Approving runs the call as the agent\'s user; rejecting tells the agent why.', 'agent-governance' ),
			'activity' => __( 'Every call an agent made, and what your rules did with it.', 'agent-governance' ),
			'policies' => __( 'Rules decide which agent calls run, wait for approval or are refused.', 'agent-governance' ),
		);
		if ( isset( $intros[ $tab ] ) ) {
			echo '<p class="axle-intro">' . esc_html( $intros[ $tab ] ) . '</p>';
		}

		if ( 'requests' === $tab && ! Request::has( 'agent_governance_request' ) ) {
			$this->render_steps();
		}

		switch ( $tab ) {
			case 'activity':
				( new ActivityView( $this->log, $this->settings ) )->render();
				break;
			case 'sessions':
				( new SessionsView( $this->log, $this->rollback ) )->render();
				break;
			case 'policies':
				if ( isset( $tabs['policies'] ) ) {
					$this->render_policies();
				}
				break;
			default:
				( new RequestsView( $this->requests, $this->suggestions ) )->render();
		}

		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The pause button beside the heading, or the banner under it once paused.
	 *
	 * @param bool $banner False for the part before the header rule, true for the part after it.
	 */
	private function render_pause( bool $banner ): void {
		$can     = current_user_can( self::settings_capability() );
		$paused  = $this->settings->is_paused();
		$confirm = $paused ? '' : __( 'This refuses every agent write on the site until someone resumes them. Agents can still read. You can undo it with the Resume button.', 'agent-governance' );

		if ( $banner !== $paused ) {
			if ( ! $banner && $paused ) {
				echo '<span class="axle-status"><span class="axle-badge axle-badge--warning">' . esc_html__( 'Paused', 'agent-governance' ) . '</span></span>';
			}
			return;
		}

		if ( $paused ) {
			$by = get_userdata( (int) $this->settings->get( 'paused_by' ) );
			echo '<div class="notice notice-warning inline agent-governance-paused" role="status"><p><strong>' . esc_html__( 'Agent writes are paused.', 'agent-governance' ) . '</strong> ';
			if ( $by ) {
				/* translators: %s: user name. */
				echo esc_html( sprintf( __( 'Paused by %s.', 'agent-governance' ), $by->display_name ) ) . ' ' . wp_kses( AxleUi::relative_time( (int) $this->settings->get( 'paused_at' ) ), Display::allowed_html() ) . '. ';
			}
			echo esc_html__( 'Agents can still read; every write is refused.', 'agent-governance' );
			echo '</p>';
		}

		if ( $can ) {
			printf(
				'<form method="post" action="%1$s" class="agent-governance-pause-form"><input type="hidden" name="action" value="agent_governance_pause"><input type="hidden" name="agent_governance_do" value="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $paused ? 'resume' : 'pause' )
			);
			wp_nonce_field( 'agent_governance_pause' );
			printf(
				'<button type="submit" class="%1$s" data-agent-governance-confirm="%2$s" data-agent-governance-action="%3$s">%4$s</button></form>',
				esc_attr( $paused ? 'button' : 'page-title-action agent-governance-pause-button' ),
				esc_attr( $confirm ),
				esc_attr( $paused ? 'resume' : 'pause' ),
				esc_html( $paused ? __( 'Resume agent writes', 'agent-governance' ) : __( 'Pause agent writes', 'agent-governance' ) )
			);
		}

		if ( $paused ) {
			echo '</div>';
		}
	}

	/**
	 * The message after a form was handled.
	 */
	private function render_message(): void {
		$code = Request::key( self::NOTICE_ARG );
		if ( '' === $code ) {
			return;
		}

		$messages = array(
			'executed'       => array( 'success', __( 'Approved. The call ran.', 'agent-governance' ) ),
			'failed'         => array( 'warning', __( 'Approved, but the call failed. The error is under Result.', 'agent-governance' ) ),
			'rejected'       => array( 'success', __( 'Rejected. The agent will see your reason.', 'agent-governance' ) ),
			'error'          => array( 'error', __( 'That did not work.', 'agent-governance' ) ),
			'rolled_back'    => array( 'success', __( 'Session rolled back.', 'agent-governance' ) ),
			'paused'         => array( 'warning', __( 'Agent writes are paused.', 'agent-governance' ) ),
			'resumed'        => array( 'success', __( 'Agent writes are allowed again.', 'agent-governance' ) ),
			'saved'          => array( 'success', __( 'Policies saved.', 'agent-governance' ) ),
			'webhook_ok'     => array( 'success', __( 'Policies saved. The test message was delivered.', 'agent-governance' ) ),
			'webhook_failed' => array( 'error', __( 'Policies saved. The test message was not delivered. Check the address and try again.', 'agent-governance' ) ),
			'webhook_none'   => array( 'warning', __( 'Policies saved. Enter a webhook address to send a test.', 'agent-governance' ) ),
			'rule_added'     => array( 'success', __( 'Rule added. It is the first rule, so it applies right away.', 'agent-governance' ) ),
			'rule_gone'      => array( 'success', __( 'Rule removed.', 'agent-governance' ) ),
			'dismissed'      => array( 'success', __( 'Suggestion hidden. It will not come back for you.', 'agent-governance' ) ),
			'steps_done'     => array( 'success', __( 'Getting started hidden.', 'agent-governance' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		// The details were kept for this person by the handler, never read from the address.
		$extra = self::take_detail();
		$text  = $messages[ $code ][1] . ( '' !== $extra ? ' ' . $extra : '' );

		printf(
			'<div class="notice notice-%1$s is-dismissible agent-governance-message" data-agent-governance-speak="%2$s"><p>%3$s',
			esc_attr( $messages[ $code ][0] ),
			esc_attr( $text ),
			esc_html( $text )
		);

		// An added rule can be taken out again.
		$rule_id = Request::key( self::RULE_ARG );
		if ( 'rule_added' === $code && '' !== $rule_id && current_user_can( self::settings_capability() ) ) {
			$undo = add_query_arg(
				array(
					'action'       => 'agent_governance_undo_rule',
					self::RULE_ARG => $rule_id,
				),
				admin_url( 'admin-post.php' )
			);
			printf( ' <a href="%1$s">%2$s</a>', esc_url( wp_nonce_url( $undo, 'agent_governance_undo_rule_' . $rule_id ) ), esc_html__( 'Undo', 'agent-governance' ) );
		}

		echo '</p></div>';
	}

	/**
	 * Warns, on this screen only, when ability calls cannot be guarded.
	 */
	private function render_requirements(): void {
		$message = Requirements::message();
		if ( '' === $message ) {
			return;
		}

		echo '<div class="notice notice-warning is-dismissible inline agent-governance-requirements"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Keeps the details of a message for the current person, for the next screen.
	 *
	 * @param string $detail Plain text.
	 */
	private static function keep_detail( string $detail ): void {
		set_transient( 'agent_governance_detail_' . get_current_user_id(), $detail, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * The details kept for the current person, once.
	 *
	 * @return string Plain text.
	 */
	private static function take_detail(): string {
		$key    = 'agent_governance_detail_' . get_current_user_id();
		$detail = get_transient( $key );
		if ( false === $detail ) {
			return '';
		}

		delete_transient( $key );

		return sanitize_text_field( (string) $detail );
	}

	/**
	 * Approve or reject.
	 */
	public function handle_decide(): void {
		$id = isset( $_POST['agent_governance_request'] ) ? absint( $_POST['agent_governance_request'] ) : 0;
		check_admin_referer( 'agent_governance_decide_' . $id );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to decide agent requests.', 'agent-governance' ), 403 );
		}

		$decision = isset( $_POST['agent_governance_decision'] ) ? sanitize_key( wp_unslash( $_POST['agent_governance_decision'] ) ) : '';
		$reason   = isset( $_POST['agent_governance_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['agent_governance_reason'] ) ) : '';
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			$this->back( self::request_url( $id ), 'error' );
		}

		$result = 'approve' === $decision
			? $this->approvals->approve( $id, get_current_user_id() )
			: $this->approvals->reject( $id, get_current_user_id(), $reason );

		if ( is_wp_error( $result ) ) {
			$this->back( self::request_url( $id ), 'error', $result->get_error_message() );
		}

		$this->back( self::request_url( $id ), 'approve' === $decision ? (string) $result['status'] : 'rejected' );
	}

	/**
	 * Roll back a session.
	 */
	public function handle_rollback(): void {
		$session = isset( $_POST['agent_governance_session'] ) ? sanitize_text_field( wp_unslash( $_POST['agent_governance_session'] ) ) : '';
		check_admin_referer( 'agent_governance_rollback_' . $session );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to roll back agent sessions.', 'agent-governance' ), 403 );
		}

		$plan   = $this->rollback->plan( $this->log->session_rows( $session ) );
		$result = $this->rollback->run( $plan, $session );

		$detail = sprintf(
			/* translators: 1: posts restored, 2: posts trashed, 3: failures. */
			__( 'Restored %1$d, moved to the trash %2$d, failed %3$d.', 'agent-governance' ),
			$result['restored'],
			$result['trashed'],
			$result['failed']
		);
		if ( $result['denied'] ) {
			$detail .= ' ' . sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was left alone because you are not allowed to change it.', '%d posts were left alone because you are not allowed to change them.', $result['denied'], 'agent-governance' ),
				$result['denied']
			);
		}

		$this->back( self::url( 'sessions', array( 'agent_governance_session' => $session ) ), 'rolled_back', $detail );
	}

	/**
	 * Pause or resume.
	 */
	public function handle_pause(): void {
		check_admin_referer( 'agent_governance_pause' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to pause agents.', 'agent-governance' ), 403 );
		}

		$resume = isset( $_POST['agent_governance_do'] ) && 'resume' === sanitize_key( wp_unslash( $_POST['agent_governance_do'] ) );
		if ( $resume ) {
			$this->settings->resume( get_current_user_id() );
		} else {
			$this->settings->pause( get_current_user_id() );
		}

		$referer = wp_get_referer();
		$this->back( $referer ? $referer : self::url(), $resume ? 'resumed' : 'paused' );
	}

	/**
	 * Save policies.
	 */
	public function handle_policies(): void {
		check_admin_referer( 'agent_governance_policies' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'agent-governance' ), 403 );
		}

		$posted = $this->posted_policy();
		$url    = isset( $_POST['agent_governance_webhook_url'] ) ? Settings::clean_webhook_url( sanitize_text_field( wp_unslash( $_POST['agent_governance_webhook_url'] ) ) ) : '';

		// The webhook shows details only for what the person who set it up could open.
		$by = $url === $this->settings->get( 'webhook_url' ) && (int) $this->settings->get( 'webhook_by' ) > 0 ? (int) $this->settings->get( 'webhook_by' ) : get_current_user_id();

		$this->settings->update(
			array(
				'rate_limit'     => $posted['rate_limit'],
				'retention_days' => isset( $_POST['agent_governance_retention_days'] ) ? absint( $_POST['agent_governance_retention_days'] ) : 30,
				'email'          => ! empty( $_POST['agent_governance_email'] ),
				'notice'         => ! empty( $_POST['agent_governance_notice'] ),
				'webhook_url'    => $url,
				'webhook_format' => isset( $_POST['agent_governance_webhook_format'] ) ? sanitize_key( wp_unslash( $_POST['agent_governance_webhook_format'] ) ) : 'json',
				'webhook_by'     => '' === $url ? 0 : $by,
				'batch_minutes'  => isset( $_POST['agent_governance_batch_minutes'] ) ? absint( $_POST['agent_governance_batch_minutes'] ) : 5,
				'reminder_hours' => isset( $_POST['agent_governance_reminder_hours'] ) ? absint( $_POST['agent_governance_reminder_hours'] ) : 4,
				'defaults'       => $posted['defaults'],
			)
		);

		$rules = $posted['rules'];
		$this->settings->save_rules( $rules );

		if ( ! empty( $_POST['agent_governance_send_test'] ) ) {
			if ( '' === $url ) {
				$this->back( self::url( 'policies' ), 'webhook_none' );
			}
			$webhook = new Webhook( $this->settings );
			$this->back( self::url( 'policies' ), $webhook->test() ? 'webhook_ok' : 'webhook_failed', (string) ( Webhook::status()['message'] ?? '' ) );
		}

		$this->back( self::url( 'policies' ), 'saved' );
	}

	/**
	 * The policy fields of the Policies form: rules, what happens when no rule matches and the rate limit.
	 * The caller has checked the capability.
	 *
	 * @return array{rules: array[], defaults: array, rate_limit: int}
	 */
	private function posted_policy(): array {
		check_admin_referer( 'agent_governance_policies' );

		$defaults = isset( $_POST['agent_governance_defaults'] ) && is_array( $_POST['agent_governance_defaults'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['agent_governance_defaults'] ) ) : array();
		$limit    = isset( $_POST['agent_governance_rate_limit'] ) ? absint( $_POST['agent_governance_rate_limit'] ) : 60;
		$rules    = array();
		if ( isset( $_POST['agent_governance_rules'] ) && is_array( $_POST['agent_governance_rules'] ) ) {
			foreach ( map_deep( wp_unslash( $_POST['agent_governance_rules'] ), 'sanitize_text_field' ) as $rule ) {
				if ( ! is_array( $rule ) || ! empty( $rule['remove'] ) ) {
					continue;
				}
				$rules[] = array(
					'id'      => sanitize_key( (string) ( $rule['id'] ?? '' ) ),
					'scope'   => sanitize_key( (string) ( $rule['scope'] ?? '' ) ),
					'subject' => (string) ( $rule['subject'] ?? '' ),
					'pattern' => (string) ( $rule['pattern'] ?? '' ),
					'action'  => sanitize_key( (string) ( $rule['action'] ?? '' ) ),
				);
			}
		}

		return array(
			'rules'      => $rules,
			'defaults'   => $defaults,
			'rate_limit' => $limit,
		);
	}

	/**
	 * The Policies tab. When the form was posted with "Try this policy", replays
	 * the log against the draft in it and shows the result above the form.
	 */
	private function render_policies(): void {
		$view = new PoliciesView( $this->settings, $this->log, $this->simulator );

		if ( ! isset( $_POST['agent_governance_try'] ) ) {
			$view->render();
			return;
		}

		check_admin_referer( 'agent_governance_policies' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'agent-governance' ), 403 );
		}

		$posted = $this->posted_policy();
		$days   = Simulator::days( isset( $_POST['agent_governance_try_days'] ) ? absint( $_POST['agent_governance_try_days'] ) : 0 );
		$draft  = $this->simulator->draft( $posted );
		$result = $this->simulator->run(
			array(
				'live'  => $this->simulator->live(),
				'draft' => $draft,
			),
			$days
		);

		update_user_meta( get_current_user_id(), 'agent_governance_tried_policy', time() );

		$view->render( $draft, $result, $days );
	}

	/**
	 * The "Get started" card, until it is done or dismissed by this user.
	 */
	private function render_steps(): void {
		$user = get_current_user_id();
		if ( ! current_user_can( self::settings_capability() ) || get_user_meta( $user, Suggestions::STEPS_META, true ) ) {
			return;
		}

		$steps = array(
			array(
				'title' => __( 'Connect an agent', 'agent-governance' ),
				'text'  => Requirements::mcp_adapter()
					? __( 'An agent counts once it calls the site with an application password or through the MCP adapter. Create an application password in your profile.', 'agent-governance' )
					: __( 'An agent counts once it calls the site with an application password. Create one in your profile. The MCP adapter plugin is not active, so agents cannot connect through MCP until you install it.', 'agent-governance' ),
				'done'  => (bool) $this->log->identities(),
				'url'   => admin_url( 'profile.php#application-passwords-section' ),
				'label' => __( 'Create an application password', 'agent-governance' ),
			),
			array(
				'title' => __( 'Check the rules', 'agent-governance' ),
				'text'  => __( 'By default reads and writes run and are logged, and destructive calls wait for approval. Change that for an agent, a user or a role.', 'agent-governance' ),
				'done'  => false !== get_option( Settings::OPTION, false ) || (bool) $this->settings->rules(),
				'url'   => self::url( 'policies' ),
				'label' => __( 'Open policies', 'agent-governance' ),
			),
			array(
				'title' => __( 'Try a policy on past calls', 'agent-governance' ),
				'text'  => __( 'See what a rule would have held, allowed or refused over the last 30 days before you switch it on.', 'agent-governance' ),
				'done'  => (bool) get_user_meta( $user, 'agent_governance_tried_policy', true ),
				'url'   => self::url( 'policies' ) . '#agent-governance-try',
				'label' => __( 'Try a policy', 'agent-governance' ),
			),
		);

		$open = array_filter(
			$steps,
			static function ( array $step ): bool {
				return ! $step['done'];
			}
		);
		if ( ! $open ) {
			return;
		}

		echo '<section class="axle-card agent-governance-steps" aria-labelledby="agent-governance-steps-title"><h2 class="axle-card__title" id="agent-governance-steps-title">' . esc_html__( 'Get started', 'agent-governance' ) . '</h2><ol class="axle-steps">';
		foreach ( $steps as $step ) {
			printf(
				'<li class="axle-step"><div class="axle-step__body"><strong class="axle-step__title">%1$s</strong><p>%2$s</p></div>',
				esc_html( $step['title'] ),
				esc_html( $step['text'] )
			);
			if ( $step['done'] ) {
				echo '<span class="axle-badge axle-badge--good">' . esc_html__( 'Done', 'agent-governance' ) . '</span>';
			} else {
				printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $step['url'] ), esc_html( $step['label'] ) );
			}
			echo '</li>';
		}
		echo '</ol>';
		printf( '<form method="post" action="%1$s"><input type="hidden" name="action" value="agent_governance_dismiss_steps">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'agent_governance_dismiss_steps' );
		printf( '<p><button type="submit" class="button-link">%1$s</button></p></form></section>', esc_html__( 'Hide this', 'agent-governance' ) );
	}

	/**
	 * Help tabs for the screen: an overview, and one tab for each job of the tab being shown.
	 */
	public function help(): void {
		$tab = $this->tab();

		$tabs = array(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'agent-governance' ),
				'content' => '<p>' . esc_html__( 'Agent Governance watches AI agents that call this site, through application passwords or the MCP adapter. It holds risky calls until a person approves them, keeps a log of every call and lets you roll back what an agent changed.', 'agent-governance' ) . '</p><p>' . esc_html__( 'Requests are the calls waiting for you. Activity is the log. Sessions group one agent\'s work. Policies are the rules.', 'agent-governance' ) . '</p>',
			),
		);

		$jobs = array(
			'requests' => array(
				array(
					'id'      => 'deciding',
					'title'   => __( 'Deciding a request', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Open a waiting request to see what it would change. Approve and run runs it now as the user the agent signed in as. Reject tells the agent your reason. You can only decide a request about something you could change yourself.', 'agent-governance' ) . '</p>',
				),
				array(
					'id'      => 'suggestions',
					'title'   => __( 'Suggested rules', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'When you approve the same kind of call from the same agent many times and never reject it, the queue suggests an allow rule. It shows what the rule would have done over the last 30 days. Nothing is added until you accept, and you can undo it.', 'agent-governance' ) . '</p>',
				),
			),
			'activity' => array(
				array(
					'id'      => 'filtering',
					'title'   => __( 'Finding a call', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Filter by agent, outcome or part of the ability name or route. The Why column says which rule or default decided the call.', 'agent-governance' ) . '</p>',
				),
			),
			'sessions' => array(
				array(
					'id'      => 'rollback',
					'title'   => __( 'Rolling back', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Review a session to see the posts the agent changed. Roll back restores each one to how it was before, or moves what the agent created to the trash. Posts you are not allowed to edit are left alone.', 'agent-governance' ) . '</p>',
				),
				array(
					'id'      => 'evidence',
					'title'   => __( 'Evidence', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Download signed evidence for a session: its calls, decisions, approvers and timings as a JSON file this site signs. The command wp agent-governance verify-evidence checks it later.', 'agent-governance' ) . '</p>',
				),
			),
			'policies' => array(
				array(
					'id'      => 'notifications',
					'title'   => __( 'Telling approvers', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Approvers get an email when a call is held, and the webhook gets a message if you set one. The first request after a quiet spell goes out at once. Requests that follow within the group time are sent together. A reminder goes out before a request expires.', 'agent-governance' ) . '</p><p>' . esc_html__( 'Each approver can turn their own email, reminders and notice off on their profile. People are only told about requests on things they could change themselves. Nobody can approve from a message: the link opens wp-admin, where you sign in and confirm.', 'agent-governance' ) . '</p>',
				),
				array(
					'id'      => 'rules',
					'title'   => __( 'Rules', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'The first matching rule wins: rules for the agent first, then its user, then its role, then every agent. When no rule matches, the default for the kind of call decides.', 'agent-governance' ) . '</p>',
				),
				array(
					'id'      => 'try',
					'title'   => __( 'Trying a policy', 'agent-governance' ),
					'content' => '<p>' . esc_html__( 'Try this policy replays past calls against the form as it is now, without saving it. It shows, per agent, how many calls would be allowed, held, refused or rate limited, and how that differs from today.', 'agent-governance' ) . '</p>',
				),
			),
		);

		AxleUi::help_tabs( array_merge( $tabs, $jobs[ $tab ] ?? array() ) );
	}

	/**
	 * Adds a suggested allow rule.
	 */
	public function handle_accept_suggestion(): void {
		$key = isset( $_POST['agent_governance_suggestion'] ) ? sanitize_key( wp_unslash( $_POST['agent_governance_suggestion'] ) ) : '';
		check_admin_referer( 'agent_governance_suggestion_' . $key );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'agent-governance' ), 403 );
		}

		$suggestion = $this->suggestions->find( $key );
		$rule       = $suggestion ? $this->suggestions->accept( $suggestion, get_current_user_id() ) : null;
		if ( ! $rule ) {
			$this->back( self::url( 'requests' ), 'error', __( 'That suggestion is no longer valid. Nothing was changed.', 'agent-governance' ) );
		}

		$args = array(
			self::NOTICE_ARG => 'rule_added',
			self::RULE_ARG   => $rule['id'],
		);
		wp_safe_redirect( add_query_arg( $args, self::url( 'requests' ) ) );
		exit;
	}

	/**
	 * Hides a suggestion for the current user.
	 */
	public function handle_dismiss_suggestion(): void {
		$key = isset( $_POST['agent_governance_suggestion'] ) ? sanitize_key( wp_unslash( $_POST['agent_governance_suggestion'] ) ) : '';
		check_admin_referer( 'agent_governance_suggestion_' . $key );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'agent-governance' ), 403 );
		}

		$this->suggestions->dismiss( $key, get_current_user_id() );
		$this->back( self::url( 'requests' ), 'dismissed' );
	}

	/**
	 * Takes an added rule out again.
	 */
	public function handle_undo_rule(): void {
		$id = isset( $_GET[ self::RULE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RULE_ARG ] ) ) : '';
		check_admin_referer( 'agent_governance_undo_rule_' . $id );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'agent-governance' ), 403 );
		}

		$this->settings->delete_rule( $id );
		$this->back( self::url( 'requests' ), 'rule_gone' );
	}

	/**
	 * Hides the Get started card for the current user.
	 */
	public function handle_dismiss_steps(): void {
		check_admin_referer( 'agent_governance_dismiss_steps' );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'agent-governance' ), 403 );
		}

		update_user_meta( get_current_user_id(), Suggestions::STEPS_META, 1 );
		$this->back( self::url( 'requests' ), 'steps_done' );
	}

	/**
	 * Sends the signed evidence file of a session.
	 */
	public function handle_evidence(): void {
		$session = isset( $_POST['agent_governance_session'] ) ? sanitize_text_field( wp_unslash( $_POST['agent_governance_session'] ) ) : '';
		check_admin_referer( 'agent_governance_evidence_' . $session );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'agent-governance' ), 403 );
		}

		$file = $this->evidence->export( $session );
		if ( ! $file ) {
			$this->back( self::url( 'sessions' ), 'error', __( 'No calls in that session.', 'agent-governance' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="agent-session-evidence-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		// A JSON file with its own content type. These are the same bytes as Evidence::encode(), which the signature covers.
		echo wp_json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * Redirects back with a message, and stops.
	 *
	 * @param string $url    Where to.
	 * @param string $code   Message code.
	 * @param string $detail Extra text.
	 */
	private function back( string $url, string $code, string $detail = '' ): void {
		if ( '' !== $detail ) {
			self::keep_detail( $detail );
		}

		wp_safe_redirect( add_query_arg( self::NOTICE_ARG, $code, remove_query_arg( array( self::NOTICE_ARG, self::RULE_ARG ), $url ) ) );
		exit;
	}
}
