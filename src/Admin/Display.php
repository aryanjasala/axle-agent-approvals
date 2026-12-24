<?php
/**
 * Small formatting helpers for the screens.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\ToolServers\Servers;

defined( 'ABSPATH' ) || exit;

/**
 * Dates, outcome badges and JSON blocks, escaped for output.
 */
final class Display {

	/**
	 * The markup the helpers below build, for wp_kses() where it is printed.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'span'   => array(
				'class' => true,
			),
			'time'   => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
			'code'   => array(
				'dir' => true,
			),
			'a'      => array(
				'href'  => true,
				'class' => true,
			),
			'pre'    => array(
				'class' => true,
				'dir'   => true,
			),
			'em'     => array(),
			'strong' => array(),
		);
	}

	/**
	 * A stored UTC datetime as "5 minutes ago", with the exact time on hover.
	 *
	 * @param string|null $datetime Y-m-d H:i:s in UTC.
	 * @param string      $fallback What to show when there is no time.
	 * @return string Escaped HTML.
	 */
	public static function time( ?string $datetime, string $fallback = '' ): string {
		return AxleUi::relative_time( $datetime ? (int) strtotime( $datetime . ' UTC' ) : 0, $fallback );
	}

	/**
	 * The status to show for a request. An approved tool call may still wait for
	 * its agent to send it again.
	 *
	 * @param array $row Request row.
	 * @return string
	 */
	public static function request_status( array $row ): string {
		if ( Requests::is_overdue( $row ) ) {
			return Requests::EXPIRED;
		}

		if ( Requests::APPROVED === $row['status'] && Servers::SOURCE === ( $row['source'] ?? '' ) ) {
			$pass = (array) json_decode( (string) ( $row['result'] ?? '' ), true );
			if ( isset( $pass['until'] ) ) {
				return (int) $pass['until'] < time() ? 'unused' : 'waiting';
			}
		}

		return (string) $row['status'];
	}

	/**
	 * A colored badge for an outcome or status.
	 *
	 * @param string $value Outcome or status.
	 * @return string Escaped HTML.
	 */
	public static function badge( string $value ): string {
		return sprintf( '<span class="axle-badge axle-badge--%3$s axle-agent-approvals-badge axle-agent-approvals-badge--%1$s">%2$s</span>', esc_attr( sanitize_html_class( $value ) ), esc_html( self::outcome( $value ) ), esc_attr( self::tone( $value ) ) );
	}

	/**
	 * The Axle tone of an outcome or status.
	 *
	 * @param string $value Outcome or status.
	 * @return string good, warning, error, info or neutral.
	 */
	public static function tone( string $value ): string {
		$tones = array(
			'allowed'  => 'good',
			'executed' => 'good',
			'approved' => 'good',
			'held'     => 'warning',
			'pending'  => 'info',
			'denied'   => 'error',
			'failed'   => 'error',
			'refused'  => 'error',
			'waiting'  => 'info',
			'unused'   => 'neutral',
		);

		return $tones[ $value ] ?? 'neutral';
	}

	/**
	 * An outcome or status in words.
	 *
	 * @param string $value Outcome or status.
	 * @return string
	 */
	public static function outcome( string $value ): string {
		$labels = array(
			'allowed'  => __( 'Allowed', 'axle-agent-approvals' ),
			'denied'   => __( 'Denied', 'axle-agent-approvals' ),
			'held'     => __( 'Held', 'axle-agent-approvals' ),
			'executed' => __( 'Executed', 'axle-agent-approvals' ),
			'failed'   => __( 'Failed', 'axle-agent-approvals' ),
			'pending'  => __( 'Pending', 'axle-agent-approvals' ),
			'approved' => __( 'Approved', 'axle-agent-approvals' ),
			'rejected' => __( 'Rejected', 'axle-agent-approvals' ),
			'expired'  => __( 'Expired', 'axle-agent-approvals' ),
			'refused'  => __( 'Refused', 'axle-agent-approvals' ),
			'waiting'  => __( 'Approved, waiting for the agent', 'axle-agent-approvals' ),
			'unused'   => __( 'Approved, not used in time', 'axle-agent-approvals' ),
		);

		return $labels[ $value ] ?? $value;
	}

