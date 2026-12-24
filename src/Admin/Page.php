<?php
/**
 * Tools > Axle Agent Approvals.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Admin;

use AryanX\Axle\AgentApprovals\Approvals;
use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Evidence;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Notifier;
use AryanX\Axle\AgentApprovals\Rehearsal;
use AryanX\Axle\AgentApprovals\Requirements;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Review;
use AryanX\Axle\AgentApprovals\Rollback;
use AryanX\Axle\AgentApprovals\Service;
use AryanX\Axle\AgentApprovals\Settings;
use AryanX\Axle\AgentApprovals\Simulator;
use AryanX\Axle\AgentApprovals\Suggestions;
use AryanX\Axle\AgentApprovals\Webhook;

use const AryanX\Axle\AgentApprovals\PLUGIN_FILE;
use const AryanX\Axle\AgentApprovals\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen, with four tabs: Requests (the approval queue), Activity (the
 * log), Sessions (review and roll back) and Policies. Forms post to
 * admin-post.php and come back with a message.
 */
final class Page implements Service {

	public const SLUG = 'axle-agent-approvals';

	/**
	 * Query argument with the code of the message to show after a form.
	 */
	public const NOTICE_ARG = 'axle_agent_approvals_notice';

	/**
	 * Query argument with the ID of the rule that was just added.
	 */
	public const RULE_ARG = 'axle_agent_approvals_rule';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * The approval queue.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Approvals.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * Session rollback.
	 *
	 * @var Rollback
	 */
	private Rollback $rollback;

	/**
	 * Allow rules the approvals suggest.
	 *
	 * @var Suggestions
	 */
	private Suggestions $suggestions;

	/**
	 * Replays the log against a draft policy.
	 *
	 * @var Simulator
	 */
	private Simulator $simulator;

	/**
	 * Signed session evidence.
	 *
	 * @var Evidence
	 */
	private Evidence $evidence;

	/**
	 * Agent connections and their coverage.
	 *
	 * @var Connections|null
	 */
	private ?Connections $connections;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings    $settings  Settings.
	 * @param Log         $log       The audit log.
	 * @param Requests    $requests  The approval queue.
	 * @param Approvals   $approvals Approvals.
	 * @param Rollback    $rollback  Session rollback.
	 * @param Suggestions $suggestions Allow rules the approvals suggest.
	 * @param Simulator   $simulator Replays the log against a draft policy.
	 * @param Evidence    $evidence  Signed session evidence.
	 * @param Connections $connections Agent connections and their coverage.
	 */
	public function __construct( Settings $settings, Log $log, Requests $requests, Approvals $approvals, Rollback $rollback, Suggestions $suggestions, Simulator $simulator, Evidence $evidence, ?Connections $connections = null ) {
		$this->settings    = $settings;
		$this->log         = $log;
		$this->requests    = $requests;
		$this->approvals   = $approvals;
		$this->rollback    = $rollback;
		$this->suggestions = $suggestions;
		$this->simulator   = $simulator;
		$this->evidence    = $evidence;
		$this->connections = $connections;
	}

