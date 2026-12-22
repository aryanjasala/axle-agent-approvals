<?php
/**
 * Tests for the rules a new site starts with.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Policy;
use AryanX\Axle\AgentApprovals\Schema;
use AryanX\Axle\AgentApprovals\Settings;

/**
 * Tests for the rules a new site starts with.
 */
final class StarterRulesTest extends AgentTestCase {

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
}
