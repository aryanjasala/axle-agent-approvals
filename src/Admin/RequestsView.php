<?php
/**
 * The Requests tab: the approval queue and one request.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Approvals;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Notifier;
use AryanX\Axle\AgentApprovals\Rehearsal;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Review;
use AryanX\Axle\AgentApprovals\Suggestions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists held requests by status, and shows one with its input, the dry-run
 * preview, and the Approve and Reject buttons.
 */
final class RequestsView {

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Allow rules the approvals suggest.
	 *
	 * @var Suggestions|null
	 */
	private ?Suggestions $suggestions;

	/**
	 * Sets up the tab.
	 *
	 * @param Requests         $requests    The approval queue.
	 * @param Suggestions|null $suggestions Allow rules the approvals suggest.
	 */
	public function __construct( Requests $requests, ?Suggestions $suggestions = null ) {
		$this->requests    = $requests;
		$this->suggestions = $suggestions;
	}

	/**
	 * Renders the list, or one request.
	 */
	public function render(): void {
		$id = Request::int( 'axle_agent_approvals_request' );
		if ( $id ) {
			$this->render_one( $id );
			return;
		}

		$this->render_list();
	}

	/**
	 * The list, filtered by status.
	 */
	private function render_list(): void {
		$status = Request::key( 'axle_agent_approvals_status' );
		$paged  = max( 1, Request::int( 'paged' ) );
		$status = 'all' === $status || in_array( $status, Requests::STATUSES, true ) ? $status : Requests::PENDING;
		$per    = Page::per_page();

		$filters = array(
			Requests::PENDING  => __( 'Waiting', 'axle-agent-approvals' ),
			Requests::EXECUTED => __( 'Executed', 'axle-agent-approvals' ),
			Requests::FAILED   => __( 'Failed', 'axle-agent-approvals' ),
			Requests::REJECTED => __( 'Rejected', 'axle-agent-approvals' ),
			Requests::EXPIRED  => __( 'Expired', 'axle-agent-approvals' ),
			'all'              => __( 'All', 'axle-agent-approvals' ),
		);
		echo '<ul class="subsubsub axle-agent-approvals-status-filter">';
		$last = array_key_last( $filters );
		foreach ( $filters as $key => $label ) {
			// As core's list tables: the bar inside the item, a space between items, so it reads "Waiting | Executed".
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a>%4$s</li>' . "\n",
				esc_url( Page::url( 'requests', array( 'axle_agent_approvals_status' => $key ) ) ),
				$key === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$key === $last ? '' : ' |'
			);
		}
		echo '</ul>';

		$found = $this->requests->query(
			array(
				'status' => 'all' === $status ? '' : $status,
				'limit'  => $per,
				'offset' => ( $paged - 1 ) * $per,
			)
		);

		$columns = array(
			'request' => __( 'Request', 'axle-agent-approvals' ),
			'agent'   => __( 'Agent', 'axle-agent-approvals' ),
			'preview' => __( 'What it does', 'axle-agent-approvals' ),
			'asked'   => __( 'Asked', 'axle-agent-approvals' ),
			'status'  => __( 'Status', 'axle-agent-approvals' ),
		);

		if ( Requests::PENDING === $status ) {
			$this->render_suggestions();
		}

