<?php
/**
 * The ways an agent can reach this site, and which of them are covered.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every agent connection on the site with its coverage: the MCP adapter,
 * application passwords, the MCP servers of AI Engine and Royal MCP, and any
 * other REST route that looks like an MCP server. Nothing here calls another
 * plugin: a server is found by its class or its registered routes.
 */
final class Connections implements Service {

	public const FULL    = 'full';
	public const PARTIAL = 'partial';
	public const NONE    = 'none';

	/**
	 * Cache of the servers found by their routes.
	 */
	public const UNKNOWN_CACHE = 'axle_agent_approvals_unknown_servers';

	/**
	 * Option holding the uncovered connections already reported.
	 */
	public const FOUND_OPTION = 'axle_agent_approvals_uncovered';

	/**
	 * AI Engine's MCP route.
	 */
	private const AI_ENGINE_ROUTE = '/mcp/v1/http';

	/**
	 * Royal MCP's MCP route.
	 */
	private const ROYAL_ROUTE = '/royal-mcp/v1/mcp';

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Other plugins' MCP servers whose tools are checked.
	 *
	 * @var ToolServers\Servers|null
	 */
	private ?ToolServers\Servers $servers;

	/**
	 * Sets up the list.
	 *
	 * @param Log                      $log     The audit log, for when each connection was last used.
	 * @param ToolServers\Servers|null $servers The servers whose tools are checked.
	 */
	public function __construct( Log $log, ?ToolServers\Servers $servers = null ) {
		$this->log     = $log;
		$this->servers = $servers;
	}

	/**
	 * A plugin that comes or goes can bring a server with it.
	 */
	public function register(): void {
		add_action( 'activated_plugin', array( $this, 'forget' ) );
		add_action( 'deactivated_plugin', array( $this, 'forget' ) );
	}

	/**
	 * Drops the cached list of servers found by their routes.
	 */
	public function forget(): void {
		delete_transient( self::UNKNOWN_CACHE );
	}

	/**
	 * Every connection the site has.
	 *
	 * @return array[] id, label, active, coverage, reason and last_seen (GMT, or empty).
	 */
	public function all(): array {
		$routes = self::routes();
		$list   = array_merge( $this->built_in( $routes ), $this->unknown( $routes ) );

		/**
		 * Filters the agent connections shown on the Policies tab, in Site Health
		 * and in WP-CLI.
		 *
		 * @param array[] $connections Each with id, label, active, coverage (full,
		 *                             partial or none), reason and last_seen.
		 */
		$filtered = (array) apply_filters( 'axle_agent_approvals_connections', $list );

		$clean = array();
		foreach ( $filtered as $connection ) {
			$connection = (array) $connection;
			if ( '' === (string) ( $connection['id'] ?? '' ) ) {
				continue;
			}
			$coverage = (string) ( $connection['coverage'] ?? '' );
			$clean[]  = array(
				'id'        => (string) $connection['id'],
				'label'     => (string) ( $connection['label'] ?? $connection['id'] ),
				'active'    => ! empty( $connection['active'] ),
				// Anything else is not a claim of coverage.
				'coverage'  => in_array( $coverage, array( self::FULL, self::PARTIAL ), true ) ? $coverage : self::NONE,
				'reason'    => (string) ( $connection['reason'] ?? '' ),
				'last_seen' => (string) ( $connection['last_seen'] ?? '' ),
			);
		}

		$this->report( $clean );

		return $clean;
	}

	/**
	 * Connections in use that are not fully covered.
	 *
	 * @param array[]|null $connections From all(), to avoid building it twice.
	 * @return array[]
	 */
	public function uncovered( ?array $connections = null ): array {
		return array_values(
			array_filter(
				$connections ?? $this->all(),
				static function ( array $connection ): bool {
					return $connection['active'] && self::FULL !== $connection['coverage'];
				}
			)
		);
	}

	/**
	 * The coverage in words.
	 *
	 * @param string $coverage full, partial or none.
	 * @return string
	 */
	public static function coverage_label( string $coverage ): string {
		if ( self::FULL === $coverage ) {
			return __( 'Covered', 'axle-agent-approvals' );
		}

		return self::PARTIAL === $coverage ? __( 'Partly covered', 'axle-agent-approvals' ) : __( 'Not covered', 'axle-agent-approvals' );
	}

	/**
	 * The REST routes of the servers the MCP adapter registered. What runs inside
	 * them are abilities, which are checked one by one.
	 *
	 * @return string[]
	 */
	public static function adapter_routes(): array {
		if ( ! class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
			return array();
		}

		$routes = array();
		foreach ( (array) \WP\MCP\Core\McpAdapter::instance()->get_servers() as $server ) {
			if ( is_object( $server ) && method_exists( $server, 'get_server_route' ) && method_exists( $server, 'get_server_route_namespace' ) ) {
				$routes[] = '/' . trim( (string) $server->get_server_route_namespace(), '/' ) . '/' . trim( (string) $server->get_server_route(), '/' );
			}
		}

		return $routes;
	}

