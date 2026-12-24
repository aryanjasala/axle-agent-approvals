<?php
/**
 * An MCP server of another plugin whose tools are checked.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\ToolServers;

defined( 'ABSPATH' ) || exit;

/**
 * One implementation per server plugin. Nothing here may change that plugin's
 * behaviour for a person signed in to wp-admin.
 */
interface ToolServer {

	/**
	 * Short identifier, used in targets such as "ai-engine:wp_delete_post".
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name shown to people.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Whether the plugin is here to run tools.
	 *
	 * @return bool
	 */
	public function active(): bool;

	/**
	 * The plugin's version, or empty.
	 *
	 * @return string
	 */
	public function version(): string;

	/**
	 * REST routes whose tool calls this class checks, so the REST check leaves them.
	 *
	 * @return string[]
	 */
	public function routes(): array;

	/**
	 * Adds the hooks.
	 *
	 * @param Servers $servers Where calls are checked.
	 */
	public function register( Servers $servers ): void;

	/**
	 * What a tool does: readonly, write or destructive.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return string
	 */
	public function kind( string $tool, array $input ): string;

	/**
	 * Whether an approved call can only run when the agent sends it again.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return bool
	 */
	public function needs_repeat( string $tool, array $input ): bool;

	/**
	 * Runs an approved call as the current user.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return mixed The result, or a WP_Error.
	 */
	public function run( string $tool, array $input );
}
