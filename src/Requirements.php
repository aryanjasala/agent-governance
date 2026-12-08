<?php
/**
 * What the site offers the guards.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Axle Agent Approvals guards ability calls through the Abilities API, which
 * arrived in WordPress 6.9, and sees MCP calls when the MCP adapter plugin is
 * active. Neither is needed to run: without the Abilities API only REST API
 * writes are guarded, and without the MCP adapter agents can still connect
 * with an application password. The plugin's own screen says which is missing.
 */
final class Requirements {

	public const MIN_WP = '6.9';

	/**
	 * Whether the Abilities API is loaded, so ability calls can be guarded.
	 *
	 * @return bool
	 */
	public static function abilities_api(): bool {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Whether the MCP adapter plugin is active.
	 *
	 * @return bool
	 */
	public static function mcp_adapter(): bool {
		$active = class_exists( 'WP\\MCP\\Core\\McpAdapter' ) || did_action( 'mcp_adapter_init' ) > 0;

		/**
		 * Filters whether Axle Agent Approvals treats the MCP adapter as active.
		 *
		 * @param bool $active Default true when the adapter's main class is loaded.
		 */
		return (bool) apply_filters( 'axle_agent_approvals_mcp_adapter_active', $active );
	}

	/**
	 * The warning for the plugin's own screen when ability calls cannot be
	 * guarded. Empty when the Abilities API is there.
	 *
	 * @return string Plain text.
	 */
	public static function message(): string {
		if ( self::abilities_api() ) {
			return '';
		}

		return sprintf(
			/* translators: 1: WordPress version that has the Abilities API, 2: running WordPress version. */
			__( 'The Abilities API is not available on this site. It comes with WordPress %1$s, and this site runs %2$s. Agent writes through the REST API are still checked, but ability and MCP calls are not until you update WordPress.', 'axle-agent-approvals' ),
			self::MIN_WP,
			(string) get_bloginfo( 'version' )
		);
	}
}