	/**
	 * Whether AI Engine's MCP server is on.
	 *
	 * @param string[]|null $routes Registered routes, to avoid reading them twice.
	 * @return bool
	 */
	public static function ai_engine_running( ?array $routes = null ): bool {
		return class_exists( 'Meow_MWAI_Core' ) && in_array( self::AI_ENGINE_ROUTE, $routes ?? self::routes(), true );
	}

	/**
	 * Routes of a known server that run no tool of their own: AI Engine's upload
	 * route only takes the file for a tool call that was already checked.
	 *
	 * @return string[]
	 */
	public static function passed_routes(): array {
		$routes = self::adapter_routes();

		if ( class_exists( 'Meow_MWAI_Core' ) ) {
			$routes[] = '/mcp/v1/upload/';
		}

		return $routes;
	}

	/**
	 * The route to record for a call. AI Engine can carry its token in the route,
	 * and a secret never goes into the log or the queue.
	 *
	 * @param string $route REST route.
	 * @return string
	 */
	public static function canonical_route( string $route ): string {
		if ( 0 !== stripos( $route, '/mcp/v1/' ) ) {
			return $route;
		}

		$options = (array) get_option( 'mwai_options', array() );
		$token   = (string) ( $options['mcp_bearer_token'] ?? '' );

		return '' !== $token && 0 === strcasecmp( $route, '/mcp/v1/' . $token ) ? self::AI_ENGINE_ROUTE : $route;
	}

	/**
	 * Every registered REST route.
	 *
	 * @return string[]
	 */
	private static function routes(): array {
		return function_exists( 'rest_get_server' ) ? array_map( 'strval', array_keys( (array) rest_get_server()->get_routes() ) ) : array();
	}

	/**
	 * The connections the plugin knows by name.
	 *
	 * @param string[] $routes Registered routes.
	 * @return array[]
	 */
	private function built_in( array $routes ): array {
		$royal = (array) get_option( 'royal_mcp_settings', array() );

		return array(
			array(
				'id'        => 'mcp-adapter',
				'label'     => __( 'MCP adapter', 'axle-agent-approvals' ),
				'active'    => class_exists( '\WP\MCP\Core\McpAdapter' ),
				'coverage'  => self::FULL,
				'reason'    => __( 'Its tools run abilities, and each ability is checked.', 'axle-agent-approvals' ),
				'last_seen' => $this->log->last_seen(
					array(
						'via'    => 'mcp',
						'source' => 'ability',
					) 
				),
			),
			array(
				'id'        => 'application-passwords',
				'label'     => __( 'Application passwords', 'axle-agent-approvals' ),
				'active'    => function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
				'coverage'  => self::FULL,
				'reason'    => __( 'REST calls and abilities signed in with one are checked.', 'axle-agent-approvals' ),
				'last_seen' => $this->log->last_seen( array( 'via' => 'app-password' ) ),
			),
			$this->tool_server( 'ai-engine', 'AI Engine', self::ai_engine_running( $routes ), __( 'Each tool call is checked as a plain write. Which tool runs is not covered yet.', 'axle-agent-approvals' ), self::PARTIAL, array( self::AI_ENGINE_ROUTE ) ),
			$this->tool_server( 'royal-mcp', 'Royal MCP', class_exists( 'Royal_MCP\MCP\Server' ) && ! empty( $royal['enabled'] ) && in_array( self::ROYAL_ROUTE, $routes, true ), __( 'Its tools are not covered yet.', 'axle-agent-approvals' ), self::NONE, array() ),
		);
	}

	/**
	 * The row of a server plugin known by name.
	 *
	 * @param string   $id      Server id.
	 * @param string   $label   Name.
	 * @param bool     $active  Whether its server is on.
	 * @param string   $without Why it is not fully covered without per-tool checks.
	 * @param string   $level   Its coverage without them.
	 * @param string[] $targets Targets its calls have without them.
	 * @return array
	 */
	private function tool_server( string $id, string $label, bool $active, string $without, string $level, array $targets ): array {
		$server = $this->servers ? $this->servers->get( $id ) : null;
		$reason = $without;

		if ( $server && ToolServers\Servers::unhooked( $server ) ) {
			$level  = self::NONE;
			$reason = __( 'This version ran a tool without asking first, so its tools are not covered yet.', 'axle-agent-approvals' );
		} elseif ( $server ) {
			$level   = self::FULL;
			$reason  = __( 'Each tool call is checked before it runs.', 'axle-agent-approvals' );
			$targets = array( ToolServers\Servers::target( $id, '' ) );
		}

		return array(
			'id'        => $id,
			'label'     => $label,
			'active'    => $active,
			'coverage'  => $level,
			'reason'    => $reason,
			'last_seen' => $targets ? $this->log->last_seen( array( 'targets' => $targets ) ) : '',
		);
	}

