<?php
/**
 * REST routes match in any letter case, as WordPress routes them.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Classifier;
use AryanX\Axle\AgentApprovals\DryRun;
use AryanX\Axle\AgentApprovals\Guards\RestGuard;
use AryanX\Axle\AgentApprovals\Rehearsal;
use AryanX\Axle\AgentApprovals\Review;
use Brain\Monkey\Functions;

/**
 * Covers every place that compares a REST route.
 */
final class Round8RouteCaseTest extends AgentTestCase {

	/**
	 * File changing calls, however the route is written.
	 */
	public function test_file_changes_are_not_rehearsed(): void {
		foreach ( array( '/WP/V2/Plugins', '/wp/v2/THEMES/twentytwentyfive', '/Wp/V2/Media/5' ) as $route ) {
			$this->assertNotSame(
				'',
				Rehearsal::unsafe_reason(
					array(
						'source' => 'rest',
						'target' => $route,
						'method' => 'DELETE',
					)
				),
				$route
			);
		}
	}

	/**
	 * The preview is built for the same routes.
	 */
	public function test_the_preview_covers_any_case(): void {
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );

		$preview = ( new DryRun() )->rest( 'POST', '/WP/V2/Plugins', array( 'body' => array( 'slug' => 'hello' ) ) );

		$this->assertStringContainsString( 'hello', (string) ( $preview['summary'] ?? '' ) );
	}

	/**
	 * An approver needs the same capabilities.
	 */
	public function test_the_approver_needs_the_same_capabilities(): void {
		$asked = array();
		Functions\when( 'user_can' )->alias(
			static function ( $user, $cap ) use ( &$asked ) {
				$asked[] = $cap;
				return false;
			}
		);
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );

		foreach ( array(
			'/WP/V2/Settings' => 'manage_options',
			'/WP/V2/Plugins'  => 'install_plugins',
			'/WP/V2/Themes'   => 'switch_themes',
			'/WP/V2/Users'    => 'create_users',
		) as $route => $cap ) {
			$asked = array();
			Review::reset();
			Review::can(
				$this->request_row(
					array(
						'source' => 'rest',
						'target' => $route,
						'method' => 'POST',
						'input'  => '{}',
					)
				),
				1
			);
			$this->assertContains( $cap, $asked, $route );
		}
	}

	/**
	 * A call under an agent route is an agent call.
	 */
	public function test_an_agent_route_is_recognised(): void {
		$routes = array_keys( Classifier::agent_routes() );

		$identity = $this->classifier->classify(
			array(
				'user_id' => 1,
				'route'   => strtoupper( $routes[0] ) . 'server',
				'method'  => 'POST',
			)
		);

		$this->assertSame( 'mcp', $identity['via'] ?? '' );
	}

	/**
	 * A refused ability run is logged under the ability's name.
	 */
	public function test_a_refused_ability_run_keeps_its_name(): void {
		$request = \Mockery::mock();
		$request->shouldReceive( 'get_route' )->andReturn( '/WP-Abilities/V1/Abilities/my/ability/Run' );
		$request->shouldReceive( 'get_query_params' )->andReturn( array() );
		$request->shouldReceive( 'get_json_params' )->andReturn( array() );
		$request->shouldReceive( 'get_body_params' )->andReturn( array() );
		$request->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$request->shouldReceive( 'get_param' )->andReturn( array() );

		$this->assertSame( 'my/ability', RestGuard::refused_call( $request )['target'] );
	}
}