	/**
	 * Adds the menu and form handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_axle_agent_approvals_decide', array( $this, 'handle_decide' ) );
		add_action( 'admin_post_axle_agent_approvals_rehearse', array( $this, 'handle_rehearse' ) );
		add_action( 'admin_post_axle_agent_approvals_rollback', array( $this, 'handle_rollback' ) );
		add_action( 'admin_post_axle_agent_approvals_rollback_undo', array( $this, 'handle_rollback_undo' ) );
		add_action( 'admin_post_axle_agent_approvals_pause', array( $this, 'handle_pause' ) );
		add_action( 'admin_post_axle_agent_approvals_policies', array( $this, 'handle_policies' ) );
		add_action( 'admin_post_axle_agent_approvals_accept_suggestion', array( $this, 'handle_accept_suggestion' ) );
		add_action( 'admin_post_axle_agent_approvals_dismiss_suggestion', array( $this, 'handle_dismiss_suggestion' ) );
		add_action( 'admin_post_axle_agent_approvals_undo_rule', array( $this, 'handle_undo_rule' ) );
		add_action( 'admin_post_axle_agent_approvals_dismiss_steps', array( $this, 'handle_dismiss_steps' ) );
		add_action( 'admin_post_axle_agent_approvals_evidence', array( $this, 'handle_evidence' ) );
		add_action( 'axle_agent_approvals_rules_saved', array( Suggestions::class, 'flush' ) );
		add_action( 'axle_agent_approvals_request_executed', array( Suggestions::class, 'flush' ) );
		add_action( 'axle_agent_approvals_request_rejected', array( Suggestions::class, 'flush' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds a link to the screen in the plugin's row on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Notifier::capability() ) ) {
			array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Open', 'axle-agent-approvals' ) ) );
		}

		return $links;
	}

	/**
	 * Who may change policies.
	 *
	 * @return string
	 */
	public static function settings_capability(): string {
		/**
		 * Filters the capability that may change policies, the pause and the settings.
		 *
		 * @param string $capability Default manage_options.
		 */
		$cap = (string) apply_filters( 'axle_agent_approvals_settings_capability', 'manage_options' );

		return '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * Rows per page on the lists.
	 *
	 * @return int
	 */
	public static function per_page(): int {
		/**
		 * Filters the rows per page on the Requests, Activity and Sessions tabs.
		 *
		 * @param int $per_page Default 30. 5 to 200.
		 */
		return max( 5, min( 200, (int) apply_filters( 'axle_agent_approvals_list_per_page', 30 ) ) );
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  requests, activity, sessions or policies.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( string $tab = 'requests', array $args = array() ): string {
		$base = array(
			'page' => self::SLUG,
			'tab'  => $tab,
		);

		return add_query_arg( array_merge( $base, $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * URL of one request.
	 *
	 * @param int $id Request ID.
	 * @return string
	 */
	public static function request_url( int $id ): string {
		return self::url( 'requests', array( 'axle_agent_approvals_request' => $id ) );
	}

	/**
	 * Whether the current screen is this one.
	 *
	 * @return bool
	 */
	public static function is_current(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && 'tools_page_' . self::SLUG === $screen->id;
	}

	/**
	 * The label under Tools. Short, so it fits on one line with the count of
	 * waiting requests next to it.
	 *
	 * @return string Plain text.
	 */
	public static function menu_title(): string {
		/**
		 * Filters the menu label under Tools. The screen keeps its title, Axle Agent Approvals.
		 *
		 * @param string $title Default "AI Agents".
		 */
		$title = trim( (string) apply_filters( 'axle_agent_approvals_menu_title', __( 'AI Agents', 'axle-agent-approvals' ) ) );

		return '' !== $title ? $title : __( 'AI Agents', 'axle-agent-approvals' );
	}

	/**
	 * Adds Tools > AI Agents, with the count of waiting requests.
	 */
	public function add_page(): void {
		$count = current_user_can( Notifier::capability() ) ? $this->requests->pending_count_for( get_current_user_id() ) : 0;
		$title = __( 'Axle Agent Approvals', 'axle-agent-approvals' );
		$label = esc_html( self::menu_title() );
		$menu  = $count ? $label . sprintf( ' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>', $count ) : $label;

		$hook = add_management_page( $title, $menu, Notifier::capability(), self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue' ) );
			add_action( "load-{$hook}", array( $this, 'help' ) );
		}
	}

	/**
	 * Styles and the small script for confirmations and the rules table.
	 */
	public function enqueue(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-agent-approvals-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		wp_enqueue_script( 'axle-agent-approvals-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-hooks', 'wp-a11y', 'heartbeat' ), VERSION, true );
	}

	/**
	 * The current tab.
	 *
	 * @return string
	 */
	private function tab(): string {
		$tab = Request::key( 'tab' );

		return in_array( $tab, array( 'requests', 'activity', 'sessions', 'policies' ), true ) ? $tab : 'requests';
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'axle-agent-approvals' ), 403 );
		}

		$tab   = $this->tab();
		$count = $this->requests->pending_count_for( get_current_user_id() );
		$tabs  = array(
			'requests' => $count
				/* translators: %d: number of waiting requests. */
				? sprintf( __( 'Requests (%d)', 'axle-agent-approvals' ), $count )
				: __( 'Requests', 'axle-agent-approvals' ),
			'activity' => __( 'Activity', 'axle-agent-approvals' ),
			'sessions' => __( 'Sessions', 'axle-agent-approvals' ),
		);
		if ( current_user_can( self::settings_capability() ) ) {
			$tabs['policies'] = __( 'Policies', 'axle-agent-approvals' );
		}

		echo '<div class="wrap axle-ui axle-agent-approvals-wrap" data-axle-agent-approvals-pending="' . (int) $count . '" data-axle-agent-approvals-tab="' . esc_attr( $tab ) . '" data-axle-agent-approvals-cancel="' . esc_attr__( 'Cancel', 'axle-agent-approvals' ) . '" data-axle-agent-approvals-busy="' . esc_attr__( 'Trying the policy on past calls.', 'axle-agent-approvals' ) . '">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Axle Agent Approvals', 'axle-agent-approvals' ) . '</h1>';
		$this->render_pause( false );
		echo '<hr class="wp-header-end">';
		$this->render_pause( true );
		$this->render_message();
		$this->render_requirements();

		echo '<nav class="nav-tab-wrapper axle-agent-approvals-tabs">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', $key === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';

		$intros = array(
			'requests' => __( 'Agent calls that wait for a person. Approving runs the call as the agent\'s user; rejecting tells the agent why.', 'axle-agent-approvals' ),
			'activity' => __( 'Every call an agent made, and what your rules did with it.', 'axle-agent-approvals' ),
			'policies' => __( 'Rules decide which agent calls run, wait for approval or are refused.', 'axle-agent-approvals' ),
		);
		if ( isset( $intros[ $tab ] ) ) {
			echo '<p class="axle-intro">' . esc_html( $intros[ $tab ] ) . '</p>';
		}

		if ( 'requests' === $tab && ! Request::has( 'axle_agent_approvals_request' ) ) {
			$this->render_steps();
		}

		switch ( $tab ) {
			case 'activity':
				( new ActivityView( $this->log, $this->settings ) )->render();
				break;
			case 'sessions':
				( new SessionsView( $this->log, $this->rollback ) )->render();
				break;
			case 'policies':
				if ( isset( $tabs['policies'] ) ) {
					$this->render_policies();
				}
				break;
			default:
				( new RequestsView( $this->requests, $this->suggestions ) )->render();
		}

		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The pause button beside the heading, or the banner under it once paused.
	 *
	 * @param bool $banner False for the part before the header rule, true for the part after it.
	 */
	private function render_pause( bool $banner ): void {
		$can     = current_user_can( self::settings_capability() );
		$paused  = $this->settings->is_paused();
		$confirm = $paused ? '' : __( 'This refuses agent writes through abilities and the REST API until someone resumes them. Agents can still read. A person can still approve a held call, and XML-RPC calls, if you allowed them, are not paused. You can undo it with the Resume button.', 'axle-agent-approvals' );

		if ( $banner !== $paused ) {
			if ( ! $banner ) {
				echo '<span class="axle-status"><span class="axle-badge axle-badge--warning">' . esc_html__( 'Paused', 'axle-agent-approvals' ) . '</span></span>';
			}
			return;
		}

		if ( $paused ) {
			$by = get_userdata( (int) $this->settings->get( 'paused_by' ) );
			echo '<div class="notice notice-warning inline axle-agent-approvals-paused" role="status"><p><strong>' . esc_html__( 'Agent writes are paused.', 'axle-agent-approvals' ) . '</strong> ';
			if ( $by ) {
				/* translators: %s: user name. */
				echo esc_html( sprintf( __( 'Paused by %s.', 'axle-agent-approvals' ), $by->display_name ) ) . ' ' . wp_kses( AxleUi::relative_time( (int) $this->settings->get( 'paused_at' ) ), Display::allowed_html() ) . '. ';
			}
			echo esc_html__( 'Agents can still read. Writes through abilities and the REST API are refused. A person can still approve a held call, and XML-RPC calls, if you allowed them, are not paused.', 'axle-agent-approvals' );
			echo '</p>';
		}

		if ( $can ) {
			printf(
				'<form method="post" action="%1$s" class="axle-agent-approvals-pause-form"><input type="hidden" name="action" value="axle_agent_approvals_pause"><input type="hidden" name="axle_agent_approvals_do" value="%2$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $paused ? 'resume' : 'pause' )
			);
			wp_nonce_field( 'axle_agent_approvals_pause' );
			printf(
				'<button type="submit" class="%1$s" data-axle-agent-approvals-confirm="%2$s" data-axle-agent-approvals-action="%3$s">%4$s</button></form>',
				esc_attr( $paused ? 'button' : 'page-title-action axle-agent-approvals-pause-button' ),
				esc_attr( $confirm ),
				esc_attr( $paused ? 'resume' : 'pause' ),
				esc_html( $paused ? __( 'Resume agent writes', 'axle-agent-approvals' ) : __( 'Pause agent writes', 'axle-agent-approvals' ) )
			);
		}

		if ( $paused ) {
			echo '</div>';
		}
	}

	/**
	 * The message after a form was handled.
	 */
	private function render_message(): void {
		$code = Request::key( self::NOTICE_ARG );
		if ( '' === $code ) {
			return;
		}

		$messages = array(
			'executed'       => array( 'success', __( 'Approved. The call ran.', 'axle-agent-approvals' ) ),
			'approved'       => array( 'success', __( 'Approved, waiting for the agent. It runs when the agent sends the same call again.', 'axle-agent-approvals' ) ),
			'failed'         => array( 'warning', __( 'Approved, but the call failed. The error is under Result.', 'axle-agent-approvals' ) ),
			'rejected'       => array( 'success', __( 'Rejected. The agent will see your reason.', 'axle-agent-approvals' ) ),
			'rehearsed'      => array( 'success', __( 'Rehearsed. Nothing was kept: the call ran and its database changes were rolled back. What it did is under Rehearsal.', 'axle-agent-approvals' ) ),
			'error'          => array( 'error', __( 'That did not work.', 'axle-agent-approvals' ) ),
			'rolled_back'    => array( 'success', __( 'Session rolled back.', 'axle-agent-approvals' ) ),
			'paused'         => array( 'warning', __( 'Agent writes are paused.', 'axle-agent-approvals' ) ),
			'resumed'        => array( 'success', __( 'Agent writes are allowed again.', 'axle-agent-approvals' ) ),
			'saved'          => array( 'success', __( 'Policies saved.', 'axle-agent-approvals' ) ),
			'webhook_ok'     => array( 'success', __( 'Policies saved. The test message was delivered.', 'axle-agent-approvals' ) ),
			'webhook_failed' => array( 'error', __( 'Policies saved. The test message was not delivered. Check the address and try again.', 'axle-agent-approvals' ) ),
			'webhook_none'   => array( 'warning', __( 'Policies saved. Enter a webhook address to send a test.', 'axle-agent-approvals' ) ),
			'rule_added'     => array( 'success', __( 'Rule added. It is the first rule, so it applies right away.', 'axle-agent-approvals' ) ),
			'rule_gone'      => array( 'success', __( 'Rule removed.', 'axle-agent-approvals' ) ),
			'dismissed'      => array( 'success', __( 'Suggestion hidden. It will not come back for you.', 'axle-agent-approvals' ) ),
			'steps_done'     => array( 'success', __( 'Getting started hidden.', 'axle-agent-approvals' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		// The details were kept for this person by the handler, never read from the address.
		$extra = self::take_detail();
		$text  = $messages[ $code ][1] . ( '' !== $extra ? ' ' . $extra : '' );

		printf(
			'<div class="notice notice-%1$s is-dismissible axle-agent-approvals-message" data-axle-agent-approvals-speak="%2$s"><p>%3$s',
			esc_attr( $messages[ $code ][0] ),
			esc_attr( $text ),
			esc_html( $text )
		);

		// An added rule can be taken out again.
		$rule_id = Request::key( self::RULE_ARG );
		if ( 'rule_added' === $code && '' !== $rule_id && current_user_can( self::settings_capability() ) ) {
			$undo = add_query_arg(
				array(
					'action'       => 'axle_agent_approvals_undo_rule',
					self::RULE_ARG => $rule_id,
				),
				admin_url( 'admin-post.php' )
			);
			printf( ' <a href="%1$s">%2$s</a>', esc_url( wp_nonce_url( $undo, 'axle_agent_approvals_undo_rule_' . $rule_id ) ), esc_html__( 'Undo', 'axle-agent-approvals' ) );
		}

		echo '</p></div>';
	}

	/**
	 * Warns, on this screen only, when ability calls cannot be guarded.
	 */
	private function render_requirements(): void {
		$message = Requirements::message();
		if ( '' === $message ) {
			return;
		}

		echo '<div class="notice notice-warning is-dismissible inline axle-agent-approvals-requirements"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Keeps the details of a message for the current person, for the next screen.
	 *
	 * @param string $detail Plain text.
	 */
	private static function keep_detail( string $detail ): void {
		set_transient( 'axle_agent_approvals_detail_' . get_current_user_id(), $detail, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * The details kept for the current person, once.
	 *
	 * @return string Plain text.
	 */
	private static function take_detail(): string {
		$key    = 'axle_agent_approvals_detail_' . get_current_user_id();
		$detail = get_transient( $key );
		if ( false === $detail ) {
			return '';
		}

		delete_transient( $key );

		return sanitize_text_field( (string) $detail );
	}

	/**
	 * Approve or reject.
	 */
	public function handle_decide(): void {
		$id = isset( $_POST['axle_agent_approvals_request'] ) ? absint( $_POST['axle_agent_approvals_request'] ) : 0;
		check_admin_referer( 'axle_agent_approvals_decide_' . $id );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to decide agent requests.', 'axle-agent-approvals' ), 403 );
		}

		$decision = isset( $_POST['axle_agent_approvals_decision'] ) ? sanitize_key( wp_unslash( $_POST['axle_agent_approvals_decision'] ) ) : '';
		$reason   = isset( $_POST['axle_agent_approvals_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['axle_agent_approvals_reason'] ) ) : '';
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			$this->back( self::request_url( $id ), 'error' );
		}

		// Fields left ticked when approving in part. Nothing ticked is an error, not an approval of everything.
		$only = null;
		if ( 'approve' === $decision && ! empty( $_POST['axle_agent_approvals_partial'] ) ) {
			$only = isset( $_POST['axle_agent_approvals_allow'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['axle_agent_approvals_allow'] ) ) : array();
		}

		$result = 'approve' === $decision
			? $this->approvals->approve( $id, get_current_user_id(), $only )
			: $this->approvals->reject( $id, get_current_user_id(), $reason );

		if ( is_wp_error( $result ) ) {
			$this->back( self::request_url( $id ), 'error', $result->get_error_message() );
		}

		$this->back( self::request_url( $id ), 'approve' === $decision ? (string) $result['status'] : 'rejected' );
	}

	/**
	 * Runs a held request in a transaction that is rolled back, and shows what it did.
	 */
	public function handle_rehearse(): void {
		$id = isset( $_POST['axle_agent_approvals_request'] ) ? absint( $_POST['axle_agent_approvals_request'] ) : 0;
		check_admin_referer( 'axle_agent_approvals_rehearse_' . $id );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to decide agent requests.', 'axle-agent-approvals' ), 403 );
		}

		$report = ( new Rehearsal( $this->requests, $this->approvals ) )->run( $id, get_current_user_id() );
		if ( is_wp_error( $report ) ) {
			$this->back( self::request_url( $id ), 'error', $report->get_error_message() );
		}

		$this->back( self::request_url( $id ), 'rehearsed' );
	}

	/**
	 * Roll back a session.
	 */
	public function handle_rollback(): void {
		$session = isset( $_POST['axle_agent_approvals_session'] ) ? sanitize_text_field( wp_unslash( $_POST['axle_agent_approvals_session'] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_rollback_' . $session );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to roll back agent sessions.', 'axle-agent-approvals' ), 403 );
		}

		$rows = $this->log->session_rows( $session );
		if ( $this->log->was_truncated() ) {
			$this->back( self::url( 'sessions', array( 'axle_agent_approvals_session' => $session ) ), 'error', __( 'This session is too long to roll back from this screen. Nothing was changed.', 'axle-agent-approvals' ) );
		}

		// Posts and values ticked as "roll back anyway": post IDs, and "d" plus letters and digits for the rest.
		$include = isset( $_POST['axle_agent_approvals_include'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['axle_agent_approvals_include'] ) ) : array();
		$plan    = $this->rollback->plan( $rows );
		$result  = $this->rollback->run( $plan, $session, $include );

		$detail = sprintf(
			/* translators: 1: posts restored, 2: posts trashed, 3: failures. */
			__( 'Restored %1$d, moved to the trash %2$d, failed %3$d.', 'axle-agent-approvals' ),
			$result['restored'],
			$result['trashed'],
			$result['failed']
		);
		if ( $result['values'] ) {
			$detail .= ' ' . sprintf(
				/* translators: %d: number of settings, custom fields and term lists. */
				_n( '%d setting, custom field or term list put back.', '%d settings, custom fields and term lists put back.', $result['values'], 'axle-agent-approvals' ),
				$result['values']
			);
		}
		if ( $result['denied'] ) {
			$detail .= ' ' . sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was left alone because you are not allowed to change it.', '%d posts were left alone because you are not allowed to change them.', $result['denied'], 'axle-agent-approvals' ),
				$result['denied']
			);
		}

		if ( $result['edited'] ) {
			$detail .= ' ' . sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was left alone because a person saved it after the agent did.', '%d posts were left alone because a person saved them after the agent did.', $result['edited'], 'axle-agent-approvals' ),
				$result['edited']
			);
		}

		$this->back( self::url( 'sessions', array( 'axle_agent_approvals_session' => $session ) ), 'rolled_back', $detail );
	}

	/**
	 * Puts back what a rollback replaced in settings, custom fields and term lists.
	 */
	public function handle_rollback_undo(): void {
		$session = isset( $_POST['axle_agent_approvals_session'] ) ? sanitize_text_field( wp_unslash( $_POST['axle_agent_approvals_session'] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_rollback_undo_' . $session );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to roll back agent sessions.', 'axle-agent-approvals' ), 403 );
		}

		$result = $this->rollback->redo( $session );
		if ( is_wp_error( $result ) ) {
			$this->back( self::url( 'sessions', array( 'axle_agent_approvals_session' => $session ) ), 'error', $result->get_error_message() );
		}

		$this->back(
			self::url( 'sessions', array( 'axle_agent_approvals_session' => $session ) ),
			'rolled_back',
			sprintf(
				/* translators: 1: values put back, 2: failures, 3: left alone. */
				__( 'Put back the agent\'s version of %1$d settings, custom fields and term lists. Failed %2$d, left alone %3$d.', 'axle-agent-approvals' ),
				$result['restored'],
				$result['failed'],
				$result['denied']
			)
		);
	}

	/**
	 * Pause or resume.
	 */
	public function handle_pause(): void {
		check_admin_referer( 'axle_agent_approvals_pause' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to pause agents.', 'axle-agent-approvals' ), 403 );
		}

		$resume = isset( $_POST['axle_agent_approvals_do'] ) && 'resume' === sanitize_key( wp_unslash( $_POST['axle_agent_approvals_do'] ) );
		if ( $resume ) {
			$this->settings->resume( get_current_user_id() );
		} else {
			$this->settings->pause( get_current_user_id() );
		}

		$referer = wp_get_referer();
		$this->back( $referer ? $referer : self::url(), $resume ? 'resumed' : 'paused' );
	}

	/**
	 * Save policies.
	 */
	public function handle_policies(): void {
		check_admin_referer( 'axle_agent_approvals_policies' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'axle-agent-approvals' ), 403 );
		}

		$posted = $this->posted_policy();
		$url    = isset( $_POST['axle_agent_approvals_webhook_url'] ) ? Settings::clean_webhook_url( sanitize_text_field( wp_unslash( $_POST['axle_agent_approvals_webhook_url'] ) ) ) : '';

		// The webhook shows details only for what the person who set it up could open.
		$by = $url === $this->settings->get( 'webhook_url' ) && (int) $this->settings->get( 'webhook_by' ) > 0 ? (int) $this->settings->get( 'webhook_by' ) : get_current_user_id();

		$this->settings->update(
			array(
				'rate_limit'     => $posted['rate_limit'],
				'retention_days' => isset( $_POST['axle_agent_approvals_retention_days'] ) ? absint( $_POST['axle_agent_approvals_retention_days'] ) : 30,
				'email'          => ! empty( $_POST['axle_agent_approvals_email'] ),
				'notice'         => ! empty( $_POST['axle_agent_approvals_notice'] ),
				'webhook_url'    => $url,
				'webhook_format' => isset( $_POST['axle_agent_approvals_webhook_format'] ) ? sanitize_key( wp_unslash( $_POST['axle_agent_approvals_webhook_format'] ) ) : 'json',
				'webhook_by'     => '' === $url ? 0 : $by,
				'batch_minutes'  => isset( $_POST['axle_agent_approvals_batch_minutes'] ) ? absint( $_POST['axle_agent_approvals_batch_minutes'] ) : 5,
				'reminder_hours' => isset( $_POST['axle_agent_approvals_reminder_hours'] ) ? absint( $_POST['axle_agent_approvals_reminder_hours'] ) : 4,
				'allow_xmlrpc'   => ! empty( $_POST['axle_agent_approvals_allow_xmlrpc'] ),
				'defaults'       => $posted['defaults'],
			)
		);

		$rules = $posted['rules'];
		$this->settings->save_rules( $rules );

		if ( ! empty( $_POST['axle_agent_approvals_send_test'] ) ) {
			if ( '' === $url ) {
				$this->back( self::url( 'policies' ), 'webhook_none' );
			}
			$webhook = new Webhook( $this->settings );
			$this->back( self::url( 'policies' ), $webhook->test() ? 'webhook_ok' : 'webhook_failed', (string) ( Webhook::status()['message'] ?? '' ) );
		}

		$this->back( self::url( 'policies' ), 'saved' );
	}

