<?php
/**
 * Tests for leaving posts a person saved since the agent alone in a rollback.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Covers the edited-since check in Rollback::plan() and Rollback::run().
 */
final class RollbackEditedTest extends AgentTestCase {

	/**
	 * A post that a person saved a minute ago, and a session row from ten minutes ago.
	 *
	 * @param string $modified When the post was last saved, GMT.
	 * @return array[] Session rows.
	 */
	private function session( string $modified ): array {
		$post = (object) array(
			'ID'                => 5,
			'post_type'         => 'post',
			'post_title'        => 'Page',
			'post_status'       => 'publish',
			'post_modified_gmt' => $modified,
		);
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_the_title' )->justReturn( 'Page' );
		Functions\when( 'wp_get_post_revision' )->justReturn( (object) array( 'ID' => 41 ) );
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'wp_revisions_enabled' )->justReturn( true );
		$this->caps['edit_post'] = true;

		return array(
			$this->log_row(
				array(
					'id'      => 3,
					'created' => gmdate( 'Y-m-d H:i:s', time() - 600 ),
					'changes' => '[{"post_id":5,"action":"updated","revision_id":41,"status":"publish"}]',
				)
			),
		);
	}

	public function test_a_post_saved_after_the_agent_is_flagged_in_the_plan(): void {
		$plan = $this->rollback->plan( $this->session( gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );

		$this->assertTrue( $plan['posts'][0]['edited'] );
		$this->assertStringContainsString( 'left alone unless you tick it', $plan['posts'][0]['note'] );
	}

	public function test_a_post_not_saved_since_is_not_flagged(): void {
		$plan = $this->rollback->plan( $this->session( gmdate( 'Y-m-d H:i:s', time() - 600 ) ) );

		$this->assertFalse( $plan['posts'][0]['edited'] );
	}

	public function test_an_edited_post_is_left_alone_and_the_session_stays_open(): void {
		$plan = $this->rollback->plan( $this->session( gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
		Functions\expect( 'wp_restore_post_revision' )->never();

		$result = $this->rollback->run( $plan, 's1' );

		$this->assertSame( 1, $result['edited'] );
		$this->assertSame( 0, $result['restored'] );
		$this->assertSame( array(), $this->wpdb->queries, 'The rows are not marked rolled back.' );
	}

	public function test_a_ticked_edited_post_is_restored_and_their_version_is_kept_as_a_revision(): void {
		$plan = $this->rollback->plan( $this->session( gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
		Functions\expect( 'wp_save_post_revision' )->once()->with( 5 );
		Functions\expect( 'wp_restore_post_revision' )->once()->with( 41 )->andReturn( 41 );

		$result = $this->rollback->run( $plan, 's1', array( 5 ) );

		$this->assertSame( 1, $result['restored'] );
		$this->assertSame( 0, $result['edited'] );
	}
}
