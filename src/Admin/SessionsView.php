<?php
/**
 * The Sessions tab: review and roll back an agent session.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Rollback;

defined( 'ABSPATH' ) || exit;

/**
 * Lists sessions (one agent's calls close together in time, or one MCP
 * session) and shows what rolling one back would do before it does it.
 */
final class SessionsView {

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Session rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Sets up the tab.
	 *
	 * @param Log      $log      The audit log.
	 * @param Rollback $rollback Session rollback.
	 */
	public function __construct( Log $log, Rollback $rollback ) {
		$this->log      = $log;
		$this->rollback = $rollback;
	}

	/**
	 * Renders the list, or one session.
	 */
	public function render(): void {
		$session = Request::text( 'axle_agent_approvals_session' );
		if ( '' !== $session ) {
			$this->render_one( $session );
			return;
		}

		/* translators: %s: time span, such as "30 mins". */
		echo '<p class="axle-intro axle-agent-approvals-intro">' . esc_html( sprintf( __( 'A session is one agent\'s calls with no gap longer than %s, or one MCP session. Review a session to see what it changed and roll back its post edits.', 'axle-agent-approvals' ), human_time_diff( 0, Log::session_gap() ) ) ) . '</p>';

		$sessions = $this->log->sessions( array( 'limit' => Page::per_page() ) );

		$columns = array(
			'agent'       => __( 'Agent', 'axle-agent-approvals' ),
			'started'     => __( 'Started', 'axle-agent-approvals' ),
			'last'        => __( 'Last call', 'axle-agent-approvals' ),
			'calls'       => __( 'Calls', 'axle-agent-approvals' ),
			'writes'      => __( 'Writes', 'axle-agent-approvals' ),
			'rolled_back' => __( 'Rolled back', 'axle-agent-approvals' ),
		);

		if ( ! $sessions ) {
			echo '<div class="axle-empty axle-agent-approvals-empty"><p>' . esc_html__( 'No agent sessions yet. A session appears here once an agent has made a call.', 'axle-agent-approvals' ) . '</p></div>';
			return;
		}

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Agent sessions', 'axle-agent-approvals' ) );
		echo '<table class="widefat striped axle-agent-approvals-table axle-agent-approvals-stack axle-agent-approvals-sessions"><thead><tr>';
		foreach ( $columns as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		// The last column only holds the Review button, so its heading is for screen readers.
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'axle-agent-approvals' ) . '</span></th>';
		echo '</tr></thead><tbody>';

		foreach ( $sessions as $row ) {
			printf(
				'<tr><td data-colname="%9$s">%1$s</td><td data-colname="%10$s">%2$s</td><td data-colname="%11$s">%3$s</td><td data-colname="%12$s">%4$d</td><td data-colname="%13$s">%5$d</td><td data-colname="%14$s">%6$s</td><td><a class="button" href="%7$s">%8$s</a></td></tr>',
				esc_html( Log::identity_label( $row ) ),
				wp_kses( Display::time( (string) $row['first'] ), Display::allowed_html() ),
				wp_kses( Display::time( (string) $row['last'] ), Display::allowed_html() ),
				(int) $row['calls'],
				(int) $row['writes'],
				wp_kses( Display::time( (string) $row['rolled_back'], __( 'Not rolled back', 'axle-agent-approvals' ) ), Display::allowed_html() ),
				esc_url( Page::url( 'sessions', array( 'axle_agent_approvals_session' => (string) $row['session'] ) ) ),
				esc_html__( 'Review', 'axle-agent-approvals' ),
				esc_attr( $columns['agent'] ),
				esc_attr( $columns['started'] ),
				esc_attr( $columns['last'] ),
				esc_attr( $columns['calls'] ),
				esc_attr( $columns['writes'] ),
				esc_attr( $columns['rolled_back'] )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * One session: its calls and the rollback plan.
	 *
	 * @param string $session Session key.
	 */
	private function render_one( string $session ): void {
		$rows      = $this->log->session_rows( $session );
		$truncated = $this->log->was_truncated();

		printf( '<p><a href="%1$s">%2$s %3$s</a></p>', esc_url( Page::url( 'sessions' ) ), esc_html( Display::back_arrow() ), esc_html__( 'All sessions', 'axle-agent-approvals' ) );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No calls in this session.', 'axle-agent-approvals' ) . '</p>';
			return;
		}

		$first = $rows[0];
		printf(
			'<h2 class="axle-agent-approvals-session-title">%1$s</h2><p class="axle-muted">%2$s</p>',
			esc_html( sprintf( /* translators: %s: agent name. */ __( 'Session of %s', 'axle-agent-approvals' ), Log::identity_label( $first ) ) ),
			esc_html( sprintf( /* translators: %d: number of calls. */ _n( '%d call in this session.', '%d calls in this session.', count( $rows ), 'axle-agent-approvals' ), count( $rows ) ) )
		);

		$plan = $this->rollback->plan( $rows );

		echo '<div class="axle-agent-approvals-columns"><div class="axle-agent-approvals-main">';
		echo '<div class="axle-card axle-card--danger axle-agent-approvals-card axle-agent-approvals-plan"><h3 class="axle-card__title">' . esc_html__( 'Roll back', 'axle-agent-approvals' ) . '</h3>';

		if ( $truncated ) {
			echo '<p class="notice notice-warning inline"><span>' . esc_html(
				sprintf(
					/* translators: %s: number of calls. */
					__( 'This session has more calls than one rollback reads (%s). Rolling back only some of them would leave the rest as they are, so the button is off. Use WP-CLI with --since to roll back in parts, or raise the limit with the axle_agent_approvals_rollback_limit filter.', 'axle-agent-approvals' ),
					number_format_i18n( count( $rows ) )
				)
			) . '</span></p>';
		}

		if ( ! $plan['posts'] && ! $plan['data'] && ! $plan['other'] ) {
			echo '<p>' . esc_html__( 'Nothing to roll back: this session only read, or was rolled back already.', 'axle-agent-approvals' ) . '</p>';
		}

		if ( $plan['posts'] ) {
			printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Posts this session changed', 'axle-agent-approvals' ) );
			echo '<table class="widefat axle-agent-approvals-plan-posts"><thead><tr><th scope="col">' . esc_html__( 'Post', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Rolling back', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Saved by a person since', 'axle-agent-approvals' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['posts'] as $item ) {
				$link = get_edit_post_link( (int) $item['post_id'] );
				printf( '<tr class="%1$s"><td>', esc_attr( $item['possible'] ? 'axle-agent-approvals-plan-ok' : 'axle-agent-approvals-plan-skip' ) );
				if ( $link ) {
					printf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( (string) $item['title'] ) );
				} else {
					echo esc_html( (string) $item['title'] );
				}
				printf( '</td><td>%1$s</td><td>', esc_html( (string) $item['note'] ) );
				if ( ! empty( $item['edited'] ) ) {
					printf(
						'<label><input type="checkbox" name="axle_agent_approvals_include[]" value="%1$d" form="axle-agent-approvals-rollback-form"> %2$s</label>',
						(int) $item['post_id'],
						esc_html__( 'Roll back anyway', 'axle-agent-approvals' )
					);
				} else {
					echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'No', 'axle-agent-approvals' ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		if ( $plan['data'] ) {
			printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Settings, custom fields and terms this session changed', 'axle-agent-approvals' ) );
			echo '<table class="widefat axle-agent-approvals-plan-data"><thead><tr><th scope="col">' . esc_html__( 'What', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Rolling back', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Changed since', 'axle-agent-approvals' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['data'] as $item ) {
				printf( '<tr class="%1$s"><td>%2$s</td><td>%3$s</td><td>', esc_attr( $item['possible'] ? 'axle-agent-approvals-plan-ok' : 'axle-agent-approvals-plan-skip' ), esc_html( (string) $item['label'] ), esc_html( (string) $item['note'] ) );
				if ( ! empty( $item['edited'] ) ) {
					printf(
						'<label><input type="checkbox" name="axle_agent_approvals_include[]" value="%1$s" form="axle-agent-approvals-rollback-form"> %2$s</label>',
						esc_attr( (string) $item['id'] ),
						esc_html__( 'Roll back anyway', 'axle-agent-approvals' )
					);
				} else {
					echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'No', 'axle-agent-approvals' ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		if ( $plan['other'] ) {
			echo '<h4>' . esc_html__( 'Not reversible here', 'axle-agent-approvals' ) . '</h4><ul class="axle-agent-approvals-other">';
			foreach ( $plan['other'] as $other ) {
				printf( '<li>%1$s <span class="axle-agent-approvals-sub">%2$s</span></li>', wp_kses( Display::call( $other + array( 'source' => 'rest' ) ), Display::allowed_html() ), esc_html( (string) $other['note'] ) );
			}
			echo '</ul>';
			$undo = Rollback::undo_url();
			if ( '' !== $undo ) {
				printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $undo ), esc_html__( 'Undo these in Activity Log with Undo', 'axle-agent-approvals' ) );
			}
		}

		$possible = array_filter(
			array_merge( $plan['posts'], $plan['data'] ),
			static function ( array $item ): bool {
				return $item['possible'];
			}
		);
		if ( $possible && ! $truncated ) {
			printf(
				'<form method="post" id="axle-agent-approvals-rollback-form" action="%1$s"><input type="hidden" name="action" value="axle_agent_approvals_rollback"><input type="hidden" name="axle_agent_approvals_session" value="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $session )
			);
			wp_nonce_field( 'axle_agent_approvals_rollback_' . $session );
			printf(
				'<p><button type="submit" class="button axle-button--danger axle-agent-approvals-rollback" data-axle-agent-approvals-confirm="%1$s" data-axle-agent-approvals-action="rollback">%2$s</button></p></form>',
				esc_attr__( 'This restores or trashes the posts listed above and puts back the settings, custom fields and term lists. Restored posts go back to how they were before the agent changed them, and trashed posts can be restored from the trash. The replaced settings, custom fields and term lists can be put back from this screen afterwards.', 'axle-agent-approvals' ),
				esc_html__( 'Roll back session', 'axle-agent-approvals' )
			);
		}

		$redo = Rollback::redo_count( $session );
		if ( $redo ) {
			printf(
				'<form method="post" action="%1$s"><input type="hidden" name="action" value="axle_agent_approvals_rollback_undo"><input type="hidden" name="axle_agent_approvals_session" value="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $session )
			);
			wp_nonce_field( 'axle_agent_approvals_rollback_undo_' . $session );
			printf(
				'<p class="description">%1$s</p><p><button type="submit" class="button">%2$s</button></p></form>',
				esc_html(
					sprintf(
						/* translators: %d: number of values. */
						_n( 'The last rollback replaced %d setting, custom field or term list. Put the agent\'s version back if you rolled back by mistake. Posts keep their earlier versions in the revisions.', 'The last rollback replaced %d settings, custom fields and term lists. Put the agent\'s version back if you rolled back by mistake. Posts keep their earlier versions in the revisions.', $redo, 'axle-agent-approvals' ),
						$redo
					)
				),
				esc_html__( 'Put the agent\'s version back', 'axle-agent-approvals' )
			);
		}
		echo '</div></div><div class="axle-agent-approvals-side">';

		echo '<div class="axle-card axle-agent-approvals-card"><h3 class="axle-card__title">' . esc_html__( 'Evidence', 'axle-agent-approvals' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'A JSON file of these calls, what was decided for each, who approved and how long it took. This site signs it, so it can check later that the file did not change. Inputs and results are not in it.', 'axle-agent-approvals' ) . '</p>';
		printf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="axle_agent_approvals_evidence"><input type="hidden" name="axle_agent_approvals_session" value="%2$s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $session )
		);
		wp_nonce_field( 'axle_agent_approvals_evidence_' . $session );
		printf( '<p><button type="submit" class="button">%1$s</button></p></form></div>', esc_html__( 'Download signed evidence', 'axle-agent-approvals' ) );

		echo '<div class="axle-card axle-agent-approvals-card"><h3 class="axle-card__title">' . esc_html__( 'Calls', 'axle-agent-approvals' ) . '</h3><ol class="axle-agent-approvals-calls">';
		foreach ( $rows as $row ) {
			printf( '<li>%1$s %2$s <span class="axle-agent-approvals-sub">%3$s</span></li>', wp_kses( Display::badge( (string) $row['decision'] ), Display::allowed_html() ), wp_kses( Display::call( $row ), Display::allowed_html() ), wp_kses( Display::time( (string) $row['created'] ), Display::allowed_html() ) );
		}
		echo '</ol></div>';

		echo '</div></div>';
	}
}
