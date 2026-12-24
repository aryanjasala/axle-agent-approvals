<?php
/**
 * The Policies tab.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Settings;
use AryanX\Axle\AgentApprovals\Simulator;
use AryanX\Axle\AgentApprovals\Webhook;

defined( 'ABSPATH' ) || exit;

/**
 * Rules per agent, user, role or for every agent; what happens when no rule
 * matches; the rate limit; notifications and how long the log is kept.
 */
final class PoliciesView {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The audit log, for the agents seen so far.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Replays the log against a draft.
	 *
	 * @var Simulator|null
	 */
	private ?Simulator $simulator;

	/**
	 * Agent connections and their coverage.
	 *
	 * @var Connections|null
	 */
	private ?Connections $connections;

	/**
	 * Sets up the tab.
	 *
	 * @param Settings         $settings  Settings.
	 * @param Log              $log       The audit log.
	 * @param Simulator|null   $simulator   Replays the log against a draft.
	 * @param Connections|null $connections Agent connections and their coverage.
	 */
	public function __construct( Settings $settings, Log $log, ?Simulator $simulator = null, ?Connections $connections = null ) {
		$this->settings    = $settings;
		$this->log         = $log;
		$this->simulator   = $simulator;
		$this->connections = $connections;
	}

	/**
	 * Renders the result of trying a draft, then the form filled with the draft.
	 *
	 * @param array|null $draft  The draft policy from the form, or null to show what is saved.
	 * @param array|null $result A simulation result, or null.
	 * @param int        $days   Days of history that were asked for.
	 */
	public function render( ?array $draft = null, ?array $result = null, int $days = 0 ): void {
		$settings = $this->settings->all();
		$actions  = self::action_labels();
		$rules    = $draft ? $draft['rules'] : $this->settings->rules();
		if ( $draft ) {
			$settings['defaults']   = $draft['defaults'];
			$settings['rate_limit'] = $draft['rate_limit'];
		}

		if ( $this->simulator && null !== $result ) {
			$this->render_result( $result );
		}

		// A jump list: this tab is long, so each card can be reached from the top.
		$jumps = array(
			'axle-agent-approvals-rules'         => __( 'Rules', 'axle-agent-approvals' ),
			'axle-agent-approvals-defaults'      => __( 'When no rule matches', 'axle-agent-approvals' ),
			'axle-agent-approvals-limits'        => __( 'Limits and log', 'axle-agent-approvals' ),
			'axle-agent-approvals-notifications' => __( 'Notifications and webhook', 'axle-agent-approvals' ),
		);
		if ( $this->simulator ) {
			$jumps['axle-agent-approvals-try'] = __( 'Try this policy', 'axle-agent-approvals' );
		}
		echo '<nav class="axle-agent-approvals-jump" aria-label="' . esc_attr__( 'Jump to a section', 'axle-agent-approvals' ) . '"><span class="axle-agent-approvals-jump__label">' . esc_html__( 'Jump to', 'axle-agent-approvals' ) . '</span><ul class="axle-agent-approvals-jump__list">';
		if ( $this->connections ) {
			$jumps['axle-agent-approvals-connections'] = __( 'Agent connections', 'axle-agent-approvals' );
		}
		foreach ( $jumps as $anchor => $label ) {
			printf( '<li><a href="#%1$s">%2$s</a></li>', esc_attr( $anchor ), esc_html( $label ) );
		}
		echo '</ul></nav>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-agent-approvals-policies">';
		echo '<input type="hidden" name="action" value="axle_agent_approvals_policies">';
		wp_nonce_field( 'axle_agent_approvals_policies' );
		// Enter in a field saves. Without this the first button, "send a test", would take it.
		echo '<button type="submit" class="hidden" tabindex="-1" aria-hidden="true">' . esc_html__( 'Save policies', 'axle-agent-approvals' ) . '</button>';

		echo '<section class="axle-card" id="axle-agent-approvals-rules" aria-labelledby="axle-agent-approvals-rules-title"><h2 class="axle-card__title" id="axle-agent-approvals-rules-title">' . esc_html__( 'Rules', 'axle-agent-approvals' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The first matching rule wins, checking rules for the agent first, then its user, then its role, then every agent. Patterns match ability names or REST routes: * matches anything. Start a pattern with a method to match only REST calls with it, such as "DELETE /wp/v2/*".', 'axle-agent-approvals' ) . '</p>';

		echo '<p class="description">' . esc_html__( 'A site starts with rules that hold plugin, theme, user, application password and settings changes made by an agent. They are ordinary rules: edit or remove them here.', 'axle-agent-approvals' ) . '</p>';

		echo '<table class="widefat axle-agent-approvals-stack axle-agent-approvals-rules"><thead><tr><th scope="col">' . esc_html__( 'Applies to', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Which one', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Ability or route', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Then', 'axle-agent-approvals' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Remove', 'axle-agent-approvals' ) . '</span></th></tr></thead><tbody>';
		$index = 0;
		foreach ( $rules as $rule ) {
			$this->rule_row( $index++, $rule );
		}
		$this->rule_row( $index, array(), true );
		echo '</tbody></table>';
		echo '<p><button type="button" class="button axle-agent-approvals-add-rule">' . esc_html__( 'Add rule', 'axle-agent-approvals' ) . '</button></p>';

		$identities = $this->log->identities();
		if ( $identities ) {
			echo '<details class="axle-agent-approvals-known"><summary>' . esc_html__( 'Agents seen so far', 'axle-agent-approvals' ) . '</summary><table class="widefat striped"><tbody>';
			foreach ( $identities as $key => $label ) {
				$subject = 0 === strpos( $key, 'app:' ) ? substr( $key, 4 ) : $key;
				printf( '<tr><td>%1$s</td><td><code>%2$s</code></td></tr>', esc_html( $label ), esc_html( $subject ) );
			}
			echo '</tbody></table></details>';
		}

		echo '</section><section class="axle-card" id="axle-agent-approvals-defaults" aria-labelledby="axle-agent-approvals-defaults-title"><h2 class="axle-card__title" id="axle-agent-approvals-defaults-title">' . esc_html__( 'When no rule matches', 'axle-agent-approvals' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		$kinds = array(
			'readonly'    => __( 'Read-only calls', 'axle-agent-approvals' ),
			'write'       => __( 'Writes', 'axle-agent-approvals' ),
			'destructive' => __( 'Destructive calls', 'axle-agent-approvals' ),
			'unknown'     => __( 'Unlabelled abilities', 'axle-agent-approvals' ),
		);
		$hints = array(
			'readonly'    => __( 'Abilities marked read-only, and REST GET requests.', 'axle-agent-approvals' ),
			'write'       => __( 'Abilities marked as changing data but not destructive, and REST POST, PUT and PATCH requests.', 'axle-agent-approvals' ),
			'destructive' => __( 'Abilities marked destructive, and REST DELETE requests.', 'axle-agent-approvals' ),
			'unknown'     => __( 'Abilities that do not say whether they read or change data, which most third-party abilities do not. Held by default.', 'axle-agent-approvals' ),
		);
		foreach ( $kinds as $kind => $label ) {
			printf( '<tr><th scope="row"><label for="axle-agent-approvals-default-%1$s">%2$s</label></th><td><select id="axle-agent-approvals-default-%1$s" name="axle_agent_approvals_defaults[%1$s]">', esc_attr( $kind ), esc_html( $label ) );
			foreach ( $actions as $value => $text ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $settings['defaults'][ $kind ], false ), esc_html( $text ) );
			}
			printf( '</select><p class="description">%s</p></td></tr>', esc_html( $hints[ $kind ] ) );
		}
		echo '</tbody></table></section>';

		echo '<section class="axle-card" id="axle-agent-approvals-limits" aria-labelledby="axle-agent-approvals-limits-title"><h2 class="axle-card__title" id="axle-agent-approvals-limits-title">' . esc_html__( 'Limits and log', 'axle-agent-approvals' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="axle-agent-approvals-rate">%1$s</label></th><td><input type="number" min="0" max="100000" id="axle-agent-approvals-rate" name="axle_agent_approvals_rate_limit" value="%2$d" class="small-text"> %3$s<p class="description">%4$s</p></td></tr>',
			esc_html__( 'Rate limit', 'axle-agent-approvals' ),
			(int) $settings['rate_limit'],
			esc_html__( 'calls per minute, per agent', 'axle-agent-approvals' ),
			esc_html__( '0 turns the limit off. Calls over the limit get HTTP 429.', 'axle-agent-approvals' )
		);
		printf(
			'<tr><th scope="row"><label for="axle-agent-approvals-retention">%1$s</label></th><td><input type="number" min="1" max="3650" id="axle-agent-approvals-retention" name="axle_agent_approvals_retention_days" value="%2$d" class="small-text"> %3$s</td></tr>',
			esc_html__( 'Keep the log', 'axle-agent-approvals' ),
			(int) $settings['retention_days'],
			esc_html__( 'days', 'axle-agent-approvals' )
		);
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="axle_agent_approvals_allow_xmlrpc" value="1"%2$s aria-describedby="axle-agent-approvals-xmlrpc-help"> %3$s</label><p class="description" id="axle-agent-approvals-xmlrpc-help">%4$s</p></td></tr>',
			esc_html__( 'XML-RPC', 'axle-agent-approvals' ),
			checked( $settings['allow_xmlrpc'], true, false ),
			esc_html__( 'Allow application passwords without rules of their own over XML-RPC', 'axle-agent-approvals' ),
			esc_html__( 'Off, older apps that sign in over XML-RPC with an application password, such as some mobile and desktop publishing apps, stop working. On, they work again, and their XML-RPC calls are not held, logged or paused. Passwords with a preset, or with deny or approval rules, stay refused. Signing in with the account password is not affected.', 'axle-agent-approvals' )
		);
		echo '</tbody></table></section>';

