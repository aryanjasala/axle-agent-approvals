<?php
/**
 * Tests for the calls inside a REST batch.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Settings;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers RestGuard inside /batch/v1, where core checks a copy of each request
 * and then runs the original.
 */
final class RestBatchTest extends AgentTestCase {

	/**
	 * The guard.
	 *
	 * @var RestGuard
	 */
	private RestGuard $guard;

	/**
	 * Request doubles, kept alive so their object IDs stay their own.
	 *
	 * @var array
	 */
	private array $kept = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options['axle_agent_approvals_settings'] = array(
			'rate_limit' => 0,
			'email'      => false,
		);
		Functions\when( 'rest_convert_error_to_response' )->alias(
			static function ( $error ) {
				return new \WP_REST_Response( array( 'code' => $error->get_error_code() ) );
			}
		);
		$this->guard = new RestGuard( $this->gate );
		$this->as_app_password();
	}

	/**
	 * A REST request double.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @return \WP_REST_Request
	 */
	private function request( string $method, string $route ) {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_method' )->andReturn( $method );
		$request->shouldReceive( 'get_query_params' )->andReturn( array() );
		$request->shouldReceive( 'get_json_params' )->andReturn( array() );
		$request->shouldReceive( 'get_body_params' )->andReturn( array() );
		$this->kept[] = $request;

		return $request;
	}

	/**
	 * Starts a batch.
	 *
	 * @param string $route Batch route as sent.
	 * @return \WP_REST_Request The batch request.
	 */
	private function batch( string $route = '/batch/v1' ) {
		$batch = $this->request( 'POST', $route );
		$this->guard->guard( null, null, $batch );

		return $batch;
	}

	public function test_an_allowed_inner_call_is_logged_when_it_ends_with_its_own_result(): void {
		$this->batch();

		$this->guard->guard( null, null, $this->request( 'POST', '/wp/v2/posts/5' ) );
		$this->guard->after( new \WP_Error( 'rest_invalid_param', 'No.' ), array(), $this->request( 'POST', '/wp/v2/posts/5' ) );

		$rows = $this->wpdb->rows( 'log' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'rest_invalid_param', $rows[0]['result'] );

		$this->guard->guard( null, null, $this->request( 'POST', '/wp/v2/posts/6' ) );
		$this->guard->post_dispatch( new \WP_REST_Response( array() ), null, $this->request( 'POST', '/wp/v2/posts/6' ) );

		$rows = $this->wpdb->rows( 'log' );
		$this->assertSame( array( '/wp/v2/posts/5', '/wp/v2/posts/6' ), array_column( $rows, 'target' ) );
		$this->assertSame( 'ok', $rows[1]['result'] );
		$this->assertFalse( $this->context->has_frame() );
	}

	public function test_a_request_made_inside_an_inner_call_closes_only_itself(): void {
		$this->batch();
		$this->guard->guard( null, null, $this->request( 'POST', '/wp/v2/posts/5' ) );

		$nested = $this->request( 'GET', '/wp/v2/types' );
		$this->guard->guard( null, null, $nested );
		$this->guard->after( new \WP_REST_Response( array() ), array(), $nested );

		$this->assertSame( array( '/wp/v2/types' ), array_column( $this->wpdb->rows( 'log' ), 'target' ) );
		$this->assertTrue( $this->context->has_frame() );
	}

	public function test_a_refused_inner_call_is_answered_with_a_response(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_policy' )->andReturn(
			array(
				'action' => Settings::DENY,
				'reason' => 'paused',
			)
		);
		$this->batch( '/Batch/V1' );

		$result = $this->guard->guard( null, null, $this->request( 'POST', '/wp/v2/posts/5' ) );

		$this->assertInstanceOf( 'WP_REST_Response', $result );
		$this->assertSame( array( 'code' => 'axle_agent_approvals_paused' ), $result->get_data() );
	}

	public function test_an_inner_call_another_plugin_refused_is_logged_and_answered(): void {
		$this->batch();
		$error   = new \WP_Error( 'axle_read_only_mode', 'Frozen.' );
		$refused = Mockery::mock( 'WP_REST_Response' );
		$refused->shouldReceive( 'as_error' )->andReturn( $error );

		$this->assertSame( $refused, $this->guard->guard( $refused, null, $this->request( 'POST', '/wp/v2/posts/5' ) ) );
		$this->assertInstanceOf( 'WP_REST_Response', $this->guard->guard( $error, null, $this->request( 'POST', '/wp/v2/posts/6' ) ) );

		$rows = $this->wpdb->rows( 'log' );
		$this->assertSame( array( 'refused', 'refused' ), array_column( $rows, 'decision' ) );
		$this->assertSame( array( 'axle_read_only_mode', 'axle_read_only_mode' ), array_column( $rows, 'result' ) );
	}

	public function test_a_refusal_after_the_batch_is_an_error_again(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_policy' )->andReturn(
			array(
				'action' => Settings::DENY,
				'reason' => 'rule',
			)
		);
		$batch = $this->request( 'POST', '/batch/v1' );
		$this->guard->guard( null, null, $batch );
		$this->guard->after( new \WP_REST_Response( array() ), array(), $batch );

		$this->assertInstanceOf( 'WP_Error', $this->guard->guard( null, null, $this->request( 'DELETE', '/wp/v2/posts/5' ) ) );
	}
}
