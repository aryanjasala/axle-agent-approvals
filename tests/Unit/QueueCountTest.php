<?php
/**
 * Tests for the waiting count behind the toolbar, menu and tab title.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Review;
use Brain\Monkey\Functions;

/**
 * Tests for the waiting count behind the toolbar, menu and tab title.
 */
final class QueueCountTest extends AgentTestCase {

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
}
