<?php
/**
 * Decides what happens to each agent call.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

use const AryanX\Axle\AgentApprovals\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * The policy engine.
 *
 * In order: the pause refuses every write; the rate limit refuses calls over
 * the limit; a REST call that would deactivate, delete or update this plugin
 * waits for a person; then the first matching rule of the most specific
 * scope (agent, then user, then role, then every agent); then the default for
 * the kind of call. The axle_agent_approvals_policy filter has the last word,
 * except that it cannot let a write through while agents are paused.
 */
final class Policy {

	/**
	 * Settings and rules.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The log, for the rate limit.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Sets up the engine.
	 *
	 * @param Settings $settings Settings and rules.
	 * @param Log      $log      The log, for the rate limit.
	 */
	public function __construct( Settings $settings, Log $log ) {
		$this->settings = $settings;
		$this->log      = $log;
	}

	/**
	 * Decides a call.
	 *
	 * @param array $call     source (ability or rest), target, method, kind (readonly, write or destructive), input.
	 * @param array $identity key, label, user_id, via, session.
	 * @return array{action: string, reason: string, rule: array|null}
	 */
	public function decide( array $call, array $identity ): array {
		$decision = $this->evaluate( $call, $identity );

		/**
		 * Filters the final decision for an agent call.
		 *
		 * @param array $decision action (allow, deny or require_approval), reason
		 *                        (paused, rate_limit, self, rule or default) and rule
		 *                        (the matching rule, or null).
		 * @param array $call     source (ability or rest), target (ability name or
		 *                        REST route), method, kind (readonly, write or
		 *                        destructive) and input.
		 * @param array $identity The agent: key, label, user_id, via and session.
		 */
		$filtered = (array) apply_filters( 'axle_agent_approvals_policy', $decision, $call, $identity );

		if ( isset( $filtered['action'] ) && in_array( $filtered['action'], Settings::ACTIONS, true ) ) {
			$decision = array(
				'action' => $filtered['action'],
				'reason' => isset( $filtered['reason'] ) ? sanitize_key( (string) $filtered['reason'] ) : 'filter',
				'rule'   => isset( $filtered['rule'] ) && is_array( $filtered['rule'] ) ? $filtered['rule'] : null,
			);
		}

		// The pause is the emergency stop: nothing may write while it is on.
		if ( Settings::ALLOW === $decision['action'] && 'readonly' !== $call['kind'] && $this->settings->is_paused() ) {
			$decision = array(
				'action' => Settings::DENY,
				'reason' => 'paused',
				'rule'   => null,
			);
		}

		return $decision;
	}

	/**
	 * The decision before the filter, from the live settings and the log.
	 *
	 * @param array $call     The call.
	 * @param array $identity The agent.
	 * @return array{action: string, reason: string, rule: array|null}
	 */
	private function evaluate( array $call, array $identity ): array {
		$policy = array(
			'rules'      => $this->settings->all_rules(),
			'defaults'   => $this->settings->default_rules(),
			'rate_limit' => $this->settings->rate_limit( (string) $identity['key'] ),
		);

		// The pause does not need the log, so it is only read when a limit is set.
		$limit  = (int) $policy['rate_limit'];
		$recent = 0;
		if ( $limit > 0 && ! ( 'readonly' !== $call['kind'] && $this->settings->is_paused() ) ) {
			// The log only sees a call once it finished, so parallel calls are counted here as well.
			$recent = max( $this->log->recent_calls( (string) $identity['key'] ), $this->log->burst( (string) $identity['key'] ) );
		}

		$decision = self::resolve(
			$call,
			$identity,
			$policy,
			array(
				'paused' => $this->settings->is_paused(),
				'recent' => $recent,
			)
		);

		if ( $limit > 0 && ! in_array( $decision['reason'], array( 'rate_limit', 'paused' ), true ) && Settings::DENY !== $decision['action'] ) {
			$this->log->burst( (string) $identity['key'], true );
		}

		return $decision;
	}

	/**
	 * The pure decision: the same code answers a live call and a replay of a
	 * logged one.
	 *
	 * @param array $call     The call: source, target, method, kind, input.
	 * @param array $identity The agent: key, user_id.
	 * @param array $policy   rules (each with scope, subject, pattern, action), defaults (action per kind) and rate_limit (calls per minute, 0 for none).
	 * @param array $state    paused (bool) and recent (calls this agent made in the last minute).
	 * @return array{action: string, reason: string, rule: array|null}
	 */
	public static function resolve( array $call, array $identity, array $policy, array $state ): array {
		if ( 'readonly' !== $call['kind'] && ! empty( $state['paused'] ) ) {
			return self::decision( Settings::DENY, 'paused' );
		}

		$limit = (int) ( $policy['rate_limit'] ?? 0 );
		if ( $limit > 0 && (int) ( $state['recent'] ?? 0 ) >= $limit ) {
			return self::decision( Settings::DENY, 'rate_limit' );
		}

		// An agent may not switch off what governs it without a person saying yes.
		// Only agent calls reach the policy: a person in wp-admin is never held.
		if ( 'readonly' !== $call['kind'] && self::targets_self( $call ) ) {
			return self::decision( Settings::REQUIRE_APPROVAL, 'self' );
		}

		$rule = self::first_match( $call, $identity, (array) ( $policy['rules'] ?? array() ) );
		if ( $rule ) {
			return self::decision( $rule['action'], 'rule', $rule );
		}

		$defaults = (array) ( $policy['defaults'] ?? array() );
		$kind     = in_array( $call['kind'], Settings::KINDS, true ) ? $call['kind'] : 'write';

		return self::decision( $defaults[ $kind ] ?? Settings::defaults()['defaults'][ $kind ], 'default' );
	}

