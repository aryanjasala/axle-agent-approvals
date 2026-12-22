<?php
/**
 * Tests for reading a long session in pages.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use Brain\Monkey\Filters;

/**
 * Covers Log::session_rows() paging and Log::was_truncated().
 */
final class LogPagingTest extends AgentTestCase {

	/**
	 * Rows with consecutive IDs.
	 *
	 * @param int $from First ID.
	 * @param int $to   Last ID.
	 * @return array[]
	 */
	private function rows( int $from, int $to ): array {
		$rows = array();
		for ( $i = $from; $i <= $to; $i++ ) {
			$rows[] = array( 'id' => $i );
		}

		return $rows;
	}

	public function test_a_long_session_is_read_in_pages_and_not_flagged(): void {
		$this->wpdb->returns['get_results'] = array( $this->rows( 1, 5000 ), $this->rows( 5001, 10000 ), $this->rows( 10001, 10001 ) );

		$rows = $this->log->session_rows( 's1' );

		$this->assertCount( 10001, $rows );
		$this->assertFalse( $this->log->was_truncated() );
		$this->assertCount( 3, $this->wpdb->queries );
	}

	public function test_a_session_longer_than_the_limit_is_cut_and_flagged(): void {
		Filters\expectApplied( 'axle_agent_approvals_rollback_limit' )->andReturn( 100 );
		$this->wpdb->returns['get_results'] = array( $this->rows( 1, 5000 ) );

		$this->assertCount( 100, $this->log->session_rows( 's1' ) );
		$this->assertTrue( $this->log->was_truncated() );
	}

	public function test_a_short_session_is_whole(): void {
		$this->wpdb->returns['get_results'] = array( $this->rows( 1, 3 ) );

		$this->assertCount( 3, $this->log->session_rows( 's1' ) );
		$this->assertFalse( $this->log->was_truncated() );
	}

	public function test_an_identity_is_paged_the_same_way(): void {
		$this->wpdb->returns['get_results'] = array( $this->rows( 1, 5000 ), $this->rows( 5001, 5002 ) );

		$this->assertCount( 5002, $this->log->identity_rows( 'app:aaaa', 0 ) );
		$this->assertFalse( $this->log->was_truncated() );
	}
}