		if ( ! $found['rows'] ) {
			echo '<div class="axle-empty axle-agent-approvals-empty"><p>' . esc_html( Requests::PENDING === $status ? __( 'No agent calls are waiting for approval. When a rule holds a call, it shows up here, and you can approve or reject it in one step. Rules decide which calls are held.', 'axle-agent-approvals' ) : __( 'No requests here. Pick another status above to see the rest.', 'axle-agent-approvals' ) ) . '</p>';
			if ( Requests::PENDING === $status && current_user_can( Page::settings_capability() ) ) {
				printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( Page::url( 'policies' ) ), esc_html__( 'Review the rules', 'axle-agent-approvals' ) );
			}
			echo '</div>';
			return;
		}

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Agent requests', 'axle-agent-approvals' ) );
		echo '<table class="widefat striped axle-agent-approvals-table axle-agent-approvals-stack axle-agent-approvals-requests"><thead><tr>';
		foreach ( $columns as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $found['rows'] as $row ) {
			$preview = Requests::preview( $row );
			$status  = Requests::is_overdue( $row ) ? Requests::EXPIRED : (string) $row['status'];
			$summary = Review::can( $row ) ? self::summary( $preview ) : __( 'You are not allowed to open what this call touches.', 'axle-agent-approvals' );
			printf(
				'<tr data-request="%1$d"><td data-colname="%8$s"><a class="row-title" href="%2$s">#%1$d</a> %3$s</td><td data-colname="%9$s">%4$s</td><td data-colname="%10$s">%5$s</td><td data-colname="%11$s">%6$s</td><td data-colname="%12$s">%7$s</td></tr>',
				(int) $row['id'],
				esc_url( Page::request_url( (int) $row['id'] ) ),
				wp_kses( Display::call( $row ), Display::allowed_html() ),
				esc_html( Log::identity_label( $row ) ),
				esc_html( $summary ),
				wp_kses( Display::time( (string) $row['created'] ), Display::allowed_html() ),
				wp_kses( Display::badge( $status ), Display::allowed_html() ),
				esc_attr( $columns['request'] ),
				esc_attr( $columns['agent'] ),
				esc_attr( $columns['preview'] ),
				esc_attr( $columns['asked'] ),
				esc_attr( $columns['status'] )
			);
		}
		echo '</tbody></table></div>';

		self::pagination( $found['total'], $per, $paged );
	}

	/**
	 * One request.
	 *
	 * @param int $id Request ID.
	 */
	private function render_one( int $id ): void {
		$row = $this->requests->get( $id );
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'No request with that ID.', 'axle-agent-approvals' ) . '</p>';
			return;
		}

		$status  = Requests::is_overdue( $row ) ? Requests::EXPIRED : (string) $row['status'];
		$preview = Requests::preview( $row );
		$decider = $row['decided_by'] ? get_userdata( (int) $row['decided_by'] ) : false;
		$user    = get_userdata( (int) $row['user_id'] );

		printf( '<p><a href="%1$s">%2$s %3$s</a></p>', esc_url( Page::url( 'requests' ) ), esc_html( Display::back_arrow() ), esc_html__( 'All requests', 'axle-agent-approvals' ) );
		printf( '<h2 class="axle-agent-approvals-request-title">%1$s %2$s</h2>', esc_html( sprintf( /* translators: %d: request ID. */ __( 'Request #%d', 'axle-agent-approvals' ), $id ) ), wp_kses( Display::badge( $status ), Display::allowed_html() ) );

		echo '<div class="axle-agent-approvals-columns"><div class="axle-agent-approvals-main">';

		$pending    = Requests::PENDING === $status;
		$may        = Review::can( $row );
		$partial    = array();
		$unreadable = $pending && ! empty( $row['input_unreadable'] );
		if ( ! $may ) {
			echo '<div class="notice notice-warning inline axle-agent-approvals-no-access"><p>' . esc_html__( 'This call touches something you are not allowed to open, so its preview, input and result are hidden and you cannot decide it. Ask an administrator, or someone who can edit it.', 'axle-agent-approvals' ) . '</p></div>';
		}
		if ( $may ) {
			echo '<div class="axle-card axle-agent-approvals-card axle-agent-approvals-preview"><h3 class="axle-card__title">' . esc_html( $pending ? __( 'What it would change', 'axle-agent-approvals' ) : __( 'What it was asked to change', 'axle-agent-approvals' ) ) . '</h3>';
			// Fields an approver may allow one by one: only on a request this person can decide.
			$partial = $pending && current_user_can( Notifier::capability() ) ? Approvals::partial_fields( $row ) : array();
			$this->render_preview( $preview, $pending, array_keys( $partial ) );
			$this->render_input_fields( array_diff_key( $partial, array_flip( self::row_keys( $preview ) ) ), (string) $row['input'] );
			echo '</div>';

			// Folded on phones and wherever the preview already says what changes; open when there is no preview to read instead.
			printf( '<details class="axle-card axle-agent-approvals-card axle-agent-approvals-input"%s><summary class="axle-card__title axle-agent-approvals-input__summary">%s</summary>', ! empty( $preview['supported'] ) ? '' : ' open', esc_html__( 'Input', 'axle-agent-approvals' ) );
			if ( $unreadable ) {
				echo '<p class="notice notice-warning inline axle-agent-approvals-unreadable"><span>' . esc_html( self::unreadable_message() ) . '</span></p>';
			} else {
				echo '<p class="description">' . esc_html__( 'What the agent sent. Passwords, tokens and keys are hidden here.', 'axle-agent-approvals' ) . '</p>';
			}
			if ( ! $unreadable ) {
				echo wp_kses( Display::json( \AryanX\Axle\AgentApprovals\Redactor::encode( json_decode( (string) $row['input'], true ), 'input' ) ), Display::allowed_html() );
			}
			echo '</details>';

			if ( $pending ) {
				$this->render_rehearsal( Rehearsal::last( $id ) );
			}

			if ( null !== $row['result'] && '' !== (string) $row['result'] ) {
				echo '<div class="axle-card axle-agent-approvals-card axle-agent-approvals-result"><h3 class="axle-card__title">' . esc_html__( 'Result', 'axle-agent-approvals' ) . '</h3>';
				echo wp_kses( Display::json( (string) $row['result'] ), Display::allowed_html() );
				echo '</div>';
			}
		}

		echo '</div><div class="axle-agent-approvals-side">';

		echo '<div class="axle-card axle-agent-approvals-card axle-agent-approvals-facts-card"><dl class="axle-facts axle-agent-approvals-facts">';
		$facts = array(
			__( 'Agent', 'axle-agent-approvals' )        => esc_html( Log::identity_label( $row ) ),
			__( 'Signed in as', 'axle-agent-approvals' ) => esc_html( $user ? $user->user_login : '#' . (int) $row['user_id'] ),
			__( 'Through', 'axle-agent-approvals' )      => esc_html( Display::via( (string) $row['via'] ) ),
			__( 'Call', 'axle-agent-approvals' )         => Display::call( $row ),
			__( 'Kind', 'axle-agent-approvals' )         => esc_html( Display::kind( (string) $row['kind'] ) ),
			__( 'Asked', 'axle-agent-approvals' )        => Display::time( (string) $row['created'] ),
		);
		if ( Requests::PENDING === $status ) {
			$facts[ __( 'Expires', 'axle-agent-approvals' ) ] = AxleUi::relative_time( Requests::expires_at( $row ) );
		}
		if ( $row['decided_at'] ) {
			$facts[ __( 'Decided', 'axle-agent-approvals' ) ] = Display::time( (string) $row['decided_at'] ) . ( $decider ? ' ' . esc_html( sprintf( /* translators: %s: user name. */ __( 'by %s', 'axle-agent-approvals' ), $decider->display_name ) ) : '' );
		}
		if ( '' !== (string) $row['reason'] ) {
			$facts[ __( 'Reason', 'axle-agent-approvals' ) ] = esc_html( (string) $row['reason'] );
		}
		$facts[ __( 'Session', 'axle-agent-approvals' ) ] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( Page::url( 'sessions', array( 'axle_agent_approvals_session' => (string) $row['session'] ) ) ), esc_html__( 'All calls in this session', 'axle-agent-approvals' ) );
		foreach ( $facts as $label => $value ) {
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( $label ), wp_kses( $value, Display::allowed_html() ) );
		}
		echo '</dl></div>';

		if ( Requests::PENDING === $status && $may && current_user_can( Notifier::capability() ) ) {
			$this->render_decision( $id, ! empty( $partial ), ! $unreadable );
		}

		echo '</div></div>';
	}

	/**
	 * Why a held request cannot be approved: the key its input was sealed with is gone.
	 *
	 * @return string
	 */
	public static function unreadable_message(): string {
		return __( 'What the agent sent can no longer be read, because the site keys changed after the request was held. It cannot be approved. Reject it and ask the agent to try again.', 'axle-agent-approvals' );
	}

	/**
	 * Allow rules the approvals suggest, with what each would have done. Shown
	 * only to people who may change policies, and never applied by themselves.
	 */
	private function render_suggestions(): void {
		if ( ! $this->suggestions || ! current_user_can( Page::settings_capability() ) ) {
			return;
		}

		foreach ( $this->suggestions->for_user( get_current_user_id() ) as $suggestion ) {
			$result = $suggestion['result'] ?? array(
				'days'  => 0,
				'freed' => 0,
				'other' => 0,
			);
			$key    = (string) $suggestion['key'];

			echo '<section class="axle-card axle-agent-approvals-suggestion" aria-labelledby="axle-agent-approvals-suggest-' . esc_attr( $key ) . '">';
			printf(
				'<h2 class="axle-card__title" id="axle-agent-approvals-suggest-%1$s">%2$s</h2>',
				esc_attr( $key ),
				esc_html__( 'Suggested rule', 'axle-agent-approvals' )
			);
			printf(
				'<p>%s</p>',
				sprintf(
					/* translators: 1: the call as a pattern, 2: number of approvals, 3: agent name. */
					esc_html( _n( 'You approved %1$s %2$d time for %3$s and never rejected it. Always allow it for this agent?', 'You approved %1$s %2$d times for %3$s and never rejected it. Always allow it for this agent?', (int) $suggestion['approved'], 'axle-agent-approvals' ) ),
					'<code dir="ltr">' . esc_html( (string) $suggestion['pattern'] ) . '</code>',
					(int) $suggestion['approved'],
					esc_html( (string) $suggestion['agent'] )
				)
			);

			$days = (int) $result['days'];
			if ( $days > 0 ) {
				$text = sprintf(
					/* translators: 1: calls that would run at once, 2: days of history. */
					_n( 'Over the last %2$d days, this rule would have let %1$d held call run at once.', 'Over the last %2$d days, this rule would have let %1$d held calls run at once.', (int) $result['freed'], 'axle-agent-approvals' ),
					(int) $result['freed'],
					$days
				);
				$text .= ' ' . ( (int) $result['other']
					? sprintf(
						/* translators: %d: number of calls. */
						_n( 'It would also change %d other call.', 'It would also change %d other calls.', (int) $result['other'], 'axle-agent-approvals' ),
						(int) $result['other']
					)
					: __( 'Nothing else would change.', 'axle-agent-approvals' ) );
				echo '<p class="axle-agent-approvals-suggestion-result">' . esc_html( $text ) . '</p>';
			}

			echo '<div class="axle-actions">';
			$forms = array(
				'axle_agent_approvals_accept_suggestion'  => array( 'button', __( 'Always allow it', 'axle-agent-approvals' ) ),
				'axle_agent_approvals_dismiss_suggestion' => array( 'button-link', __( 'Not now', 'axle-agent-approvals' ) ),
			);
			foreach ( $forms as $form_action => $button ) {
				printf(
					'<form method="post" action="%1$s"><input type="hidden" name="action" value="%2$s"><input type="hidden" name="axle_agent_approvals_suggestion" value="%3$s">',
					esc_url( admin_url( 'admin-post.php' ) ),
					esc_attr( $form_action ),
					esc_attr( $key )
				);
				wp_nonce_field( 'axle_agent_approvals_suggestion_' . $key );
				printf( '<button type="submit" class="%1$s">%2$s</button></form>', esc_attr( $button[0] ), esc_html( $button[1] ) );
			}
			echo '</div></section>';
		}
	}

	/**
	 * The preview's summary, without the advice to check the input that requests
	 * held by version 1.0.0 stored in it.
	 *
	 * @param array $preview Stored preview.
	 * @return string
	 */
	public static function summary( array $preview ): string {
		$summary = (string) ( $preview['summary'] ?? '' );
		$advice  = ' ' . __( 'Check the input below before you approve it.', 'axle-agent-approvals' );

		return substr( $summary, -strlen( $advice ) ) === $advice ? substr( $summary, 0, -strlen( $advice ) ) : $summary;
	}

	/**
	 * The preview: summary, the object and the field changes.
	 *
	 * @param array $preview Stored preview.
	 * @param bool  $pending Whether the request still waits for a decision.
	 * @param array $allowable Input keys the approver may allow one by one.
	 */
	private function render_preview( array $preview, bool $pending = true, array $allowable = array() ): void {
		if ( ! empty( $preview['_truncated'] ) ) {
			echo '<p>' . esc_html__( 'The preview was too big to store.', 'axle-agent-approvals' ) . '</p>';
			return;
		}

		printf( '<p class="axle-agent-approvals-summary%1$s">%2$s</p>', empty( $preview['supported'] ) ? ' axle-agent-approvals-summary--none' : '', esc_html( self::summary( $preview ) ) );
		if ( empty( $preview['supported'] ) && $pending ) {
			echo '<p class="description axle-agent-approvals-check-input">' . esc_html__( 'Check the input below before you approve it.', 'axle-agent-approvals' ) . '</p>';
		}

		if ( ! empty( $preview['object']['url'] ) ) {
			printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( (string) $preview['object']['url'] ), esc_html( sprintf( /* translators: %s: item name. */ __( 'Open "%s"', 'axle-agent-approvals' ), (string) $preview['object']['label'] ) ) );
		}

		$changes = isset( $preview['changes'] ) && is_array( $preview['changes'] ) ? $preview['changes'] : array();
		if ( ! $changes ) {
			return;
		}

		if ( array_intersect( self::row_keys( $preview ), $allowable ) ) {
			echo '<p class="description">' . esc_html__( 'Untick a field to leave it out. The call then runs with the fields that stay ticked, and the request records what was left out.', 'axle-agent-approvals' ) . '</p>';
		}

		// One block per field, each side labelled: reads the same on a phone as on a wide screen.
		printf( '<div class="axle-agent-approvals-diff" role="group" aria-label="%s">', esc_attr__( 'Fields this call would change', 'axle-agent-approvals' ) );
		foreach ( $changes as $change ) {
			$before = (string) ( $change['before'] ?? '' );
			$after  = (string) ( $change['after'] ?? '' );
			printf( '<div class="axle-agent-approvals-field"><h4 class="axle-agent-approvals-field__name">%s</h4>', esc_html( (string) $change['field'] ) );
			if ( ! empty( $change['key'] ) && in_array( (string) $change['key'], $allowable, true ) ) {
				printf(
					'<label class="axle-agent-approvals-allow"><input type="checkbox" name="axle_agent_approvals_allow[]" value="%1$s" form="axle-agent-approvals-approve-form" checked> %2$s<span class="screen-reader-text"> %3$s</span></label>',
					esc_attr( (string) $change['key'] ),
					esc_html__( 'Allow', 'axle-agent-approvals' ),
					esc_html( (string) $change['field'] )
				);
			}
			printf(
				'<div class="axle-diff axle-diff--labelled axle-agent-approvals-field__diff" dir="auto"><del data-label="%3$s">%1$s</del><ins data-label="%4$s">%2$s</ins></div></div>',
				'' === $before ? '<em>' . esc_html__( 'empty', 'axle-agent-approvals' ) . '</em>' : esc_html( $before ),
				'' === $after ? '<em>' . esc_html__( 'empty', 'axle-agent-approvals' ) . '</em>' : esc_html( $after ),
				esc_attr__( 'Before', 'axle-agent-approvals' ),
				esc_attr__( 'After', 'axle-agent-approvals' )
			);
		}
		echo '</div>';
	}

	/**
	 * The input keys the preview's rows name.
	 *
	 * @param array $preview Stored preview.
	 * @return string[]
	 */
	private static function row_keys( array $preview ): array {
		return array_map( 'strval', array_column( isset( $preview['changes'] ) && is_array( $preview['changes'] ) ? $preview['changes'] : array(), 'key' ) );
	}

	/**
	 * Allow boxes for the input fields that have no row in the preview, each with what the agent sent.
	 *
	 * @param array<string, string> $fields Input key to name.
	 * @param string                $input  The input as sent (JSON).
	 */
	private function render_input_fields( array $fields, string $input ): void {
		if ( ! $fields ) {
			return;
		}

		$sent = (array) json_decode( \AryanX\Axle\AgentApprovals\Redactor::encode( json_decode( $input, true ), 'input' ), true );

		echo '<p class="description">' . esc_html__( 'Untick a field of what the agent sent to leave it out. The call then runs with the fields that stay ticked. Without a field that sets a limit or a filter it can change more than you expect. The request records what was left out.', 'axle-agent-approvals' ) . '</p>';
		printf( '<div class="axle-agent-approvals-diff" role="group" aria-label="%s">', esc_attr__( 'Fields the agent sent', 'axle-agent-approvals' ) );
		foreach ( $fields as $key => $label ) {
			$value = $sent[ $key ] ?? '';
			$value = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
			printf(
				'<div class="axle-agent-approvals-field"><h4 class="axle-agent-approvals-field__name">%1$s</h4><label class="axle-agent-approvals-allow"><input type="checkbox" name="axle_agent_approvals_allow[]" value="%2$s" form="axle-agent-approvals-approve-form" checked> %3$s<span class="screen-reader-text"> %1$s</span></label><p dir="auto"><code>%4$s</code></p></div>',
				esc_html( (string) $label ),
				esc_attr( (string) $key ),
				esc_html__( 'Allow', 'axle-agent-approvals' ),
				esc_html( function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $value, 0, 200, '…' ) : substr( $value, 0, 200 ) )
			);
		}
		echo '</div>';
	}

	/**
	 * Approve and Reject.
	 *
	 * @param int  $id      Request ID.
	 * @param bool $partial Whether the preview fields can be allowed one by one.
	 * @param bool $can_approve Whether the request can be approved. False when its input cannot be read.
	 */
	private function render_decision( int $id, bool $partial = false, bool $can_approve = true ): void {
		echo '<div class="axle-card axle-agent-approvals-card axle-agent-approvals-decide"><h3 class="axle-card__title">' . esc_html__( 'Decide', 'axle-agent-approvals' ) . '</h3>';
		if ( $can_approve ) {
			echo '<p class="description">' . esc_html__( 'Approving runs the call now, as the user the agent signed in as.', 'axle-agent-approvals' ) . '</p>';

			printf(
				'<form method="post" id="axle-agent-approvals-approve-form" action="%1$s"><input type="hidden" name="action" value="axle_agent_approvals_decide"><input type="hidden" name="axle_agent_approvals_request" value="%2$d"><input type="hidden" name="axle_agent_approvals_decision" value="approve">%3$s',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $id,
				$partial ? '<input type="hidden" name="axle_agent_approvals_partial" value="1">' : ''
			);
			wp_nonce_field( 'axle_agent_approvals_decide_' . $id );
			printf(
				'<p><button type="submit" class="button button-primary axle-agent-approvals-approve" data-axle-agent-approvals-confirm="%1$s" data-axle-agent-approvals-action="approve">%2$s</button></p></form>',
				esc_attr__( 'Approving runs this call now, as the user the agent signed in as. It cannot be undone from here.', 'axle-agent-approvals' ),
				esc_html__( 'Approve and run', 'axle-agent-approvals' )
			);
		}

		printf(
			'<form method="post" action="%1$s" class="axle-agent-approvals-reject"><input type="hidden" name="action" value="axle_agent_approvals_decide"><input type="hidden" name="axle_agent_approvals_request" value="%2$d"><input type="hidden" name="axle_agent_approvals_decision" value="reject">',
			esc_url( admin_url( 'admin-post.php' ) ),
			(int) $id
		);
		wp_nonce_field( 'axle_agent_approvals_decide_' . $id );
		printf(
			'<p><label for="axle-agent-approvals-reason">%1$s</label><textarea id="axle-agent-approvals-reason" name="axle_agent_approvals_reason" rows="3" class="large-text"></textarea></p><p><button type="submit" class="button axle-button--danger axle-agent-approvals-reject-button" data-axle-agent-approvals-confirm="%2$s" data-axle-agent-approvals-action="reject">%3$s</button></p></form>',
			esc_html__( 'Reason, shown to the agent', 'axle-agent-approvals' ),
			esc_attr__( 'Rejecting tells the agent your reason. A rejected call cannot be approved later.', 'axle-agent-approvals' ),
			esc_html__( 'Reject this call', 'axle-agent-approvals' )
		);

		if ( ! $can_approve ) {
			echo '</div>';
			return;
		}

		// A rehearsal runs the call for real and rolls it back: only offered where it can be rolled back.
		$can = Rehearsal::available();
		echo '<hr>';
		if ( $can['ok'] ) {
			printf(
				'<form method="post" action="%1$s" class="axle-agent-approvals-rehearse"><input type="hidden" name="action" value="axle_agent_approvals_rehearse"><input type="hidden" name="axle_agent_approvals_request" value="%2$d">',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $id
			);
			wp_nonce_field( 'axle_agent_approvals_rehearse_' . $id );
			printf(
				'<p class="description">%1$s %4$s</p><p><button type="submit" class="button axle-agent-approvals-rehearse-button" data-axle-agent-approvals-confirm="%2$s" data-axle-agent-approvals-action="rehearse">%3$s</button></p></form>',
				esc_html__( 'Not sure what it really does? Run it as a rehearsal: its database changes are rolled back, web requests, emails and file changes made through WordPress are blocked, and you see what it did.', 'axle-agent-approvals' ),
				esc_attr__( 'This runs the call now, as the user the agent signed in as, and rolls its database changes back. A file it writes or deletes with plain PHP really changes, and anything that leaves WordPress without using its HTTP API is not stopped.', 'axle-agent-approvals' ),
				esc_html__( 'Run in rehearsal', 'axle-agent-approvals' ),
				esc_html( Rehearsal::limits_note() )
			);
		} else {
			echo '<p class="description axle-agent-approvals-rehearse-off">' . esc_html( $can['reason'] ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * What the last rehearsal of a request did.
	 *
	 * @param array|null $report The report, if there is one.
	 */
	private function render_rehearsal( ?array $report ): void {
		if ( ! $report ) {
			return;
		}

		echo '<div class="axle-card axle-agent-approvals-card axle-agent-approvals-rehearsal"><h3 class="axle-card__title">' . esc_html__( 'Rehearsal', 'axle-agent-approvals' ) . '</h3>';
		echo '<p>' . esc_html(
			'ok' === $report['status']
				? __( 'The call ran and would have succeeded. Everything below was rolled back.', 'axle-agent-approvals' )
				/* translators: %s: error message. */
				: sprintf( __( 'The call ran and failed: %s Everything below was rolled back.', 'axle-agent-approvals' ), '' !== (string) $report['result'] ? (string) $report['result'] : (string) $report['code'] )
		) . '</p>';

		if ( $report['tables'] ) {
			echo '<table class="widefat striped axle-agent-approvals-rehearsal-tables"><thead><tr><th scope="col">' . esc_html__( 'Table', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Inserted', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Updated', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Deleted', 'axle-agent-approvals' ) . '</th></tr></thead><tbody>';
			foreach ( $report['tables'] as $table => $counts ) {
				printf( '<tr><th scope="row">%1$s</th><td>%2$d</td><td>%3$d</td><td>%4$d</td></tr>', esc_html( (string) $table ), (int) $counts['insert'], (int) $counts['update'], (int) $counts['delete'] );
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'It wrote nothing to the database.', 'axle-agent-approvals' ) . '</p>';
		}

		$lists = array(
			__( 'Settings written', 'axle-agent-approvals' ) => $report['options'],
			__( 'Posts written', 'axle-agent-approvals' ) => array_map( 'strval', $report['posts'] ),
			__( 'Web requests blocked', 'axle-agent-approvals' ) => $report['http'],
		);
		echo '<dl class="axle-facts">';
		foreach ( $lists as $label => $items ) {
			if ( $items ) {
				printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( (string) $label ), esc_html( implode( ', ', $items ) ) );
			}
		}
		if ( ! empty( $report['files'] ) ) {
			$labels = array(
				'write'       => __( 'write', 'axle-agent-approvals' ),
				'move'        => __( 'move', 'axle-agent-approvals' ),
				'delete'      => __( 'delete', 'axle-agent-approvals' ),
				'folder'      => __( 'create folder', 'axle-agent-approvals' ),
				'permissions' => __( 'change permissions', 'axle-agent-approvals' ),
				'upload'      => __( 'upload', 'axle-agent-approvals' ),
				'image'       => __( 'use the image editor', 'axle-agent-approvals' ),
			);
			$files  = array();
			foreach ( $report['files'] as $file ) {
				$files[] = trim( ( $labels[ $file['action'] ] ?? $file['action'] ) . ' ' . $file['path'] );
			}
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html__( 'File changes blocked', 'axle-agent-approvals' ), esc_html( implode( ', ', $files ) ) );
		}
		if ( $report['mail'] ) {
			printf( '<dt>%1$s</dt><dd>%2$d</dd>', esc_html__( 'Emails blocked', 'axle-agent-approvals' ), (int) $report['mail'] );
		}
		echo '</dl>';

		foreach ( $report['notes'] as $note ) {
			echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Previous and next page links.
	 *
	 * @param int $total Rows.
	 * @param int $per   Rows per page.
	 * @param int $paged Current page.
	 */
	public static function pagination( int $total, int $per, int $paged ): void {
		$pages = (int) ceil( $total / $per );
		if ( $pages <= 1 ) {
			return;
		}

		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		/* translators: 1: current page, 2: number of pages. */
		echo '<span class="displaying-num">' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'axle-agent-approvals' ), $paged, $pages ) ) . '</span> ';
		if ( $paged > 1 ) {
			printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( add_query_arg( 'paged', $paged - 1 ) ), esc_html__( 'Newer', 'axle-agent-approvals' ) );
		}
		if ( $paged < $pages ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( add_query_arg( 'paged', $paged + 1 ) ), esc_html__( 'Older', 'axle-agent-approvals' ) );
		}
		echo '</div></div>';
	}
}
