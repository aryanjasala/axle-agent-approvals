<?php
/**
 * The classes the MCP adapter, AI Engine and Royal MCP are found by.
 *
 * @package AryanX\Axle\AgentApprovals
 */

// phpcs:disable

namespace WP\MCP\Core {
	if ( ! class_exists( McpAdapter::class ) ) {
		class McpAdapter {
			/** @var object[] */
			public static $servers = array();

			public static function instance() {
				return new self();
			}

			public function get_servers() {
				return self::$servers;
			}
		}
	}
}

namespace {
	if ( ! class_exists( 'Agg_Mcp_Server' ) ) {
		class Agg_Mcp_Server {
			private $namespace;
			private $route;

			public function __construct( $namespace, $route ) {
				$this->namespace = $namespace;
				$this->route     = $route;
			}

			public function get_server_route_namespace() {
				return $this->namespace;
			}

			public function get_server_route() {
				return $this->route;
			}
		}
		class Meow_MWAI_Core {}
	}
}
