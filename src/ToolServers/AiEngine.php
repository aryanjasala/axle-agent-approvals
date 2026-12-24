<?php
/**
 * AI Engine's MCP server.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\ToolServers;

defined( 'ABSPATH' ) || exit;

/**
 * Checks each tool in AI Engine's own dispatch, on the mwai_mcp_callback filter,
 * so a person using its workspace in wp-admin is not an agent call. Its two
 * change journal tools run before that filter and are checked on the request.
 */
final class AiEngine implements ToolServer {

	/**
	 * Tools AI Engine answers itself, before mwai_mcp_callback.
	 */
	private const BUILT_IN = array( 'mcp_list_changes', 'mcp_undo_change' );

	/**
	 * Tools that can remove content, run SQL, write files or change options,
	 * plugins, themes or users.
	 */
	public const DESTRUCTIVE = array(
		'mcp_undo_change',
		'wc_bulk_update_stock',
		'wc_delete_product',
		'wc_delete_review',
		'wp_activate_plugin',
		'wp_create_user',
		'wp_db_query',
		'wp_deactivate_plugin',
		'wp_delete_comment',
		'wp_delete_media',
		'wp_delete_plugin',
		'wp_delete_post',
		'wp_delete_post_meta',
		'wp_delete_term',
		'wp_delete_theme',
		'wp_install_plugin',
		'wp_install_theme',
		'wp_plugin_alter_file',
		'wp_plugin_delete_path',
		'wp_plugin_put_file',
		'wp_switch_theme',
		'wp_theme_alter_file',
		'wp_theme_delete_path',
		'wp_theme_put_file',
		'wp_update_all',
		'wp_update_core',
		'wp_update_option',
		'wp_update_plugin',
		'wp_update_theme',
		'wp_update_user',
	);

	/**
	 * Where calls are checked.
	 *
	 * @var Servers|null
	 */
	private ?Servers $servers = null;

	/**
	 * Calls seen by the filter and not finished, newest last.
	 *
	 * @var array<int, int|null> Frame number, or null when the call is not an agent's.
	 */
	private array $open = array();

	/**
	 * Calls already checked, by tool name, for the safety net.
	 *
	 * @var array<string, bool>
	 */
	private array $seen = array();

	/**
	 * Decisions made when AI Engine asked about its own approval.
	 *
	 * @var array<string, array>
	 */
	private array $decided = array();

	/**
	 * Server id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'ai-engine';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label(): string {
		return Servers::LABELS['ai-engine'];
	}

	/**
	 * Whether AI Engine is active.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return class_exists( 'Meow_MWAI_Core' );
	}

	/**
	 * Its version.
	 *
	 * @return string
	 */
	public function version(): string {
		return defined( 'MWAI_VERSION' ) ? (string) constant( 'MWAI_VERSION' ) : '';
	}

