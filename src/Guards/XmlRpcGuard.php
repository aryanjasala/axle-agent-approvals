<?php
/**
 * Refuses XML-RPC sign-in with application passwords.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Guards;

use AryanX\Axle\AgentApprovals\Context;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * XML-RPC calls do not go through the policy, so they cannot be held, logged one
 * by one or paused. Application passwords are therefore refused at XML-RPC
 * sign-in. A setting lets passwords without rules of their own in again; one
 * with a preset, or with deny or approval rules, stays refused. Signing in with
 * the account password is not touched.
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
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * What this request knows, for the IP address.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings  Settings.
	 * @param Log           $log       The audit log.
	 * @param Context       $context   What this request knows.
	 * @param callable|null $is_xmlrpc Says whether this is an XML-RPC request. For tests.
	 */
	public function __construct( Settings $settings, Log $log, Context $context, ?callable $is_xmlrpc = null ) {
		$this->settings  = $settings;
		$this->log       = $log;
		$this->context   = $context;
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
	 * Adds an error when an application password signs in over XML-RPC.
	 *
	 * Core fires this only after the password matched.
	 *
	 * @param \WP_Error $error Errors so far. Any error refuses the sign-in.
	 * @param \WP_User  $user  The user.
	 * @param array     $item  The application password.
	 */
	public function check( $error, $user, $item ): void {
		if ( ! ( $this->is_xmlrpc )() ) {
			return;
		}

		$item   = (array) $item;
		$scoped = $this->is_scoped( (string) ( $item['uuid'] ?? '' ) );
		$allow  = ! $scoped && (bool) $this->settings->get( 'allow_xmlrpc' );

		/**
		 * Filters whether an application password may sign in over XML-RPC, where
		 * calls are not held, logged or paused and no rules are applied.
		 *
		 * @param bool     $allow Default true only when the setting allows it and
		 *                        the password has no preset, deny or approval rules.
		 * @param array    $item  The application password: uuid, name and more.
		 * @param \WP_User $user  The user.
		 */
		if ( apply_filters( 'axle_agent_approvals_allow_xmlrpc', $allow, $item, $user ) ) {
			return;
		}

		$error->add( self::CODE, self::message( $item, $scoped ) );
		$this->record( $item, $user, $scoped );

		/**
		 * Fires when an XML-RPC sign-in with an application password was refused.
		 *
		 * @param array    $item The application password: uuid, name and more.
		 * @param \WP_User $user The user.
		 */
		do_action( 'axle_agent_approvals_xmlrpc_refused', $item, $user );
	}

	/**
	 * What the XML-RPC client is told.
	 *
	 * @param array $item   The application password.
	 * @param bool  $scoped Whether it has rules of its own.
	 * @return string
	 */
	private static function message( array $item, bool $scoped ): string {
		$default = $scoped
			? __( 'This application password has rules that cannot be applied to XML-RPC, so it cannot sign in this way, whatever the XML-RPC setting says. Use the REST API.', 'axle-agent-approvals' )
			: __( 'Axle Agent Approvals refuses application passwords over XML-RPC, because it cannot hold, log or pause those calls. Use the REST API, or ask an administrator to allow XML-RPC under Tools > AI Agents > Policies.', 'axle-agent-approvals' );

		/**
		 * Filters what an XML-RPC client is told when its application password is refused.
		 *
		 * @param string $message Message. An empty value keeps the default.
		 * @param array  $item    The application password: uuid, name and more.
		 * @param bool   $scoped  Whether the password has rules of its own.
		 */
		$message = (string) apply_filters( 'axle_agent_approvals_xmlrpc_message', $default, $item, $scoped );

		return '' !== trim( $message ) ? $message : $default;
	}

	/**
	 * Puts a refused sign-in in the activity log, once per password and interval,
	 * so a client that keeps trying cannot fill the log.
	 *
	 * @param array    $item   The application password.
	 * @param \WP_User $user   The user.
	 * @param bool     $scoped Whether it has rules of its own.
	 */
	private function record( array $item, $user, bool $scoped ): void {
		$uuid = (string) ( $item['uuid'] ?? '' );
		$key  = 'axle_agent_approvals_xmlrpc_' . md5( $uuid );
		if ( get_transient( $key ) ) {
			return;
		}

		/**
		 * Filters how long one application password's refused XML-RPC sign-ins
		 * count as one log entry.
		 *
		 * @param int $seconds Default one hour. 60 to one day.
		 */
		$interval = max( MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, (int) apply_filters( 'axle_agent_approvals_xmlrpc_log_interval', HOUR_IN_SECONDS ) ) );
		set_transient( $key, 1, $interval );

		$this->log->add(
			array(
				'identity' => 'app:' . $uuid,
				'agent'    => (string) ( $item['name'] ?? '' ),
				'user_id'  => (int) $user->ID,
				'via'      => 'xml-rpc',
				'source'   => 'xmlrpc',
				'target'   => 'xmlrpc.php',
				'decision' => 'denied',
				'reason'   => $scoped ? 'xmlrpc_rules' : 'xmlrpc_off',
				'result'   => self::CODE,
				'ip'       => $this->context->ip(),
			)
		);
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