	/**
	 * The policy fields of the Policies form: rules, what happens when no rule matches and the rate limit.
	 * The caller has checked the capability.
	 *
	 * @return array{rules: array[], defaults: array, rate_limit: int}
	 */
	private function posted_policy(): array {
		check_admin_referer( 'axle_agent_approvals_policies' );

		$defaults = isset( $_POST['axle_agent_approvals_defaults'] ) && is_array( $_POST['axle_agent_approvals_defaults'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['axle_agent_approvals_defaults'] ) ) : array();
		$limit    = isset( $_POST['axle_agent_approvals_rate_limit'] ) ? absint( $_POST['axle_agent_approvals_rate_limit'] ) : 60;
		$rules    = array();
		if ( isset( $_POST['axle_agent_approvals_rules'] ) && is_array( $_POST['axle_agent_approvals_rules'] ) ) {
			foreach ( map_deep( wp_unslash( $_POST['axle_agent_approvals_rules'] ), 'sanitize_text_field' ) as $rule ) {
				if ( ! is_array( $rule ) || ! empty( $rule['remove'] ) ) {
					continue;
				}
				$rules[] = array(
					'id'      => sanitize_key( (string) ( $rule['id'] ?? '' ) ),
					'scope'   => sanitize_key( (string) ( $rule['scope'] ?? '' ) ),
					'subject' => (string) ( $rule['subject'] ?? '' ),
					'pattern' => (string) ( $rule['pattern'] ?? '' ),
					'action'  => sanitize_key( (string) ( $rule['action'] ?? '' ) ),
				);
			}
		}

		return array(
			'rules'      => $rules,
			'defaults'   => $defaults,
			'rate_limit' => $limit,
		);
	}

