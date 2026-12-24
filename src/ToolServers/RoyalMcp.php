<?php
/**
 * Royal MCP's server.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\ToolServers;

use AryanX\Axle\AgentApprovals\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Checks each tool on royal_mcp_tool_call_start and closes it when Royal MCP
 * ends it. Royal MCP offers no way to run a tool later with the connection's own
 * limits, so an approval lets the agent's next identical call through.
 */
final class RoyalMcp implements ToolServer {

	/**
	 * Tools that only hand the call to an ability, which is checked there.
	 */
	private const WRAPPER_PREFIX = 'ext_';

	/**
	 * Tools that can run SQL, write files or change options, plugins, themes or
	 * users. Royal MCP marks most other removals itself.
	 */
	public const DESTRUCTIVE = '/(^|_)(sql|query_db|db_query|option|options|plugin|theme_file|file_write|write_file|snippet|user|users|role)(_|$)/';

	/**
	 * Request signals.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * Where calls are checked.
	 *
	 * @var Servers|null
	 */
	private ?Servers $servers = null;

	/**
	 * Calls that started and did not end, newest last.
	 *
	 * @var array<int, array{frame: int|null, mcp: bool, result: mixed}>
	 */
	private array $open = array();

	/**
	 * Whether any tool reached the start hook in this request.
	 *
	 * @var bool
	 */
	private bool $seen = false;

	/**
	 * Tool definitions, read once.
	 *
	 * @var array<string, array>|null
	 */
	private static ?array $definitions = null;

	/**
	 * Sets up the adapter.
	 *
	 * @param Context $context Request signals.
	 */
	public function __construct( Context $context ) {
		$this->context = $context;
	}

	/**
	 * Server id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'royal-mcp';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label(): string {
		return Servers::LABELS['royal-mcp'];
	}

	/**
	 * Whether Royal MCP is active.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return class_exists( 'Royal_MCP\MCP\Server' );
	}

	/**
	 * Its version.
	 *
	 * @return string
	 */
	public function version(): string {
		return defined( 'ROYAL_MCP_VERSION' ) ? (string) constant( 'ROYAL_MCP_VERSION' ) : '';
	}

	/**
	 * Its MCP endpoint.
	 *
	 * @return string[]
	 */
	public function routes(): array {
		return array( '/royal-mcp/v1/mcp' );
	}

	/**
	 * Adds the hooks.
	 *
	 * @param Servers $servers Where calls are checked.
	 */
	public function register( Servers $servers ): void {
		$this->servers = $servers;

		add_action( 'royal_mcp_tool_call_start', array( $this, 'start' ), 1, 2 );
		add_filter( 'royal_mcp_tool_call_result', array( $this, 'result' ), PHP_INT_MAX );
		add_filter( 'royal_mcp_tool_call_exception', array( $this, 'failed' ), PHP_INT_MAX );
		add_action( 'royal_mcp_tool_call_end', array( $this, 'finish' ), PHP_INT_MAX, 0 );
		add_action( 'royal_mcp_tool_called', array( $this, 'called' ), 1, 2 );
	}

	/**
	 * Checks a tool before Royal MCP runs it.
	 *
	 * @param mixed $name Tool name.
	 * @param mixed $args Arguments.
	 * @throws \Exception To refuse the call, which Royal MCP turns into the reply.
	 */
	public function start( $name, $args = array() ): void {
		$this->seen = true;
		$tool       = (string) $name;
		$input      = (array) $args;

		// The compact dispatcher runs another tool without firing this again.
		if ( 'execute_tool' === $tool ) {
			$tool  = (string) ( $input['tool_name'] ?? '' );
			$input = (array) ( $input['arguments'] ?? array() );
		}

		$entry = array(
			'frame'  => null,
			'mcp'    => false,
			'result' => null,
		);

		// Already inside a checked ability, or not one of Royal MCP's own ways in.
		if ( ! $this->servers || $this->context->has_frame() || ( ! $this->from_agent() && ! $this->context->replay() ) ) {
			$this->open[] = $entry;
			return;
		}

		// Its route is not one of the agent routes, so say that this is MCP.
		$this->context->enter_mcp();
		if ( 0 === strpos( $tool, self::WRAPPER_PREFIX ) ) {
			// The ability inside is the checked call, and it has to count as an agent's.
			$entry['mcp'] = true;
		} else {
			$frame = $this->servers->enter( $this, $tool, $input );
			$this->context->leave_mcp();
			if ( is_wp_error( $frame ) ) {
				// Royal MCP turns an exception from this hook into the tool's reply.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text in a JSON reply, not HTML.
				throw new \Exception( $frame->get_error_message() );
			}
			$entry['frame'] = $frame;
		}

		$this->open[] = $entry;
	}