	/**
	 * How a call came in, in words.
	 *
	 * @param string $via Stored value: app-password, mcp, abilities-api (older entries), custom, or a label from axle_agent_approvals_agent_routes.
	 * @return string
	 */
	public static function via( string $via ): string {
		/**
		 * Filters the names shown for how an agent call came in.
		 *
		 * @param array<string, string> $labels Stored value => label.
		 */
		$labels = (array) apply_filters(
			'axle_agent_approvals_via_labels',
			array(
				'app-password'  => __( 'Application password', 'axle-agent-approvals' ),
				'mcp'           => __( 'MCP', 'axle-agent-approvals' ),
				'abilities-api' => __( 'Abilities API', 'axle-agent-approvals' ),
				'custom'        => __( 'Custom code', 'axle-agent-approvals' ),
				'xml-rpc'       => __( 'XML-RPC', 'axle-agent-approvals' ),
			)
		);

		if ( '' === $via ) {
			return '';
		}

		$label = trim( (string) ( $labels[ $via ] ?? '' ) );

		return '' !== $label ? $label : ucfirst( str_replace( array( '-', '_' ), ' ', $via ) );
	}

	/**
	 * A stored result code for a table cell: in words when there are words for
	 * it, otherwise the code itself.
	 *
	 * @param string $code Result code.
	 * @return string Escaped HTML.
	 */
	public static function result_html( string $code ): string {
		$label = self::result( $code );

		return $label === $code ? '<code dir="ltr">' . esc_html( $code ) . '</code>' : esc_html( $label );
	}

	/**
	 * A stored result code, in words.
	 *
	 * @param string $code ok, an error code, or http_<status>.
	 * @return string
	 */
	public static function result( string $code ): string {
		/**
		 * Filters the words shown for the result codes in the Activity tab.
		 *
		 * @param array<string, string> $labels Result code => label. Codes not in
		 *                                      the list are shown as they are.
		 */
		$labels = (array) apply_filters(
			'axle_agent_approvals_result_labels',
			array(
				'ok'                                  => __( 'OK', 'axle-agent-approvals' ),
				'axle_agent_approvals_pending'        => __( 'Waiting for approval', 'axle-agent-approvals' ),
				'axle_agent_approvals_denied'         => __( 'Refused by a rule', 'axle-agent-approvals' ),
				'axle_agent_approvals_paused'         => __( 'Agent writes are paused', 'axle-agent-approvals' ),
				'axle_agent_approvals_rate_limited'   => __( 'Over the rate limit', 'axle-agent-approvals' ),
				'axle_agent_approvals_exception'      => __( 'The call threw an error', 'axle-agent-approvals' ),
				'axle_agent_approvals_xmlrpc_refused' => __( 'Sign-in refused', 'axle-agent-approvals' ),
				'axle_read_only_mode'                 => __( 'Refused: the site is frozen', 'axle-agent-approvals' ),
				'site_read_only_mode'                 => __( 'Refused: the site is frozen', 'axle-agent-approvals' ),
				'rest_forbidden'                      => __( 'Not allowed', 'axle-agent-approvals' ),
				'rest_no_route'                       => __( 'No such route', 'axle-agent-approvals' ),
				'rest_invalid_param'                  => __( 'Invalid input', 'axle-agent-approvals' ),
				'ability_invalid_input'               => __( 'Invalid input', 'axle-agent-approvals' ),
				'ability_invalid_permissions'         => __( 'Not allowed', 'axle-agent-approvals' ),
			)
		);

		$label = trim( (string) ( $labels[ $code ] ?? '' ) );
		if ( '' !== $label ) {
			return $label;
		}

		if ( preg_match( '/^http_(\d{3})$/', $code, $m ) ) {
			/* translators: %s: HTTP status code. */
			return sprintf( __( 'HTTP %s', 'axle-agent-approvals' ), $m[1] );
		}

		return $code;
	}

