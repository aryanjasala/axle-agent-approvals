<?php
/**
 * Whether a person may look at, and decide, what a held request touches.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

use AryanX\Axle\AgentApprovals\Guards\AbilityGuard;

defined( 'ABSPATH' ) || exit;

/**
 * The approver capability says who may use the queue. This says whether that
 * person may decide one request: an approved call runs as the agent's user, so
 * the approver must hold the capabilities for what the call would do
 * themselves. Installing a plugin needs install_plugins, activating it
 * activate_plugins, a setting manage_options, a post edit_post on that post,
 * and so on. A call this does not know is held to the strictest rule:
 * manage_options, and the call's own permission check passing for the approver.
 *
 * Every path that decides, previews or tells someone about a request uses this:
 * the Requests screen, the editor panel, emails, the webhook and WP-CLI.
 */
final class Review {

	/**
	 * Whether a user may see the preview of a request and decide it.
	 *
	 * @param array $request The request row: source, target, method, input and dry_run.
	 * @param int   $user_id The user, 0 for the current one.
	 * @return bool
	 */
	public static function can( array $request, int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		// WP-CLI has no signed-in person: whoever has shell access decides.
		$allowed = $user_id > 0 ? self::check( $request, $user_id ) : defined( 'WP_CLI' ) && WP_CLI;

		/**
		 * Filters whether a user may see what a held request touches and decide it.
		 *
		 * The built-in check needs the capabilities from Review::caps() for what
		 * the call would do. To change those, use axle_agent_approvals_approval_caps.
		 *
		 * @param bool  $allowed Whether they may.
		 * @param array $request The request row.
		 * @param int   $user_id The user.
		 */
		return (bool) apply_filters( 'axle_agent_approvals_can_review_request', $allowed, $request, $user_id );
	}

	/**
	 * The capabilities an approver needs for what a held call would do.
	 *
	 * Each entry is a capability and its arguments, as for user_can(), such as
	 * array( 'edit_post', 12 ). Null means the call is not one this knows, and
	 * the strictest rule applies: manage_options, and the call's own permission
	 * check passing for the approver.
	 *
	 * @param array $request The request row.
	 * @return array[]|null
	 */
	public static function caps( array $request ): ?array {
		$caps = 'rest' === ( $request['source'] ?? '' ) ? self::rest_caps( $request ) : null;

		/**
		 * Filters the capabilities an approver needs to decide a held call.
		 *
		 * The approved call runs as the agent's user, so by default the approver
		 * needs the capabilities for what it would do: install_plugins to install
		 * a plugin, activate_plugins to switch one on or off, delete_plugins,
		 * manage_options for settings, create_users and promote_users for users,
		 * edit_post or delete_post for a post, and so on. Return null to apply the
		 * strictest rule: manage_options, and the call's own permission check
		 * passing for the approver. Calls through abilities are null by default.
		 *
		 * @param array[]|null $caps    Each a capability and its arguments, as for user_can().
		 * @param array        $request The request row.
		 */
		$caps = apply_filters( 'axle_agent_approvals_approval_caps', $caps, $request );

		return is_array( $caps ) ? array_values( array_filter( $caps, 'is_array' ) ) : null;
	}

