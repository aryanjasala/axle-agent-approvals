<?php
/**
 * Refuses XML-RPC sign-in for application passwords that have rules of their own.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Guards;

use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * XML-RPC calls do not go through the policy, so a preset or deny rule cannot be
 * applied to them. An application password scoped with such rules is therefore
 * refused at sign-in. Passwords without rules of their own are left alone.
 */
final class XmlRpcGuard implements Service {

	public const CODE = 'axle_agent_approvals_xmlrpc_refused';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Says whether this is an XML-RPC request.
	 *
	 * @var callable
	 */
	private $is_xmlrpc;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings  Settings.
	 * @param callable|null $is_xmlrpc Says whether this is an XML-RPC request. For tests.
	 */
	public function __construct( Settings $settings, ?callable $is_xmlrpc = null ) {
		$this->settings  = $settings;
		$this->is_xmlrpc = $is_xmlrpc ?? static function (): bool {
			return defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
		};
	}

	/**
	 * Checks application passwords as they sign in, and words the XML-RPC error.
	 */
	public function register(): void {
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'check' ), 10, 3 );
		add_filter( 'xmlrpc_login_error', array( $this, 'login_error' ), 10, 2 );
	}

	/**
	 * Adds an error when a scoped application password signs in over XML-RPC.
	 *
	 * @param \WP_Error $error Errors so far. Any error refuses the sign-in.
	 * @param \WP_User  $user  The user.
	 * @param array     $item  The application password.
	 */
	public function check( $error, $user, $item ): void {
		$item = (array) $item;
		if ( ! ( $this->is_xmlrpc )() || ! $this->is_scoped( (string) ( $item['uuid'] ?? '' ) ) ) {
			return;
		}

		/**
		 * Filters whether an application password that has a preset or deny rules
		 * may sign in over XML-RPC. Its rules are not applied to XML-RPC calls.
		 *
		 * @param bool     $allow Default false.
		 * @param array    $item  The application password: uuid, name and more.
		 * @param \WP_User $user  The user.
		 */
		if ( apply_filters( 'axle_agent_approvals_allow_xmlrpc', false, $item, $user ) ) {
			return;
		}

		$error->add(
			self::CODE,
			__( 'This application password has rules that cannot be applied to XML-RPC, so it cannot sign in this way. Use the REST API, or a password without rules.', 'axle-agent-approvals' )
		);

		/**
		 * Fires when an XML-RPC sign-in with an application password was refused.
		 *
		 * @param array    $item The application password: uuid, name and more.
		 * @param \WP_User $user The user.
		 */
		do_action( 'axle_agent_approvals_xmlrpc_refused', $item, $user );
	}

	/**
	 * Tells the XML-RPC client why, in place of core's "Incorrect username or password".
	 *
	 * @param \IXR_Error $fault Fault core is about to send.
	 * @param \WP_Error  $error Why sign-in failed.
	 * @return \IXR_Error
	 */
	public function login_error( $fault, $error ) {
		if ( self::CODE !== $error->get_error_code() ) {
			return $fault;
		}

		return new \IXR_Error( 403, $error->get_error_message() );
	}

	/**
	 * Whether rules of this password's own refuse or hold anything.
	 *
	 * @param string $uuid Application password UUID.
	 * @return bool
	 */
	private function is_scoped( string $uuid ): bool {
		foreach ( $this->settings->all_rules() as $rule ) {
			if ( 'agent' === $rule['scope'] && ( $uuid === $rule['subject'] || 'app:' . $uuid === $rule['subject'] ) && Settings::ALLOW !== $rule['action'] ) {
				return true;
			}
		}

		return false;
	}
}
