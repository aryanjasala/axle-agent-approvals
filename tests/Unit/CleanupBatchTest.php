<?php
/**
 * Tests for the log and request purges that run until nothing is left.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Cleanup;
use Brain\Monkey\Filters;

/**
 * Covers Cleanup::batches(), Log::purge() and Requests::purge().
 */
final class CleanupBatchTest extends AgentTestCase {

	public function test_the_log_purge_runs_until_a_pass_comes_up_short(): void {
		$this->wpdb->returns['query'] = array( 1000, 1000, 400 );

		$this->assertSame( 2400, $this->log->purge( 30 ) );
		$this->assertCount( 3, $this->wpdb->queries );
	}

	public function test_the_requests_purge_runs_until_a_pass_comes_up_short(): void {
		$this->wpdb->returns['query'] = array( 1000, 12 );

		$this->assertSame( 1012, $this->requests->purge( 30 ) );
	}

	public function test_a_short_first_pass_stops_at_once(): void {
		$calls = 0;
		$total = Cleanup::batches(
			static function () use ( &$calls ): int {
				++$calls;
				return 5;
			}
		);

		$this->assertSame( 5, $total );
		$this->assertSame( 1, $calls );
	}

	public function test_the_time_budget_ends_the_run_and_is_filterable(): void {
		Filters\expectApplied( 'axle_agent_approvals_cleanup_budget' )->once()->with( 20 )->andReturn( 0 );
		$calls = 0;
		$total = Cleanup::batches(
			static function () use ( &$calls ): int {
				++$calls;
				usleep( 1100000 );
				return Cleanup::BATCH;
			}
		);

		// The budget is clamped to one second, so a pass that takes longer ends the run.
		$this->assertSame( 1, $calls );
		$this->assertSame( Cleanup::BATCH, $total );
	}
}