	/**
	 * The first matching rule of the most specific scope.
	 *
	 * @param array   $call     The call.
	 * @param array   $identity The agent.
	 * @param array[] $rules    Rules.
	 * @return array|null
	 */
	public function match( array $call, array $identity, array $rules ): ?array {
		return self::first_match( $call, $identity, $rules );
	}

	/**
	 * The first matching rule of the most specific scope.
	 *
	 * @param array   $call     The call.
	 * @param array   $identity The agent.
	 * @param array[] $rules    Rules.
	 * @return array|null
	 */
	public static function first_match( array $call, array $identity, array $rules ): ?array {
		foreach ( Settings::SCOPES as $scope ) {
			foreach ( $rules as $rule ) {
				if ( $rule['scope'] === $scope && self::applies_to( $rule, $identity ) && self::pattern_matches( (string) $rule['pattern'], (string) $call['target'], (string) $call['method'] ) ) {
					return $rule;
				}
			}
		}

		return null;
	}

	/**
	 * Whether a rule's scope covers the agent.
	 *
	 * @param array $rule     Rule.
	 * @param array $identity The agent.
	 * @return bool
	 */
	public static function applies_to( array $rule, array $identity ): bool {
		$subject = (string) $rule['subject'];
		$user_id = (int) $identity['user_id'];

		switch ( $rule['scope'] ) {
			case 'agent':
				return $identity['key'] === $subject || 'app:' . $subject === $identity['key'];
			case 'user':
				if ( ctype_digit( $subject ) ) {
					return (int) $subject === $user_id;
				}
				$user = $user_id ? get_userdata( $user_id ) : false;
				return $user && ( $user->user_login === $subject || $user->user_email === $subject );
			case 'role':
				$user = $user_id ? get_userdata( $user_id ) : false;
				return $user && in_array( $subject, (array) $user->roles, true );
			default:
				return true;
		}
	}

	/**
	 * Whether a rule pattern matches a target.
	 *
	 * "*" matches anything, including slashes, "?" one character. A pattern may
	 * start with HTTP methods, such as "DELETE /wp/v2/*" or "POST|PUT /wp/v2/users*",
	 * which then only match REST calls with that method.
	 *
	 * @param string $pattern Pattern.
	 * @param string $target  Ability name or REST route.
	 * @param string $method  HTTP method, empty for abilities run from PHP.
	 * @return bool
	 */
	public static function pattern_matches( string $pattern, string $target, string $method ): bool {
		$pattern = trim( $pattern );

		if ( preg_match( '/^([A-Za-z]+(?:\|[A-Za-z]+)*)\s+(\S.*)$/', $pattern, $parts ) ) {
			$methods = explode( '|', strtoupper( $parts[1] ) );
			if ( ! in_array( strtoupper( $method ), $methods, true ) ) {
				return false;
			}
			$pattern = $parts[2];
		}

		$regex = '#^' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '#' ) ) . '$#i';

		return (bool) preg_match( $regex, $target );
	}

	/**
	 * Whether a call goes to this plugin's own entry in the REST plugins
	 * endpoint, which deactivates, deletes or updates it.
	 *
	 * @param array $call The call.
	 * @return bool
	 */
	public static function targets_self( array $call ): bool {
		// A tool of another server that names this plugin or its options.
		if ( ToolServers\Servers::SOURCE === ( $call['source'] ?? '' ) ) {
			return 1 === preg_match( '/axle[-_]agent[-_]approvals/i', (string) wp_json_encode( $call['input'] ?? null ) )
				&& 1 === preg_match( '/(plugin|option|file|theme|query|sql)/i', (string) ( $call['target'] ?? '' ) )
				&& (bool) apply_filters( 'axle_agent_approvals_hold_self_changes', true, $call );
		}

		if ( 'rest' !== ( $call['source'] ?? '' ) ) {
			return false;
		}

		$self = basename( dirname( PLUGIN_FILE ) ) . '/' . basename( PLUGIN_FILE, '.php' );
		if ( 1 !== preg_match( '#^/wp/v2/plugins/' . preg_quote( $self, '#' ) . '/?$#i', rawurldecode( (string) ( $call['target'] ?? '' ) ) ) ) {
			return false;
		}

		/**
		 * Filters whether an agent's REST call that would deactivate, delete or
		 * update this plugin waits for a person. It never applies to people
		 * signed in to wp-admin, whose calls are not agent calls.
		 *
		 * @param bool  $hold Default true.
		 * @param array $call The call.
		 */
		return (bool) apply_filters( 'axle_agent_approvals_hold_self_changes', true, $call );
	}

	/**
	 * Builds a decision.
	 *
	 * @param string     $action Action.
	 * @param string     $reason Why.
	 * @param array|null $rule   Matching rule.
	 * @return array{action: string, reason: string, rule: array|null}
	 */
	private static function decision( string $action, string $reason, ?array $rule = null ): array {
		return array(
			'action' => $action,
			'reason' => $reason,
			'rule'   => $rule,
		);
	}
}
