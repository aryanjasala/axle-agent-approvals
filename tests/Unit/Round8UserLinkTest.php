<?php
/**
 * Tests the link a held user write gives the approver.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\DryRun;
use Brain\Monkey\Functions;

/**
 * Covers DryRun::preview() for an agent writing to its own account.
 */
final class Round8UserLinkTest extends AgentTestCase {

	public function test_a_write_to_the_agents_own_account_links_to_that_account(): void {
		$this->user_id = 2;
		// As core does: the person asking gets profile.php for their own account.
		Functions\when( 'get_edit_user_link' )->alias(
			function ( $id ) {
				return 'https://example.com/wp-admin/' . ( (int) $id === $this->user_id ? 'profile.php' : 'user-edit.php?user_id=' . (int) $id );
			}
		);

		$preview = ( new DryRun() )->preview(
			array(
				'source' => 'rest',
				'target' => '/wp/v2/users/me',
				'method' => 'DELETE',
				'kind'   => 'write',
				'input'  => array(
					'query' => array(),
					'body'  => array(),
				),
			)
		);

		$this->assertSame( 'https://example.com/wp-admin/user-edit.php?user_id=2', $preview['object']['url'] );
	}
}
