<?php
/**
 * Tests for the number a new request is given.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * A held call is told the number of its own request.
 */
final class Round9RequestNumberTest extends AgentTestCase {

	public function test_saving_an_option_after_the_insert_does_not_change_the_number(): void {
		$wpdb = $this->wpdb;
		// The first write of an option is an insert of its own, which moves insert_id.
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( $wpdb ) {
				$this->options[ $name ] = $value;
				$wpdb->insert_id        = 160;
				return true;
			}
		);

		$id = $this->requests->create(
			array(
				'source' => 'rest',
				'target' => '/wp/v2/posts',
			)
		);

		$this->assertSame( 1, $id );
	}
}