	/**
	 * The Policies tab. When the form was posted with "Try this policy", replays
	 * the log against the draft in it and shows the result above the form.
	 */
	private function render_policies(): void {
		$view = new PoliciesView( $this->settings, $this->log, $this->simulator, $this->connections );

		if ( ! isset( $_POST['axle_agent_approvals_try'] ) ) {
			$view->render();
			return;
		}

		check_admin_referer( 'axle_agent_approvals_policies' );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'axle-agent-approvals' ), 403 );
		}

		$posted = $this->posted_policy();
		$days   = Simulator::days( isset( $_POST['axle_agent_approvals_try_days'] ) ? absint( $_POST['axle_agent_approvals_try_days'] ) : 0 );
		$draft  = $this->simulator->draft( $posted );
		$result = $this->simulator->run(
			array(
				'live'  => $this->simulator->live(),
				'draft' => $draft,
			),
			$days
		);

		update_user_meta( get_current_user_id(), 'axle_agent_approvals_tried_policy', time() );

		$view->render( $draft, $result, $days );
	}

	/**
	 * The "Get started" card, until it is done or dismissed by this user.
	 */
	private function render_steps(): void {
		$user = get_current_user_id();
		if ( ! current_user_can( self::settings_capability() ) || get_user_meta( $user, Suggestions::STEPS_META, true ) ) {
			return;
		}

		$steps = array(
			array(
				'title' => __( 'Connect an agent', 'axle-agent-approvals' ),
				'text'  => Requirements::mcp_adapter()
					? __( 'An agent counts once it calls the site with an application password or through the MCP adapter. Create an application password in your profile.', 'axle-agent-approvals' )
					: __( 'An agent counts once it calls the site with an application password. Create one in your profile. The MCP adapter plugin is not active, so agents cannot connect through MCP until you install it.', 'axle-agent-approvals' ),
				'done'  => (bool) $this->log->identities(),
				'url'   => admin_url( 'profile.php#application-passwords-section' ),
				'label' => __( 'Create an application password', 'axle-agent-approvals' ),
			),
			array(
				'title' => __( 'Check the rules', 'axle-agent-approvals' ),
				'text'  => __( 'By default reads and writes run and are logged, and destructive calls wait for approval. Change that for an agent, a user or a role.', 'axle-agent-approvals' ),
				'done'  => false !== get_option( Settings::OPTION, false ) || (bool) $this->settings->rules(),
				'url'   => self::url( 'policies' ),
				'label' => __( 'Open policies', 'axle-agent-approvals' ),
			),
			array(
				'title' => __( 'Try a policy on past calls', 'axle-agent-approvals' ),
				'text'  => __( 'See what a rule would have held, allowed or refused over the last 30 days before you switch it on.', 'axle-agent-approvals' ),
				'done'  => (bool) get_user_meta( $user, 'axle_agent_approvals_tried_policy', true ),
				'url'   => self::url( 'policies' ) . '#axle-agent-approvals-try',
				'label' => __( 'Try a policy', 'axle-agent-approvals' ),
			),
		);

		$open = array_filter(
			$steps,
			static function ( array $step ): bool {
				return ! $step['done'];
			}
		);
		if ( ! $open ) {
			return;
		}

		echo '<section class="axle-card axle-agent-approvals-steps" aria-labelledby="axle-agent-approvals-steps-title"><h2 class="axle-card__title" id="axle-agent-approvals-steps-title">' . esc_html__( 'Get started', 'axle-agent-approvals' ) . '</h2><ol class="axle-steps">';
		foreach ( $steps as $step ) {
			printf(
				'<li class="axle-step"><div class="axle-step__body"><strong class="axle-step__title">%1$s</strong><p>%2$s</p></div>',
				esc_html( $step['title'] ),
				esc_html( $step['text'] )
			);
			if ( $step['done'] ) {
				echo '<span class="axle-badge axle-badge--good">' . esc_html__( 'Done', 'axle-agent-approvals' ) . '</span>';
			} else {
				printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $step['url'] ), esc_html( $step['label'] ) );
			}
			echo '</li>';
		}
		echo '</ol>';
		printf( '<form method="post" action="%1$s"><input type="hidden" name="action" value="axle_agent_approvals_dismiss_steps">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'axle_agent_approvals_dismiss_steps' );
		printf( '<p><button type="submit" class="button-link">%1$s</button></p></form></section>', esc_html__( 'Hide this', 'axle-agent-approvals' ) );
	}

	/**
	 * Help tabs for the screen: an overview, and one tab for each job of the tab being shown.
	 */
	public function help(): void {
		$tab = $this->tab();

		$tabs = array(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'axle-agent-approvals' ),
				'content' => '<p>' . esc_html__( 'Axle Agent Approvals watches AI agents that call this site, through application passwords or the MCP adapter. It holds risky calls until a person approves them, keeps a log of every call and lets you roll back what an agent changed.', 'axle-agent-approvals' ) . '</p><p>' . esc_html__( 'Requests are the calls waiting for you. Activity is the log. Sessions group one agent\'s work. Policies are the rules.', 'axle-agent-approvals' ) . '</p>',
			),
		);

		$jobs = array(
			'requests' => array(
				array(
					'id'      => 'deciding',
					'title'   => __( 'Deciding a request', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Open a waiting request to see what it would change. Approve and run runs it now as the user the agent signed in as. Reject tells the agent your reason. You can only decide a request about something you could change yourself.', 'axle-agent-approvals' ) . '</p>',
				),
				array(
					'id'      => 'suggestions',
					'title'   => __( 'Suggested rules', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'When you approve the same kind of call from the same agent many times and never reject it, the queue suggests an allow rule. It shows what the rule would have done over the last 30 days. Nothing is added until you accept, and you can undo it.', 'axle-agent-approvals' ) . '</p>',
				),
			),
			'activity' => array(
				array(
					'id'      => 'filtering',
					'title'   => __( 'Finding a call', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Filter by agent, outcome or part of the ability name or route. The Why column says which rule or default decided the call.', 'axle-agent-approvals' ) . '</p>',
				),
			),
			'sessions' => array(
				array(
					'id'      => 'rollback',
					'title'   => __( 'Rolling back', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Review a session to see the posts the agent changed. Roll back restores each one to how it was before, or moves what the agent created to the trash. Posts you are not allowed to edit are left alone.', 'axle-agent-approvals' ) . '</p>',
				),
				array(
					'id'      => 'evidence',
					'title'   => __( 'Evidence', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Download signed evidence for a session: its calls, decisions, approvers and timings as a JSON file this site signs. The command wp axle-agent-approvals verify-evidence checks it later.', 'axle-agent-approvals' ) . '</p>',
				),
			),
			'policies' => array(
				array(
					'id'      => 'notifications',
					'title'   => __( 'Telling approvers', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Approvers get an email when a call is held, and the webhook gets a message if you set one. The first request after a quiet spell goes out at once. Requests that follow within the group time are sent together. A reminder goes out before a request expires.', 'axle-agent-approvals' ) . '</p><p>' . esc_html__( 'Each approver can turn their own email, reminders and notice off on their profile. People are only told about requests on things they could change themselves. Nobody can approve from a message: the link opens wp-admin, where you sign in and confirm.', 'axle-agent-approvals' ) . '</p>',
				),
				array(
					'id'      => 'rules',
					'title'   => __( 'Rules', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'The first matching rule wins: rules for the agent first, then its user, then its role, then every agent. When no rule matches, the default for the kind of call decides.', 'axle-agent-approvals' ) . '</p>',
				),
				array(
					'id'      => 'try',
					'title'   => __( 'Trying a policy', 'axle-agent-approvals' ),
					'content' => '<p>' . esc_html__( 'Try this policy replays past calls against the form as it is now, without saving it. It shows, per agent, how many calls would be allowed, held, refused or rate limited, and how that differs from today.', 'axle-agent-approvals' ) . '</p>',
				),
			),
		);

		AxleUi::help_tabs( array_merge( $tabs, $jobs[ $tab ] ?? array() ) );
	}

	/**
	 * Adds a suggested allow rule.
	 */
	public function handle_accept_suggestion(): void {
		$key = isset( $_POST['axle_agent_approvals_suggestion'] ) ? sanitize_key( wp_unslash( $_POST['axle_agent_approvals_suggestion'] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_suggestion_' . $key );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'axle-agent-approvals' ), 403 );
		}

		$suggestion = $this->suggestions->find( $key );
		$rule       = $suggestion ? $this->suggestions->accept( $suggestion, get_current_user_id() ) : null;
		if ( ! $rule ) {
			$this->back( self::url( 'requests' ), 'error', __( 'That suggestion is no longer valid. Nothing was changed.', 'axle-agent-approvals' ) );
		}

		$args = array(
			self::NOTICE_ARG => 'rule_added',
			self::RULE_ARG   => $rule['id'],
		);
		wp_safe_redirect( add_query_arg( $args, self::url( 'requests' ) ) );
		exit;
	}

	/**
	 * Hides a suggestion for the current user.
	 */
	public function handle_dismiss_suggestion(): void {
		$key = isset( $_POST['axle_agent_approvals_suggestion'] ) ? sanitize_key( wp_unslash( $_POST['axle_agent_approvals_suggestion'] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_suggestion_' . $key );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'axle-agent-approvals' ), 403 );
		}

		$this->suggestions->dismiss( $key, get_current_user_id() );
		$this->back( self::url( 'requests' ), 'dismissed' );
	}

	/**
	 * Takes an added rule out again.
	 */
	public function handle_undo_rule(): void {
		$id = isset( $_GET[ self::RULE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RULE_ARG ] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_undo_rule_' . $id );
		if ( ! current_user_can( self::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change agent policies.', 'axle-agent-approvals' ), 403 );
		}

		$this->settings->delete_rule( $id );
		$this->back( self::url( 'requests' ), 'rule_gone' );
	}

	/**
	 * Hides the Get started card for the current user.
	 */
	public function handle_dismiss_steps(): void {
		check_admin_referer( 'axle_agent_approvals_dismiss_steps' );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'axle-agent-approvals' ), 403 );
		}

		update_user_meta( get_current_user_id(), Suggestions::STEPS_META, 1 );
		$this->back( self::url( 'requests' ), 'steps_done' );
	}

	/**
	 * Sends the signed evidence file of a session.
	 */
	public function handle_evidence(): void {
		$session = isset( $_POST['axle_agent_approvals_session'] ) ? sanitize_text_field( wp_unslash( $_POST['axle_agent_approvals_session'] ) ) : '';
		check_admin_referer( 'axle_agent_approvals_evidence_' . $session );
		if ( ! current_user_can( Notifier::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to see agent activity.', 'axle-agent-approvals' ), 403 );
		}

		$file = $this->evidence->export( $session );
		if ( ! $file ) {
			$this->back( self::url( 'sessions' ), 'error', __( 'No calls in that session.', 'axle-agent-approvals' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="agent-session-evidence-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		// A JSON file with its own content type. These are the same bytes as Evidence::encode(), which the signature covers.
		echo wp_json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * Redirects back with a message, and stops.
	 *
	 * @param string $url    Where to.
	 * @param string $code   Message code.
	 * @param string $detail Extra text.
	 */
	private function back( string $url, string $code, string $detail = '' ): void {
		if ( '' !== $detail ) {
			self::keep_detail( $detail );
		}

		wp_safe_redirect( add_query_arg( self::NOTICE_ARG, $code, remove_query_arg( array( self::NOTICE_ARG, self::RULE_ARG ), $url ) ) );
		exit;
	}
}
