<?php
/**
 * Tests for the connections list and the narrowed passthrough.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Health\SiteHealth;
use AryanX\Axle\AgentApprovals\Schema;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Connections and what RestGuard does with MCP servers.
 *
 * In their own processes: the stand-ins for the other plugins' classes must not
 * make them look installed to the rest of the suite.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ConnectionsTest extends AgentTestCase {

	/** @var RestGuard */
	private RestGuard $guard;

	/** @var string[] Registered REST routes. */
	private array $routes = array();

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Stubs/mcp-servers.php';
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );
		$this->options['axle_agent_approvals_settings'] = array(
			'rate_limit' => 0,
			'email'      => false,
		);
		$this->guard                          = new RestGuard( $this->gate );
		\WP\MCP\Core\McpAdapter::$servers     = array( new \Agg_Mcp_Server( 'mcp', 'mcp-adapter-default-server' ) );
		$this->routes                         = array();
		Functions\when( 'wp_is_application_passwords_available' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'rest_get_server' )->alias(
			function () {
				$routes = array_fill_keys( $this->routes, array() );
				return new class( $routes ) {
					/** @var array */
					private $routes;

					public function __construct( $routes ) {
						$this->routes = $routes;
					}

					public function get_routes(): array {
						return $this->routes;
					}
				};
			}
		);
	}

	private function request( string $method, string $route, array $json = array() ) {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_method' )->andReturn( $method );
		$request->shouldReceive( 'get_query_params' )->andReturn( array() );
		$request->shouldReceive( 'get_json_params' )->andReturn( $json );
		$request->shouldReceive( 'get_body_params' )->andReturn( array() );
		$request->shouldReceive( 'get_header' )->andReturn( '' );

		return $request;
	}

	private function tool_call( string $tool, $id = 4 ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $tool,
				'arguments' => array( 'ID' => 9 ),
			),
		);
	}

	private function connections(): array {
		$list = ( new Connections( $this->log ) )->all();

		return array_column( $list, null, 'id' );
	}

	public function test_another_write_under_the_mcp_prefix_is_checked(): void {
		$this->as_app_password();

		$result = $this->guard->guard( null, null, $this->request( 'DELETE', '/mcp/my-server/item/4' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_agent_approvals_pending', $result->get_error_code() );
		$this->assertSame( '/mcp/my-server/item/4', $this->wpdb->rows( 'requests' )[0]['target'] );
	}

	public function test_an_mcp_message_waits_for_the_server_to_sign_the_caller_in(): void {
		$this->as_app_password();
		$request = $this->request( 'POST', '/mcp/my-server', $this->tool_call( 'wipe' ) );

		$this->assertNull( $this->guard->guard( null, null, $request ) );
		$this->assertSame( array(), $this->wpdb->inserted );

		$this->assertNull( $this->guard->guard_tool_call( null, $request ) );
		$this->guard->after( null, array(), $request );

		$row = $this->wpdb->rows( 'log' )[0];
		$this->assertSame( '/mcp/my-server', $row['target'] );
		$this->assertSame( 'allowed', $row['decision'] );
		$this->assertSame( 1, (int) $row['user_id'] );
	}

	public function test_a_held_tool_call_answers_as_a_tool_result(): void {
		$this->as_app_password();
		$this->options['axle_agent_approvals_settings']['defaults'] = array( 'write' => 'require_approval' );

		$reply = $this->guard->guard_tool_call( null, $this->request( 'POST', '/mcp/my-server', $this->tool_call( 'wipe' ) ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $reply );
		$data = $reply->get_data();
		$this->assertSame( 4, $data['id'] );
		$this->assertTrue( $data['result']['isError'] );
		$this->assertStringContainsString( '#1', $data['result']['content'][0]['text'] );
		$this->assertCount( 1, $this->wpdb->rows( 'requests' ) );
	}

	public function test_setting_up_and_listing_are_not_checked(): void {
		$this->as_app_password();
		$this->options['axle_agent_approvals_settings']['defaults'] = array( 'write' => 'require_approval' );

		foreach ( array( 'initialize', 'tools/list', 'notifications/initialized', 'ping' ) as $method ) {
			$request = $this->request( 'POST', '/mcp/my-server', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method ) );
			$this->assertNull( $this->guard->guard( null, null, $request ), $method );
			$this->assertNull( $this->guard->guard_tool_call( null, $request ), $method );
		}
		$this->assertSame( array(), $this->wpdb->inserted );
	}

	public function test_a_batch_with_one_tool_call_in_it_is_checked(): void {
		$this->as_app_password();
		$this->options['axle_agent_approvals_settings']['defaults'] = array( 'write' => 'require_approval' );
		$batch   = array( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), $this->tool_call( 'wipe' ) );
		$request = $this->request( 'POST', '/mcp/my-server', $batch );

		$this->assertInstanceOf( \WP_Error::class, $this->guard->guard_tool_call( null, $request ) );
	}

	public function test_the_adapter_route_is_left_to_the_ability_check(): void {
		$this->as_app_password();
		$request = $this->request( 'POST', '/mcp/mcp-adapter-default-server', $this->tool_call( 'x' ) );

		$this->assertNull( $this->guard->guard( null, null, $request ) );
		$this->assertNull( $this->guard->guard_tool_call( null, $request ) );
		$this->assertSame( array(), $this->wpdb->inserted );
	}

	public function test_ai_engine_token_never_reaches_the_record(): void {
		$this->as_app_password();
		$this->options['mwai_options'] = array( 'mcp_bearer_token' => 'S3cretT0ken' );

		$this->guard->guard_tool_call( null, $this->request( 'POST', '/mcp/v1/S3cretT0ken', $this->tool_call( 'wp_get_posts' ) ) );
		$this->context->frames() && $this->gate->leave( 1, null );

		$this->assertStringNotContainsString( 'S3cretT0ken', (string) json_encode( $this->wpdb->inserted ) );
		$this->assertSame( '/mcp/v1/http', $this->wpdb->rows( 'log' )[0]['target'] );
	}

	public function test_servers_are_found_by_their_routes(): void {
		$found = Connections::find_servers(
			array( '/', '/wp/v2', '/wp/v2/posts', '/mcp', '/mcp/mcp-adapter-default-server', '/mcp/mine', '/acme/v1', '/acme/v1/sse', '/chat-mcp/v2/run', '/royal-mcp/v1/mcp', '/shop/v1/orders' ),
			array( '/mcp/mcp-adapter-default-server' ),
			false
		);

		$this->assertSame( array( 'mcp', 'acme/v1', 'chat-mcp/v2' ), array_column( $found, 'namespace' ) );
		$this->assertSame( array( true, false, false ), array_column( $found, 'checked' ) );
	}

	public function test_coverage_of_each_connection(): void {
		$this->routes                             = array( '/mcp/v1/http', '/acme/v1/mcp' );
		$this->options['royal_mcp_settings']      = array( 'enabled' => true );

		$list = $this->connections();

		$this->assertSame( 'full', $list['mcp-adapter']['coverage'] );
		$this->assertSame( 'partial', $list['ai-engine']['coverage'] );
		$this->assertTrue( $list['ai-engine']['active'] );
		$this->assertFalse( $list['royal-mcp']['active'], 'Its class is not loaded.' );
		$this->assertSame( 'none', $list['route:acme/v1']['coverage'] );
	}

	public function test_an_uncovered_connection_is_reported_once(): void {
		$this->routes = array( '/acme/v1/mcp' );
		Actions\expectDone( 'axle_agent_approvals_uncovered_connection_found' )->once();

		$this->connections();
		$this->connections();
	}

	public function test_site_health_does_not_claim_what_is_not_covered(): void {
		$this->routes = array( '/acme/v1/mcp' );
		$health       = new SiteHealth( $this->settings, $this->requests, new Connections( $this->log ) );
		Functions\when( 'get_users' )->justReturn( array( 1 ) );
		Functions\when( 'esc_url' )->returnArg( 1 );

		$this->wpdb->returns['get_var'] = array( Schema::log_table(), Schema::requests_table(), Schema::posts_table() );
		$method                         = new \ReflectionMethod( $health, 'run' );
		$result                         = $method->invoke( $health );

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'acme/v1', $result['description'] );
	}
}
