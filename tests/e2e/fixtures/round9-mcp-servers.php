<?php
/**
 * Plugin Name: Round 9 MCP servers
 * Description: Test fixture. Two REST routes that look like MCP servers.
 *
 * @package AryanX\Axle\AgentApprovals
 */

add_filter( 'wp_is_application_passwords_available', '__return_true' );

add_action(
	'rest_api_init',
	static function () {
		foreach ( array( 'mcp/acme-test', 'acme-test/v1' ) as $namespace ) {
			register_rest_route(
				$namespace,
				'/mcp',
				array(
					'methods'             => 'POST',
					'permission_callback' => 'is_user_logged_in',
					'callback'            => static function ( WP_REST_Request $request ) {
						$body = (array) $request->get_json_params();
						if ( 'tools/call' === ( $body['method'] ?? '' ) ) {
							update_option( 'axle_agent_approvals_fixture_tool_runs', (int) get_option( 'axle_agent_approvals_fixture_tool_runs', 0 ) + 1 );
						}

						return array(
							'jsonrpc' => '2.0',
							'id'      => $body['id'] ?? null,
							'result'  => array(),
						);
					},
				)
			);
		}
	}
);
