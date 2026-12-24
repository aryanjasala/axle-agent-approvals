<?php
/**
 * Checks tool calls on other plugins' MCP servers.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\ToolServers;

use AryanX\Axle\AgentApprovals\Context;
use AryanX\Axle\AgentApprovals\Gate;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The registry of supported servers, and the steps they share: check a call,
 * close it, and let an approved call through once.
 */
final class Servers implements Service {

	/**
	 * The source column for a tool call.
	 */
	public const SOURCE = 'mcp-tool';

	/**
	 * Option naming servers that ran a tool without asking, by id and version.
	 */
	public const UNHOOKED_OPTION = 'axle_agent_approvals_unhooked';

	/**
	 * Names of the supported servers, for screens that only have a target.
	 */
	public const LABELS = array(
		'ai-engine' => 'AI Engine',
		'royal-mcp' => 'Royal MCP',
	);

	/**
	 * The policy gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Request signals.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Open calls that used an approval, frame number to request ID.
	 *
	 * @var array<int, int>
	 */
	private array $passes = array();

	/**
	 * Sets up the registry.
	 *
	 * @param Gate     $gate     The policy gate.
	 * @param Context  $context  Request signals.
	 * @param Requests $requests The approval queue.
	 * @param Settings $settings Settings.
	 */
	public function __construct( Gate $gate, Context $context, Requests $requests, Settings $settings ) {
		$this->gate     = $gate;
		$this->context  = $context;
		$this->requests = $requests;
		$this->settings = $settings;
	}

	/**
	 * Adds each server's hooks.
	 */
	public function register(): void {
		add_filter( 'axle_agent_approvals_passthrough_routes', array( $this, 'passthrough' ), 5 );

		foreach ( $this->all() as $server ) {
			$server->register( $this );
		}
	}

	/**
	 * The supported servers.
	 *
	 * @return ToolServer[] Keyed by id.
	 */
	public function all(): array {
		/**
		 * Filters the MCP servers of other plugins whose tool calls are checked
		 * one by one. Each must implement ToolServers\ToolServer.
		 *
		 * @param array $servers Default AI Engine and Royal MCP.
		 */
		$servers = (array) apply_filters( 'axle_agent_approvals_tool_servers', array( new AiEngine(), new RoyalMcp( $this->context ) ) );

		$clean = array();
		foreach ( $servers as $server ) {
			if ( $server instanceof ToolServer ) {
				$clean[ $server->id() ] = $server;
			}
		}

		return $clean;
	}

