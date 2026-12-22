<?php
/**
 * Tests for counting calls when they are decided, so parallel calls see each other.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Settings;
use Brain\Monkey\Functions;

/**
 * Covers Log::burst() and its use in Policy::decide().
 */
final class RateLimitBurstTest extends AgentTestCase {

	/**
	 * A REST write call.
	 *
	 * @return array
	 */
	private function call(): array {
		return array(
			'source' => 'rest',
			'target' => '/wp/v2/posts/5',
			'method' => 'POST',
			'kind'   => 'write',
			'input'  => array(),
		);
	}

	/**
	 * An agent.
	 *
	 * @return array
	 */
	private function agent(): array {
		return array(
			'key'     => 'app:aaaa-1111',
			'user_id' => 2,
			'label'   => 'Helper',
			'via'     => 'app-password',
			'session' => '',
		);
	}

	public function test_calls_are_counted_per_agent_before_any_of_them_is_logged(): void {
		$this->assertSame( 0, $this->log->burst( 'app:x' ) );
		$this->log->burst( 'app:x', true );
		$this->log->burst( 'app:x', true );

		$this->assertSame( 2, $this->log->burst( 'app:x' ) );
		$this->assertSame( 0, $this->log->burst( 'app:y' ), 'Counted per agent.' );
	}

	public function test_with_a_persistent_object_cache_the_count_is_incremented_there(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value, $group = '' ) {
				if ( ! isset( $this->cache[ $group . ':' . $key ] ) ) {
					$this->cache[ $group . ':' . $key ] = $value;
				}
				return true;
			}
		);
		Functions\when( 'wp_cache_incr' )->alias(
			function ( $key, $offset = 1, $group = '' ) {
				$this->cache[ $group . ':' . $key ] = (int) ( $this->cache[ $group . ':' . $key ] ?? 0 ) + $offset;
				return $this->cache[ $group . ':' . $key ];
			}
		);

		$this->log->burst( 'app:x', true );
		$this->log->burst( 'app:x', true );

		$this->assertSame( 2, $this->log->burst( 'app:x' ) );
		$this->assertSame( array(), $this->transients, 'No transient is written when a cache holds the count.' );
	}

	public function test_the_third_parallel_call_is_refused_at_a_limit_of_two(): void {
		$this->options[ Settings::OPTION ] = array(
			'rate_limit' => 2,
			'email'      => false,
		);

		// The log stays empty: none of the earlier calls has finished.
		$this->assertSame( Settings::ALLOW, $this->policy->decide( $this->call(), $this->agent() )['action'] );
		$this->assertSame( Settings::ALLOW, $this->policy->decide( $this->call(), $this->agent() )['action'] );
		$this->assertSame( 'rate_limit', $this->policy->decide( $this->call(), $this->agent() )['reason'] );
	}

	public function test_a_refused_call_does_not_use_up_the_limit(): void {
		$this->options[ Settings::OPTION ] = array(
			'rate_limit' => 1,
			'email'      => false,
		);

		$this->policy->decide( $this->call(), $this->agent() );
		$this->policy->decide( $this->call(), $this->agent() );
		$this->policy->decide( $this->call(), $this->agent() );

		$this->assertSame( 1, $this->log->burst( 'app:aaaa-1111' ) );
	}

	public function test_no_limit_counts_nothing(): void {
		$this->options[ Settings::OPTION ] = array(
			'rate_limit' => 0,
			'email'      => false,
		);

		$this->policy->decide( $this->call(), $this->agent() );

		$this->assertSame( 0, $this->log->burst( 'app:aaaa-1111' ) );
	}
}
