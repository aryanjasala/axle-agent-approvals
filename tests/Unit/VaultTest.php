<?php
/**
 * Tests for sealing the input of held requests.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Vault;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Vault, and the sealing in Requests and Approvals.
 */
final class VaultTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'salt-for-the-test' );
	}

	public function test_held_input_is_sealed_in_the_table_and_opened_on_read(): void {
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
		$this->assertFalse( $row['input_unreadable'] );
	}

	public function test_sealed_input_stays_unreadable_after_the_salt_changes(): void {
		$sealed = Vault::seal( '{"a":1}' );
		$this->assertSame( '{"a":1}', Vault::open( $sealed ) );

		Functions\when( 'wp_salt' )->justReturn( 'two' );
		$this->assertSame( '', Vault::open( $sealed ) );
	}

	public function test_plain_text_passes_through(): void {
		$this->assertSame( 'plain text', Vault::open( 'plain text' ), 'Redacted input of decided requests is stored as it is.' );
		$this->assertSame( '', Vault::seal( '' ) );
		$this->assertFalse( Vault::is_sealed( 'plain text' ) );
	}

	public function test_the_key_filter_changes_the_seal(): void {
		$sealed = Vault::seal( 'secret' );

		Filters\expectApplied( 'axle_agent_approvals_input_key' )->once()->andReturn( 'another secret' );
		$this->assertSame( '', Vault::open( $sealed ) );
	}

	public function test_a_request_with_unreadable_input_is_flagged_and_stays_open(): void {
		$sealed = Vault::seal( '{"body":{"a":1}}' );
		Functions\when( 'wp_salt' )->justReturn( 'changed' );
		$this->wpdb->returns['get_row'][] = $this->request_row(
			array(
				'id'    => 7,
				'input' => $sealed,
			)
		);

		$row = $this->requests->get( 7 );

		$this->assertTrue( $row['input_unreadable'] );
		$this->assertSame( '', $row['input'] );
	}
}
