<?php
/**
 * Tests for the permission check that runs before a REST call is held.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Settings;
use Brain\Monkey\Functions;

/**
 * Tests for the permission check that runs before a REST call is held.
 */
final class RestPrecheckTest extends AgentTestCase {

	/**
	 * A REST server double with the routes it is given.
	 *
	 * @param array $routes Route pattern to handlers.
	 * @return object
	 */
	private function server( array $routes ) {
		return new class( $routes ) {
			/** @var array */
			private $routes;

			public function __construct( array $routes ) {
				$this->routes = $routes;
			}

			public function get_routes(): array {
				return $this->routes;
			}
		};
	}

	/**
	 * A REST request double that can be cloned.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $files  Files.
	 * @return object
	 */
	private function request( string $method, string $route, array $files = array() ) {
		return new class( $method, $route, $files ) {
			private $m;
			private $r;
			private $f;
			public function __construct( $m, $r, $f ) {
				$this->m = $m;
				$this->r = $r;
				$this->f = $f;
			}
			public function get_route() {
				return $this->r;
			}
			public function get_method() {
				return $this->m;
			}
			public function get_query_params() {
				return array();
			}
			public function get_json_params() {
				return array( 'status' => 'active' );
			}
			public function get_body_params() {
				return array();
			}
			public function get_file_params() {
				return $this->f;
			}
			public function get_header( $name ) {
				return '';
			}
			public function set_url_params( $params ) {}
			public function set_attributes( $attributes ) {}
			public function sanitize_params() {
				return true;
			}
		};
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );
		Functions\when( 'get_edit_user_link' )->justReturn( '' );
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) {
				return $this->users[ (int) $id ] ?? false;
			}
		);
	}

	public function test_a_call_the_route_would_refuse_is_not_queued(): void {
		$this->as_app_password();
		$server = $this->server(
			array(
				'/wp/v2/users/(?P<id>[\d]+)' => array(
					array(
						'methods'             => array( 'DELETE' => true ),
						'permission_callback' => static function () {
							return new \WP_Error( 'rest_cannot_delete', 'No.', array( 'status' => 403 ) );
						},
					),
				),
			)
		);
		$guard  = new RestGuard( $this->gate );

		$result = $guard->guard( null, $server, $this->request( 'DELETE', '/wp/v2/users/1' ) );

		$this->assertNull( $result, 'It carries on to the route, which answers with its own 403.' );
		$this->assertSame( array(), $this->wpdb->rows( 'requests' ), 'Nothing is queued.' );
	}

	public function test_a_call_the_route_would_allow_is_still_held(): void {
		$this->as_app_password();
		$this->options[ Settings::OPTION ] = array( 'rate_limit' => 0, 'email' => false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$server = $this->server(
			array(
				'/wp/v2/users/(?P<id>[\d]+)' => array(
					array(
						'methods'             => array( 'DELETE' => true ),
						'permission_callback' => static function () {
							return true;
						},
					),
				),
			)
		);
		$guard  = new RestGuard( $this->gate );

		$result = $guard->guard( null, $server, $this->request( 'DELETE', '/wp/v2/users/1' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_agent_approvals_pending', $result->get_error_code() );
		$this->assertCount( 1, $this->wpdb->rows( 'requests' ) );
	}

	public function test_a_route_that_does_not_exist_is_not_queued(): void {
		$server = $this->server( array() );

		$this->assertFalse( RestGuard::permitted( $server, $this->request( 'POST', '/wp/v2/nothing' ), '/wp/v2/nothing', 'POST' ) );
	}

	public function test_an_answer_that_is_not_a_plain_refusal_is_held(): void {
		$cases = array(
			'not found' => new \WP_Error( 'rest_plugin_not_found', 'No.', array( 'status' => 404 ) ),
			'no data'   => new \WP_Error( 'rest_odd', 'No.' ),
			'true'      => true,
		);
		foreach ( $cases as $name => $answer ) {
			$server = $this->server(
				array(
					'/wp/v2/things/(?P<id>[\d]+)' => array(
						array(
							'methods'             => array( 'POST' => true ),
							'permission_callback' => static function () use ( $answer ) {
								return $answer;
							},
						),
					),
				)
			);
			$this->assertTrue( RestGuard::permitted( $server, $this->request( 'POST', '/wp/v2/things/1' ), '/wp/v2/things/1', 'POST' ), $name );
		}

		$refused = $this->server(
			array(
				'/wp/v2/things/(?P<id>[\d]+)' => array(
					array(
						'methods'             => array( 'POST' => true ),
						'permission_callback' => static function () {
							return false;
						},
					),
				),
			)
		);
		$this->assertFalse( RestGuard::permitted( $refused, $this->request( 'POST', '/wp/v2/things/1' ), '/wp/v2/things/1', 'POST' ) );
	}
}
