<?php
/**
 * Tests for the move from the plugin's earlier name.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Schema;
use AryanX\Axle\AgentApprovals\Upgrade;
use Brain\Monkey\Functions;

/**
 * Covers Upgrade.
 */
final class UpgradeTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_users' )->justReturn( array() );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
	}

	public function test_options_move_and_an_old_value_never_replaces_a_new_one(): void {
		unset( $this->options['axle_agent_approvals_settings'], $this->options['axle_agent_approvals_rules'] );
		$this->options['agent_governance_settings']   = array( 'rate_limit' => 5 );
		$this->options['agent_governance_rules']      = array( array( 'id' => 'r1' ) );
		$this->options['agent_governance_db_version'] = '2';
		$this->options['axle_agent_approvals_rules']  = array( array( 'id' => 'new' ) );

		Upgrade::run();

		$this->assertSame( array( 'rate_limit' => 5 ), $this->options['axle_agent_approvals_settings'] );
		$this->assertSame( array( array( 'id' => 'new' ) ), $this->options['axle_agent_approvals_rules'], 'A value already under the new name wins.' );
		$this->assertSame( '2', $this->options['axle_agent_approvals_db_version'] );
		foreach ( array( 'settings', 'rules', 'db_version' ) as $name ) {
			$this->assertArrayNotHasKey( 'agent_governance_' . $name, $this->options );
		}
	}

	public function test_the_approver_capability_moves_to_the_new_name(): void {
		$role = $this->roles->get_role( 'administrator' );
		$role->remove_cap( Schema::CAPABILITY );
		$role->add_cap( 'agent_governance_approve' );

		Upgrade::run();

		$this->assertTrue( $role->has_cap( Schema::CAPABILITY ) );
		$this->assertFalse( $role->has_cap( 'agent_governance_approve' ) );
	}

	public function test_tables_are_renamed_only_while_the_new_name_is_free(): void {
		$this->wpdb->returns['get_var'] = array(
			'wp_agent_governance_log',
			null,
			'wp_agent_governance_requests',
			'wp_axle_agent_approvals_requests',
			null,
		);

		Upgrade::run();

		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( "RENAME TABLE `'wp_agent_governance_log'` TO `'wp_axle_agent_approvals_log'`", $sql );
		$this->assertStringNotContainsString( "RENAME TABLE `'wp_agent_governance_requests'`", $sql, 'The new table already exists: nothing is renamed.' );
		$this->assertStringContainsString( "SET `'result'` = CONCAT( 'axle_agent_approvals_'", $sql, 'The log moves its stored codes too.' );
	}
}
