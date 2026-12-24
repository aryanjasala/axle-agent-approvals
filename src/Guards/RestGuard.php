<?php
/**
 * Applies the policy to REST calls agents make outside the Abilities API.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Guards;

use AryanX\Axle\AgentApprovals\Classifier;
use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Gate;
use AryanX\Axle\AgentApprovals\Review;
use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Checks each REST request an agent makes, such as POST /wp/v2/posts/12 with an
 * application password, before WordPress runs it.
 *
 * Routes that run abilities (the Abilities API and the MCP adapter's servers)
 * and the batch route are let through here, because each ability or request
 * inside them is checked on its own.
 *
 * Another MCP server under an agent route runs its own tools. Its tool calls
 * are checked after its own sign-in, so the log names the user it signed in.
 */
final class RestGuard implements Service {

	/**
	 * The Abilities REST API.
	 */
	public const ABILITIES_ROUTE = '/wp-abilities/v1/';

	/**
	 * Applies the policy.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * MCP messages that only set up a session or read what a server offers.
	 */
	private const PROTOCOL_METHODS = array( 'initialize', 'ping', 'tools/list', 'resources/list', 'resources/read', 'resources/templates/list', 'prompts/list', 'prompts/get', 'completion/complete', 'logging/setLevel' );

	/**
	 * Open frames per request object.
	 *
	 * @var array<int, int>
	 */
	private array $frames = array();

	/**
	 * Whether the batch route is running the requests inside it.
	 *
	 * @var bool
	 */
	private bool $in_batch = false;

	/**
	 * The open call of the request a batch is running now: route, method, frame.
	 *
	 * @var array{route: string, method: string, frame: int}|null
	 */
	private ?array $batch_call = null;

	/**
	 * Sets up the guard.
	 *
	 * @param Gate $gate Applies the policy.
	 */
	public function __construct( Gate $gate ) {
		$this->gate = $gate;
	}

	/**
	 * Runs before and after each REST handler.
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'guard' ), 5, 3 );
		add_filter( 'rest_dispatch_request', array( $this, 'guard_tool_call' ), 5, 4 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after' ), 1000, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'post_dispatch' ), 1000, 3 );
	}

	/**
	 * Route prefixes that are not checked here, because what runs inside them is.
	 *
	 * @return string[]
	 */
	public static function passthrough_routes(): array {
		/**
		 * Filters the REST routes the REST check leaves alone, because what runs
		 * inside them is checked one by one.
		 *
		 * @param string[] $routes Route prefixes. Default the routes of the MCP
		 *                         adapter's servers, the Abilities API and
		 *                         /batch/v1. A route under an agent prefix that
		 *                         is not listed here is checked.
		 */
		$routes = (array) apply_filters( 'axle_agent_approvals_passthrough_routes', array_merge( Connections::passed_routes(), array( self::ABILITIES_ROUTE, '/batch/v1' ) ) );

		return array_values( array_filter( array_map( 'strval', $routes ) ) );
	}

