<?php
/**
 * Tests for the file changes a rehearsal refuses and lists.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Rehearsal;
use Brain\Monkey\Functions;

/**
 * File changes made through WordPress are refused during a rehearsal and reported.
 */
final class Round8RehearsalFilesTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_cache_flush' )->justReturn( true );
		$this->wpdb->returns['get_var'] = array( '0' );
	}

	public function test_the_call_cannot_write_through_wordpress_and_the_report_lists_what_it_tried(): void {
		global $wp_filesystem;
		$wp_filesystem = 'the real one';

		$target     = sys_get_temp_dir() . '/agg-round8-' . bin2hex( random_bytes( 4 ) );
		$rehearsal  = new Rehearsal( $this->requests, $this->approvals );
		$written    = null;
		$uploaded   = null;
		$ability    = new \Agg_Ability_Double();
		$ability->run = static function () use ( $rehearsal, $target, &$written, &$uploaded ) {
			global $wp_filesystem;
			$written  = $wp_filesystem->put_contents( $target, 'x' );
			$uploaded = $rehearsal->block_upload( array( 'name' => 'photo.jpg' ) );
			$rehearsal->block_delete( ABSPATH . 'wp-content/uploads/old.txt' );

			return array( 'ok' => true );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $this->request_row();

		$report = $rehearsal->run( 7, 1 );

		$this->assertFalse( $written );
		$this->assertFileDoesNotExist( $target );
		$this->assertNotEmpty( $uploaded['error'] );
		$this->assertSame(
			array(
				array(
					'action' => 'write',
					'path'   => $target,
				),
				array(
					'action' => 'upload',
					'path'   => 'photo.jpg',
				),
				array(
					'action' => 'delete',
					'path'   => 'wp-content/uploads/old.txt',
				),
			),
			$report['files']
		);
		$this->assertSame( 'the real one', $wp_filesystem, 'The filesystem is put back.' );
		$this->assertStringContainsString( 'plain PHP', implode( ' ', $report['notes'] ) );
		$wp_filesystem = null;
	}

	public function test_upload_bits_are_refused_with_a_message_core_returns(): void {
		$rehearsal = new Rehearsal( $this->requests, $this->approvals );

		$this->assertIsString( $rehearsal->block_upload_bits( array( 'name' => 'a.txt' ) ) );
		$this->assertSame( array(), $rehearsal->block_image_editors() );
	}
}