	/**
	 * The check before the filter.
	 *
	 * @param array $request The request row.
	 * @param int   $user_id The user.
	 * @return bool
	 */
	private static function check( array $request, int $user_id ): bool {
		foreach ( self::object_caps( $request ) as $cap ) {
			if ( ! user_can( $user_id, ...$cap ) ) {
				return false;
			}
		}

		$caps = self::caps( $request );
		if ( null === $caps ) {
			return user_can( $user_id, 'manage_options' ) && self::call_allowed( $request, $user_id );
		}

		foreach ( $caps as $cap ) {
			if ( ! user_can( $user_id, ...$cap ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The capabilities for the object the preview names: a post, term or user
	 * that still exists. Checked for every call, abilities included.
	 *
	 * @param array $request The request row.
	 * @return array[]
	 */
	private static function object_caps( array $request ): array {
		// The queue count reads rows without their preview, so the stored object columns come first.
		if ( ! empty( $request['object_type'] ) && ! empty( $request['object_id'] ) ) {
			$object = array(
				'type' => (string) $request['object_type'],
				'id'   => (int) $request['object_id'],
			);
		} else {
			$object = Requests::object_of( (string) ( $request['dry_run'] ?? '' ) );
		}
		$type   = $object['type'];
		$id     = $object['id'];
		$delete = 'DELETE' === strtoupper( (string) ( $request['method'] ?? '' ) );
		$params = self::params( $request );

		if ( '' === $type || $id < 1 ) {
			return array();
		}

		if ( 'user' === $type ) {
			if ( ! get_userdata( $id ) ) {
				return array();
			}
			$caps = array( array( $delete ? 'delete_user' : 'edit_user', $id ) );
			if ( array_key_exists( 'roles', $params ) ) {
				$caps[] = array( 'promote_user', $id );
			}

			return $caps;
		}

		if ( post_type_exists( $type ) ) {
			if ( ! get_post( $id ) ) {
				return array();
			}
			$caps = array( array( $delete ? 'delete_post' : 'edit_post', $id ) );
			if ( in_array( (string) ( $params['status'] ?? '' ), array( 'publish', 'future', 'private' ), true ) ) {
				$caps[] = array( 'publish_post', $id );
			}

			return $caps;
		}

		if ( taxonomy_exists( $type ) ) {
			return get_term( $id, $type ) ? array( array( $delete ? 'delete_term' : 'edit_term', $id ) ) : array();
		}

		return array();
	}

	/**
	 * The capabilities for a REST call, by route and method. Null for a route
	 * this does not know.
	 *
	 * @param array $request The request row.
	 * @return array[]|null
	 */
	private static function rest_caps( array $request ): ?array {
		$route  = '/' . trim( (string) ( $request['target'] ?? '' ), '/' );
		$method = strtoupper( (string) ( $request['method'] ?? '' ) );
		$params = self::params( $request );
		$status = (string) ( $params['status'] ?? '' );
		$delete = 'DELETE' === $method;

		if ( 0 === strcasecmp( '/wp/v2/settings', $route ) ) {
			return array( array( 'manage_options' ) );
		}

		// Installing a plugin, and maybe switching it on at once.
		if ( 0 === strcasecmp( '/wp/v2/plugins', $route ) ) {
			$caps = array( array( 'install_plugins' ) );
			if ( 'active' === $status ) {
				$caps[] = array( 'activate_plugins' );
			}
			if ( 'network-active' === $status ) {
				$caps[] = array( 'activate_plugins' );
				$caps[] = array( 'manage_network_plugins' );
			}

			return $caps;
		}

		if ( preg_match( '#^/wp/v2/plugins/(.+)$#i', $route, $m ) ) {
			$plugin = rawurldecode( $m[1] ) . '.php';
			if ( $delete ) {
				return array( array( 'delete_plugins' ), array( 'deactivate_plugin', $plugin ) );
			}
			$caps = array( array( 'activate_plugins' ) );
			if ( 'active' === $status || 'network-active' === $status ) {
				$caps[] = array( 'activate_plugin', $plugin );
			} elseif ( 'inactive' === $status ) {
				$caps[] = array( 'deactivate_plugin', $plugin );
			}
			if ( 'network-active' === $status ) {
				$caps[] = array( 'manage_network_plugins' );
			}

			return $caps;
		}

		if ( 0 === stripos( $route, '/wp/v2/themes' ) ) {
			return array( array( 'switch_themes' ), array( 'edit_theme_options' ) );
		}

		if ( 0 === strcasecmp( '/wp/v2/users', $route ) ) {
			$caps = array( array( 'create_users' ) );
			if ( array_key_exists( 'roles', $params ) ) {
				$caps[] = array( 'promote_users' );
			}

			return $caps;
		}
		if ( preg_match( '#^/wp/v2/users/(\d+|me)$#i', $route ) ) {
			// The user itself is checked in object_caps() while it exists.
			$caps = array( array( $delete ? 'delete_users' : 'edit_users' ) );
			if ( array_key_exists( 'roles', $params ) ) {
				$caps[] = array( 'promote_users' );
			}

			return $caps;
		}

		if ( 0 === strcasecmp( '/wp/v2/comments', $route ) ) {
			return array( array( 'moderate_comments' ) );
		}
		if ( preg_match( '#^/wp/v2/comments/(\d+)$#i', $route, $m ) ) {
			return array( array( 'edit_comment', (int) $m[1] ), array( 'moderate_comments' ) );
		}

		if ( preg_match( '#^/wp/v2/(menus|menu-items|menu-locations|sidebars|widgets|widget-types|global-styles|font-families|font-collections)(/|$)#i', $route ) ) {
			return array( array( 'edit_theme_options' ) );
		}

		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			$base = DryRun::rest_path( $type );
			if ( 0 === strcasecmp( $base, $route ) ) {
				$caps = array( array( (string) ( $type->cap->create_posts ?? 'edit_posts' ) ) );
				if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) ) {
					$caps[] = array( (string) ( $type->cap->publish_posts ?? 'publish_posts' ) );
				}

				return $caps;
			}
			if ( preg_match( '#^' . preg_quote( $base, '#' ) . '/\d+$#i', $route ) ) {
				// The post itself is checked in object_caps() while it exists.
				return array( array( (string) ( $delete ? ( $type->cap->delete_posts ?? 'delete_posts' ) : ( $type->cap->edit_posts ?? 'edit_posts' ) ) ) );
			}
		}

		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $taxonomy ) {
			$base = DryRun::rest_path( $taxonomy );
			if ( 0 === strcasecmp( $base, $route ) || preg_match( '#^' . preg_quote( $base, '#' ) . '/\d+$#i', $route ) ) {
				return array( array( (string) ( $delete ? ( $taxonomy->cap->delete_terms ?? 'manage_categories' ) : ( $taxonomy->cap->edit_terms ?? 'manage_categories' ) ) ) );
			}
		}

		return null;
	}