	/**
	 * One server.
	 *
	 * @param string $id Identifier.
	 * @return ToolServer|null
	 */
	public function get( string $id ): ?ToolServer {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Keeps the REST check off the routes whose tools are checked here.
	 *
	 * @param mixed $routes Route prefixes.
	 * @return array
	 */
	public function passthrough( $routes ): array {
		$routes = (array) $routes;
		foreach ( $this->all() as $server ) {
			if ( $server->active() ) {
				$routes = array_merge( $routes, $server->routes() );
			}
		}

		return $routes;
	}

	/**
	 * The target of a tool call.
	 *
	 * @param string $server Server id.
	 * @param string $tool   Tool name.
	 * @return string
	 */
	public static function target( string $server, string $tool ): string {
		return $server . ':' . $tool;
	}

	/**
	 * Splits a target.
	 *
	 * @param string $target Target.
	 * @return string[] Server id and tool name.
	 */
	public static function split( string $target ): array {
		return array_pad( explode( ':', $target, 2 ), 2, '' );
	}

	/**
	 * The name of the server a target belongs to, or empty.
	 *
	 * @param string $target Target.
	 * @return string
	 */
	public static function label_of( string $target ): string {
		list( $server ) = self::split( $target );

		return self::LABELS[ $server ] ?? '';
	}

	/**
	 * The call the policy sees.
	 *
	 * @param ToolServer $server Server.
	 * @param string     $tool   Tool name.
	 * @param array      $input  Arguments.
	 * @return array
	 */
	public function call( ToolServer $server, string $tool, array $input ): array {
		/**
		 * Filters what a tool of another plugin's MCP server does.
		 *
		 * @param string $kind   readonly, write or destructive.
		 * @param string $server Server id, such as ai-engine.
		 * @param string $tool   Tool name.
		 * @param array  $input  Arguments.
		 */
		$kind = (string) apply_filters( 'axle_agent_approvals_tool_kind', $server->kind( $tool, $input ), $server->id(), $tool, $input );

		return array(
			'source' => self::SOURCE,
			'target' => self::target( $server->id(), $tool ),
			'method' => '',
			'kind'   => in_array( $kind, Settings::KINDS, true ) ? $kind : 'write',
			'input'  => self::without_files( $input ),
			'repeat' => $server->needs_repeat( $tool, $input ),
		);
	}

	/**
	 * What the policy would decide, without acting on it.
	 *
	 * @param ToolServer $server Server.
	 * @param string     $tool   Tool name.
	 * @param array      $input  Arguments.
	 * @return array|null Decision, or null for a call that is not an agent's.
	 */
	public function decide( ToolServer $server, string $tool, array $input ): ?array {
		$decided = $this->gate->decide( $this->call( $server, $tool, $input ) );

		return $decided ? $decided['decision'] : null;
	}

	/**
	 * Checks a tool call before it runs.
	 *
	 * A failure in here refuses a write and lets a read through.
	 *
	 * @param ToolServer $server   Server.
	 * @param string     $tool     Tool name.
	 * @param array      $input    Arguments.
	 * @param array|null $decision The decision, when already made.
	 * @return \WP_Error|int|null As Gate::enter().
	 */
	public function enter( ToolServer $server, string $tool, array $input, ?array $decision = null ) {
		try {
			$call = $this->call( $server, $tool, $input );
			$pass = $this->context->replay() ? null : $this->pass_for( $call['target'], $input );
			if ( ! $pass ) {
				return $this->gate->enter( $call, null, null, $decision );
			}

			$this->context->begin_replay( $pass );
			try {
				$frame = $this->gate->enter( $call );
			} finally {
				$this->context->end_replay();
			}
			if ( is_int( $frame ) ) {
				$this->passes[ $frame ] = (int) $pass['id'];

				/**
				 * Fires when an agent sent an approved call again and it was let through.
				 *
				 * @param array $request The request row.
				 */
				do_action( 'axle_agent_approvals_pass_used', $pass );
			}

			return $frame;
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A failed check must be visible to the site owner.
			error_log( 'Axle Agent Approvals could not check ' . self::target( $server->id(), $tool ) . ': ' . get_class( $error ) );

			if ( 'readonly' === $server->kind( $tool, $input ) ) {
				return null;
			}

			return new \WP_Error( 'axle_agent_approvals_check_failed', __( 'This call could not be checked, so it did not run. Nothing was changed.', 'axle-agent-approvals' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Closes a checked call.
	 *
	 * @param int   $frame  Frame number from enter().
	 * @param mixed $result What the tool returned.
	 */
	public function leave( int $frame, $result ): void {
		$this->gate->leave( $frame, $result );

		if ( isset( $this->passes[ $frame ] ) ) {
			$this->requests->update( $this->passes[ $frame ], array( 'status' => is_wp_error( $result ) ? Requests::FAILED : Requests::EXECUTED ) );
			unset( $this->passes[ $frame ] );
		}
	}

	/**
	 * Records that a server ran a tool without asking, which a newer version of it
	 * could do by dropping a hook. Its connection then shows as not covered.
	 *
	 * @param ToolServer $server Server.
	 */
	public function missed( ToolServer $server ): void {
		$missed                  = (array) get_option( self::UNHOOKED_OPTION, array() );
		$missed[ $server->id() ] = $server->version();
		update_option( self::UNHOOKED_OPTION, $missed, false );
	}

	/**
	 * Whether this version of a server ran a tool without asking.
	 *
	 * @param ToolServer $server Server.
	 * @return bool
	 */
	public static function unhooked( ToolServer $server ): bool {
		$missed = (array) get_option( self::UNHOOKED_OPTION, array() );

		return isset( $missed[ $server->id() ] ) && $missed[ $server->id() ] === $server->version();
	}

	/**
	 * Minutes an approval waits for the agent to send the call again.
	 *
	 * @return int
	 */
	public static function pass_minutes(): int {
		/**
		 * Filters how long an approved call waits for the agent to send it again.
		 *
		 * @param int $minutes Default 15. 1 to 60.
		 */
		return max( 1, min( 60, (int) apply_filters( 'axle_agent_approvals_pass_minutes', 15 ) ) );
	}

	/**
	 * What an approval is bound to: exactly these arguments.
	 *
	 * @param array $input Arguments.
	 * @return string
	 */
	public static function hash( array $input ): string {
		return hash( 'sha256', (string) wp_json_encode( self::sorted( $input ) ) );
	}

	/**
	 * Arguments without the bytes of files, which are never stored.
	 *
	 * @param array $input Arguments.
	 * @return array
	 */
	public static function without_files( array $input ): array {
		foreach ( $input as $key => $value ) {
			if ( is_array( $value ) ) {
				$input[ $key ] = self::without_files( $value );
			} elseif ( is_string( $value ) && strlen( $value ) > 2048 && preg_match( '/base64|^data$|file_?data|^bytes$/i', (string) $key ) ) {
				$input[ $key ] = array(
					'file_not_stored' => true,
					'bytes'           => strlen( $value ),
					'sha256'          => hash( 'sha256', $value ),
				);
			}
		}

		return $input;
	}

	/**
	 * Claims an approval that waits for this call.
	 *
	 * @param string $target Target.
	 * @param array  $input  Arguments as sent now.
	 * @return array|null The request row.
	 */
	private function pass_for( string $target, array $input ): ?array {
		$identity = $this->gate->identity();
		// The pause stops writes, approved or not.
		if ( ! $identity || $this->settings->is_paused() ) {
			return null;
		}

		$hash = self::hash( self::without_files( $input ) );
		foreach ( $this->requests->waiting_for_agent( $target, (int) $identity['user_id'] ) as $request ) {
			$pass = (array) json_decode( (string) ( $request['result'] ?? '' ), true );
			if ( (int) ( $pass['until'] ?? 0 ) < time() || ! hash_equals( (string) ( $pass['input_hash'] ?? '' ), $hash ) ) {
				continue;
			}

			// Claimed by changing its status, so only one call can use it.
			if ( $this->requests->update( (int) $request['id'], array( 'status' => Requests::EXECUTED ), Requests::APPROVED ) ) {
				return $request;
			}
		}

		return null;
	}

	/**
	 * Arguments with their keys in one order.
	 *
	 * @param array $input Arguments.
	 * @return array
	 */
	private static function sorted( array $input ): array {
		ksort( $input );

		return array_map(
			static function ( $value ) {
				return is_array( $value ) ? self::sorted( $value ) : $value;
			},
			$input
		);
	}
}
