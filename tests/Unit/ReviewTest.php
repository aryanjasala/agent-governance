<?php
/**
 * Tests for object-level checks on requests, suggestions and evidence.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Evidence;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Review;
use AryanX\Axle\AgentApprovals\Simulator;
use AryanX\Axle\AgentApprovals\Suggestions;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Covers Review, Suggestions and Evidence.
 */
final class ReviewTest extends AgentTestCase {

	/**
	 * Capabilities by user ID, then name.
	 *
	 * @var array<int, array<string, bool>>
	 */
	private $user_caps = array();

	protected function setUp(): void {
		parent::setUp();
		$this->user_caps = array(
			1 => array( 'edit_post' => true, 'edit_user' => true, 'edit_term' => true, 'manage_options' => true, 'create_users' => true ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			2 => array(),
		);
		Functions\when( 'user_can' )->alias(
			function ( $user, $cap ) {
				return ! empty( $this->user_caps[ (int) $user ][ $cap ] );
			}
		);
		Functions\when( 'post_type_exists' )->alias(
			static function ( $type ) {
				return 'post' === $type || 'page' === $type;
			}
		);
		Functions\when( 'taxonomy_exists' )->alias(
			static function ( $type ) {
				return 'category' === $type;
			}
		);
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 5 ) );
		Functions\when( 'get_term' )->justReturn( (object) array( 'term_id' => 3 ) );
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );
	}

	/**
	 * A request about an object.
	 *
	 * @param array  $object Object: type, id.
	 * @param string $target Route.
	 * @param string $method Method.
	 * @return array
	 */
	private function request_about( array $object, string $target = '/wp/v2/posts/5', string $method = 'POST' ): array {
		return $this->request_row(
			array(
				'source'  => 'rest',
				'target'  => $target,
				'method'  => $method,
				'dry_run' => (string) wp_json_encode( array( 'supported' => true, 'summary' => 'x', 'object' => $object ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			)
		);
	}

	public function test_an_approver_needs_access_to_the_object(): void {
		$post = $this->request_about( array( 'type' => 'post', 'id' => 5 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertTrue( Review::can( $post, 1 ) );
		$this->assertFalse( Review::can( $post, 2 ), 'An approver who cannot edit the post may not see its preview.' );

		$this->assertFalse( Review::can( $this->request_about( array( 'type' => 'user', 'id' => 1 ), '/wp/v2/users/1' ), 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( Review::can( $this->request_about( array( 'type' => 'category', 'id' => 3 ), '/wp/v2/categories/3' ), 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_routes_without_an_object_use_their_own_capability(): void {
		$this->assertFalse( Review::can( $this->request_about( array(), '/wp/v2/settings' ), 2 ) );
		$this->assertTrue( Review::can( $this->request_about( array(), '/wp/v2/settings' ), 1 ) );
		$this->assertFalse( Review::can( $this->request_about( array(), '/wp/v2/users' ), 2 ) );
		$this->assertFalse( Review::can( $this->request_about( array(), '/wp/v2/plugins/akismet/akismet', 'DELETE' ), 2 ) );
		$this->assertFalse( Review::can( $this->request_row(), 2 ), 'An ability is not a call this knows: it needs manage_options.' );
		$this->assertTrue( Review::can( $this->request_row(), 1 ) );
	}

	/**
	 * A REST request with a body.
	 *
	 * @param string $target Route.
	 * @param string $method Method.
	 * @param array  $body   Body.
	 * @return array
	 */
	private function rest_call( string $target, string $method, array $body = array() ): array {
		return $this->request_row(
			array(
				'source'  => 'rest',
				'target'  => $target,
				'method'  => $method,
				'input'   => (string) wp_json_encode(
					array(
						'query' => array(),
						'body'  => $body,
					)
				),
				'dry_run' => '{"supported":true,"summary":"x","object":null}',
			)
		);
	}

	public function test_the_approver_needs_the_capability_for_what_the_call_would_do(): void {
		$install  = $this->rest_call( '/wp/v2/plugins', 'POST', array( 'slug' => 'hello-dolly' ) );
		$activate = $this->rest_call( '/wp/v2/plugins/akismet/akismet', 'POST', array( 'status' => 'active' ) );

		$this->assertSame( array( array( 'install_plugins' ) ), Review::caps( $install ) );
		$this->assertSame( array( array( 'install_plugins' ), array( 'activate_plugins' ) ), Review::caps( $this->rest_call( '/wp/v2/plugins', 'POST', array( 'slug' => 'x', 'status' => 'active' ) ) ) );
		$this->assertSame( array( array( 'activate_plugins' ), array( 'activate_plugin', 'akismet/akismet.php' ) ), Review::caps( $activate ) );
		$this->assertSame( array( array( 'delete_plugins' ), array( 'deactivate_plugin', 'akismet/akismet.php' ) ), Review::caps( $this->rest_call( '/wp/v2/plugins/akismet/akismet', 'DELETE' ) ) );
		$this->assertSame( array( array( 'create_users' ), array( 'promote_users' ) ), Review::caps( $this->rest_call( '/wp/v2/users', 'POST', array( 'roles' => array( 'administrator' ) ) ) ) );
		$this->assertSame( array( array( 'manage_options' ) ), Review::caps( $this->rest_call( '/wp/v2/settings', 'POST' ) ) );
		$this->assertSame( array( array( 'edit_theme_options' ) ), Review::caps( $this->rest_call( '/wp/v2/menu-items/4', 'POST' ) ) );
		$this->assertNull( Review::caps( $this->rest_call( '/my-plugin/v1/thing', 'POST' ) ), 'Unknown: the strictest rule.' );
		$this->assertNull( Review::caps( $this->request_row() ), 'An ability: the strictest rule.' );

		// An approver who may activate plugins but not install them cannot approve an install.
		$this->user_caps[2] = array(
			'activate_plugins' => true,
			'activate_plugin'  => true,
		);
		$this->assertFalse( Review::can( $install, 2 ) );
		$this->assertTrue( Review::can( $activate, 2 ) );

		$this->user_caps[2]['install_plugins'] = true;
		$this->assertTrue( Review::can( $install, 2 ) );
	}

	public function test_an_unknown_call_needs_manage_options_and_its_own_permission_check(): void {
		$call = $this->rest_call( '/my-plugin/v1/things/3', 'POST', array( 'name' => 'x' ) );
		$seen = array();
		Functions\when( 'rest_get_server' )->justReturn(
			new class( $seen ) {
				/**
				 * Who the permission callback ran as.
				 *
				 * @var array
				 */
				public $seen;

				/**
				 * Sets up.
				 *
				 * @param array $seen Who ran.
				 */
				public function __construct( array &$seen ) {
					$this->seen = &$seen;
				}

				/**
				 * One route, allowed only for user 1.
				 *
				 * @return array
				 */
				public function get_routes(): array {
					return array(
						'/my-plugin/v1/things/(?P<id>\\d+)' => array(
							array(
								'methods'             => array( 'POST' => true ),
								'permission_callback' => function ( $request ) {
									$this->seen[] = array( get_current_user_id(), $request->get_param( 'id' ), $request->get_param( 'name' ) );
									return 1 === get_current_user_id();
								},
							),
						),
					);
				}
			}
		);

		$this->user_id = 9;
		$this->assertTrue( Review::can( $call, 1 ) );
		$this->user_caps[2]['manage_options'] = true;
		$this->assertFalse( Review::can( $call, 2 ), 'manage_options is not enough when the call itself would be refused to them.' );
		$this->assertSame( array( array( 1, '3', 'x' ), array( 2, '3', 'x' ) ), $seen, 'The check ran as each approver, with the call\'s own parameters.' );
		$this->assertSame( 9, $this->user_id, 'The current user is back afterwards.' );
	}

	public function test_the_filter_has_the_last_word(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_can_review_request' )->once()->andReturn( false );
		$this->assertFalse( Review::can( $this->request_row(), 1 ) );
	}

	public function test_deciding_is_refused_without_access_and_nothing_changes(): void {
		$this->wpdb->returns['get_row'][] = $this->request_about( array( 'type' => 'post', 'id' => 5 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$error = $this->approvals->approve( 7, 2 );

		$this->assertSame( 'axle_agent_approvals_forbidden', $error->get_error_code() );
		$this->assertSame( array(), $this->wpdb->updated );
	}

	public function test_only_approvers_who_can_open_the_object_are_emailed(): void {
		Functions\when( 'get_users' )->justReturn(
			array(
				(object) array( 'ID' => 1, 'user_email' => 'admin@example.com' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				(object) array( 'ID' => 2, 'user_email' => 'ed@example.com' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			)
		);

		$this->assertSame( array( 'admin@example.com' ), $this->notifier->recipients( $this->request_about( array( 'type' => 'post', 'id' => 5 ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_a_rollback_leaves_posts_the_person_may_not_edit_and_stays_open(): void {
		$this->caps['edit_post'] = false;
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 5, 'post_status' => 'draft', 'post_title' => 'Secret title' ) );
		Functions\when( 'get_the_title' )->justReturn( 'Secret title' );
		Functions\when( 'wp_get_post_revision' )->justReturn( (object) array() );
		Functions\expect( 'wp_restore_post_revision' )->never();

		$plan = $this->rollback->plan( array( $this->log_row( array( 'changes' => '[{"post_id":5,"action":"updated","revision_id":41,"status":"publish"}]' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( $plan['posts'][0]['possible'] );
		$this->assertSame( 'Post #5', $plan['posts'][0]['title'], 'The title is not shown.' );

		$result = $this->rollback->run( $plan, 's1' );
		$this->assertSame( 1, $result['denied'] );
		$this->assertSame( array(), $this->wpdb->queries, 'The session is not marked as rolled back.' );
	}

	public function test_a_rule_is_suggested_after_enough_approvals_and_never_after_a_rejection(): void {
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$base = array(
			'identity' => 'app:aaaa-1111',
			'agent'    => 'Helper',
			'user_id'  => 2,
			'kind'     => 'destructive',
			'source'   => 'rest',
			'method'   => 'DELETE',
		);
		// Approvals of different posts are one kind of call.
		$this->wpdb->returns['get_results'] = array(
			array(
				$base + array( 'target' => '/wp/v2/posts/1', 'status' => 'executed', 'n' => 3 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$base + array( 'target' => '/wp/v2/posts/2', 'status' => 'failed', 'n' => 3 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$base + array( 'target' => '/wp/v2/pages/9', 'status' => 'executed', 'n' => 9 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$base + array( 'target' => '/wp/v2/pages/10', 'status' => 'rejected', 'n' => 1 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			),
			array(),
		);
		$this->wpdb->returns['get_var'] = array( null );

		$suggestions = new Suggestions( $this->settings, $this->requests, new Simulator( $this->settings, $this->log ) );
		$found       = $suggestions->all();

		$this->assertCount( 1, $found, 'Pages were rejected once, so no rule for them.' );
		$this->assertSame( 'DELETE /wp/v2/posts/*', $found[0]['pattern'] );
		$this->assertSame( 6, $found[0]['approved'] );
		$this->assertSame( 'agent', $found[0]['rule']['scope'] );
		$this->assertSame( 'aaaa-1111', $found[0]['rule']['subject'] );
		$this->assertSame( 'allow', $found[0]['rule']['action'] );
	}

	public function test_accepting_puts_the_rule_first_and_fires_the_action(): void {
		$this->options['axle_agent_approvals_rules'] = array(
			array(
				'id'      => 'old1',
				'scope'   => 'default',
				'pattern' => '*',
				'action'  => 'deny',
			),
		);
		$this->build();
		$suggestions = new Suggestions( $this->settings, $this->requests, new Simulator( $this->settings, $this->log ) );
		Actions\expectDone( 'axle_agent_approvals_suggestion_accepted' )->once();

		$rule = $suggestions->accept(
			array(
				'rule' => array(
					'scope'   => 'agent',
					'subject' => 'aaaa-1111',
					'pattern' => 'my/save',
					'action'  => 'allow',
				),
			),
			1
		);

		$this->assertSame( 'my/save', $this->options['axle_agent_approvals_rules'][0]['pattern'] );
		$this->assertSame( 'old1', $this->options['axle_agent_approvals_rules'][1]['id'] );
		$this->assertSame( $rule['id'], $this->options['axle_agent_approvals_rules'][0]['id'] );
	}

	public function test_the_suggestion_threshold_and_pattern(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_suggestion_threshold' )->once()->andReturn( 1 );
		$this->assertSame( 2, Suggestions::threshold() );
		$this->assertSame( 'my/save', Suggestions::pattern_for( 'ability', '', 'my/save' ) );
		$this->assertSame( 'PUT /wp/v2/posts/*/meta/*', Suggestions::pattern_for( 'rest', 'put', '/wp/v2/posts/12/meta/4' ) );
	}

	public function test_evidence_is_signed_and_a_changed_file_fails_verification(): void {
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		$this->wpdb->returns['get_results'] = array(
			array( $this->log_row( array( 'id' => 1, 'request_id' => 7, 'decision' => 'held' ) ), $this->log_row( array( 'id' => 2 ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array(
				array(
					'id'         => 7,
					'created'    => '2026-11-10 10:00:00',
					'status'     => Requests::EXECUTED,
					'decided_by' => 1,
					'decided_at' => '2026-11-10 10:05:00',
					'reason'     => '',
				),
			),
		);
		Actions\expectDone( 'axle_agent_approvals_evidence_exported' )->once();

		$evidence = new Evidence( $this->log, $this->requests );
		$file     = $evidence->export( 's1' );

		$this->assertSame( 'admin', $file['payload']['calls'][0]['request']['approver'] );
		$this->assertSame( 300, $file['payload']['calls'][0]['request']['seconds_to_decide'] );
		$this->assertNull( $file['payload']['calls'][1]['request'] );
		$this->assertArrayNotHasKey( 'input', $file['payload']['calls'][0], 'Inputs are not in the file.' );

		$decoded = json_decode( Evidence::encode( $file ), true );
		$this->assertTrue( Evidence::verify( $decoded ) );

		$decoded['payload']['calls'][0]['decision'] = 'allowed';
		$this->assertFalse( Evidence::verify( $decoded ), 'Any change breaks the signature.' );
		$this->assertFalse( Evidence::verify( 'nope' ) );
	}

	public function test_an_empty_session_has_no_evidence(): void {
		$this->assertNull( ( new Evidence( $this->log, $this->requests ) )->export( 'none' ) );
	}
}
