<?php
/**
 * Read-only abilities: what was decided about an agent's own held call, and
 * which agent connections are covered.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * A held call returns at once, so the agent has to ask later whether it ran,
 * was refused, or ran without some of its fields. Only the agent that made the
 * request can read its decision.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-agent-approvals';

	public const DECISION = 'axle-agent-approvals/get-decision';

	public const CONNECTIONS = 'axle-agent-approvals/list-connections';

	/**
	 * Agent connections and their coverage.
	 *
	 * @var Connections|null
	 */
	private ?Connections $connections;

	/**
	 * Stored requests.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Tells which agent is calling.
	 *
	 * @var Classifier
	 */
	private Classifier $classifier;

	/**
	 * Sets up the service.
	 *
	 * @param Requests         $requests   Stored requests.
	 * @param Classifier       $classifier  Tells which agent is calling.
	 * @param Connections|null $connections Agent connections and their coverage.
	 */
	public function __construct( Requests $requests, Classifier $classifier, ?Connections $connections = null ) {
		$this->requests    = $requests;
		$this->classifier  = $classifier;
		$this->connections = $connections;
	}

	/**
	 * Hooks into the Abilities API.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'ability' ) );
	}

	/**
	 * Registers the category.
	 */
	public function category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Axle Agent Approvals', 'axle-agent-approvals' ),
					'description' => __( 'What was decided about held agent calls.', 'axle-agent-approvals' ),
				)
			);
		}
	}

	/**
	 * Registers the ability.
	 */
	public function ability(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			self::DECISION,
			array(
				'label'               => __( 'Get the decision on a held call', 'axle-agent-approvals' ),
				'description'         => __( 'Says whether a person approved or rejected a call of yours that was held, the reason, and which input fields were left out.', 'axle-agent-approvals' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'request_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'request_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'request_id' => array( 'type' => 'integer' ),
						'status'     => array(
							'type' => 'string',
							'enum' => Requests::STATUSES,
						),
						'reason'     => array( 'type' => 'string' ),
						'left_out'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'decision' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => array(
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		if ( $this->connections ) {
			$this->connections_ability();
		}
	}

	/**
	 * Registers the ability that lists the agent connections.
	 */
	private function connections_ability(): void {
		wp_register_ability(
			self::CONNECTIONS,
			array(
				'label'               => __( 'List agent connections', 'axle-agent-approvals' ),
				'description'         => __( 'Lists each way an agent can reach this site and whether it is covered, partly covered or not covered.', 'axle-agent-approvals' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'        => array( 'type' => 'string' ),
							'label'     => array( 'type' => 'string' ),
							'active'    => array( 'type' => 'boolean' ),
							'coverage'  => array(
								'type' => 'string',
								'enum' => array( Connections::FULL, Connections::PARTIAL, Connections::NONE ),
							),
							'reason'    => array( 'type' => 'string' ),
							'last_seen' => array( 'type' => 'string' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'list_connections' ),
				'permission_callback' => array( $this, 'can_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * The list asks for what the screen it is on asks for.
	 *
	 * @return bool
	 */
	public function can_list(): bool {
		return current_user_can( Notifier::capability() );
	}

	/**
	 * The connections.
	 *
	 * @return array[]
	 */
	public function list_connections(): array {
		return $this->connections ? $this->connections->all() : array();
	}

	/**
	 * Whether the caller is the agent that made the request. The same answer for
	 * a request of someone else and one that does not exist.
	 *
	 * @param mixed $input request_id.
	 * @return bool
	 */
	public function can_read( $input = null ): bool {
		return null !== $this->own( $input );
	}

	/**
	 * The decision.
	 *
	 * @param mixed $input request_id.
	 * @return array|\WP_Error
	 */
	public function decision( $input = null ) {
		$row = $this->own( $input );
		if ( ! $row ) {
			return new \WP_Error( 'axle_agent_approvals_not_found', __( 'You have no held request with that ID.', 'axle-agent-approvals' ), array( 'status' => 404 ) );
		}

		$preview = Requests::preview( $row );

		return array(
			'request_id' => (int) $row['id'],
			'status'     => (string) $row['status'],
			'reason'     => (string) ( $row['reason'] ?? '' ),
			'left_out'   => array_values( array_map( 'strval', (array) ( $preview['left_out'] ?? array() ) ) ),
		);
	}

	/**
	 * The request, when the calling agent made it.
	 *
	 * @param mixed $input request_id.
	 * @return array|null
	 */
	private function own( $input ): ?array {
		$identity = $this->classifier->current();
		$id       = is_array( $input ) ? (int) ( $input['request_id'] ?? 0 ) : 0;
		if ( null === $identity || $id < 1 ) {
			return null;
		}

		$row = $this->requests->get( $id );

		return $row && (string) $row['identity'] === (string) $identity['key'] && (int) $row['user_id'] === (int) $identity['user_id'] ? $row : null;
	}
}