		echo '<section class="axle-card" id="axle-agent-approvals-notifications" aria-labelledby="axle-agent-approvals-notifications-title"><h2 class="axle-card__title" id="axle-agent-approvals-notifications-title">' . esc_html__( 'Notifications and webhook', 'axle-agent-approvals' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'How approvers learn that a call is waiting. Each person can also turn their own email, reminders and toolbar count off on their profile.', 'axle-agent-approvals' ) . '</p><table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="axle_agent_approvals_email" value="1"%2$s> %3$s</label><br><label><input type="checkbox" name="axle_agent_approvals_notice" value="1"%4$s> %5$s</label></td></tr>',
			esc_html__( 'Tell approvers', 'axle-agent-approvals' ),
			checked( $settings['email'], true, false ),
			esc_html__( 'Email them when a call is held', 'axle-agent-approvals' ),
			checked( $settings['notice'], true, false ),
			esc_html__( 'Show the number of waiting calls in the toolbar', 'axle-agent-approvals' )
		);
		$this->render_delivery( $settings );
		echo '</tbody></table></section>';

		if ( $this->simulator ) {
			$this->render_try( $days );
		}

		submit_button( __( 'Save policies', 'axle-agent-approvals' ) );
		echo '</form>';

		$this->render_connections();
	}

	/**
	 * The card listing each way an agent can reach the site, and whether it is covered.
	 */
	private function render_connections(): void {
		if ( ! $this->connections ) {
			return;
		}

		echo '<section class="axle-card" id="axle-agent-approvals-connections" aria-labelledby="axle-agent-approvals-connections-title"><h2 class="axle-card__title" id="axle-agent-approvals-connections-title">' . esc_html__( 'Agent connections', 'axle-agent-approvals' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The ways an agent can reach this site now, and how much of each one is covered.', 'axle-agent-approvals' ) . '</p>';
		echo '<table class="widefat striped axle-agent-approvals-stack"><thead><tr><th scope="col">' . esc_html__( 'Connection', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Coverage', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Why', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Last call', 'axle-agent-approvals' ) . '</th></tr></thead><tbody>';

		$tones = array(
			Connections::FULL    => 'good',
			Connections::PARTIAL => 'warning',
			Connections::NONE    => 'error',
		);
		$shown = 0;
		foreach ( $this->connections->all() as $connection ) {
			if ( ! $connection['active'] ) {
				continue;
			}
			++$shown;
			$seen = '' === $connection['last_seen'] ? 0 : (int) strtotime( $connection['last_seen'] . ' UTC' );
			printf(
				'<tr><td data-colname="%1$s"><strong>%2$s</strong></td><td data-colname="%3$s"><span class="axle-badge axle-badge--%4$s">%5$s</span></td><td data-colname="%6$s">%7$s</td><td data-colname="%8$s">%9$s</td></tr>',
				esc_attr__( 'Connection', 'axle-agent-approvals' ),
				esc_html( $connection['label'] ),
				esc_attr__( 'Coverage', 'axle-agent-approvals' ),
				esc_attr( $tones[ $connection['coverage'] ] ),
				esc_html( Connections::coverage_label( $connection['coverage'] ) ),
				esc_attr__( 'Why', 'axle-agent-approvals' ),
				esc_html( $connection['reason'] ),
				esc_attr__( 'Last call', 'axle-agent-approvals' ),
				$seen ? esc_html( sprintf( /* translators: %s: time span, such as "2 hours". */ __( '%s ago', 'axle-agent-approvals' ), human_time_diff( $seen ) ) ) : esc_html__( 'None yet', 'axle-agent-approvals' )
			);
		}
		if ( ! $shown ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No agent connection is switched on.', 'axle-agent-approvals' ) . '</td></tr>';
		}

		echo '</tbody></table></section>';
	}

	/**
	 * The rows for the webhook, bursts and reminders.
	 *
	 * @param array $settings Saved settings.
	 */
	private function render_delivery( array $settings ): void {
		printf(
			'<tr><th scope="row"><label for="axle-agent-approvals-webhook">%1$s</label></th><td><input type="url" id="axle-agent-approvals-webhook" name="axle_agent_approvals_webhook_url" value="%2$s" class="regular-text code" dir="ltr" autocomplete="off" aria-describedby="axle-agent-approvals-webhook-help"> <select name="axle_agent_approvals_webhook_format" aria-label="%3$s"><option value="json"%4$s>%5$s</option><option value="slack"%6$s>%7$s</option></select> <button type="submit" name="axle_agent_approvals_send_test" value="1" class="button">%8$s</button><p class="description" id="axle-agent-approvals-webhook-help">%9$s</p>',
			esc_html__( 'Webhook', 'axle-agent-approvals' ),
			esc_attr( (string) $settings['webhook_url'] ),
			esc_attr__( 'Webhook format', 'axle-agent-approvals' ),
			selected( 'json', $settings['webhook_format'], false ),
			esc_html__( 'JSON', 'axle-agent-approvals' ),
			selected( 'slack', $settings['webhook_format'], false ),
			esc_html__( 'Slack', 'axle-agent-approvals' ),
			esc_html__( 'Save and send a test', 'axle-agent-approvals' ),
			esc_html__( 'Posts waiting requests, with the dry-run summary and a link, to this address. Leave it empty to turn it off. It shows details only for things you could open yourself. Deciding always happens in wp-admin, after you sign in.', 'axle-agent-approvals' )
		);
		$this->render_webhook_status();
		echo '</td></tr>';
		printf(
			'<tr><th scope="row"><label for="axle-agent-approvals-batch">%1$s</label></th><td><input type="number" min="0" max="60" id="axle-agent-approvals-batch" name="axle_agent_approvals_batch_minutes" value="%2$d" class="small-text"> %3$s<p class="description">%4$s</p></td></tr>',
			esc_html__( 'Group a burst', 'axle-agent-approvals' ),
			(int) $settings['batch_minutes'],
			esc_html__( 'minutes', 'axle-agent-approvals' ),
			esc_html__( 'The first request goes out at once. Requests that arrive within this time of the last message are sent together. 0 sends each one at once.', 'axle-agent-approvals' )
		);
		printf(
			'<tr><th scope="row"><label for="axle-agent-approvals-reminder">%1$s</label></th><td><input type="number" min="0" max="168" id="axle-agent-approvals-reminder" name="axle_agent_approvals_reminder_hours" value="%2$d" class="small-text"> %3$s<p class="description">%4$s</p></td></tr>',
			esc_html__( 'Remind approvers', 'axle-agent-approvals' ),
			(int) $settings['reminder_hours'],
			esc_html__( 'hours before a request expires', 'axle-agent-approvals' ),
			esc_html__( 'Each person can turn reminders off on their own profile. 0 turns reminders off for everyone.', 'axle-agent-approvals' )
		);
	}

	/**
	 * How the last webhook message went.
	 */
	private function render_webhook_status(): void {
		$status = Webhook::status();
		if ( ! $status ) {
			return;
		}

		if ( $status['ok'] ) {
			echo '<p class="description"><span class="axle-badge axle-badge--good">' . esc_html__( 'Delivered', 'axle-agent-approvals' ) . '</span> ' . wp_kses( AxleUi::relative_time( $status['time'] ), Display::allowed_html() ) . '</p>';
			return;
		}

		echo '<p class="description"><span class="axle-badge axle-badge--bad">' . esc_html__( 'Failed', 'axle-agent-approvals' ) . '</span> ' . wp_kses( AxleUi::relative_time( $status['time'] ), Display::allowed_html() ) . ' ' . esc_html( $status['message'] ) . ' ' . esc_html__( 'Check the address, then send a test.', 'axle-agent-approvals' ) . '</p>';
	}

	/**
	 * The "Try this policy" controls, inside the form so they read what is typed in it.
	 *
	 * @param int $days Days asked for last time.
	 */
	private function render_try( int $days ): void {
		echo '<section class="axle-card axle-agent-approvals-try" id="axle-agent-approvals-try"><h2 class="axle-card__title">' . esc_html__( 'Try this policy', 'axle-agent-approvals' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Replays the calls agents made in the last days against the rules and settings above, as they are now in this form, and shows what would change compared with the policies that are live today. Nothing is saved and no call is run.', 'axle-agent-approvals' ) . '</p>';
		printf(
			'<div class="axle-toolbar"><label for="axle-agent-approvals-try-days">%1$s</label><input type="number" min="1" max="365" id="axle-agent-approvals-try-days" name="axle_agent_approvals_try_days" value="%2$d" class="small-text"> <button type="submit" class="button axle-agent-approvals-try-button" name="axle_agent_approvals_try" value="1" formaction="%3$s">%4$s</button><span class="spinner axle-agent-approvals-try-spinner" aria-hidden="true"></span></div>',
			esc_html__( 'Days of history', 'axle-agent-approvals' ),
			(int) ( $days > 0 ? $days : Simulator::days() ),
			esc_url( Page::url( 'policies' ) . '#axle-agent-approvals-try-result' ),
			esc_html__( 'Try this policy', 'axle-agent-approvals' )
		);
		echo '</section>';
	}

	/**
	 * What the draft would have done, per agent.
	 *
	 * @param array $result From Simulator::run().
	 */
	private function render_result( array $result ): void {
		$summary = Simulator::summary( $result );
		$days    = (int) $summary['days'];

		echo '<section class="axle-card axle-agent-approvals-try-result" id="axle-agent-approvals-try-result" role="region" tabindex="-1" aria-labelledby="axle-agent-approvals-try-title">';
		echo '<h2 class="axle-card__title" id="axle-agent-approvals-try-title">' . esc_html__( 'What this policy would have done', 'axle-agent-approvals' ) . '</h2>';

		if ( ! $summary['calls'] ) {
			echo '<div class="axle-empty"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of days. */
					_n( 'No agent calls in the last %d day, so there is nothing to replay yet. Once agents have made calls, try the policy again.', 'No agent calls in the last %d days, so there is nothing to replay yet. Once agents have made calls, try the policy again.', $days, 'axle-agent-approvals' ),
					$days
				)
			) . '</p></div></section>';
			return;
		}

		$sentence = sprintf(
			/* translators: 1: number of calls, 2: number of days. */
			_n( 'Replayed %1$d call from the last %2$d day. Nothing was saved.', 'Replayed %1$d calls from the last %2$d days. Nothing was saved.', (int) $summary['calls'], 'axle-agent-approvals' ),
			(int) $summary['calls'],
			$days
		);
		printf( '<p class="axle-agent-approvals-try-summary" data-axle-agent-approvals-speak="%1$s">%1$s</p>', esc_attr( $sentence ) );

		if ( $summary['truncated'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The log has more calls in this window than one replay reads, so only the newest are included.', 'axle-agent-approvals' ) . '</p></div>';
		}
		if ( $summary['partial'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The replay stopped early to keep the screen responsive, so the numbers cover the oldest calls only. Try fewer days.', 'axle-agent-approvals' ) . '</p></div>';
		}

		if ( ! $summary['changes'] ) {
			echo '<p><strong>' . esc_html__( 'This policy would not have changed what happened to any of these calls.', 'axle-agent-approvals' ) . '</strong></p>';
		} else {
			echo '<ul class="axle-agent-approvals-try-changes">';
			foreach ( $summary['changes'] as $change ) {
				echo '<li>' . esc_html( (string) $change['summary'] ) . '</li>';
			}
			echo '</ul>';
		}

		$columns = array(
			'allow'            => __( 'Allowed', 'axle-agent-approvals' ),
			'require_approval' => __( 'Held for approval', 'axle-agent-approvals' ),
			'deny'             => __( 'Refused', 'axle-agent-approvals' ),
			'rate_limit'       => __( 'Rate limited', 'axle-agent-approvals' ),
		);

		printf( '<div class="axle-scroll" tabindex="0" role="region" aria-label="%s">', esc_attr__( 'Calls per agent', 'axle-agent-approvals' ) );
		echo '<table class="widefat striped axle-agent-approvals-table axle-agent-approvals-try-table"><thead><tr><th scope="col">' . esc_html__( 'Agent', 'axle-agent-approvals' ) . '</th><th scope="col">' . esc_html__( 'Calls', 'axle-agent-approvals' ) . '</th>';
		foreach ( $columns as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $summary['agents'] as $agent ) {
			printf( '<tr><th scope="row">%1$s</th><td>%2$d</td>', esc_html( (string) $agent['label'] ), (int) $agent['calls'] );
			foreach ( array_keys( $columns ) as $outcome ) {
				$now  = (int) ( $agent['baseline'][ $outcome ] ?? 0 );
				$then = (int) ( $agent['policy'][ $outcome ] ?? 0 );
				echo '<td>';
				if ( $now === $then ) {
					echo (int) $then;
				} else {
					printf(
						'<div class="axle-diff"><del><span class="screen-reader-text">%3$s</span> %1$d</del><ins><span class="screen-reader-text">%4$s</span> %2$d</ins></div>',
						(int) $now,
						(int) $then,
						esc_html__( 'Live today:', 'axle-agent-approvals' ),
						esc_html__( 'With this policy:', 'axle-agent-approvals' )
					);
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		foreach ( $summary['agents'] as $agent ) {
			if ( ! $agent['changes'] ) {
				continue;
			}

			printf( '<details class="axle-agent-approvals-try-examples"><summary>%s</summary>', esc_html( sprintf( /* translators: %s: agent name. */ __( 'Example calls for %s', 'axle-agent-approvals' ), (string) $agent['label'] ) ) );
			foreach ( $agent['changes'] as $change ) {
				echo '<p>' . esc_html( (string) $change['summary'] ) . '</p><ul>';
				foreach ( $change['examples'] as $example ) {
					printf( '<li><code dir="ltr">%1$s</code> %2$s</li>', esc_html( (string) $example['call'] ), wp_kses( AxleUi::relative_time( (int) strtotime( (string) $example['time'] ) ), Display::allowed_html() ) );
				}
				echo '</ul>';
			}
			echo '</details>';
		}

		echo '<p class="description">' . esc_html__( 'The replay uses the same decision code as live calls. It leaves out the pause and anything the axle_agent_approvals_policy filter decides in code.', 'axle-agent-approvals' ) . '</p>';
		echo '</section>';
	}

	/**
	 * What each rule action is called on screen, keyed by the stored action.
	 *
	 * @return array<string, string>
	 */
	public static function action_labels(): array {
		return array(
			Settings::ALLOW            => __( 'Allow and log', 'axle-agent-approvals' ),
			Settings::REQUIRE_APPROVAL => __( 'Hold for approval', 'axle-agent-approvals' ),
			Settings::DENY             => __( 'Deny', 'axle-agent-approvals' ),
		);
	}

	/**
	 * One row of the rules table.
	 *
	 * @param int   $index    Row number.
	 * @param array $rule     Rule, empty for a new one.
	 * @param bool  $template Whether this is the empty row new rules start from.
	 */
	private function rule_row( int $index, array $rule, bool $template = false ): void {
		$scopes = array(
			'default' => __( 'Every agent', 'axle-agent-approvals' ),
			'agent'   => __( 'Agent (application password)', 'axle-agent-approvals' ),
			'user'    => __( 'User', 'axle-agent-approvals' ),
			'role'    => __( 'Role', 'axle-agent-approvals' ),
		);
		$name   = 'axle_agent_approvals_rules[' . $index . ']';

		printf( '<tr class="axle-agent-approvals-rule%1$s" data-index="%2$d"><td data-colname="%5$s"><input type="hidden" name="%3$s[id]" value="%4$s"><select name="%3$s[scope]" aria-label="%5$s">', $template ? ' axle-agent-approvals-rule--new' : '', (int) $index, esc_attr( $name ), esc_attr( (string) ( $rule['id'] ?? '' ) ), esc_attr__( 'Applies to', 'axle-agent-approvals' ) );
		foreach ( $scopes as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $rule['scope'] ?? 'default', false ), esc_html( $label ) );
		}
		printf(
			'</select></td><td data-colname="%4$s"><input type="text" name="%1$s[subject]" value="%2$s" placeholder="%3$s" aria-label="%4$s" class="regular-text axle-agent-approvals-subject"></td><td data-colname="%7$s"><input type="text" name="%1$s[pattern]" value="%5$s" placeholder="%6$s" aria-label="%7$s" class="regular-text code" dir="ltr"></td><td data-colname="%8$s"><select name="%1$s[action]" aria-label="%8$s">',
			esc_attr( $name ),
			esc_attr( (string) ( $rule['subject'] ?? '' ) ),
			esc_attr__( 'UUID, user or role', 'axle-agent-approvals' ),
			esc_attr__( 'Which one', 'axle-agent-approvals' ),
			esc_attr( (string) ( $rule['pattern'] ?? '' ) ),
			esc_attr__( 'my-plugin/delete-*', 'axle-agent-approvals' ),
			esc_attr__( 'Ability or route', 'axle-agent-approvals' ),
			esc_attr__( 'Then', 'axle-agent-approvals' )
		);
		foreach ( self::action_labels() as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $rule['action'] ?? Settings::REQUIRE_APPROVAL, false ), esc_html( $label ) );
		}
		printf(
			'</select></td><td><label class="axle-agent-approvals-remove"><input type="checkbox" name="%1$s[remove]" value="1"> %2$s</label></td></tr>',
			esc_attr( $name ),
			esc_html__( 'Remove', 'axle-agent-approvals' )
		);
	}
}
