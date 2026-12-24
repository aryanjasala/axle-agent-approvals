<?php
/**
 * Approves, rejects, runs and expires held requests.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * An approved request runs right away, as the user who made it: the current
 * user is switched to them for the call and switched back after. Abilities run
 * through the Abilities API again, so their input and permission checks still
 * apply; REST calls are sent again with rest_do_request(). The result is stored
 * on the request, and shown to approvers on the Requests screen.
 */
final class Approvals {

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Request signals.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * Other plugins' MCP servers.
	 *
	 * @var ToolServers\Servers|null
	 */
	private ?ToolServers\Servers $servers = null;

	/**
	 * Builds the REST request to send again.
	 *
	 * @var callable
	 */
	private $make_request;

	/**
	 * Sets up approvals.
	 *
	 * @param Requests      $requests     The approval queue.
	 * @param Context       $context      Request signals.
	 * @param callable|null $make_request Builds a WP_REST_Request from a method and route. For tests.
	 */
	public function __construct( Requests $requests, Context $context, ?callable $make_request = null ) {
		$this->requests     = $requests;
		$this->context      = $context;
		$this->make_request = $make_request ?? static function ( string $method, string $route ) {
			return new \WP_REST_Request( $method, $route );
		};
	}

	/**
	 * Says where tool calls are run. They depend on the approvals being built first.
	 *
	 * @param ToolServers\Servers $servers The registry.
	 */
	public function use_tool_servers( ToolServers\Servers $servers ): void {
		$this->servers = $servers;
	}

