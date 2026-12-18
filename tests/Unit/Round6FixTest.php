<?php
/**
 * Tests for the round 6 fixes: default holds, unlabelled abilities, the queue
 * count, the permission check before a hold, honest rollback, uploads, clean-up,
 * the rate limit burst and sealed input.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Policy;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Review;
use AryanX\Axle\AgentApprovals\Schema;
use AryanX\Axle\AgentApprovals\Settings;
use AryanX\Axle\AgentApprovals\Vault;
use Brain\Monkey\Functions;

/**
 * Covers the round 6 fixes.
 */
final class Round6FixTest extends AgentTestCase {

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
			public function __construct( private $m, private $r, private $f ) {} // phpcs:ignore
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

	private function agent(): array {
		return array(
			'key'     => 'app:aaaa-1111',
			'user_id' => 2,
		);
	}

	private function call( string $target, string $method, string $kind ): array {
		return array(
			'source' => 'rest',
			'target' => $target,
			'method' => $method,
			'kind'   => $kind,
			'input'  => array(),
		);
	}

	public function test_a_new_site_starts_with_rules_that_hold_the_dangerous_routes(): void {
		Schema::seed_starter_rules();

		$rules = $this->options[ Settings::RULES_OPTION ];
		$this->assertNotEmpty( $rules );
		$this->assertSame( '1', $this->options[ Schema::STARTER_OPTION ] );

		$policy = array(
			'rules'      => $rules,
			'defaults'   => Settings::defaults()['defaults'],
			'rate_limit' => 0,
		);
		$state  = array(
			'paused' => false,
			'recent' => 0,
		);
		$held   = array(
			array( '/wp/v2/plugins', 'POST' ),
			array( '/wp/v2/plugins/akismet/akismet', 'PUT' ),
			array( '/wp/v2/users', 'POST' ),
			array( '/wp/v2/users/me', 'POST' ),
			array( '/wp/v2/users/me/application-passwords', 'POST' ),
			array( '/wp/v2/themes/twentytwentyfive', 'PUT' ),
			array( '/wp/v2/settings', 'POST' ),
		);
		foreach ( $held as list( $route, $method ) ) {
			$decision = Policy::resolve( $this->call( $route, $method, 'write' ), $this->agent(), $policy, $state );
			$this->assertSame( Settings::REQUIRE_APPROVAL, $decision['action'], $method . ' ' . $route );
		}

		$let_through = array(
			array( '/wp/v2/posts/5', 'POST' ),
			array( '/wp/v2/plugins', 'GET' ),
			array( '/wp/v2/users', 'GET' ),
			array( '/wp/v2/settings', 'GET' ),
		);
		foreach ( $let_through as list( $route, $method ) ) {
			$kind     = 'GET' === $method ? 'readonly' : 'write';
			$decision = Policy::resolve( $this->call( $route, $method, $kind ), $this->agent(), $policy, $state );
			$this->assertSame( Settings::ALLOW, $decision['action'], $method . ' ' . $route );
		}
	}

	public function test_a_site_with_its_own_rules_keeps_them_and_gets_no_starter_rules(): void {
		$own = array(
			array(
				'id'      => 'abc',
				'scope'   => 'default',
				'subject' => '',
				'pattern' => 'DELETE /wp/v2/posts/*',
				'action'  => 'deny',
			),
		);
		$this->options[ Settings::RULES_OPTION ] = $own;

		Schema::seed_starter_rules();

		$this->assertSame( $own, $this->options[ Settings::RULES_OPTION ] );
		$this->assertSame( '1', $this->options[ Schema::STARTER_OPTION ], 'Marked done, so it never asks again.' );
	}

	public function test_starter_rules_are_added_once_and_removing_them_sticks(): void {
		Schema::seed_starter_rules();
		$this->options[ Settings::RULES_OPTION ] = array();

		Schema::seed_starter_rules();

		$this->assertSame( array(), $this->options[ Settings::RULES_OPTION ] );
	}

	public function test_the_starter_rules_filter_can_start_a_site_with_none(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_starter_rules' )->once()->andReturn( array() );

		Schema::seed_starter_rules();

		$this->assertArrayNotHasKey( Settings::RULES_OPTION, $this->options );
	}