	/**
	 * The MCP endpoint, also with the token in the route.
	 *
	 * @return string[]
	 */
	public function routes(): array {
		$options = (array) get_option( 'mwai_options', array() );
		$token   = (string) ( $options['mcp_bearer_token'] ?? '' );

		return array_merge( array( '/mcp/v1/http' ), '' !== $token ? array( '/mcp/v1/' . $token ) : array() );
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Servers $servers Where calls are checked.
	 */
	public function register( Servers $servers ): void {
		$this->servers = $servers;

		add_filter( 'mwai_mcp_callback', array( $this, 'before' ), 1, 3 );
		add_filter( 'mwai_mcp_callback', array( $this, 'after' ), PHP_INT_MAX, 1 );
		add_filter( 'mwai_mcp_needs_approval', array( $this, 'needs_approval' ), 20, 3 );
		add_filter( 'rest_dispatch_request', array( $this, 'before_built_in' ), 6, 2 );
		add_action( 'mwai_mcp_tool_called', array( $this, 'finished' ), 1 );
	}

	/**
	 * Checks a tool before AI Engine's modules run it.
	 *
	 * @param mixed  $result Null until a module answered.
	 * @param string $tool   Tool name.
	 * @param mixed  $args   Arguments.
	 * @return mixed
	 * @throws \Exception To refuse the call, which AI Engine turns into the reply.
	 */
	public function before( $result, $tool = '', $args = array() ) {
		$tool                = (string) $tool;
		$this->seen[ $tool ] = true;
		if ( null !== $result || ! $this->servers ) {
			return $result;
		}

		$input = (array) $args;
		if ( $this->wraps( $tool ) ) {
			$this->open[] = null;
			return $result;
		}

		$key   = $tool . ':' . Servers::hash( $input );
		$frame = $this->servers->enter( $this, $tool, $input, $this->decided[ $key ] ?? null );
		unset( $this->decided[ $key ] );
		if ( is_wp_error( $frame ) ) {
			$this->refuse( $frame );
		}
		$this->open[] = $frame;

		return $result;
	}

	/**
	 * Closes the call with what a module answered.
	 *
	 * @param mixed $result The answer.
	 * @return mixed
	 */
	public function after( $result ) {
		$frame = array_pop( $this->open );
		if ( $frame && $this->servers ) {
			$this->servers->leave( $frame, self::outcome( $result ) );
		}

		return $result;
	}

	/**
	 * When this site's policy will hold or refuse the call, AI Engine does not ask
	 * its own question first.
	 *
	 * @param mixed  $needs Whether AI Engine would ask.
	 * @param string $tool  Tool name.
	 * @param mixed  $args  Arguments.
	 * @return mixed
	 */
	public function needs_approval( $needs, $tool = '', $args = array() ) {
		$tool = (string) $tool;
		if ( ! $needs || ! $this->servers || in_array( $tool, self::BUILT_IN, true ) || $this->wraps( $tool ) ) {
			return $needs;
		}

		$input    = (array) $args;
		$decision = $this->servers->decide( $this, $tool, $input );
		if ( ! $decision ) {
			return $needs;
		}
		$this->decided[ $tool . ':' . Servers::hash( $input ) ] = $decision;

		return 'allow' === $decision['action'] ? $needs : false;
	}

	/**
	 * Checks the change journal tools, which AI Engine runs itself.
	 *
	 * @param mixed            $result  Null to carry on.
	 * @param \WP_REST_Request $request The request.
	 * @return mixed
	 */
	public function before_built_in( $result, $request ) {
		// WordPress matches routes without regard to case.
		if ( null !== $result || ! $this->servers || ! in_array( strtolower( (string) $request->get_route() ), array_map( 'strtolower', $this->routes() ), true ) ) {
			return $result;
		}

		// AI Engine reads the body itself, whatever content type it came with.
		$message = (array) json_decode( (string) $request->get_body(), true );
		$params  = (array) ( $message['params'] ?? array() );
		$tool    = (string) ( $params['name'] ?? '' );
		if ( 'tools/call' !== ( $message['method'] ?? '' ) || ! in_array( $tool, self::BUILT_IN, true ) ) {
			return $result;
		}

		$frame = $this->servers->enter( $this, $tool, (array) ( $params['arguments'] ?? array() ) );
		if ( is_wp_error( $frame ) ) {
			return new \WP_REST_Response(
				array(
					'jsonrpc' => '2.0',
					'id'      => $message['id'] ?? null,
					'result'  => array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => $frame->get_error_message(),
							),
						),
						'isError' => true,
					),
				),
				200
			);
		}
		$this->open[] = $frame;

		return $result;
	}

	/**
	 * Closes a call that ended without reaching the last filter, and notices a
	 * tool that ran without reaching the first one.
	 *
	 * @param mixed $event tool, status and error_msg, from AI Engine.
	 */
	public function finished( $event ): void {
		$event  = (array) $event;
		$tool   = (string) ( $event['tool'] ?? '' );
		$status = (string) ( $event['status'] ?? '' );

		if ( $this->open && $this->servers ) {
			$frame = array_pop( $this->open );
			if ( $frame ) {
				$this->servers->leave( $frame, 'success' === $status ? null : new \WP_Error( 'tool_failed', (string) ( $event['error_msg'] ?? '' ) ) );
			}
		} elseif ( 'success' === $status && $this->servers && empty( $this->seen[ $tool ] ) && 'mcp_ping' !== $tool && ! in_array( $tool, self::BUILT_IN, true ) ) {
			$this->servers->missed( $this );
		}
	}

	/**
	 * What a tool does, from what AI Engine says about it. Unknown is a write.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return string
	 */
	public function kind( string $tool, array $input ): string {
		if ( in_array( $tool, self::DESTRUCTIVE, true ) || self::trashes( $tool, $input ) ) {
			return 'destructive';
		}
		if ( 'mcp_list_changes' === $tool ) {
			return 'readonly';
		}

		$hints = (array) ( $this->definition( $tool )['annotations'] ?? array() );
		if ( ! empty( $hints['destructiveHint'] ) ) {
			return 'destructive';
		}

		return ! empty( $hints['readOnlyHint'] ) ? 'readonly' : 'write';
	}

	/**
	 * The journal tools run inside AI Engine, and a file is never stored.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return bool
	 */
	public function needs_repeat( string $tool, array $input ): bool {
		return in_array( $tool, self::BUILT_IN, true ) || Servers::without_files( $input ) !== $input;
	}

	/**
	 * Runs an approved tool through AI Engine's own filter.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return mixed
	 */
	public function run( string $tool, array $input ) {
		// Its modules add their tools when REST starts.
		rest_get_server();

		$depth = count( $this->open );
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- AI Engine's own filter.
			$result = apply_filters( 'mwai_mcp_callback', null, $tool, $input, 0, null );
		} finally {
			// A tool that threw never reached the last filter.
			foreach ( array_reverse( array_splice( $this->open, $depth ) ) as $frame ) {
				if ( $frame && $this->servers ) {
					$this->servers->leave( $frame, new \WP_Error( 'tool_failed', '' ) );
				}
			}
		}

		if ( null === $result ) {
			/* translators: %s: tool name. */
			return new \WP_Error( 'axle_agent_approvals_tool_missing', sprintf( __( 'AI Engine has no tool named %s any more.', 'axle-agent-approvals' ), $tool ) );
		}

		return self::outcome( $result );
	}

	/**
	 * A tool's answer, with a reported failure as a WP_Error.
	 *
	 * @param mixed $result Answer.
	 * @return mixed
	 */
	private static function outcome( $result ) {
		if ( is_array( $result ) && isset( $result['jsonrpc'] ) ) {
			if ( isset( $result['error'] ) ) {
				return new \WP_Error( 'tool_failed', (string) ( $result['error']['message'] ?? '' ) );
			}
			if ( ! empty( $result['result']['isError'] ) ) {
				return new \WP_Error( 'tool_failed', (string) ( $result['result']['content'][0]['text'] ?? '' ) );
			}
		}

		return $result;
	}

	/**
	 * Refuses a call the way AI Engine refuses its own.
	 *
	 * @param \WP_Error $error Why.
	 * @throws \Exception Always.
	 */
	private function refuse( \WP_Error $error ): void {
		$code = defined( 'Meow_MWAI_Labs_MCP::DENIED_CODE' ) ? (int) constant( 'Meow_MWAI_Labs_MCP::DENIED_CODE' ) : 40301;

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text in a JSON reply, not HTML.
		throw new \Exception( $error->get_error_message(), $code );
	}

	/**
	 * Whether a tool only passes the call to an ability or a REST route, which is
	 * checked there: one request, one log row.
	 *
	 * @param string $tool Tool name.
	 * @return bool
	 */
	private function wraps( string $tool ): bool {
		$definition = $this->definition( $tool );

		return isset( $definition['ability'] ) || 'Dynamic REST' === ( $definition['category'] ?? '' );
	}

	/**
	 * What AI Engine lists for a tool.
	 *
	 * @param string $tool Tool name.
	 * @return array
	 */
	private function definition( string $tool ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- AI Engine's own filter.
		foreach ( (array) apply_filters( 'mwai_mcp_tools', array() ) as $definition ) {
			if ( is_array( $definition ) && ( $definition['name'] ?? '' ) === $tool ) {
				return $definition;
			}
		}

		return array();
	}

	/**
	 * Moving a post to the trash by its status is a delete under another name.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return bool
	 */
	private static function trashes( string $tool, array $input ): bool {
		if ( 'wp_update_post' !== $tool ) {
			return false;
		}

		$fields = $input['fields'] ?? array();
		$fields = is_string( $fields ) ? (array) json_decode( $fields, true ) : (array) $fields;

		return 'trash' === ( $fields['post_status'] ?? $input['post_status'] ?? '' );
	}
}
