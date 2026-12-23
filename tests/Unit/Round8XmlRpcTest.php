<?php
/**
 * XML-RPC sign-in with an application password.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Guards\XmlRpcGuard;
use AryanX\Axle\AgentApprovals\Presets;
use AryanX\Axle\AgentApprovals\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Mockery;

/**
 * Covers XmlRpcGuard.
 */
final class Round8XmlRpcTest extends AgentTestCase {

	private const ITEM = array(
		'uuid' => 'aaaa-1111',
		'name' => 'Helper',
	);

	/**
	 * Builds the guard.
	 *
	 * @param bool $xmlrpc Whether this is an XML-RPC request.
	 */
	private function guard( bool $xmlrpc = true ): XmlRpcGuard {
		return new XmlRpcGuard(
			$this->settings,
			$this->log,
			$this->context,
			static function () use ( $xmlrpc ) {
				return $xmlrpc;
			}
		);
	}

	/**
	 * Runs the check and says whether it added an error.
	 *
	 * @param XmlRpcGuard $guard Guard.
	 */
	private function refused( XmlRpcGuard $guard ): bool {
		$added = false;
		$error = Mockery::mock( 'WP_Error' );
		$error->shouldReceive( 'add' )->andReturnUsing(
			static function ( $code, $message ) use ( &$added ) {
				$added = XmlRpcGuard::CODE === $code && '' !== $message;
			}
		);
		$guard->check( $error, (object) array( 'ID' => 2 ), self::ITEM );

		return $added;
	}

	public function test_it_hooks_the_password_check_and_the_xmlrpc_message(): void {
		$guard = $this->guard();
		$guard->register();

		$this->assertNotFalse( has_action( 'wp_authenticate_application_password_errors', array( $guard, 'check' ) ) );
		$this->assertNotFalse( has_filter( 'xmlrpc_login_error', array( $guard, 'login_error' ) ) );
	}

	/**
	 * Rows written to the log.
	 */
	private function logged(): array {
		return $this->wpdb->rows( 'log' );
	}

	public function test_a_password_without_rules_is_refused_by_default(): void {
		Actions\expectDone( 'axle_agent_approvals_xmlrpc_refused' )->once();

		$this->assertTrue( $this->refused( $this->guard() ) );
	}

	public function test_the_setting_lets_a_password_without_rules_in(): void {
		$this->settings->add_rule(
			array(
				'scope'   => 'agent',
				'subject' => 'bbbb-2222',
				'pattern' => '*',
				'action'  => Settings::DENY,
			)
		);
		$this->settings->add_rule(
			array(
				'scope'   => 'agent',
				'subject' => 'aaaa-1111',
				'pattern' => '*',
				'action'  => Settings::ALLOW,
			)
		);
		$this->settings->update( array( 'allow_xmlrpc' => true ) );

		$this->assertFalse( $this->refused( $this->guard() ) );
		$this->assertSame( array(), $this->logged() );
	}

	public function test_a_password_with_a_preset_is_refused_whatever_the_setting(): void {
		Actions\expectDone( 'axle_agent_approvals_xmlrpc_refused' )->times( 3 );
		$this->settings->update( array( 'allow_xmlrpc' => true ) );

		foreach ( array( 'reader', 'drafts', 'shop' ) as $preset ) {
			$this->settings->save_rules( array() );
			( new Presets( $this->settings ) )->apply( 'aaaa-1111', $preset );
			$this->assertTrue( $this->refused( $this->guard() ), $preset );
		}
	}

	public function test_other_requests_are_left_alone(): void {
		( new Presets( $this->settings ) )->apply( 'aaaa-1111', 'reader' );

		$this->assertFalse( $this->refused( $this->guard( false ) ) );
		$this->assertSame( array(), $this->logged() );
	}

	public function test_the_filter_can_allow_a_scoped_password(): void {
		( new Presets( $this->settings ) )->apply( 'aaaa-1111', 'reader' );
		Filters\expectApplied( 'axle_agent_approvals_allow_xmlrpc' )->once()->with( false, self::ITEM, Mockery::any() )->andReturn( true );

		$this->assertFalse( $this->refused( $this->guard() ) );
	}

	public function test_the_filter_can_refuse_what_the_setting_allows(): void {
		$this->settings->update( array( 'allow_xmlrpc' => true ) );
		Filters\expectApplied( 'axle_agent_approvals_allow_xmlrpc' )->once()->with( true, self::ITEM, Mockery::any() )->andReturn( false );

		$this->assertTrue( $this->refused( $this->guard() ) );
	}

	public function test_a_refusal_is_logged_once_however_often_it_repeats(): void {
		for ( $i = 0; $i < 20; $i++ ) {
			$this->refused( $this->guard() );
		}

		$rows = $this->logged();
		$this->assertCount( 1, $rows );
		$row = (array) reset( $rows );
		$this->assertSame( 'app:aaaa-1111', $row['identity'] );
		$this->assertSame( 'Helper', $row['agent'] );
		$this->assertSame( 2, (int) $row['user_id'] );
		$this->assertSame( 'denied', $row['decision'] );
		$this->assertSame( 'xmlrpc_off', $row['reason'] );
		$this->assertNull( $row['input'] );
	}

	public function test_the_message_and_the_log_interval_can_be_filtered(): void {
		Filters\expectApplied( 'axle_agent_approvals_xmlrpc_message' )->once()->with( Mockery::type( 'string' ), self::ITEM, false )->andReturn( '' );
		Filters\expectApplied( 'axle_agent_approvals_xmlrpc_log_interval' )->once()->with( HOUR_IN_SECONDS )->andReturn( 0 );

		$this->assertTrue( $this->refused( $this->guard() ), 'An empty message keeps the default.' );
	}

	public function test_a_refused_sign_in_is_not_replayed_by_the_simulator(): void {
		$this->refused( $this->guard() );

		$this->log->replay_rows( 0, 10 );
		$this->assertStringContainsString( "source <> 'xmlrpc'", (string) end( $this->wpdb->queries ) );
	}

	public function test_the_setting_is_off_on_new_and_old_installs(): void {
		$this->assertFalse( Settings::defaults()['allow_xmlrpc'] );
		$this->assertFalse( Settings::sanitize( array( 'rate_limit' => 5 ) )['allow_xmlrpc'] );
		$this->assertTrue( Settings::sanitize( array( 'allow_xmlrpc' => '1' ) )['allow_xmlrpc'] );
	}

	public function test_the_client_is_told_why(): void {
		$ours = new \WP_Error( XmlRpcGuard::CODE, 'Why it was refused.' );

		$this->assertSame( 'Why it was refused.', $this->guard()->login_error( new \IXR_Error( 403, 'Incorrect username or password.' ), $ours )->message );

		$other = new \IXR_Error( 403, 'Incorrect username or password.' );
		$this->assertSame( $other, $this->guard()->login_error( $other, new \WP_Error( 'incorrect_password', 'x' ) ) );
	}
}
