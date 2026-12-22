<?php
/**
 * The hourly clean-up.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Expires requests that waited too long, and deletes log rows and decided
 * requests older than the retention period, 1000 at a time.
 */
final class Cleanup implements Service {

	public const BATCH = 1000;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Approvals, for expiring.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Sets up the clean-up.
	 *
	 * @param Settings  $settings  Settings.
	 * @param Log       $log       The audit log.
	 * @param Requests  $requests  The approval queue.
	 * @param Approvals $approvals Approvals, for expiring.
	 */
	public function __construct( Settings $settings, Log $log, Requests $requests, Approvals $approvals ) {
		$this->settings  = $settings;
		$this->log       = $log;
		$this->requests  = $requests;
		$this->approvals = $approvals;
	}

	/**
	 * Runs a delete again and again until a pass removes fewer rows than a full
	 * batch, or the time budget of the run ends.
	 *
	 * @param callable $pass Deletes up to BATCH rows and returns how many.
	 * @return int Rows deleted in all.
	 */
	public static function batches( callable $pass ): int {
		/**
		 * Filters the seconds one clean-up may spend deleting old rows. The next
		 * hourly run carries on where it stopped.
		 *
		 * @param int $seconds Default 20. 1 to 300.
		 */
		$budget = max( 1, min( 300, (int) apply_filters( 'axle_agent_approvals_cleanup_budget', 20 ) ) );
		$end    = microtime( true ) + $budget;
		$total  = 0;

		do {
			$done   = (int) $pass();
			$total += $done;
		} while ( $done >= self::BATCH && microtime( true ) < $end );

		return $total;
	}

	/**
	 * Hooks the schedule.
	 */
	public function register(): void {
		add_action( Schema::CRON_HOOK, array( $this, 'scheduled' ) );
	}

	/**
	 * Runs from the hourly schedule.
	 */
	public function scheduled(): void {
		$this->run();
	}

	/**
	 * Runs one clean-up.
	 *
	 * @return array{expired: int, log: int, requests: int}
	 */
	public function run(): array {
		$days   = $this->settings->retention_days();
		$result = array(
			'expired'  => $this->approvals->expire_overdue(),
			'log'      => $this->log->purge( $days ),
			'requests' => $this->requests->purge( $days ),
		);

		/**
		 * Fires after the clean-up ran.
		 *
		 * @param array $result expired (requests), log (rows deleted) and requests (rows deleted).
		 */
		do_action( 'axle_agent_approvals_cleaned_up', $result );

		return $result;
	}
}
