<?php
/**
 * Tests that approve fails the command when the held call fails.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Cli\Command;
use AryanX\Axle\AgentApprovals\Evidence;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Simulator;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wp-cli.php';

/**
 * Covers the exit code of `approve`.
 */
final class Round8CliExitTest extends AgentTestCase {

	public function test_a_call_that_fails_after_approval_fails_the_command(): void {
		$ability      = new \Agg_Ability_Double();
		$ability->run = static function () {
			return new \WP_Error( 'nope', 'No.' );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $this->request_row();
		$this->wpdb->returns['get_row'][] = $this->request_row( array( 'status' => Requests::FAILED ) );

		$cli = new Command( $this->settings, $this->log, $this->requests, $this->approvals, $this->rollback, new Simulator( $this->settings, $this->log ), new Evidence( $this->log, $this->requests ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'the call failed' );

		$cli->approve( array( '7' ) );
	}
}
