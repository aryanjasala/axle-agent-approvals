<?php
/**
 * Tests for counting held requests whose input can no longer be opened.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Vault;
use Brain\Monkey\Functions;

/**
 * Covers Requests::unreadable_pending().
 */
final class UnreadableHeldTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'before' );
	}

	public function test_only_requests_sealed_with_an_old_key_are_counted(): void {
		$old = Vault::seal( '{"a":1}' );
		Functions\when( 'wp_salt' )->justReturn( 'after' );
		$new = Vault::seal( '{"a":2}' );

		$this->wpdb->returns['get_results'][] = array(
			array(
				'id'    => 1,
				'input' => $old,
			),
			array(
				'id'    => 2,
				'input' => $new,
			),
		);

		$this->assertSame( 1, $this->requests->unreadable_pending() );
	}

	public function test_nothing_is_counted_when_no_sealed_request_waits(): void {
		$this->wpdb->returns['get_results'][] = array();

		$this->assertSame( 0, $this->requests->unreadable_pending() );
	}
}