	/**
	 * Servers no known connection accounts for, found by their routes.
	 *
	 * @param string[] $routes Registered routes.
	 * @return array[]
	 */
	private function unknown( array $routes ): array {
		$found = get_transient( self::UNKNOWN_CACHE );
		if ( ! is_array( $found ) ) {
			$found = self::find_servers( $routes, self::adapter_routes(), self::ai_engine_running( $routes ) );
			set_transient( self::UNKNOWN_CACHE, $found, HOUR_IN_SECONDS );
		}

		$list = array();
		foreach ( $found as $server ) {
			$namespace = (string) $server['namespace'];
			$partial   = ! empty( $server['checked'] );
			$list[]    = array(
				'id'        => 'route:' . $namespace,
				'label'     => $namespace,
				'active'    => true,
				'coverage'  => $partial ? self::PARTIAL : self::NONE,
				'reason'    => $partial
					? __( 'It looks like an MCP server. Each tool call is checked as a plain write. Which tool runs is not covered yet.', 'axle-agent-approvals' )
					: __( 'It looks like an MCP server, and its tools are not covered yet.', 'axle-agent-approvals' ),
				'last_seen' => $this->log->last_seen( array( 'targets' => (array) $server['routes'] ) ),
			);
		}

		return $list;
	}

	/**
	 * Groups the routes that look like an MCP server by namespace.
	 *
	 * @param string[] $routes    Registered routes.
	 * @param string[] $adapter   The MCP adapter's routes.
	 * @param bool     $ai_engine Whether AI Engine's server is on.
	 * @return array[] namespace, routes and checked (under a prefix the REST check reads).
	 */
	public static function find_servers( array $routes, array $adapter, bool $ai_engine ): array {
		$found = array();

		foreach ( $routes as $route ) {
			$parts = explode( '/', trim( $route, '/' ) );
			if ( count( $parts ) < 2 || in_array( $route, $adapter, true ) ) {
				continue;
			}

			// A namespace is everything up to and including the version, or the first part.
			// Without a version, each server under /mcp/ is its own.
			$length = 'mcp' === $parts[0] && count( $parts ) > 2 ? 2 : 1;
			foreach ( $parts as $index => $part ) {
				if ( preg_match( '/^v\d+(\.\d+)*$/', $part ) ) {
					$length = $index + 1;
					break;
				}
			}
			$namespace = implode( '/', array_slice( $parts, 0, $length ) );

			// The index of a namespace lists its routes and runs nothing.
			if ( count( $parts ) === $length ) {
				continue;
			}
			if ( preg_match( '#^(wp/|wp-abilities/|wp-block-editor/|wp-site-health/|oembed/|batch/|mwai|royal-mcp|axle-agent-approvals)#', $namespace . '/' ) || ( $ai_engine && 'mcp/v1' === $namespace ) ) {
				continue;
			}

			$last = end( $parts );
			if ( ! in_array( $last, array( 'mcp', 'sse', 'messages' ), true ) && false === strpos( $namespace, 'mcp' ) ) {
				continue;
			}

			if ( ! isset( $found[ $namespace ] ) ) {
				$found[ $namespace ] = array(
					'namespace' => $namespace,
					'routes'    => array(),
					'checked'   => 0 === strpos( $route, '/mcp/' ),
				);
			}
			$found[ $namespace ]['routes'][] = $route;
		}

		return array_values( $found );
	}

	/**
	 * Fires the action once for each connection that shows up uncovered.
	 *
	 * @param array[] $connections Connections.
	 */
	private function report( array $connections ): void {
		$uncovered = $this->uncovered( $connections );
		$ids       = array_column( $uncovered, 'id' );
		$known     = (array) get_option( self::FOUND_OPTION, array() );
		if ( $ids === $known ) {
			return;
		}

		foreach ( $uncovered as $connection ) {
			if ( ! in_array( $connection['id'], $known, true ) ) {
				/**
				 * Fires the first time a connection shows up that is not fully covered.
				 *
				 * @param array $connection id, label, active, coverage, reason and last_seen.
				 */
				do_action( 'axle_agent_approvals_uncovered_connection_found', $connection );
			}
		}

		update_option( self::FOUND_OPTION, $ids, false );
	}
}