	/**
	 * Pretty-printed JSON in a pre block.
	 *
	 * @param string|null $json Stored JSON.
	 * @return string Escaped HTML.
	 */
	public static function json( ?string $json ): string {
		$data = json_decode( (string) $json, true );
		if ( null === $data && 'null' !== trim( (string) $json ) ) {
			return '<pre class="axle-agent-approvals-json" dir="ltr">' . esc_html( (string) $json ) . '</pre>';
		}

		return '<pre class="axle-agent-approvals-json" dir="ltr">' . esc_html( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre>';
	}

	/**
	 * The call: method and target.
	 *
	 * @param array $row Log or request row.
	 * @return string Escaped HTML.
	 */
	public static function call( array $row ): string {
		$method = (string) $row['method'];

		return ( '' !== $method && 'rest' === $row['source'] ? '<span class="axle-badge axle-badge--neutral axle-agent-approvals-method">' . esc_html( $method ) . '</span> ' : '' ) . '<code dir="ltr">' . esc_html( (string) $row['target'] ) . '</code>' . self::through( $row );
	}

	/**
	 * Which plugin's server a tool call went through.
	 *
	 * @param array $row Log or request row.
	 * @return string Escaped HTML, or empty.
	 */
	private static function through( array $row ): string {
		$name = Servers::SOURCE === ( $row['source'] ?? '' ) ? Servers::label_of( (string) $row['target'] ) : '';

		/* translators: %s: plugin name, such as AI Engine. */
		return '' === $name ? '' : ' <span class="description">' . esc_html( sprintf( __( 'through %s', 'axle-agent-approvals' ), $name ) ) . '</span>';
	}

	/**
	 * The "back to the list" arrow, pointing the right way in right-to-left languages.
	 *
	 * @return string The arrow character.
	 */
	public static function back_arrow(): string {
		return function_exists( 'is_rtl' ) && is_rtl() ? "\u{2192}" : "\u{2190}";
	}

	/**
	 * Readable kind of call.
	 *
	 * @param string $kind readonly, write, destructive or unknown.
	 * @return string
	 */
	public static function kind( string $kind ): string {
		$labels = array(
			'readonly'    => __( 'Read', 'axle-agent-approvals' ),
			'write'       => __( 'Write', 'axle-agent-approvals' ),
			'destructive' => __( 'Destructive', 'axle-agent-approvals' ),
			'unknown'     => __( 'Unlabelled', 'axle-agent-approvals' ),
		);

		return $labels[ $kind ] ?? $kind;
	}

	/**
	 * Readable reason for a decision.
	 *
	 * @param string                $reason   Stored reason.
	 * @param array<string, string> $patterns Rule patterns by rule ID.
	 * @return string
	 */
	public static function reason( string $reason, array $patterns = array() ): string {
		if ( 0 === strpos( $reason, 'rule:' ) ) {
			$id = substr( $reason, 5 );
			/* translators: %s: rule pattern, or its ID when the rule was removed. */
			return sprintf( __( 'Rule %s', 'axle-agent-approvals' ), $patterns[ $id ] ?? $id );
		}

		$labels = array(
			'paused'              => __( 'Paused', 'axle-agent-approvals' ),
			'self'                => __( 'Changes Axle Agent Approvals itself', 'axle-agent-approvals' ),
			'rate_limit'          => __( 'Rate limit', 'axle-agent-approvals' ),
			'default'             => __( 'Default', 'axle-agent-approvals' ),
			'approved'            => __( 'Approved', 'axle-agent-approvals' ),
			'filter'              => __( 'Custom code', 'axle-agent-approvals' ),
			'refused'             => __( 'Another plugin', 'axle-agent-approvals' ),
			'xmlrpc_off'          => __( 'Application passwords cannot use XML-RPC', 'axle-agent-approvals' ),
			'xmlrpc_rules'        => __( 'This password has rules, so no XML-RPC', 'axle-agent-approvals' ),
			// A refusal by another plugin stores its error code as the reason.
			'axle_read_only_mode' => __( 'Axle Read-Only Mode freeze', 'axle-agent-approvals' ),
			'site_read_only_mode' => __( 'Axle Read-Only Mode freeze', 'axle-agent-approvals' ),
		);

		if ( isset( $labels[ $reason ] ) ) {
			return $labels[ $reason ];
		}

		$result = self::result( $reason );

		return $result !== $reason ? $result : $reason;
	}
}