	/**
	 * Approves a request and runs it.
	 *
	 * @param int           $id          Request ID.
	 * @param int           $approver_id Who approved.
	 * @param string[]|null $only        Input keys to allow, for approving part of a request. The
	 *                                   other fields the preview lists are left out of the call.
	 *                                   Null allows everything.
	 * @return array|\WP_Error The updated request.
	 */
	public function approve( int $id, int $approver_id, ?array $only = null ) {
		$request = $this->decidable( $id, $approver_id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		// Part of a request: the call runs with the allowed fields only, and the whole of what was asked stays on record.
		$original = (string) $request['input'];
		$left_out = array();
		$dropped  = array();
		if ( null !== $only ) {
			$partial = $this->partial( $request, $only );
			if ( is_wp_error( $partial ) ) {
				return $partial;
			}
			$request['input'] = $partial['input'];
			$left_out         = $partial['left_out'];
			$dropped          = $partial['dropped'];
		}

		// The call runs as the agent's user, so the credential that made it has to still be good.
		$gone = self::credential_error( $request );
		if ( $gone ) {
			$this->expire( $request, $gone->get_error_message() );
			return $gone;
		}

		$server = null;
		$tool   = '';
		if ( ToolServers\Servers::SOURCE === $request['source'] ) {
			list( $server_id, $tool ) = ToolServers\Servers::split( (string) $request['target'] );
			$server                   = $this->servers ? $this->servers->get( $server_id ) : null;
			// The request stays open, so it can run once the plugin is back.
			if ( ! $server || ! $server->active() ) {
				$name = ToolServers\Servers::label_of( (string) $request['target'] );
				/* translators: %s: plugin name, such as AI Engine. */
				return new \WP_Error( 'axle_agent_approvals_server_inactive', sprintf( __( '%s is not active any more, so nothing ran.', 'axle-agent-approvals' ), '' !== $name ? $name : $server_id ), array( 'status' => 409 ) );
			}
		}

		// A request that cannot be read stays open, so it can still be rejected.
		if ( ! empty( $request['input_unreadable'] ) ) {
			return self::unreadable_error();
		}

		$now     = gmdate( 'Y-m-d H:i:s' );
		$decided = array(
			'status'     => Requests::APPROVED,
			'decided_by' => $approver_id,
			'decided_at' => $now,
		);
		if ( $left_out ) {
			/* translators: %s: field names, separated by commas. */
			$decided['reason'] = sprintf( __( 'Approved without: %s.', 'axle-agent-approvals' ), implode( ', ', $left_out ) );
			// The input keys, so the agent can be told exactly what did not run.
			$decided['dry_run'] = Redactor::encode( array( 'left_out' => $dropped ) + Requests::preview( $request ), 'dry_run' );
		}
		if ( ! $this->requests->update( $id, $decided, Requests::PENDING ) ) {
			return new \WP_Error( 'axle_agent_approvals_already_decided', __( 'Someone else decided this request first.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}

		$request = array_merge( $request, $decided );

		if ( $left_out ) {
			/**
			 * Fires when a held request was approved in part, before it runs with
			 * the allowed fields only.
			 *
			 * @param array    $request     The request row, with the input that will run.
			 * @param int      $approver_id Who approved it.
			 * @param string[] $left_out    The fields left out.
			 */
			do_action( 'axle_agent_approvals_request_partly_approved', $request, $approver_id, $left_out );
		}

		/**
		 * Fires when a held request was approved, before it runs.
		 *
		 * @param array $request     The request row.
		 * @param int   $approver_id Who approved it.
		 */
		do_action( 'axle_agent_approvals_request_approved', $request, $approver_id );

		if ( $server ) {
			$input = (array) json_decode( (string) $request['input'], true );
			if ( $server->needs_repeat( $tool, $input ) || self::holds_files( $input ) ) {
				return $this->wait_for_agent( $request, $input, $original );
			}
		}

		$result = $this->execute( $request );
		$status = self::failed( $result ) ? Requests::FAILED : Requests::EXECUTED;

		$this->requests->update(
			$id,
			array(
				'status' => $status,
				'result' => Redactor::encode( self::result_data( $result ), 'result' ),
				'input'  => Redactor::encode( json_decode( $original, true ), 'input' ),
			)
		);

		$request = (array) $this->requests->get( $id );

		/**
		 * Fires after an approved request ran.
		 *
		 * @param array $request The request row, with status executed or failed and the result.
		 * @param mixed $result  What the ability or REST route returned.
		 */
		do_action( 'axle_agent_approvals_request_executed', $request, $result );

		return $request;
	}

	/**
	 * The fields of a request that can be allowed one by one: the keys of the
	 * preview rows that name the input they come from. An ability whose preview
	 * rows name fewer than two has its own top-level input fields instead.
	 *
	 * @param array $request The request row.
	 * @return string[] Input key to the field's name in the preview.
	 */
	public static function partial_fields( array $request ): array {
		$fields  = array();
		$preview = Requests::preview( $request );
		foreach ( isset( $preview['changes'] ) && is_array( $preview['changes'] ) ? $preview['changes'] : array() as $change ) {
			if ( is_array( $change ) && ! empty( $change['key'] ) ) {
				$fields[ (string) $change['key'] ] = (string) ( $change['field'] ?? $change['key'] );
			}
		}

		if ( count( $fields ) < 2 && 'ability' === ( $request['source'] ?? '' ) ) {
			$input = json_decode( (string) ( $request['input'] ?? '' ), true );
			// A list has positions, not fields, and dropping one would turn it into something else.
			if ( is_array( $input ) && $input && array_keys( $input ) !== range( 0, count( $input ) - 1 ) ) {
				foreach ( array_keys( $input ) as $key ) {
					$fields[ (string) $key ] = $fields[ (string) $key ] ?? (string) $key;
				}
			}
		}

		// One field is all or nothing.
		return count( $fields ) > 1 ? $fields : array();
	}

	/**
	 * The input of a request without the fields that were not allowed.
	 *
	 * @param array    $request The request row.
	 * @param string[] $only    Input keys allowed.
	 * @return array{input: string, left_out: string[], dropped: string[]}|\WP_Error
	 */
	private function partial( array $request, array $only ) {
		$fields = self::partial_fields( $request );
		if ( ! $fields ) {
			return new \WP_Error( 'axle_agent_approvals_not_partial', __( 'This request cannot be approved in part: its preview does not list fields that can be allowed one by one.', 'axle-agent-approvals' ), array( 'status' => 400 ) );
		}

		$allowed = array_values( array_intersect( array_keys( $fields ), array_map( 'strval', $only ) ) );
		if ( ! $allowed ) {
			return new \WP_Error( 'axle_agent_approvals_nothing_allowed', __( 'No field was allowed. Allow at least one, or reject the request.', 'axle-agent-approvals' ), array( 'status' => 400 ) );
		}

		$drop     = array_values( array_diff( array_keys( $fields ), $allowed ) );
		$left_out = array();
		foreach ( $drop as $key ) {
			$left_out[] = $fields[ $key ];
		}

		$input = json_decode( (string) $request['input'], true );
		if ( ! $drop || ! is_array( $input ) ) {
			return array(
				'input'    => (string) $request['input'],
				'left_out' => array(),
				'dropped'  => array(),
			);
		}

		if ( 'rest' === $request['source'] ) {
			foreach ( $drop as $key ) {
				unset( $input['query'][ $key ], $input['body'][ $key ] );
			}
		} else {
			foreach ( $drop as $key ) {
				unset( $input[ $key ] );
			}
		}

		$invalid = $this->invalid_without( $request, $input );
		if ( $invalid ) {
			return $invalid;
		}

		return array(
			'input'    => (string) wp_json_encode( $input ),
			'left_out' => $left_out,
			'dropped'  => array_map( 'strval', $drop ),
		);
	}

	/**
	 * Checks that the call still passes its own input check without the fields
	 * that were left out, so nothing runs that would fail half way.
	 *
	 * @param array $request The request row.
	 * @param array $input   The input that would run.
	 * @return \WP_Error|null
	 */
	private function invalid_without( array $request, array $input ): ?\WP_Error {
		$error = new \WP_Error( 'axle_agent_approvals_partial_invalid', __( 'The call would no longer be valid without the fields you left out, so nothing ran. Allow them, or reject the request.', 'axle-agent-approvals' ), array( 'status' => 400 ) );

		if ( 'ability' === $request['source'] ) {
			$ability = Guards\AbilityGuard::find( (string) $request['target'] );
			if ( $ability && method_exists( $ability, 'validate_input' ) && is_wp_error( $ability->validate_input( $input ) ) ) {
				return $error;
			}

			return null;
		}

		$found = self::route_handler( (string) $request['target'], strtoupper( (string) $request['method'] ) );
		if ( $found && class_exists( 'WP_REST_Request' ) ) {
			$rest = new \WP_REST_Request( strtoupper( (string) $request['method'] ), (string) $request['target'] );
			$rest->set_url_params( array_filter( $found['matches'], 'is_string', ARRAY_FILTER_USE_KEY ) );
			$rest->set_query_params( (array) ( $input['query'] ?? array() ) );
			$rest->set_body_params( (array) ( $input['body'] ?? array() ) );
			$rest->set_attributes( $found['handler'] );
			if ( is_wp_error( $rest->has_valid_params() ) ) {
				return $error;
			}
		}

		return null;
	}

	/**
	 * The handler of the REST route a request calls, and what the route pattern captured.
	 *
	 * @param string $route  Route, such as /wp/v2/posts/12.
	 * @param string $method HTTP method.
	 * @return array{handler: array, matches: array}|null Null when no route takes it.
	 */
	private static function route_handler( string $route, string $method ): ?array {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return null;
		}

		foreach ( (array) rest_get_server()->get_routes() as $pattern => $handlers ) {
			if ( ! preg_match( '@^' . $pattern . '$@i', $route, $matches ) ) {
				continue;
			}
			foreach ( (array) $handlers as $handler ) {
				if ( ! empty( $handler['methods'][ $method ] ) ) {
					return array(
						'handler' => $handler,
						'matches' => $matches,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Rejects a request.
	 *
	 * @param int    $id          Request ID.
	 * @param int    $approver_id Who rejected.
	 * @param string $reason      Why, shown to the agent.
	 * @return array|\WP_Error The updated request.
	 */
	public function reject( int $id, int $approver_id, string $reason = '' ) {
		$request = $this->decidable( $id, $approver_id );
		if ( is_wp_error( $request ) ) {
			return $request;
		}

		$reason = sanitize_textarea_field( $reason );
		if ( ! $this->requests->update(
			$id,
			array(
				'status'     => Requests::REJECTED,
				'decided_by' => $approver_id,
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'reason'     => $reason,
				'input'      => Redactor::encode( json_decode( (string) $request['input'], true ), 'input' ),
			),
			Requests::PENDING
		) ) {
			return new \WP_Error( 'axle_agent_approvals_already_decided', __( 'Someone else decided this request first.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}

		$request = (array) $this->requests->get( $id );

		/**
		 * Fires when a held request was rejected.
		 *
		 * @param array  $request     The request row.
		 * @param int    $approver_id Who rejected it.
		 * @param string $reason      Why.
		 */
		do_action( 'axle_agent_approvals_request_rejected', $request, $approver_id, $reason );

		return $request;
	}

	/**
	 * Expires requests that waited too long.
	 *
	 * @return int How many expired.
	 */
	public function expire_overdue(): int {
		$count = 0;
		foreach ( $this->requests->overdue() as $request ) {
			if ( $this->expire( $request ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Expires the requests a person's application passwords made that still wait.
	 *
	 * For when that person reports a sign-in that was not theirs, or signs out
	 * everywhere: what an agent asked with their credentials must not run
	 * after someone clicks Approve.
	 *
	 * @param int    $user_id User whose application passwords made the requests.
	 * @param string $reason  Why, shown on each request.
	 * @return int How many expired.
	 */
	public function expire_for_user( int $user_id, string $reason ): int {
		$count = 0;
		foreach ( $this->requests->pending_for_app_passwords( $user_id ) as $request ) {
			if ( $this->expire( $request, $reason ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Why a request cannot run any more because of who made it, if that is so.
	 *
	 * An application password that was revoked since the call was held, or a
	 * user who is gone, ends the request: nothing may run with those credentials.
	 *
	 * @param array $request The request row.
	 * @return \WP_Error|null Null when the credentials are still good.
	 */
	public static function credential_error( array $request ): ?\WP_Error {
		$user_id = (int) $request['user_id'];
		if ( $user_id > 0 && ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'axle_agent_approvals_user_gone', __( 'The user this agent signed in as no longer exists, so the request cannot run.', 'axle-agent-approvals' ), array( 'status' => 410 ) );
		}

		$identity = (string) $request['identity'];
		if ( 0 !== strpos( $identity, 'app:' ) ) {
			return null;
		}

		$uuid = substr( $identity, 4 );
		$item = class_exists( 'WP_Application_Passwords' ) ? \WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) : null;
		if ( is_array( $item ) ) {
			return null;
		}

		return new \WP_Error( 'axle_agent_approvals_credential_revoked', __( 'The application password this agent used was revoked, so the request cannot run. The agent has to ask again with a valid one.', 'axle-agent-approvals' ), array( 'status' => 410 ) );
	}

	/**
	 * Expires one request.
	 *
	 * @param array  $request The request row.
	 * @param string $reason  Why, when it did not simply wait too long.
	 * @return bool Whether it was still pending.
	 */
	public function expire( array $request, string $reason = '' ): bool {
		$changes = array(
			'status'     => Requests::EXPIRED,
			'decided_at' => gmdate( 'Y-m-d H:i:s' ),
			'input'      => Redactor::encode( json_decode( (string) $request['input'], true ), 'input' ),
		);
		if ( '' !== $reason ) {
			$changes['reason'] = $reason;
		}

		$changed = $this->requests->update( (int) $request['id'], $changes, Requests::PENDING );

		if ( $changed ) {
			/**
			 * Fires when a held request expired without a decision.
			 *
			 * @param array  $request The request row, as it was while pending.
			 * @param string $reason  Why, when it was not just the waiting time. Empty otherwise.
			 */
			do_action( 'axle_agent_approvals_request_expired', $request, $reason );
		}

		return $changed;
	}

	/**
	 * A request that can still be decided.
	 *
	 * @param int $id          Request ID.
	 * @param int $approver_id Who is deciding.
	 * @return array|\WP_Error
	 */
	private function decidable( int $id, int $approver_id ) {
		$request = $this->requests->get( $id );
		if ( ! $request ) {
			return new \WP_Error( 'axle_agent_approvals_not_found', __( 'No request with that ID.', 'axle-agent-approvals' ), array( 'status' => 404 ) );
		}

		// Having the approver capability is not enough: the person has to be able to change what the call touches.
		if ( ! Review::can( $request, $approver_id ) ) {
			return new \WP_Error( 'axle_agent_approvals_forbidden', __( 'This call touches something you are not allowed to change, so you cannot decide it.', 'axle-agent-approvals' ), array( 'status' => 403 ) );
		}

		if ( Requests::is_overdue( $request ) ) {
			$this->expire( $request );
			return new \WP_Error( 'axle_agent_approvals_expired', __( 'This request waited too long and expired. The agent has to ask again.', 'axle-agent-approvals' ), array( 'status' => 410 ) );
		}

		if ( Requests::PENDING !== $request['status'] ) {
			return new \WP_Error( 'axle_agent_approvals_already_decided', __( 'This request was already decided.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}

		return $request;
	}

	/**
	 * The error for a held request whose input was sealed with keys that have changed since.
	 *
	 * @return \WP_Error
	 */
	private static function unreadable_error(): \WP_Error {
		return new \WP_Error( 'axle_agent_approvals_input_unreadable', __( 'What the agent sent can no longer be read, because the site keys changed after the request was held. Nothing was run. Reject the request and ask the agent to try again.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
	}

	/**
	 * Runs an approved request as the user who made it.
	 *
	 * @param array $request The request row.
	 * @return mixed What the ability or route returned.
	 */
	public function execute( array $request ) {
		// Last look before anything runs: the credential may have been revoked while the request was approved.
		$gone = self::credential_error( $request );
		if ( $gone ) {
			return $gone;
		}

		if ( ! empty( $request['input_unreadable'] ) ) {
			return self::unreadable_error();
		}

		$input    = json_decode( (string) $request['input'], true );
		$previous = get_current_user_id();

		wp_set_current_user( (int) $request['user_id'] );
		$this->context->begin_replay( $request );

		try {
			if ( 'rest' === $request['source'] ) {
				$result = $this->run_rest( $request, is_array( $input ) ? $input : array() );
			} elseif ( ToolServers\Servers::SOURCE === $request['source'] ) {
				list( $server_id, $tool ) = ToolServers\Servers::split( (string) $request['target'] );
				$server                   = $this->servers ? $this->servers->get( $server_id ) : null;
				$result                   = $server
					? $server->run( $tool, (array) $input )
					: new \WP_Error( 'axle_agent_approvals_server_inactive', __( 'The server this tool belongs to is not active any more.', 'axle-agent-approvals' ) );
			} else {
				$result = $this->run_ability( (string) $request['target'], $input );
			}
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'axle_agent_approvals_exception', $error->getMessage() );
		} finally {
			$this->context->end_replay();
			wp_set_current_user( $previous );
		}

		return $result;
	}

	/**
	 * Leaves an approved call waiting for the agent to send it again. The
	 * approval is bound to the user, the tool and exactly these arguments.
	 *
	 * @param array  $request  The approved row.
	 * @param array  $input    Its arguments.
	 * @param string $original The stored input as it was.
	 * @return array The request row.
	 */
	private function wait_for_agent( array $request, array $input, string $original ): array {
		$minutes = ToolServers\Servers::pass_minutes();
		/* translators: %d: minutes. */
		$reason = sprintf( __( 'Approved. Send the same call again with the same arguments within %d minutes.', 'axle-agent-approvals' ), $minutes );

		$this->requests->update(
			(int) $request['id'],
			array(
				'reason' => $reason,
				// Not redacted: the hash is what the next call is compared with, and it holds no secret.
				'result' => (string) wp_json_encode(
					array(
						'until'      => time() + $minutes * MINUTE_IN_SECONDS,
						// Of the arguments as stored: a file is in them as its size and hash.
						'input_hash' => ToolServers\Servers::hash( $input ),
					)
				),
				'input'  => Redactor::encode( json_decode( $original, true ), 'input' ),
			)
		);

		return (array) $this->requests->get( (int) $request['id'] );
	}

	/**
	 * Whether the stored arguments only describe a file.
	 *
	 * @param array $input Arguments.
	 * @return bool
	 */
	private static function holds_files( array $input ): bool {
		if ( ! empty( $input['file_not_stored'] ) ) {
			return true;
		}
		foreach ( $input as $value ) {
			if ( is_array( $value ) && self::holds_files( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Runs a held ability with its stored input, or says it is no longer registered.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return mixed
	 */
	private function run_ability( string $name, $input ) {
		$ability = Guards\AbilityGuard::find( $name );
		if ( ! $ability ) {
			/* translators: %s: ability name. */
			return new \WP_Error( 'axle_agent_approvals_ability_missing', sprintf( __( 'The ability %s is not registered any more.', 'axle-agent-approvals' ), $name ) );
		}

		return $ability->execute( $input );
	}

	/**
	 * Sends a REST request again.
	 *
	 * @param array $request The request row.
	 * @param array $input   query and body.
	 * @return \WP_REST_Response
	 */
	private function run_rest( array $request, array $input ) {
		$rest = call_user_func( $this->make_request, (string) $request['method'], (string) $request['target'] );
		$rest->set_query_params( (array) ( $input['query'] ?? array() ) );
		$body = (array) ( $input['body'] ?? array() );
		if ( $body ) {
			$rest->set_header( 'content-type', 'application/json' );
			$rest->set_body( (string) wp_json_encode( $body ) );
		}

		$response = rest_do_request( $rest );

		// As when core preloads a request: lets the post-dispatch filters see it, including the log.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
		return apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), rest_get_server(), $rest );
	}

	/**
	 * Whether a result is a failure.
	 *
	 * @param mixed $result Result.
	 * @return bool
	 */
	public static function failed( $result ): bool {
		if ( is_wp_error( $result ) ) {
			return true;
		}

		return is_object( $result ) && method_exists( $result, 'get_status' ) && (int) $result->get_status() >= 400;
	}

	/**
	 * A result as plain data for storage.
	 *
	 * @param mixed $result Result.
	 * @return mixed
	 */
	public static function result_data( $result ) {
		if ( is_wp_error( $result ) ) {
			return array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'data'    => $result->get_error_data(),
			);
		}

		if ( is_object( $result ) && method_exists( $result, 'get_status' ) && method_exists( $result, 'get_data' ) ) {
			return array(
				'status' => (int) $result->get_status(),
				'data'   => $result->get_data(),
			);
		}

		return $result;
	}
}
