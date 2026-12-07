<?php
/**
 * Tests for telling approvers.
 *
 * @package AryanX\Axle\AgentGovernance
 */

namespace AryanX\Axle\AgentGovernance\Tests\Unit;

use AryanX\Axle\AgentGovernance\Notifier;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Notifier.
 */
final class NotifierTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->options['blogname'] = 'Test site';
		Functions\when( 'get_users' )->justReturn(
			array(
				(object) array( 'ID' => 1, 'user_email' => 'admin@example.com' ),
				(object) array( 'ID' => 1, 'user_email' => 'admin@example.com' ),
				(object) array( 'ID' => 1, 'user_email' => 'not-an-email' ),
			)
		);
	}

	public function test_it_adds_the_toolbar_count_and_no_site_wide_notice(): void {
		$this->notifier->register();

		$this->assertFalse( has_action( 'admin_notices' ), 'Notices only show on the plugin screen.' );
		$this->assertSame( 90, has_action( 'admin_bar_menu', array( $this->notifier, 'admin_bar' ) ) );
	}

	public function test_the_approver_capability_filter(): void {
		$this->assertSame( 'agent_governance_approve', Notifier::capability() );

		Filters\expectApplied( 'agent_governance_approver_capability' )->once()->andReturn( 'manage_options' );
		$this->assertSame( 'manage_options', Notifier::capability() );

		Filters\expectApplied( 'agent_governance_approver_capability' )->once()->andReturn( '' );
		$this->assertSame( 'agent_governance_approve', Notifier::capability(), 'An empty capability falls back.' );
	}

	public function test_recipients_are_the_approvers_once_each(): void {
		$this->assertSame( array( 'admin@example.com' ), $this->notifier->recipients( $this->request_row() ) );
	}

	public function test_the_notify_recipients_filter(): void {
		Filters\expectApplied( 'agent_governance_notify_recipients' )->once()->with( Mockery::type( 'array' ), Mockery::type( 'array' ), 'held' )->andReturn( array( 'security@example.com', 'junk' ) );

		$this->assertSame( array( 'security@example.com' ), $this->notifier->recipients( $this->request_row() ) );
	}

	public function test_a_held_request_emails_the_approvers(): void {
		Functions\expect( 'wp_mail' )->once()->with(
			array( 'admin@example.com' ),
			'[Test site] Agent request #7 needs approval',
			Mockery::on(
				static function ( $message ) {
					return false !== strpos( $message, 'Helper' ) && false !== strpos( $message, 'POST my/ability' ) && false !== strpos( $message, 'Deletes it.' ) && false !== strpos( $message, 'request=7' );
				}
			),
			array()
		)->andReturn( true );

		$this->assertTrue( $this->notifier->request_held( $this->request_row() ) );
	}

	public function test_the_notification_email_filter_changes_or_skips_it(): void {
		Filters\expectApplied( 'agent_governance_notification_email' )->once()->andReturnUsing(
			static function ( $email ) {
				$email['subject'] = 'Custom';
				return $email;
			}
		);
		Functions\expect( 'wp_mail' )->once()->with( Mockery::any(), 'Custom', Mockery::any(), Mockery::any() )->andReturn( true );
		$this->assertTrue( $this->notifier->request_held( $this->request_row() ) );

		unset( $this->options[ Notifier::LAST_OPTION ] );
		Filters\expectApplied( 'agent_governance_notification_email' )->once()->andReturn( false );
		$this->assertFalse( $this->notifier->request_held( $this->request_row() ) );
	}

	public function test_no_email_when_it_is_off_or_nobody_approves(): void {
		Functions\expect( 'wp_mail' )->never();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		$this->options['agent_governance_settings'] = array( 'email' => false );
		$this->build();
		$this->assertFalse( $this->notifier->request_held( $this->request_row() ) );

		$this->options['agent_governance_settings'] = array();
		unset( $this->options[ Notifier::LAST_OPTION ] );
		$this->build();
		Functions\when( 'get_users' )->justReturn( array() );
		$this->assertFalse( $this->notifier->request_held( $this->request_row() ) );
	}

	/**
	 * A toolbar that records the nodes it was given.
	 *
	 * @param array $nodes Filled with the nodes.
	 * @return object
	 */
	private function bar( array &$nodes ) {
		$bar = \Mockery::mock();
		$bar->shouldReceive( 'add_node' )->andReturnUsing(
			static function ( $node ) use ( &$nodes ) {
				$nodes[] = $node;
			}
		);

		return $bar;
	}

	public function test_the_toolbar_counts_waiting_requests(): void {
		Functions\when( 'is_admin_bar_showing' )->justReturn( true );
		$this->wpdb->returns['get_results'][] = array( $this->request_row( array( 'id' => 1 ) ), $this->request_row( array( 'id' => 2 ) ), $this->request_row( array( 'id' => 3 ) ) );

		$nodes = array();
		$this->notifier->admin_bar( $this->bar( $nodes ) );

		$this->assertSame( '3 agent requests waiting', $nodes[0]['title'] );
		$this->assertStringContainsString( 'tab=requests', $nodes[0]['href'] );
	}

	public function test_no_toolbar_item_for_others_or_when_off(): void {
		Functions\when( 'is_admin_bar_showing' )->justReturn( true );

		$this->caps = array();
		$nodes      = array();
		$this->notifier->admin_bar( $this->bar( $nodes ) );
		$this->assertSame( array(), $nodes, 'Not for people who cannot approve.' );

		$this->caps                       = array( 'agent_governance_approve' => true );
		$this->wpdb->returns['get_var'][] = 0;
		$this->notifier->admin_bar( $this->bar( $nodes ) );
		$this->assertSame( array(), $nodes, 'Not while nothing waits.' );

		$this->options['agent_governance_settings'] = array( 'notice' => false );
		$this->build();
		$this->wpdb->returns['get_results'][] = array( $this->request_row( array( 'id' => 1 ) ) );
		$this->notifier->admin_bar( $this->bar( $nodes ) );
		$this->assertSame( array(), $nodes, 'Not when the site turned it off.' );
	}
}