	/**
	 * Checks a REST request.
	 *
	 * The batch route takes what this filter returns as a response, and stops
	 * with a fatal error on a WP_Error, so inside a batch a refusal, from here or
	 * from another plugin, is turned into the response a single request would get.
	 *
	 * @param mixed            $result  Response to use instead, or null.
	 * @param \WP_REST_Server  $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function guard( $result, $server, $request ) {
		$checked = $this->check( $result, $server, $request );

		if ( $this->in_batch && is_wp_error( $checked ) ) {
			return rest_convert_error_to_response( $checked );
		}

		return $checked;
	}

	/**
	 * Applies the policy to a request and opens its frame.
	 *
	 * @param mixed            $result  Response to use instead, or null.
	 * @param \WP_REST_Server  $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	private function check( $result, $server, $request ) {
		if ( null !== $result ) {
			// Another plugin answered first. When it refused an agent call, such as
			// Axle Read-Only Mode during a freeze, the call still belongs in the log.
			// Inside a batch the refusal is a response with an error status.
			$error = $this->in_batch && $result instanceof \WP_REST_Response ? $result->as_error() : $result;
			if ( is_wp_error( $error ) ) {
				$this->gate->refused( self::refused_call( $request ), $error );
			}
			return $result;
		}

		$route = (string) $request->get_route();
		if ( self::is_batch( $route ) ) {
			$this->in_batch = true;
		}

		// An MCP message waits for guard_tool_call(), which runs once the server has signed the caller in.
		if ( self::passes( $route ) || self::is_mcp_message( $request ) ) {
			return $result;
		}

		$method = strtoupper( (string) $request->get_method() );
		$call   = array(
			'source' => 'rest',
			'target' => Connections::canonical_route( $route ),
			'method' => $method,
			'kind'   => self::kind( $method ),
			'input'  => self::input( $request ),
		);

		// A file cannot wait in the queue and run later: say so, rather than hold a call that would fail when approved.
		$outcome = null;
		if ( 'readonly' !== $call['kind'] && self::carries_file( $request ) ) {
			$outcome = $this->gate->decide( $call );
			if ( $outcome && Settings::REQUIRE_APPROVAL === $outcome['decision']['action'] ) {
				$error = new \WP_Error(
					'axle_agent_approvals_upload_not_held',
					__( 'This call uploads a file, and a file cannot wait for approval. Nothing was changed. A person can upload it in wp-admin, or an administrator can add a rule that allows this agent to upload.', 'axle-agent-approvals' ),
					array( 'status' => 422 )
				);
				$this->gate->refused( $call, $error );

				return $error;
			}
		}

		
		// A call the route would refuse anyway is not queued: it carries on to the route's own 401 or 403.
		$precheck = static function () use ( $server, $request, $route, $method ): bool {
			return self::permitted( $server, $request, $route, $method );
		};

		$frame = $this->gate->enter( $call, $precheck, $outcome ? $outcome['identity'] : null, $outcome ? $outcome['decision'] : null );
		if ( is_wp_error( $frame ) ) {
			return $frame;
		}
		if ( is_int( $frame ) ) {
			// A batch checks a copy of each request and runs the original, so the
			// call is found again by what it asks for. A request made from inside
			// that call is its own object, and is kept like any other.
			if ( $this->in_batch && null === $this->batch_call ) {
				$this->batch_call = array(
					'route'  => $route,
					'method' => $method,
					'frame'  => $frame,
				);
			} else {
				$this->frames[ spl_object_id( $request ) ] = $frame;
			}
		}

		return $result;
	}

	/**
	 * Checks a tool call sent to an MCP server this plugin has no adapter for.
	 * Runs after the server's permission check, before its handler.
	 *
	 * @param mixed            $result  Response to use instead, or null.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $pattern Route pattern.
	 * @param array            $handler Route handler.
	 * @return mixed
	 */
	public function guard_tool_call( $result, $request, $pattern = '', $handler = array() ) {
		if ( null !== $result || self::passes( (string) $request->get_route() ) || ! self::is_mcp_message( $request ) ) {
			return $result;
		}

		$messages = self::messages( $request );
		$calls    = array_filter(
			$messages,
			static function ( array $message ): bool {
				$method = (string) $message['method'];

				return 0 !== strpos( $method, 'notifications/' ) && ! in_array( $method, self::PROTOCOL_METHODS, true );
			}
		);
		if ( ! $calls ) {
			return $result;
		}

		$method = strtoupper( (string) $request->get_method() );
		$frame  = $this->gate->enter(
			array(
				'source' => 'rest',
				'target' => Connections::canonical_route( (string) $request->get_route() ),
				'method' => $method,
				'kind'   => self::kind( $method ),
				'input'  => self::input( $request ),
			)
		);

		if ( is_wp_error( $frame ) ) {
			$id = 1 === count( $messages ) ? ( $messages[0]['id'] ?? null ) : null;

			// An MCP client only shows the model what a tool result says.
			return null === $id ? $frame : new \WP_REST_Response(
				array(
					'jsonrpc' => '2.0',
					'id'      => $id,
					'result'  => array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => $frame->get_error_message(),
							),
						),
						'isError' => true,
					),
				),
				200
			);
		}

		if ( is_int( $frame ) ) {
			$this->frames[ spl_object_id( $request ) ] = $frame;
		}

		return $result;
	}

	/**
	 * Whether a route is one the REST check leaves alone.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	private static function passes( string $route ): bool {
		foreach ( self::passthrough_routes() as $prefix ) {
			if ( 0 === strpos( $route, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The JSON-RPC messages a request carries, or an empty list when its body is
	 * anything else.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array[]
	 */
	private static function messages( $request ): array {
		$body = (array) $request->get_json_params();
		if ( ! $body ) {
			return array();
		}

		$messages = isset( $body['jsonrpc'] ) ? array( $body ) : array_values( $body );
		foreach ( $messages as $message ) {
			$message = (array) $message;
			if ( '2.0' !== ( $message['jsonrpc'] ?? '' ) || ! is_string( $message['method'] ?? null ) ) {
				return array();
			}
		}

		return $messages;
	}

	/**
	 * Whether a request is an MCP message to a server under an agent route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function is_mcp_message( $request ): bool {
		if ( 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return false;
		}

		foreach ( array_keys( Classifier::agent_routes() ) as $prefix ) {
			if ( 0 === stripos( (string) $request->get_route(), (string) $prefix ) ) {
				return array() !== self::messages( $request );
			}
		}

		return false;
	}

	/**
	 * Whether a request carries a file: a multipart upload, or a raw body sent
	 * with a Content-Disposition header, as the media route takes it.
	 *
	 * @param mixed $request Request.
	 * @return bool
	 */
	public static function carries_file( $request ): bool {
		if ( is_object( $request ) && method_exists( $request, 'get_file_params' ) && ! empty( $request->get_file_params() ) ) {
			return true;
		}

		return is_object( $request ) && method_exists( $request, 'get_header' ) && '' !== trim( (string) $request->get_header( 'content_disposition' ) );
	}

	/**
	 * Whether the route's own permission check would let this agent make the call,
	 * so nothing is queued that could never run.
	 *
	 * Returns true when it cannot tell (no server, or a route with no permission
	 * callback) and for any answer but a plain refusal (false, or a 401 or 403
	 * error), so a doubt is held and never let through. False for a route that
	 * does not exist, which only answers 404.
	 *
	 * @param mixed            $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $route   Route.
	 * @param string           $method  HTTP method.
	 * @return bool
	 */
	public static function permitted( $server, $request, string $route, string $method ): bool {
		if ( ! is_object( $server ) || ! method_exists( $server, 'get_routes' ) ) {
			return true;
		}

		$found = Review::route_handler( $server, $route, $method );
		if ( ! $found ) {
			return false;
		}

		$handler = $found['handler'];
		if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
			return true;
		}

		// A copy, so checking leaves the real request as it arrived.
		$check = clone $request;
		$check->set_url_params( array_filter( $found['matches'], 'is_string', ARRAY_FILTER_USE_KEY ) );
		$check->set_attributes( $handler );

		// WordPress sanitizes the arguments before it asks the route; some checks read the cleaned value.
		$check->sanitize_params();

		$answer = call_user_func( $handler['permission_callback'], $check );

		if ( is_wp_error( $answer ) ) {
			$data = $answer->get_error_data();
			// Only a plain refusal is skipped. Anything else, such as a missing item, is held: a person can still look at it.
			return ! ( is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), array( 401, 403 ), true ) );
		}

		return false !== $answer;
	}

	/**
	 * Logs an allowed call once its handler ran.
	 *
	 * @param mixed            $response Response or error.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function after( $response, $handler, $request ) {
		$this->finish( $request, $response );

		if ( $this->in_batch && self::is_batch( (string) $request->get_route() ) ) {
			$this->in_batch = false;
		}

		return $response;
	}

	/**
	 * Logs an allowed call that never reached a handler, such as an unknown route.
	 *
	 * @param mixed            $response Response.
	 * @param \WP_REST_Server  $server   REST server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function post_dispatch( $response, $server, $request ) {
		$this->finish( $request, $response );

		return self::retry_after( $response );
	}

	/**
	 * Adds the Retry-After header to a rate-limited response, from the seconds
	 * the error carries. Covers REST calls and abilities run over REST.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function retry_after( $response ) {
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'header' ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || 'axle_agent_approvals_rate_limited' !== ( $data['code'] ?? '' ) || empty( $data['data']['retry_after'] ) ) {
			return $response;
		}

		$response->header( 'Retry-After', (string) max( 1, (int) $data['data']['retry_after'] ) );

		return $response;
	}

	/**
	 * The call behind a REST request another plugin refused. A run of the
	 * Abilities API is named after its ability, as the ability check names it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array source, target, method, kind, input.
	 */
	public static function refused_call( $request ): array {
		$route  = (string) $request->get_route();
		$method = strtoupper( (string) $request->get_method() );

		if ( preg_match( '#^' . preg_quote( self::ABILITIES_ROUTE, '#' ) . 'abilities/(.+)/run$#i', $route, $m ) ) {
			$ability = AbilityGuard::find( $m[1] );
			$meta    = $ability ? (array) $ability->get_meta() : array();

			return array(
				'source' => 'ability',
				'target' => $m[1],
				'method' => $method,
				'kind'   => AbilityGuard::kind( $meta ),
				'input'  => $request->get_param( 'input' ),
			);
		}

		return array(
			'source' => 'rest',
			'target' => Connections::canonical_route( $route ),
			'method' => $method,
			'kind'   => self::kind( $method ),
			'input'  => self::input( $request ),
		);
	}

	/**
	 * Closes the frame of a request, once.
	 *
	 * @param mixed $request  Request.
	 * @param mixed $response Response.
	 */
	private function finish( $request, $response ): void {
		if ( ! is_object( $request ) ) {
			return;
		}

		$key = spl_object_id( $request );
		if ( isset( $this->frames[ $key ] ) ) {
			$frame = $this->frames[ $key ];
			unset( $this->frames[ $key ] );
			$this->gate->leave( $frame, $response );
			return;
		}

		if ( $this->batch_call
			&& (string) $request->get_route() === $this->batch_call['route']
			&& strtoupper( (string) $request->get_method() ) === $this->batch_call['method']
		) {
			$frame            = $this->batch_call['frame'];
			$this->batch_call = null;
			$this->gate->leave( $frame, $response );
		}
	}

	/**
	 * Whether a route is the batch route, which core matches in any case.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	private static function is_batch( string $route ): bool {
		return 0 === strcasecmp( $route, '/batch/v1' );
	}

	/**
	 * The kind of call (readonly, destructive or write), from the HTTP method.
	 *
	 * @param string $method HTTP method.
	 * @return string
	 */
	public static function kind( string $method ): string {
		if ( in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return 'readonly';
		}

		return 'DELETE' === $method ? 'destructive' : 'write';
	}

	/**
	 * What the agent sent, so the request can be replayed after approval.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{query: array, body: array}
	 */
	public static function input( $request ): array {
		$query = (array) $request->get_query_params();
		unset( $query['rest_route'], $query['_method'], $query['_envelope'], $query['_wpnonce'] );
		if ( 0 === stripos( (string) $request->get_route(), '/mcp/' ) ) {
			// AI Engine also takes its token here.
			unset( $query['token'] );
		}

		$body = $request->get_json_params();
		if ( ! $body ) {
			$body = (array) $request->get_body_params();
		}

		return array(
			'query' => $query,
			'body'  => $body,
		);
	}
}