	/**
	 * Keeps what the tool returned, for the log.
	 *
	 * @param mixed $result Result.
	 * @return mixed
	 */
	public function result( $result ) {
		if ( $this->open ) {
			$this->open[ count( $this->open ) - 1 ]['result'] = $result;
		}

		return $result;
	}

	/**
	 * Keeps that the tool failed.
	 *
	 * @param mixed $error The exception.
	 * @return mixed
	 */
	public function failed( $error ) {
		if ( $this->open ) {
			$this->open[ count( $this->open ) - 1 ]['result'] = new \WP_Error( 'tool_failed', $error instanceof \Throwable ? $error->getMessage() : '' );
		}

		return $error;
	}

	/**
	 * Closes the call.
	 */
	public function finish(): void {
		$entry = array_pop( $this->open );
		if ( ! $entry ) {
			return;
		}
		if ( $entry['mcp'] ) {
			$this->context->leave_mcp();
		}
		if ( $entry['frame'] && $this->servers ) {
			$this->servers->leave( $entry['frame'], $entry['result'] );
		}
	}

	/**
	 * Notices a tool that ran without reaching the start hook.
	 *
	 * @param mixed $name   Tool name.
	 * @param mixed $status success or error.
	 */
	public function called( $name, $status = '' ): void {
		if ( 'success' === $status && ! $this->seen && $this->servers && ! in_array( (string) $name, array( 'discover_tools', 'get_tool_info' ), true ) ) {
			$this->servers->missed( $this );
		}
	}

	/**
	 * What a tool does, from what Royal MCP says about it. Unknown is a write.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return string
	 */
	public function kind( string $tool, array $input ): string {
		$hints = (array) ( self::definitions()[ $tool ]['annotations'] ?? array() );
		if ( ! empty( $hints['readOnlyHint'] ) ) {
			return 'readonly';
		}

		return ! empty( $hints['destructiveHint'] ) || preg_match( self::DESTRUCTIVE, $tool ) ? 'destructive' : 'write';
	}

	/**
	 * Always: see the class description.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return bool
	 */
	public function needs_repeat( string $tool, array $input ): bool {
		return true;
	}

	/**
	 * Never called while needs_repeat() is true.
	 *
	 * @param string $tool  Tool name.
	 * @param array  $input Arguments.
	 * @return \WP_Error
	 */
	public function run( string $tool, array $input ) {
		return new \WP_Error( 'axle_agent_approvals_needs_repeat', __( 'This call runs when the agent sends it again.', 'axle-agent-approvals' ) );
	}

	/**
	 * Whether the call came in through Royal MCP's own server.
	 *
	 * @return bool
	 */
	private function from_agent(): bool {
		$rest = $this->context->rest();
		if ( 0 === stripos( (string) ( $rest['route'] ?? '' ), '/royal-mcp/' ) ) {
			return true;
		}

		// The local stdio server, started with wp royal-mcp serve.
		return defined( 'WP_CLI' ) && constant( 'WP_CLI' ) && 'royal-mcp' === ( \WP_CLI::get_runner()->arguments[0] ?? '' );
	}

	/**
	 * Royal MCP's tool list, by name.
	 *
	 * @return array<string, array>
	 */
	private static function definitions(): array {
		if ( null !== self::$definitions ) {
			return self::$definitions;
		}
		if ( ! class_exists( 'Royal_MCP\MCP\Server' ) ) {
			return array();
		}

		self::$definitions = array();
		foreach ( (array) ( new \Royal_MCP\MCP\Server() )->get_all_tools() as $definition ) {
			if ( is_array( $definition ) && isset( $definition['name'] ) ) {
				self::$definitions[ (string) $definition['name'] ] = $definition;
			}
		}

		return self::$definitions;
	}
}
