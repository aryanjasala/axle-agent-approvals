<?php
/**
 * Plugin Name: Round 9 tool server
 * Description: Test fixture. A stand-in for AI Engine's MCP server, with the same filters and action.
 *
 * @package AryanX\Axle\AgentApprovals
 */

add_filter( 'wp_is_application_passwords_available', '__return_true' );

// The real plugin is found by this class. Declared inside a condition, so PHP does not hoist it.
if ( ! class_exists( 'Meow_MWAI_Core' ) ) {
	class Meow_MWAI_Core {} // phpcs:ignore
}

add_filter(
	'mwai_mcp_tools',
	static function ( $tools ) {
		$tools[] = array(
			'name'        => 'wp_delete_post',
			'annotations' => array( 'destructiveHint' => true ),
		);
		$tools[] = array(
			'name'        => 'wp_get_post',
			'annotations' => array( 'readOnlyHint' => true ),
		);

		return $tools;
	}
);

add_filter(
	'mwai_mcp_callback',
	static function ( $result, $tool, $args ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( 'wp_delete_post' === $tool ) {
			wp_trash_post( (int) $args['ID'] );
			return 'Trashed';
		}

		return 'wp_get_post' === $tool ? (string) get_post_field( 'post_title', (int) $args['ID'] ) : $result;
	},
	10,
	3
);

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'mcp/v1',
			'/http',
			array(
				'methods'             => 'POST',
				'permission_callback' => 'is_user_logged_in',
				'callback'            => static function ( WP_REST_Request $request ) {
					$body   = (array) $request->get_json_params();
					$tool   = (string) ( $body['params']['name'] ?? '' );
					$args   = (array) ( $body['params']['arguments'] ?? array() );
					$status = 'success';
					$error  = null;
					try {
						$text = apply_filters( 'mwai_mcp_callback', null, $tool, $args, $body['id'] ?? 0, null );
					} catch ( Exception $e ) {
						$status = 'denied';
						$error  = $e->getMessage();
						$text   = $e->getMessage();
					}
					do_action(
						'mwai_mcp_tool_called',
						array(
							'tool'      => $tool,
							'status'    => $status,
							'error_msg' => $error,
						)
					);

					return array(
						'jsonrpc' => '2.0',
						'id'      => $body['id'] ?? 0,
						'result'  => array(
							'content' => array(
								array(
									'type' => 'text',
									'text' => (string) $text,
								),
							),
							'isError' => 'success' !== $status,
						),
					);
				},
			)
		);
	}
);
