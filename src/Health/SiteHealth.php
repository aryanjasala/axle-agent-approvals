<?php
/**
 * Site Health check.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Health;

use AryanX\Axle\AgentApprovals\Admin\Page;
use AryanX\Axle\AgentApprovals\Capability;
use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Notifier;
use AryanX\Axle\AgentApprovals\Webhook;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Schema;
use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an Axle Agent Approvals test to Tools > Site Health.
 *
 * Critical when the tables are missing, since every agent call then goes
 * unrecorded, and when no role has the approver capability. Recommended when
 * no user can approve held calls, when calls have waited over an hour, or when
 * agent writes are paused, or application passwords may use XML-RPC.
 */
final class SiteHealth implements Service {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Agent connections and their coverage.
	 *
	 * @var Connections|null
	 */
	private ?Connections $connections;

	/**
	 * Sets up the check.
	 *
	 * @param Settings         $settings    Settings.
	 * @param Requests         $requests    The approval queue.
	 * @param Connections|null $connections Agent connections and their coverage.
	 */
	public function __construct( Settings $settings, Requests $requests, ?Connections $connections = null ) {
		$this->settings    = $settings;
		$this->requests    = $requests;
		$this->connections = $connections;
	}

	/**
	 * Registers the test.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Adds the test to the direct tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_test( $tests ): array {
		$tests                                   = (array) $tests;
		$tests['direct']['axle_agent_approvals'] = array(
			'label' => __( 'Axle Agent Approvals', 'axle-agent-approvals' ),
			'test'  => array( $this, 'run' ),
		);

		return $tests;
	}

	/**
	 * Runs the test.
	 *
	 * @return array Site Health result.
	 */
	public function run(): array {
		$actions = sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url( 'requests' ) ), esc_html__( 'Open Axle Agent Approvals', 'axle-agent-approvals' ) );

		if ( ! Schema::tables_exist() ) {
			return self::result( 'critical', __( 'Agent calls are not being recorded', 'axle-agent-approvals' ), __( 'The Axle Agent Approvals tables are missing, so agent calls cannot be logged or held for approval. Deactivate and activate the plugin to create them.', 'axle-agent-approvals' ), $actions );
		}

		if ( ! Capability::granted() ) {
			return self::result(
				'critical',
				__( 'No role can approve agent calls', 'axle-agent-approvals' ),
				sprintf(
					/* translators: 1: capability name, 2: fallback capability name. */
					__( 'No role has the %1$s capability any more, for example because a role clean-up removed it. Until a role has it again, anyone with the %2$s capability approves held agent calls. Give it back from the notice on Tools > AI Agents or with wp axle-agent-approvals restore-capability.', 'axle-agent-approvals' ),
					Notifier::capability(),
					Capability::fallback()
				),
				$actions
			);
		}

		$approvers = get_users(
			array(
				'capability' => Notifier::capability(),
				'fields'     => 'ID',
				'number'     => 1,
			)
		);
		if ( ! $approvers ) {
			return self::result(
				'recommended',
				__( 'Nobody can approve agent calls', 'axle-agent-approvals' ),
				/* translators: %s: capability name. */
				sprintf( __( 'No user has the capability to approve held agent calls, so they wait until they expire. Give a user a role with the %s capability.', 'axle-agent-approvals' ), Notifier::capability() ),
				$actions
			);
		}

		$unreadable = $this->requests->unreadable_pending();
		if ( $unreadable > 0 ) {
			return self::result(
				'recommended',
				__( 'Some held agent calls can no longer be approved', 'axle-agent-approvals' ),
				sprintf(
					/* translators: %d: number of requests. */
					_n( '%d held agent call was sealed with site keys that have changed since, so what the agent sent cannot be read and it cannot be approved. Reject it, and the agent can try again.', '%d held agent calls were sealed with site keys that have changed since, so what the agents sent cannot be read and they cannot be approved. Reject them, and the agents can try again.', $unreadable, 'axle-agent-approvals' ),
					$unreadable
				),
				$actions
			);
		}

		$oldest = $this->requests->oldest_pending();
		if ( $oldest && time() - $oldest > HOUR_IN_SECONDS ) {
			return self::result(
				'recommended',
				__( 'Agent calls are waiting for approval', 'axle-agent-approvals' ),
				/* translators: %s: time span. */
				sprintf( __( 'An agent call has waited %s for someone to approve or reject it. Agents keep waiting until it is decided or expires.', 'axle-agent-approvals' ), human_time_diff( $oldest, time() ) ),
				$actions
			);
		}

		$webhook = Webhook::status();
		if ( $webhook && ! $webhook['ok'] && '' !== (string) $this->settings->get( 'webhook_url' ) ) {
			return self::result(
				'recommended',
				__( 'The approval webhook is failing', 'axle-agent-approvals' ),
				sprintf(
					/* translators: %s: the reason, such as "The receiver answered HTTP 404." */
					__( 'The last message to the approval webhook was not delivered. %s Approvers still get email. Check the address on the Policies screen and send a test.', 'axle-agent-approvals' ),
					$webhook['message']
				),
				$actions
			);
		}

		if ( $this->settings->is_paused() ) {
			return self::result( 'recommended', __( 'Agent writes are paused', 'axle-agent-approvals' ), __( 'Agent writes through abilities and the REST API are refused until someone resumes them. Reading still works. A person can still approve a held call, and XML-RPC calls, if you allowed them, are not paused.', 'axle-agent-approvals' ), $actions );
		}

		if ( $this->settings->get( 'allow_xmlrpc' ) ) {
			return self::result( 'recommended', __( 'Application passwords can sign in over XML-RPC', 'axle-agent-approvals' ), __( 'Passwords without rules of their own can sign in over XML-RPC, where calls are not held, logged or paused. Turn the XML-RPC setting off on the Policies tab once no app needs it.', 'axle-agent-approvals' ), $actions );
		}

		$uncovered = $this->connections ? $this->connections->uncovered() : array();
		if ( $uncovered ) {
			$names = array();
			foreach ( $uncovered as $connection ) {
				/* translators: 1: connection name, 2: how much is covered, such as "Not covered". */
				$names[] = sprintf( __( '%1$s (%2$s)', 'axle-agent-approvals' ), $connection['label'], Connections::coverage_label( $connection['coverage'] ) );
			}

			return self::result(
				'recommended',
				__( 'Some agent connections are not covered', 'axle-agent-approvals' ),
				/* translators: %s: list of connections. */
				sprintf( __( 'Not every call through these is held or logged yet: %s. The Policies tab says why for each one.', 'axle-agent-approvals' ), implode( ', ', $names ) ),
				$actions
			);
		}

		return self::result( 'good', __( 'AI agents are governed', 'axle-agent-approvals' ), __( 'Agent calls are logged, and risky ones wait for approval.', 'axle-agent-approvals' ), $actions );
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Title.
	 * @param string $description Text.
	 * @param string $actions     HTML links.
	 * @return array
	 */
	private static function result( string $status, string $label, string $description, string $actions ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'axle-agent-approvals' ),
				'color' => 'critical' === $status ? 'red' : 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => 'axle_agent_approvals',
		);
	}
}