	public function test_an_unlabelled_ability_is_held_by_default(): void {
		$call     = array(
			'source' => 'ability',
			'target' => 'shop/delete-everything',
			'method' => '',
			'kind'   => 'unknown',
			'input'  => array(),
		);
		$decision = $this->policy->decide( $call, $this->agent() + array( 'label' => 'Helper', 'via' => 'app-password', 'session' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( Settings::REQUIRE_APPROVAL, $decision['action'] );
		$this->assertSame( 'default', $decision['reason'] );
	}

	public function test_a_call_the_route_would_refuse_is_not_queued(): void {
		$this->as_app_password();
		$server = $this->server(
			array(
				'/wp/v2/users/(?P<id>[\d]+)' => array(
					array(
						'methods'             => array( 'DELETE' => true ),
						'permission_callback' => static function () {
							return new \WP_Error( 'rest_cannot_delete', 'No.' );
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

	public function test_an_upload_is_refused_with_a_clear_message_instead_of_held(): void {
		$this->as_app_password();
		$this->options[ Settings::OPTION ] = array( 'rate_limit' => 0, 'email' => false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->options[ Settings::RULES_OPTION ] = array(
			array(
				'scope'   => 'default',
				'pattern' => 'POST /wp/v2/media',
				'action'  => 'require_approval',
			),
		);
		$server = $this->server(
			array(
				'/wp/v2/media' => array(
					array(
						'methods'             => array( 'POST' => true ),
						'permission_callback' => static function () {
							return true;
						},
					),
				),
			)
		);
		$guard  = new RestGuard( $this->gate );

		$result = $guard->guard( null, $server, $this->request( 'POST', '/wp/v2/media', array( 'file' => array( 'name' => 'a.png' ) ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_agent_approvals_upload_not_held', $result->get_error_code() );
		$this->assertSame( array(), $this->wpdb->rows( 'requests' ) );
		$this->assertSame( 'refused', $this->wpdb->rows( 'log' )[0]['decision'] );
	}

	public function test_the_queue_count_reads_only_the_columns_the_check_needs(): void {
		$this->wpdb->returns['get_results'][] = array();

		$this->requests->pending_count_for( 1 );

		$sql = end( $this->wpdb->queries );
		$this->assertStringContainsString( 'object_type', $sql );
		$this->assertStringNotContainsString( 'dry_run', $sql );
		$this->assertStringNotContainsString( 'SELECT *', $sql );
	}

	public function test_without_a_persistent_cache_the_count_is_kept_between_requests(): void {
		$this->wpdb->returns['get_results'][] = array( $this->request_row( array( 'source' => 'rest', 'target' => '/wp/v2/posts', 'object_type' => '', 'object_id' => 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 1, $this->requests->pending_count_for( 1 ) );
		$queries = count( $this->wpdb->queries );

		// A new page load: the per-request cache is gone, the transient is not.
		$this->cache = array();
		$this->assertSame( 1, $this->requests->pending_count_for( 1 ) );
		$this->assertCount( $queries, $this->wpdb->queries, 'The second page load did not touch the table.' );
	}

	public function test_a_change_to_the_queue_drops_the_kept_count(): void {
		$this->wpdb->returns['get_results'][] = array( $this->request_row( array( 'source' => 'rest', 'target' => '/wp/v2/posts' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->requests->pending_count_for( 1 );

		Requests::flush();
		$this->cache                          = array();
		$this->wpdb->returns['get_results'][] = array();

		$this->assertSame( 0, $this->requests->pending_count_for( 1 ) );
	}

	public function test_the_route_permission_check_runs_once_per_request_for_a_long_queue(): void {
		$calls  = 0;
		$server = $this->server(
			array(
				'/shop/v1/orders/(?P<id>[\d]+)' => array(
					array(
						'methods'             => array( 'POST' => true ),
						'permission_callback' => static function () use ( &$calls ) {
							++$calls;
							return true;
						},
					),
				),
			)
		);
		Functions\when( 'rest_get_server' )->justReturn( $server );
		$row = $this->request_row( array( 'source' => 'rest', 'target' => '/shop/v1/orders/4', 'method' => 'POST' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertTrue( Review::can( $row, 1 ) );
		$this->assertTrue( Review::can( $row, 1 ) );
		$this->assertTrue( Review::can( $row, 1 ) );

		$this->assertSame( 1, $calls );
	}

	public function test_held_input_is_sealed_in_the_table_and_opened_on_read(): void {
		Functions\when( 'wp_salt' )->justReturn( 'salt-for-the-test' );

		$id = $this->requests->create(
			array(
				'identity' => 'app:aaaa-1111',
				'source'   => 'rest',
				'target'   => '/wp/v2/settings',
				'method'   => 'POST',
				'kind'     => 'write',
				'input'    => '{"body":{"api_key":"hunter2"}}',
			)
		);

		$stored = $this->wpdb->rows( 'requests' )[0]['input'];
		$this->assertStringStartsWith( 'aa1:', $stored );
		$this->assertStringNotContainsString( 'hunter2', $stored );

		$this->wpdb->returns['get_row'][] = $this->wpdb->rows( 'requests' )[0];
		$row                              = $this->requests->get( $id );
		$this->assertSame( '{"body":{"api_key":"hunter2"}}', $row['input'] );
	}

	public function test_sealed_input_stays_unreadable_after_the_salt_changes(): void {
		Functions\when( 'wp_salt' )->justReturn( 'one' );
		$sealed = Vault::seal( '{"a":1}' );
		$this->assertSame( '{"a":1}', Vault::open( $sealed ) );

		Functions\when( 'wp_salt' )->justReturn( 'two' );
		$this->assertSame( '', Vault::open( $sealed ) );
		$this->assertSame( 'plain text', Vault::open( 'plain text' ), 'Redacted input of decided requests is stored as it is.' );
	}

	public function test_the_log_purge_runs_until_a_pass_comes_up_short(): void {
		$this->wpdb->returns['query'] = array( 1000, 1000, 400 );

		$this->assertSame( 2400, $this->log->purge( 30 ) );
		$this->assertCount( 3, $this->wpdb->queries );
	}

	public function test_the_requests_purge_runs_until_a_pass_comes_up_short(): void {
		$this->wpdb->returns['query'] = array( 1000, 12 );

		$this->assertSame( 1012, $this->requests->purge( 30 ) );
	}

	public function test_a_long_session_is_read_in_pages_and_a_too_long_one_is_flagged(): void {
		$page  = array();
		$other = array();
		for ( $i = 1; $i <= 5000; $i++ ) {
			$page[]  = array( 'id' => $i );
			$other[] = array( 'id' => 5000 + $i );
		}
		$this->wpdb->returns['get_results'] = array( $page, $other, array( array( 'id' => 10001 ) ) );

		$rows = $this->log->session_rows( 's1' );

		$this->assertCount( 10001, $rows );
		$this->assertFalse( $this->log->was_truncated() );

		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_rollback_limit' )->andReturn( 100 );
		$this->wpdb->returns['get_results'] = array( $page );
		$this->assertCount( 100, $this->log->session_rows( 's1' ) );
		$this->assertTrue( $this->log->was_truncated() );
	}

	public function test_parallel_calls_count_before_any_of_them_is_logged(): void {
		$this->assertSame( 0, $this->log->burst( 'app:x' ) );
		$this->log->burst( 'app:x', true );
		$this->log->burst( 'app:x', true );

		$this->assertSame( 2, $this->log->burst( 'app:x' ) );
		$this->assertSame( 0, $this->log->burst( 'app:y' ), 'Counted per agent.' );
	}

	public function test_the_third_parallel_call_is_refused_at_a_limit_of_two(): void {
		$this->as_app_password();
		$this->options[ Settings::OPTION ] = array( 'rate_limit' => 2, 'email' => false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$call     = $this->call( '/wp/v2/posts/5', 'POST', 'write' );
		$identity = $this->agent() + array( 'label' => 'Helper', 'via' => 'app-password', 'session' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// The log stays empty: none of the earlier calls has finished.
		$this->assertSame( Settings::ALLOW, $this->policy->decide( $call, $identity )['action'] );
		$this->assertSame( Settings::ALLOW, $this->policy->decide( $call, $identity )['action'] );
		$this->assertSame( 'rate_limit', $this->policy->decide( $call, $identity )['reason'] );
	}

	public function test_a_post_a_person_saved_after_the_agent_is_left_alone_unless_ticked(): void {
		$saved = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$edit  = gmdate( 'Y-m-d H:i:s', time() - 60 );
		$post  = (object) array(
			'ID'                => 5,
			'post_type'         => 'post',
			'post_title'        => 'Page',
			'post_status'       => 'publish',
			'post_modified_gmt' => $edit,
		);
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_the_title' )->justReturn( 'Page' );
		Functions\when( 'wp_get_post_revision' )->justReturn( (object) array( 'ID' => 41 ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'wp_revisions_enabled' )->justReturn( true );
		Functions\expect( 'wp_restore_post_revision' )->once()->with( 41 )->andReturn( 41 );
		Functions\expect( 'wp_save_post_revision' )->once()->with( 5 );
		$this->caps['edit_post'] = true;
		$rows                    = array(
			$this->log_row(
				array(
					'id'      => 3,
					'created' => $saved,
					'changes' => '[{"post_id":5,"action":"updated","revision_id":41,"status":"publish"}]',
				)
			),
		);

		$plan = $this->rollback->plan( $rows );

		$this->assertTrue( $plan['posts'][0]['edited'] );
		$this->assertStringContainsString( 'Custom fields', $plan['posts'][0]['note'] );

		$result = $this->rollback->run( $plan, 's1' );
		$this->assertSame( 1, $result['edited'] );
		$this->assertSame( 0, $result['restored'] );
		$this->assertSame( array(), $this->wpdb->queries, 'The session stays open: its rows are not marked rolled back.' );

		$result = $this->rollback->run( $plan, 's1', array( 5 ) );
		$this->assertSame( 1, $result['restored'] );
		$this->assertSame( 0, $result['edited'] );
	}
}
