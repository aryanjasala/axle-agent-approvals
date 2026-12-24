<?php
/**
 * Tests for checking the tools of other plugins' MCP servers.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Policy;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\ToolServers\AiEngine;
use AryanX\Axle\AgentApprovals\ToolServers\RoyalMcp;
use AryanX\Axle\AgentApprovals\ToolServers\Servers;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A tool call waits, runs once after approval and is logged once.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class Round9ToolServersTest extends AgentTestCase {

	private Servers $servers;

	private AiEngine $ai;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Stubs/mcp-servers.php';
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );
		Functions\when( 'get_users' )->justReturn( array() );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		Filters\expectApplied( 'mwai_mcp_tools' )->zeroOrMoreTimes()->andReturn(
			array(
				array(
					'name'        => 'wp_get_posts',
					'annotations' => array( 'readOnlyHint' => true ),
				),
				array(
					'name'        => 'wp_delete_post',
					'annotations' => array( 'destructiveHint' => true ),
				),
				array( 'name' => 'some_new_tool' ),
				array(
					'name'    => 'my_ability',
					'ability' => 'my/ability',
				),
			)
		);

		$this->servers = new Servers( $this->gate, $this->context, $this->requests, $this->settings );
		$this->approvals->use_tool_servers( $this->servers );
		$this->ai = new AiEngine();
		$this->ai->register( $this->servers );
		$this->as_app_password();
	}

	/** Runs a call the way AI Engine does, and returns why it was refused, or null. */
	private function dispatch( string $tool, array $args, $answer = 'done' ): ?string {
		// The row the approvers are told about, if the call is held.
		if ( ! $this->wpdb->returns['get_row'] ) {
			$this->wpdb->returns['get_row'][] = $this->request_row();
		}
		try {
			$this->ai->before( null, $tool, $args );
		} catch ( \Exception $refused ) {
			return $refused->getMessage();
		}
		$this->ai->after( $answer );
		$this->ai->finished(
			array(
				'tool'   => $tool,
				'status' => 'success',
			)
		);

		return null;
	}

	private function approved_row( array $args, array $pass = array() ): array {
		return $this->request_row(
			array(
				'source'  => 'mcp-tool',
				'target'  => 'ai-engine:mcp_undo_change',
				'user_id' => 1,
				'status'  => Requests::APPROVED,
				'result'  => json_encode(
					$pass + array(
						'until'      => time() + 600,
						'input_hash' => Servers::hash( $args ),
					)
				),
			)
		);
	}

	public function test_kinds_come_from_the_server_and_the_unknown_is_a_write(): void {
		$this->assertSame( 'readonly', $this->ai->kind( 'wp_get_posts', array() ) );
		$this->assertSame( 'destructive', $this->ai->kind( 'wp_delete_post', array() ) );
		$this->assertSame( 'destructive', $this->ai->kind( 'wp_db_query', array() ) );
		$this->assertSame( 'destructive', $this->ai->kind( 'wp_update_post', array( 'fields' => array( 'post_status' => 'trash' ) ) ) );
		$this->assertSame( 'write', $this->ai->kind( 'some_new_tool', array() ) );
		$this->assertSame( 'write', $this->ai->kind( 'never_listed', array() ) );
	}

	public function test_a_destructive_call_is_refused_with_its_request_number(): void {
		$reason = $this->dispatch( 'wp_delete_post', array( 'ID' => 9 ) );

		$this->assertStringContainsString( '#1', (string) $reason );
		$row = $this->wpdb->rows( 'requests' )[0];
		$this->assertSame( 'mcp-tool', $row['source'] );
		$this->assertSame( 'ai-engine:wp_delete_post', $row['target'] );
		$this->assertSame( array( 'held' ), array_column( $this->wpdb->rows( 'log' ), 'decision' ) );
	}

	public function test_a_read_runs_and_is_logged_once_with_secrets_hidden(): void {
		$this->assertNull( $this->dispatch( 'wp_get_posts', array( 'api_key' => 'sk-abc', 'token' => 'xyz', 'search' => 'hi' ) ) );

		$log = $this->wpdb->rows( 'log' );
		$this->assertCount( 1, $log );
		$this->assertSame( 'allowed', $log[0]['decision'] );
		$this->assertStringNotContainsString( 'sk-abc', $log[0]['input'] );
		$this->assertStringNotContainsString( 'xyz', $log[0]['input'] );
		$this->assertStringContainsString( 'hi', $log[0]['input'] );
	}

	public function test_a_tool_that_only_runs_an_ability_is_left_to_the_ability_check(): void {
		$this->assertNull( $this->dispatch( 'my_ability', array() ) );
		$this->assertSame( array(), $this->wpdb->inserted );
	}

	public function test_ai_engine_does_not_ask_first_when_this_site_will(): void {
		$this->assertFalse( $this->ai->needs_approval( true, 'wp_delete_post', array( 'ID' => 9 ) ) );
		$this->assertTrue( $this->ai->needs_approval( true, 'wp_get_posts', array() ) );
		$this->assertSame( array(), $this->wpdb->inserted );
	}

	public function test_an_approved_call_runs_through_ai_engine_and_is_logged_once(): void {
		$ran = array();
		Filters\expectApplied( 'mwai_mcp_callback' )->andReturnUsing(
			function ( $result, $tool, $args ) use ( &$ran ) {
				$this->ai->before( $result, $tool, $args );
				$ran[] = array( $tool, $args, get_current_user_id() );
				return $this->ai->after( 'Deleted' );
			}
		);
		$this->wpdb->returns['get_row'][] = $this->request_row( array( 'source' => 'mcp-tool', 'target' => 'ai-engine:wp_delete_post', 'input' => '{"ID":9}' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->user_id                    = 1;

		$this->approvals->approve( 7, 1 );

		$this->assertSame( array( array( 'wp_delete_post', array( 'ID' => 9 ), 2 ) ), $ran );
		$this->assertSame( array( 'executed' ), array_column( $this->wpdb->rows( 'log' ), 'decision' ) );
		$this->assertSame( 1, $this->user_id );
	}

	public function test_approving_says_so_when_the_plugin_is_gone_and_keeps_the_request(): void {
		$this->wpdb->returns['get_row'][] = $this->request_row( array( 'source' => 'mcp-tool', 'target' => 'gone:tool' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$result = $this->approvals->approve( 7, 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_agent_approvals_server_inactive', $result->get_error_code() );
		$this->assertSame( array(), $this->wpdb->updated );
	}

	/**
	 * AI Engine reads the raw body and WordPress matches routes in any case, so
	 * the journal tools are checked however the message was labelled.
	 *
	 * @dataProvider provide_undo_messages
	 */
	public function test_the_journal_tools_wait_for_approval_however_they_are_sent( string $route, bool $typed ): void {
		$this->wpdb->returns['get_row'][] = $this->request_row();
		$body                             = (string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 5,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'mcp_undo_change',
					'arguments' => array( 'id' => 3 ),
				),
			)
		);
		$request                          = new class( $body, $route, $typed ) extends \WP_REST_Request {
			private string $raw;
			private string $path;
			private bool $typed;

			public function __construct( string $raw, string $path, bool $typed ) {
				$this->raw   = $raw;
				$this->path  = $path;
				$this->typed = $typed;
			}
			public function get_route() {
				return $this->path;
			}
			public function get_body() {
				return $this->raw;
			}
			public function get_json_params() {
				return $this->typed ? json_decode( $this->raw, true ) : null;
			}
		};

		$reply = $this->ai->before_built_in( null, $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $reply );
		$this->assertTrue( $reply->get_data()['result']['isError'] );
		$this->assertSame( 5, $reply->get_data()['id'] );
	}

	public static function provide_undo_messages(): array {
		return array(
			'as JSON'             => array( '/mcp/v1/http', true ),
			'other content type'  => array( '/mcp/v1/http', false ),
			'route in upper case' => array( '/MCP/V1/HTTP', true ),
		);
	}

	public function test_an_approval_lets_the_same_call_through_once(): void {
		$this->wpdb->returns['get_results'][] = array( $this->approved_row( array( 'id' => 3 ) ) );

		$this->assertNull( $this->dispatch( 'mcp_undo_change', array( 'id' => 3 ) ) );

		$this->assertSame( array( 'executed' ), array_column( $this->wpdb->rows( 'log' ), 'decision' ) );
		$this->assertSame( array( 'status' => Requests::APPROVED, 'id' => 7 ), array_reverse( $this->wpdb->updated[0]['where'], true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		// The next one finds nothing waiting.
		$this->wpdb->returns['get_results'][] = array();
		$this->assertNotNull( $this->dispatch( 'mcp_undo_change', array( 'id' => 3 ) ) );
	}

	public function test_an_approval_is_bound_to_the_arguments_and_runs_out(): void {
		$this->wpdb->returns['get_results'][] = array( $this->approved_row( array( 'id' => 3 ) ) );
		$this->assertNotNull( $this->dispatch( 'mcp_undo_change', array( 'id' => 4 ) ) );

		$this->wpdb->returns['get_results'][] = array( $this->approved_row( array( 'id' => 3 ), array( 'until' => time() - 1 ) ) );
		$this->assertNotNull( $this->dispatch( 'mcp_undo_change', array( 'id' => 3 ) ) );
	}

	public function test_the_pause_stops_an_approved_call_too(): void {
		$this->options['axle_agent_approvals_settings']['paused'] = true;
		$this->wpdb->returns['get_results'][]                     = array( $this->approved_row( array() ) );

		$this->assertNotNull( $this->dispatch( 'mcp_undo_change', array() ) );
		$this->assertSame( array( 'denied' ), array_column( $this->wpdb->rows( 'log' ), 'decision' ) );
	}

	public function test_a_check_that_breaks_refuses_a_write_and_lets_a_read_through(): void {
		Filters\expectApplied( 'axle_agent_approvals_tool_kind' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'broken' );
			}
		);
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$this->assertInstanceOf( \WP_Error::class, $this->servers->enter( $this->ai, 'wp_delete_post', array() ) );
		$this->assertNull( $this->servers->enter( $this->ai, 'wp_get_posts', array() ) );
	}

	public function test_a_version_that_stops_asking_shows_as_not_covered(): void {
		$this->ai->finished(
			array(
				'tool'   => 'wp_delete_post',
				'status' => 'success',
			)
		);

		$this->assertTrue( Servers::unhooked( $this->ai ) );
		$list = array_column( ( new Connections( $this->log, $this->servers ) )->all(), 'coverage', 'id' );
		$this->assertSame( Connections::NONE, $list['ai-engine'] );
		$this->assertSame( Connections::FULL, $list['royal-mcp'] );
	}

	public function test_the_rest_check_leaves_the_checked_servers_alone(): void {
		$this->options['mwai_options'] = array( 'mcp_bearer_token' => 't0ken' );

		$routes = $this->servers->passthrough( array() );

		$this->assertContains( '/mcp/v1/http', $routes );
		$this->assertContains( '/mcp/v1/t0ken', $routes );
		$this->assertNotContains( '/mcp/', $routes );
	}

	public function test_a_person_is_not_held(): void {
		$context = new \ReflectionProperty( $this->context, 'app_password' );
		$context->setAccessible( true );
		$context->setValue( $this->context, null );

		$this->assertNull( $this->dispatch( 'wp_delete_post', array( 'ID' => 9 ) ) );
		$this->assertSame( array(), $this->wpdb->inserted );
	}

	public function test_royal_mcp_checks_the_tool_inside_its_dispatcher(): void {
		$royal = new RoyalMcp( $this->context );
		$royal->register( $this->servers );
		$this->context->capture_rest( null, null, $this->rest_request( '/royal-mcp/v1/mcp' ) );

		$this->wpdb->returns['get_row'][] = $this->request_row();
		try {
			$royal->start( 'execute_tool', array( 'tool_name' => 'wp_update_option', 'arguments' => array( 'name' => 'x' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$this->fail( 'The call was not refused.' );
		} catch ( \Exception $refused ) {
			$this->assertStringContainsString( 'within 15 minutes', $refused->getMessage() );
		}
		$this->assertSame( 'royal-mcp:wp_update_option', $this->wpdb->rows( 'requests' )[0]['target'] );
		$this->assertSame( 'destructive', $this->wpdb->rows( 'requests' )[0]['kind'] );
		$this->assertFalse( $this->context->in_mcp() );
	}

	public function test_an_agent_cannot_switch_this_plugin_off_through_a_tool(): void {
		$call = array(
			'source' => 'mcp-tool',
			'target' => 'ai-engine:wp_deactivate_plugin',
			'kind'   => 'write',
			'input'  => array( 'plugin' => 'axle-agent-approvals/axle-agent-approvals.php' ),
		);

		$this->assertTrue( Policy::targets_self( $call ) );
	}

	public function test_the_bytes_of_a_file_are_never_stored(): void {
		$stored = Servers::without_files( array( 'base64' => str_repeat( 'a', 5000 ), 'content' => str_repeat( 'b', 5000 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( 5000, $stored['base64']['bytes'] );
		$this->assertSame( str_repeat( 'b', 5000 ), $stored['content'] );
		$this->assertTrue( $this->ai->needs_repeat( 'wp_upload_media', array( 'base64' => str_repeat( 'a', 5000 ) ) ) );
	}

	private function rest_request( string $route ) {
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$request->shouldReceive( 'get_header' )->andReturn( '' );

		return $request;
	}
}
