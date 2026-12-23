<?php
/**
 * XML-RPC sign-in with an application password that has rules of its own.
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

	public function test_a_password_with_a_preset_is_refused(): void {
		Actions\expectDone( 'axle_agent_approvals_xmlrpc_refused' )->times( 3 );

		foreach ( array( 'reader', 'drafts', 'shop' ) as $preset ) {
			$this->settings->save_rules( array() );
			( new Presets( $this->settings ) )->apply( 'aaaa-1111', $preset );
			$this->assertTrue( $this->refused( $this->guard() ), $preset );
		}
	}

	public function test_a_password_without_rules_keeps_working(): void {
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

		$this->assertFalse( $this->refused( $this->guard() ) );
	}

	public function test_other_requests_are_left_alone(): void {
		( new Presets( $this->settings ) )->apply( 'aaaa-1111', 'reader' );

		$this->assertFalse( $this->refused( $this->guard( false ) ) );
	}

	public function test_the_filter_can_allow_it(): void {
		( new Presets( $this->settings ) )->apply( 'aaaa-1111', 'reader' );
		Filters\expectApplied( 'axle_agent_approvals_allow_xmlrpc' )->once()->andReturn( true );

		$this->assertFalse( $this->refused( $this->guard() ) );
	}

	public function test_the_client_is_told_why(): void {
		$ours = new \WP_Error( XmlRpcGuard::CODE, 'Why it was refused.' );

		$this->assertSame( 'Why it was refused.', $this->guard()->login_error( new \IXR_Error( 403, 'Incorrect username or password.' ), $ours )->message );

		$other = new \IXR_Error( 403, 'Incorrect username or password.' );
		$this->assertSame( $other, $this->guard()->login_error( $other, new \WP_Error( 'incorrect_password', 'x' ) ) );
	}
}