	/**
	 * Whether the call's own permission check passes for the approver: the
	 * ability's permission callback, or the REST route's. Used for calls this
	 * class does not know. A call whose ability or route is gone would not run,
	 * so it passes.
	 *
	 * @param array $request The request row.
	 * @param int   $user_id The approver.
	 * @return bool
	 */
	private static function call_allowed( array $request, int $user_id ): bool {
		$memo = ! empty( $request['id'] ) ? (int) $request['id'] . '|' . $user_id . '|' . md5( (string) ( $request['input'] ?? '' ) ) : '';
		if ( '' !== $memo && isset( self::$allowed[ $memo ] ) ) {
			return self::$allowed[ $memo ];
		}

		$allowed = self::call_allowed_uncached( $request, $user_id );
		if ( '' !== $memo ) {
			self::$allowed[ $memo ] = $allowed;
		}

		return $allowed;
	}

	/**
	 * Answers of call_allowed() for this request of the page, by request and person.
	 *
	 * @var array<string, bool>
	 */
	private static array $allowed = array();

	/**
	 * Route tables already read, so a long queue reads them once.
	 *
	 * @var array{server: object|null, routes: array}
	 */
	private static array $routes = array(
		'server' => null,
		'routes' => array(),
	);

	/**
	 * Forgets what this request learned about routes and permission checks, for
	 * tests and long-running commands.
	 */
	public static function reset(): void {
		self::$allowed = array();
		self::$routes  = array(
			'server' => null,
			'routes' => array(),
		);
	}

	/**
	 * The handler of a REST route for a method, and what the route pattern captured.
	 *
	 * @param object|null $server REST server, or null for the current one.
	 * @param string      $route  Route, such as /wp/v2/posts/12.
	 * @param string      $method HTTP method.
	 * @return array{handler: array, matches: array}|null Null when no route takes it.
	 */
	public static function route_handler( $server, string $route, string $method ): ?array {
		if ( ! is_object( $server ) && function_exists( 'rest_get_server' ) ) {
			$server = rest_get_server();
		}
		if ( ! is_object( $server ) || ! method_exists( $server, 'get_routes' ) ) {
			return null;
		}

		// get_routes() rebuilds and filters the whole table on every call.
		if ( self::$routes['server'] !== $server ) {
			self::$routes = array(
				'server' => $server,
				'routes' => (array) $server->get_routes(),
			);
		}

		$method = strtoupper( $method );
		foreach ( self::$routes['routes'] as $pattern => $handlers ) {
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
	 * The uncached part of call_allowed().
	 *
	 * @param array $request The request row.
	 * @param int   $user_id The approver.
	 * @return bool
	 */
	private static function call_allowed_uncached( array $request, int $user_id ): bool {
		$input = json_decode( (string) ( $request['input'] ?? '' ), true );

		if ( 'ability' === ( $request['source'] ?? '' ) ) {
			$ability = AbilityGuard::find( (string) $request['target'] );

			return ! $ability || self::as_user(
				$user_id,
				static function () use ( $ability, $input ): bool {
					return AbilityGuard::permitted( $ability, $input );
				}
			);
		}

		// The tool checks its own permissions when it runs.
		if ( ToolServers\Servers::SOURCE === ( $request['source'] ?? '' ) ) {
			return true;
		}

		if ( 'rest' !== ( $request['source'] ?? '' ) || ! function_exists( 'rest_get_server' ) ) {
			return false;
		}

		$route  = (string) ( $request['target'] ?? '' );
		$method = strtoupper( (string) ( $request['method'] ?? '' ) );
		$input  = is_array( $input ) ? $input : array();
		$found  = self::route_handler( null, $route, $method );

		if ( ! $found ) {
			return true;
		}

		$handler = $found['handler'];
		if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
			return false;
		}

		$rest = new \WP_REST_Request( $method, $route );
		$rest->set_url_params( array_filter( $found['matches'], 'is_string', ARRAY_FILTER_USE_KEY ) );
		$rest->set_query_params( (array) ( $input['query'] ?? array() ) );
		$rest->set_body_params( (array) ( $input['body'] ?? array() ) );
		$rest->set_attributes( $handler );

		return self::as_user(
			$user_id,
			static function () use ( $handler, $rest ): bool {
				return true === call_user_func( $handler['permission_callback'], $rest );
			}
		);
	}

	/**
	 * Runs a check as another user, and switches back.
	 *
	 * @param int      $user_id The user.
	 * @param callable $check   The check.
	 * @return bool
	 */
	private static function as_user( int $user_id, callable $check ): bool {
		$previous = get_current_user_id();
		if ( $previous !== $user_id ) {
			wp_set_current_user( $user_id );
		}

		try {
			return (bool) $check();
		} finally {
			if ( $previous !== $user_id ) {
				wp_set_current_user( $previous );
			}
		}
	}

	/**
	 * The request parameters a REST call sent: its query and body together.
	 *
	 * @param array $request The request row.
	 * @return array
	 */
	private static function params( array $request ): array {
		$input = json_decode( (string) ( $request['input'] ?? '' ), true );
		if ( ! is_array( $input ) ) {
			return array();
		}

		return array_merge( (array) ( $input['query'] ?? array() ), (array) ( $input['body'] ?? array() ) );
	}
}
