<?php
/**
 * Tests that a command asked for json prints nothing a script cannot read.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Cli\Command;
use AryanX\Axle\AgentApprovals\Editor;
use AryanX\Axle\AgentApprovals\Evidence;
use AryanX\Axle\AgentApprovals\PostIndex;
use AryanX\Axle\AgentApprovals\Simulator;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wp-cli.php';

/**
 * Covers settings, notify-user and post-changes.
 */
final class Round8CliFormatTest extends AgentTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	private function cli(): Command {
		$editor = new Editor( new PostIndex( $this->settings ), $this->log, $this->requests, $this->approvals, $this->rollback, $this->classifier );

		return new Command( $this->settings, $this->log, $this->requests, $this->approvals, $this->rollback, new Simulator( $this->settings, $this->log ), new Evidence( $this->log, $this->requests ), $this->notifier, $editor );
	}

	public function test_saving_settings_adds_no_line_to_json(): void {
		$this->cli()->settings(
			array(),
			array(
				'rate-limit' => '5',
				'format'     => 'json',
			)
		);

		$this->assertSame( array(), \WP_CLI::$lines );
	}

	public function test_the_xmlrpc_setting_can_be_switched(): void {
		$this->cli()->settings( array(), array( 'allow-xmlrpc' => 'on' ) );
		$this->assertTrue( $this->settings->get( 'allow_xmlrpc' ) );

		$this->cli()->settings( array(), array( 'allow-xmlrpc' => 'off' ) );
		$this->assertFalse( $this->settings->get( 'allow_xmlrpc' ) );
	}

	public function test_saving_a_persons_notifications_adds_no_line_to_json(): void {
		Functions\when( 'get_user_by' )->justReturn(
			(object) array(
				'ID'         => 1,
				'user_login' => 'admin',
			)
		);

		$this->cli()->notify_user(
			array( '1' ),
			array(
				'email'  => 'off',
				'format' => 'json',
			)
		);

		$this->assertSame( array(), \WP_CLI::$lines );
	}

	public function test_a_post_no_agent_changed_is_null_in_json(): void {
		Functions\when( 'get_post' )->justReturn(
			(object) array(
				'ID'        => 5,
				'post_type' => 'post',
			)
		);

		$this->cli()->post_changes( array( '5' ), array( 'format' => 'json' ) );

		$this->assertSame( array( 'null' ), \WP_CLI::$lines );
	}
}
