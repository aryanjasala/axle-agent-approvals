<?php
/**
 * WP-CLI commands.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Cli;

use AryanX\Axle\AgentApprovals\Approvals;
use AryanX\Axle\AgentApprovals\Connections;
use AryanX\Axle\AgentApprovals\Capability;
use AryanX\Axle\AgentApprovals\Cleanup;
use AryanX\Axle\AgentApprovals\Editor;
use AryanX\Axle\AgentApprovals\Evidence;
use AryanX\Axle\AgentApprovals\Log;
use AryanX\Axle\AgentApprovals\Notifier;
use AryanX\Axle\AgentApprovals\Preferences;
use AryanX\Axle\AgentApprovals\Presets;
use AryanX\Axle\AgentApprovals\Rehearsal;
use AryanX\Axle\AgentApprovals\Requests;
use AryanX\Axle\AgentApprovals\Rollback;
use AryanX\Axle\AgentApprovals\Schema;
use AryanX\Axle\AgentApprovals\Settings;
use AryanX\Axle\AgentApprovals\Simulator;
use AryanX\Axle\AgentApprovals\Webhook;

defined( 'ABSPATH' ) || exit;

/**
 * Review agent calls, decide held requests, pause agents and roll back sessions.
 *
 * ## EXAMPLES
 *
 *     wp axle-agent-approvals pending
 *     wp axle-agent-approvals approve 12
 *     wp axle-agent-approvals reject 13 --reason="Not this post."
 *     wp axle-agent-approvals log --status=denied --format=json
 *     wp axle-agent-approvals rollback 6f0c2f8e-0a3e-4f53-9d1c-0d6a1f1c4b8a --dry-run
 */
final class Command {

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
	 * Replays the log against a policy.
	 *
	 * @var Simulator
	 */
	private Simulator $simulator;

	/**
	 * Tells approvers.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Signed session evidence.
	 *
	 * @var Evidence
	 */
	private Evidence $evidence;

	/**
	 * The editor panel's back end.
	 *
	 * @var Editor|null
	 */
	private ?Editor $editor;

	/**
	 * Agent connections and their coverage.
	 *
	 * @var Connections|null
	 */
	private ?Connections $connections;

	/**
	 * Sets up the command.
	 *
	 * @param Settings    $settings  Settings.
	 * @param Log         $log       The audit log.
	 * @param Requests    $requests  The approval queue.
	 * @param Approvals   $approvals Approvals.
	 * @param Rollback    $rollback  Session rollback.
	 * @param Simulator   $simulator Replays the log against a policy.
	 * @param Evidence    $evidence  Signed session evidence.
	 * @param Notifier    $notifier  Tells approvers.
	 * @param Editor      $editor    The editor panel's back end, for single-post undo.
	 * @param Connections $connections Agent connections and their coverage.
	 */
	public function __construct( Settings $settings, Log $log, Requests $requests, Approvals $approvals, Rollback $rollback, Simulator $simulator, Evidence $evidence, ?Notifier $notifier = null, ?Editor $editor = null, ?Connections $connections = null ) {
		$this->connections = $connections;
		$this->editor      = $editor;
		$this->notifier    = $notifier;
		$this->settings    = $settings;
		$this->log         = $log;
		$this->requests    = $requests;
		$this->approvals   = $approvals;
		$this->rollback    = $rollback;
		$this->simulator   = $simulator;
		$this->evidence    = $evidence;
	}

	/**
	 * Lists agent calls, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--identity=<identity>]
	 * : Only this agent: an application password UUID, app:<uuid>, user:<id> or a user login.
	 *
	 * [--status=<status>]
	 * : Only calls with this outcome.
	 * ---
	 * options:
	 *   - allowed
	 *   - denied
	 *   - held
	 *   - executed
	 *   - failed
	 *   - refused
	 * ---
	 *
	 * [--session=<session>]
	 * : Only calls in this session.
	 *
	 * [--limit=<n>]
	 * : Most rows. Default 50.
	 *
	 * [--fields=<fields>]
	 * : Fields to show.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function log( $args, $assoc_args ): void {
		$found = $this->log->query(
			array(
				'identity' => isset( $assoc_args['identity'] ) ? self::identity( (string) $assoc_args['identity'] ) : '',
				'decision' => (string) ( $assoc_args['status'] ?? '' ),
				'session'  => (string) ( $assoc_args['session'] ?? '' ),
				'limit'    => (int) ( $assoc_args['limit'] ?? 50 ),
			)
		);

		$rows = array_map(
			static function ( array $row ): array {
				return array(
					'id'          => (int) $row['id'],
					'created'     => $row['created'],
					'agent'       => Log::identity_label( $row ),
					'identity'    => $row['identity'],
					'via'         => $row['via'],
					'call'        => trim( $row['method'] . ' ' . $row['target'] ),
					'kind'        => $row['kind'],
					'status'      => $row['decision'],
					'reason'      => $row['reason'],
					'result'      => $row['result'],
					'request_id'  => (int) $row['request_id'],
					'duration_ms' => (int) $row['duration_ms'],
					'session'     => $row['session'],
					'ip'          => $row['ip'],
					'input'       => $row['input'],
				);
			},
			$found['rows']
		);

		self::format( $assoc_args, $rows, array( 'id', 'created', 'agent', 'call', 'status', 'reason', 'result' ) );
	}

	/**
	 * Lists requests waiting for approval.
	 *
	 * ## OPTIONS
	 *
	 * [--fields=<fields>]
	 * : Fields to show.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function pending( $args, $assoc_args ): void {
		$rows = array();
		foreach ( $this->requests->query(
			array(
				'status' => Requests::PENDING,
				'limit'  => 1000,
			)
		)['rows'] as $row ) {
			if ( Requests::is_overdue( $row ) ) {
				continue;
			}
			$rows[] = self::request_row( $row );
		}

		self::format( $assoc_args, $rows, array( 'id', 'created', 'agent', 'call', 'preview', 'expires' ) );
	}

	/**
	 * Shows one request, with its input and preview.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Request ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: yaml
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function show( $args, $assoc_args ): void {
		$row = $this->requests->get( (int) $args[0] );
		if ( ! $row ) {
			\WP_CLI::error( 'No request with that ID.' );
		}

		$data            = self::request_row( $row );
		$data['input']   = json_decode( \AryanX\Axle\AgentApprovals\Redactor::encode( json_decode( (string) $row['input'], true ), 'input' ), true );
		$data['dry_run'] = Requests::preview( $row );
		$data['result']  = json_decode( (string) $row['result'], true );
		$data['reason']  = (string) $row['reason'];

		if ( 'json' === ( $assoc_args['format'] ?? 'yaml' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		\WP_CLI\Utils\format_items( 'yaml', array( $data ), array_keys( $data ) );
	}

	/**
	 * Approves a held request and runs it, as the user the agent signed in as.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Request ID.
	 *
	 * [--only=<keys>]
	 * : Approve in part: the input keys to allow, separated by commas, such as title,excerpt. The other fields the request shows are left out of the call. The keys are in the preview's "key" column of `wp axle-agent-approvals get`.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function approve( $args, $assoc_args = array() ): void {
		$only   = isset( $assoc_args['only'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['only'] ) ) ) ) : null;
		$result = $this->approvals->approve( (int) $args[0], get_current_user_id(), $only );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		if ( Requests::FAILED === $result['status'] ) {
			// error() exits with 1, so a script does not carry on as if the call had run.
			\WP_CLI::error( sprintf( 'Request %d was approved, but the call failed: %s', (int) $result['id'], (string) $result['result'] ) );
		}

		if ( Requests::APPROVED === $result['status'] ) {
			\WP_CLI::success( sprintf( 'Request %d: %s', (int) $result['id'], (string) $result['reason'] ) );
			return;
		}

		\WP_CLI::success( sprintf( 'Request %d was approved and ran%s.', (int) $result['id'], null !== $only && '' !== (string) $result['reason'] ? ' (' . lcfirst( rtrim( (string) $result['reason'], '.' ) ) . ')' : '' ) );
	}

	/**
	 * Runs a held request for real inside a database transaction, rolls it back and prints what it did.
	 *
	 * Web requests and emails are blocked while it runs. Files it writes are not stopped.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Request ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: yaml
	 * options:
	 *   - yaml
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function rehearse( $args, $assoc_args ): void {
		$report = ( new Rehearsal( $this->requests, $this->approvals ) )->run( (int) $args[0], get_current_user_id() );
		if ( is_wp_error( $report ) ) {
			\WP_CLI::error( $report->get_error_message() );
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'yaml' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );
			return;
		}

		\WP_CLI\Utils\format_items( 'yaml', array( $report ), array_keys( $report ) );
	}

	/**
	 * Rejects a held request.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Request ID.
	 *
	 * [--reason=<reason>]
	 * : Why. The agent sees it.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function reject( $args, $assoc_args ): void {
		$result = $this->approvals->reject( (int) $args[0], get_current_user_id(), (string) ( $assoc_args['reason'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Request %d was rejected.', (int) $result['id'] ) );
	}

	/**
	 * Pauses agent writes through abilities and the REST API. Reading keeps working.
	 */
	public function pause(): void {
		if ( ! $this->settings->pause( get_current_user_id() ) ) {
			\WP_CLI::warning( 'Agent writes were already paused.' );
			return;
		}

		\WP_CLI::success( 'Agent writes are paused.' );
	}

	/**
	 * Lets agent writes through again.
	 */
	public function resume(): void {
		if ( ! $this->settings->resume( get_current_user_id() ) ) {
			\WP_CLI::warning( 'Agent writes were not paused.' );
			return;
		}

		\WP_CLI::success( 'Agent writes are allowed again.' );
	}

	/**
	 * Shows whether agents are paused and how many requests wait.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		$data = array(
			'paused'     => $this->settings->is_paused() ? 'yes' : 'no',
			'pending'    => $this->requests->pending_count(),
			'rate_limit' => (int) $this->settings->get( 'rate_limit' ),
			'rules'      => count( $this->settings->all_rules() ),
		);

		self::format( $assoc_args, array( $data ), array_keys( $data ) );
	}

	/**
	 * Lists the ways an agent can reach this site, and whether each is covered.
	 *
	 * Exits with code 1 when one that is in use is not fully covered.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function connections( $args, $assoc_args ): void {
		$list = $this->connections ? $this->connections->all() : array();
		$rows = array();
		foreach ( $list as $connection ) {
			$connection['active'] = $connection['active'] ? 'yes' : 'no';
			$rows[]               = $connection;
		}

		self::format( $assoc_args, $rows, array( 'id', 'label', 'active', 'coverage', 'reason', 'last_seen' ) );

		if ( $this->connections && $this->connections->uncovered( $list ) ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Rolls back the posts an agent changed: edits go back to the revision saved
	 * before them, and posts it created go to the trash.
	 *
	 * ## OPTIONS
	 *
	 * <identity>
	 * : The agent: an application password UUID, app:<uuid>, user:<id> or a user login.
	 *
	 * [--since=<when>]
	 * : Roll back everything since then, such as "2 hours ago" or "2026-10-23 09:00". Default: the start of the agent's latest session.
	 *
	 * [--session=<session>]
	 * : Roll back this session instead.
	 *
	 * [--include-edited]
	 * : Also roll back posts a person saved after the agent did. Without it they are left alone, and the session stays open.
	 *
	 * [--dry-run]
	 * : Only show what would happen.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function rollback( $args, $assoc_args ): void {
		$identity = self::identity( (string) $args[0] );

		if ( ! empty( $assoc_args['session'] ) ) {
			$scope = (string) $assoc_args['session'];
			$rows  = $this->log->session_rows( $scope );
		} else {
			$since = isset( $assoc_args['since'] ) ? strtotime( (string) $assoc_args['since'] ) : $this->log->latest_session_start( $identity );
			if ( false === $since ) {
				\WP_CLI::error( 'Could not read --since. Try "2 hours ago" or "2026-10-23 09:00".' );
			}
			$scope = $identity;
			$rows  = $since ? $this->log->identity_rows( $identity, (int) $since ) : array();
		}

		if ( $this->log->was_truncated() ) {
			\WP_CLI::error( sprintf( 'This reads more than %d calls, so only part of it would be rolled back. Narrow it with --since, or raise the axle_agent_approvals_rollback_limit filter.', Log::rollback_limit() ) );
		}

		$plan    = $this->rollback->plan( $rows );
		$include = array();
		$items   = array();
		foreach ( $plan['posts'] as $item ) {
			if ( ! empty( $item['edited'] ) && ! empty( $assoc_args['include-edited'] ) ) {
				$include[] = (string) $item['post_id'];
			}
			$items[] = array(
				'post_id' => $item['post_id'],
				'title'   => $item['title'],
				'action'  => $item['possible'] && ( empty( $item['edited'] ) || in_array( (string) $item['post_id'], $include, true ) ) ? $item['action'] : 'skip',
				'note'    => $item['note'],
			);
		}
		foreach ( $plan['data'] as $item ) {
			if ( ! empty( $item['edited'] ) && ! empty( $assoc_args['include-edited'] ) ) {
				$include[] = (string) $item['id'];
			}
			$items[] = array(
				'post_id' => '',
				'title'   => $item['label'],
				'action'  => $item['possible'] && ( empty( $item['edited'] ) || in_array( (string) $item['id'], $include, true ) ) ? 'restore' : 'skip',
				'note'    => $item['note'],
			);
		}
		foreach ( $plan['other'] as $other ) {
			$items[] = array(
				'post_id' => '',
				'title'   => trim( $other['method'] . ' ' . $other['target'] ),
				'action'  => 'skip',
				'note'    => $other['note'],
			);
		}

		if ( ! $items ) {
			\WP_CLI::success( 'Nothing to roll back.' );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $items, array( 'post_id', 'title', 'action', 'note' ) );

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			return;
		}

		\WP_CLI::confirm( 'Roll back these changes?', $assoc_args );
		$result = $this->rollback->run( $plan, $scope, $include );
		$done   = sprintf( 'Restored %d, moved to the trash %d, failed %d, skipped %d, left alone because a person saved them since %d, settings, custom fields and term lists put back %d.', $result['restored'], $result['trashed'], $result['failed'], $result['skipped'], $result['edited'], $result['values'] );
		if ( $result['failed'] ) {
			\WP_CLI::error( $done );
		}
		\WP_CLI::success( $done );
	}

	/**
	 * Puts back what the last rollback of a session replaced in settings, custom
	 * fields and term lists, which is the agent's version. Posts are not part of
	 * this: their earlier versions are in the revisions.
	 *
	 * ## OPTIONS
	 *
	 * <session>
	 * : The session key, or the identity the rollback used.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @subcommand rollback-undo
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function rollback_undo( $args, $assoc_args ): void {
		$scope = (string) $args[0];
		$count = Rollback::redo_count( $scope );
		if ( ! $count ) {
			\WP_CLI::error( 'There is nothing to put back for this session.' );
		}

		\WP_CLI::confirm( sprintf( 'Put back the agent\'s version of %d settings, custom fields and term lists?', $count ), $assoc_args );
		$result = $this->rollback->redo( $scope );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		$done = sprintf( 'Put back %d, failed %d, left alone %d.', $result['restored'], $result['failed'], $result['denied'] );
		if ( $result['failed'] ) {
			\WP_CLI::error( $done );
		}
		\WP_CLI::success( $done );
	}

	/**
	 * Shows the latest agent change to a post.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: yaml
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @subcommand post-changes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function post_changes( $args, $assoc_args ): void {
		$post = get_post( (int) $args[0] );
		if ( ! $post || ! $this->editor ) {
			\WP_CLI::error( 'No post with that ID.' );
		}

		// WP-CLI has no signed-in person, so this shows the change; held requests need an approver and are left out.
		$data = $this->editor->state( $post, 0 )['change'];
		if ( null === $data ) {
			if ( 'json' === ( $assoc_args['format'] ?? 'yaml' ) ) {
				\WP_CLI::line( 'null' );
				return;
			}
			\WP_CLI::success( 'No agent has changed this post.' );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'yaml' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		\WP_CLI\Utils\format_items( 'yaml', array( $data ), array_keys( $data ) );
	}

	/**
	 * Undoes the latest agent change to one post, not the whole session.
	 *
	 * Puts the post back as it was just before the agent's call, or moves a post
	 * the agent created to the trash. Refuses when somebody saved the post after
	 * the call, unless --force. What the post is now stays in its revisions.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--force]
	 * : Undo although somebody saved the post since.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @subcommand undo-change
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function undo_change( $args, $assoc_args ): void {
		$post_id = (int) $args[0];
		if ( ! $this->editor || ! get_post( $post_id ) ) {
			\WP_CLI::error( 'No post with that ID.' );
		}

		\WP_CLI::confirm( sprintf( 'Undo the latest agent change to post %d?', $post_id ), $assoc_args );
		$result = $this->editor->undo_change( $post_id, 0, ! empty( $assoc_args['force'] ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Post %1$d was %2$s.', $post_id, (string) $result['action'] ) );
	}

	/**
	 * Lists agent sessions, most recent first.
	 *
	 * ## OPTIONS
	 *
	 * [--identity=<identity>]
	 * : Only this agent.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function sessions( $args, $assoc_args ): void {
		$rows = array();
		foreach ( $this->log->sessions( array( 'identity' => isset( $assoc_args['identity'] ) ? self::identity( (string) $assoc_args['identity'] ) : '' ) ) as $row ) {
			$rows[] = array(
				'session'     => $row['session'],
				'agent'       => Log::identity_label( $row ),
				'first'       => $row['first'],
				'last'        => $row['last'],
				'calls'       => (int) $row['calls'],
				'writes'      => (int) $row['writes'],
				'rolled_back' => (string) $row['rolled_back'],
			);
		}

		self::format( $assoc_args, $rows, array( 'session', 'agent', 'first', 'last', 'calls', 'writes', 'rolled_back' ) );
	}

	/**
	 * Tries a policy on the calls agents made in the last days.
	 *
	 * Decides each logged call again with the code live calls use, under the live
	 * policy and under the one you give, and says per agent how many calls would
	 * be allowed, held for approval, refused or rate limited. Nothing is saved
	 * and no call is run.
	 *
	 * ## OPTIONS
	 *
	 * [--policy=<file>]
	 * : A JSON file with the draft: "rules" (a list of scope, subject, pattern and action), "defaults" (readonly, write, destructive and unknown) and "rate_limit". Anything left out keeps its live value.
	 *
	 * [--without-rule=<id>]
	 * : Try the live policy without this rule (see `wp axle-agent-approvals rules`), instead of a file.
	 *
	 * [--days=<days>]
	 * : Days of history. The log only goes back as far as its retention setting.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. json and yaml print the whole result, with example calls.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals simulate --policy=tighter.json --days=14
	 *     wp axle-agent-approvals simulate --without-rule=3fa9c1d2 --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function simulate( $args, $assoc_args ): void {
		$live  = $this->simulator->live();
		$input = array();

		if ( isset( $assoc_args['policy'] ) ) {
			$path = (string) $assoc_args['policy'];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local file named on the command line.
			$json = is_readable( $path ) ? file_get_contents( $path ) : false;
			$data = false !== $json ? json_decode( $json, true ) : null;
			if ( ! is_array( $data ) ) {
				\WP_CLI::error( 'The policy file could not be read as JSON.' );
			}
			$input = $data;
		} elseif ( ! isset( $assoc_args['without-rule'] ) ) {
			\WP_CLI::error( 'Give a draft with --policy=<file>, or try removing a rule with --without-rule=<id>.' );
		}

		$draft = $this->simulator->draft( $input );
		if ( isset( $assoc_args['without-rule'] ) ) {
			$id = (string) $assoc_args['without-rule'];
			if ( ! in_array( $id, array_column( $live['rules'], 'id' ), true ) ) {
				\WP_CLI::error( sprintf( 'No rule with ID %s. See `wp axle-agent-approvals rules`.', $id ) );
			}
			$draft['rules'] = array_values(
				array_filter(
					$draft['rules'],
					static function ( array $rule ) use ( $id ): bool {
						return $rule['id'] !== $id;
					}
				)
			);
		}

		$result  = $this->simulator->run(
			array(
				'live'  => $live,
				'draft' => $draft,
			),
			(int) ( $assoc_args['days'] ?? 0 )
		);
		$summary = Simulator::summary( $result );
		$format  = (string) ( $assoc_args['format'] ?? 'table' );

		if ( in_array( $format, array( 'json', 'yaml' ), true ) ) {
			\WP_CLI::print_value( $summary, array( 'format' => $format ) );
			return;
		}

		$cell = static function ( array $agent, string $outcome ): string {
			$now  = (int) ( $agent['baseline'][ $outcome ] ?? 0 );
			$then = (int) ( $agent['policy'][ $outcome ] ?? 0 );

			return $now === $then ? (string) $then : $now . ' -> ' . $then;
		};

		$rows = array();
		foreach ( $summary['agents'] as $agent ) {
			$rows[] = array(
				'agent'        => $agent['label'],
				'calls'        => $agent['calls'],
				'allowed'      => $cell( $agent, 'allow' ),
				'held'         => $cell( $agent, 'require_approval' ),
				'refused'      => $cell( $agent, 'deny' ),
				'rate_limited' => $cell( $agent, 'rate_limit' ),
			);
		}

		if ( 'table' === $format ) {
			\WP_CLI::log( sprintf( 'Replayed %d calls from the last %d days. Nothing was saved. Numbers read "live -> with this policy".', $summary['calls'], $summary['days'] ) );
			if ( $summary['truncated'] ) {
				\WP_CLI::warning( 'The log has more calls in this window than one replay reads. Only the newest are included.' );
			}
			if ( $summary['partial'] ) {
				\WP_CLI::warning( 'The replay stopped early. Try fewer days.' );
			}
		}

		self::format( $assoc_args, $rows, array( 'agent', 'calls', 'allowed', 'held', 'refused', 'rate_limited' ) );

		if ( 'table' === $format ) {
			foreach ( $summary['changes'] as $change ) {
				\WP_CLI::log( $change['summary'] );
			}
			if ( ! $summary['changes'] && $summary['calls'] ) {
				\WP_CLI::success( 'This policy would not have changed what happened to any of these calls.' );
			}
		}
	}

	/**
	 * Prints a signed JSON evidence file for a session.
	 *
	 * The file lists the session's calls, what was decided for each, who approved
	 * and how long it took, and carries a signature only this site can make.
	 * Inputs and results are not in it. It goes to standard output: redirect it
	 * to save it.
	 *
	 * ## OPTIONS
	 *
	 * <session>
	 * : Session ID, from `wp axle-agent-approvals sessions`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals evidence app:6f0c2f8e@20261112T091500 > evidence.json
	 *
	 * @param array $args Positional arguments.
	 */
	public function evidence( $args ): void {
		$file = $this->evidence->export( (string) $args[0] );
		if ( ! $file ) {
			\WP_CLI::error( 'No calls in that session.' );
		}

		\WP_CLI::line( Evidence::encode( $file ) );
	}

	/**
	 * Checks that an evidence file was signed by this site and did not change.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The JSON file from `wp axle-agent-approvals evidence`.
	 *
	 * @subcommand verify-evidence
	 *
	 * @param array $args Positional arguments.
	 */
	public function verify_evidence( $args ): void {
		$path = (string) $args[0];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local file named on the command line.
		$json = is_readable( $path ) ? file_get_contents( $path ) : false;

		if ( false === $json || ! Evidence::verify( json_decode( $json, true ) ) ) {
			\WP_CLI::error( 'The signature does not match. The file was changed, or another site signed it.' );
		}

		\WP_CLI::success( 'The signature matches. This site signed the file and it did not change.' );
	}

	/**
	 * Lists the policy rules, saved and from code.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function rules( $args, $assoc_args ): void {
		self::format( $assoc_args, $this->settings->all_rules(), array( 'id', 'scope', 'subject', 'pattern', 'action' ) );
	}

	/**
	 * Lists the presets that scope an application password to a purpose.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function presets( $args, $assoc_args ): void {
		$rows = array();
		foreach ( Presets::all() as $key => $preset ) {
			$rows[] = array(
				'preset' => $key,
				'label'  => $preset['label'],
				'rules'  => count( $preset['rules'] ),
			);
		}

		self::format( $assoc_args, $rows, array( 'preset', 'label', 'rules' ) );
	}

	/**
	 * Saves a preset's rules for an application password.
	 *
	 * ## OPTIONS
	 *
	 * <uuid>
	 * : The application password UUID, from the profile screen or `wp user application-password list`.
	 *
	 * <preset>
	 * : A preset key, from `wp axle-agent-approvals presets`.
	 *
	 * @subcommand apply-preset
	 *
	 * @param array $args Positional arguments.
	 */
	public function apply_preset( $args ): void {
		$saved = ( new Presets( $this->settings ) )->apply( (string) $args[0], (string) $args[1] );
		if ( is_wp_error( $saved ) ) {
			\WP_CLI::error( $saved->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Saved %d rules for %s.', count( $saved ), (string) $args[0] ) );
	}

	/**
	 * Adds a policy rule at the end.
	 *
	 * ## OPTIONS
	 *
	 * <pattern>
	 * : Ability name or REST route, with * for anything. May start with methods, such as "DELETE /wp/v2/*".
	 *
	 * <action>
	 * : What happens.
	 * ---
	 * options:
	 *   - allow
	 *   - deny
	 *   - require_approval
	 * ---
	 *
	 * [--scope=<scope>]
	 * : Who it applies to.
	 * ---
	 * default: default
	 * options:
	 *   - default
	 *   - agent
	 *   - user
	 *   - role
	 * ---
	 *
	 * [--subject=<subject>]
	 * : The application password UUID, user ID or login, or role. Needed unless the scope is default.
	 *
	 * @subcommand add-rule
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function add_rule( $args, $assoc_args ): void {
		$rule = $this->settings->add_rule(
			array(
				'pattern' => (string) $args[0],
				'action'  => (string) $args[1],
				'scope'   => (string) ( $assoc_args['scope'] ?? 'default' ),
				'subject' => (string) ( $assoc_args['subject'] ?? '' ),
			)
		);

		if ( ! $rule ) {
			\WP_CLI::error( 'That rule is not valid. A scope other than default needs --subject.' );
		}

		\WP_CLI::success( sprintf( 'Added rule %s.', $rule['id'] ) );
	}

	/**
	 * Removes a policy rule.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID, from `wp axle-agent-approvals rules`.
	 *
	 * @subcommand delete-rule
	 *
	 * @param array $args Positional arguments.
	 */
	public function delete_rule( $args ): void {
		if ( ! $this->settings->delete_rule( (string) $args[0] ) ) {
			\WP_CLI::error( 'No saved rule with that ID.' );
		}

		\WP_CLI::success( 'Rule removed.' );
	}

	/**
	 * Shows or changes the settings.
	 *
	 * ## OPTIONS
	 *
	 * [--rate-limit=<n>]
	 * : Calls per minute per agent. 0 turns the limit off.
	 *
	 * [--retention-days=<n>]
	 * : Days the log is kept.
	 *
	 * [--email=<on|off>]
	 * : Email approvers when a call is held.
	 *
	 * [--notice=<on|off>]
	 * : Show approvers the number of waiting calls in the toolbar.
	 *
	 * [--webhook-url=<url>]
	 * : Post waiting requests to this address. An empty value turns the webhook off. With the global --user, details are shown for what that user could open.
	 *
	 * [--webhook-format=<format>]
	 * : json or slack.
	 *
	 * [--batch-minutes=<n>]
	 * : Minutes a burst of requests is gathered into one message. 0 sends each at once.
	 *
	 * [--reminder-hours=<n>]
	 * : Hours before a request expires that approvers are reminded. 0 turns reminders off.
	 *
	 * [--allow-xmlrpc=<on|off>]
	 * : Let application passwords without rules of their own sign in over XML-RPC, where calls are not held, logged or paused. Off by default.
	 *
	 * [--readonly=<action>]
	 * : What happens to read-only calls no rule matches: allow, deny or require_approval.
	 *
	 * [--write=<action>]
	 * : What happens to writes no rule matches.
	 *
	 * [--destructive=<action>]
	 * : What happens to destructive calls no rule matches.
	 *
	 * [--unknown=<action>]
	 * : What happens to abilities that mark themselves neither read-only nor destructive, and no rule matches.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function settings( $args, $assoc_args ): void {
		$changes = array();
		if ( isset( $assoc_args['rate-limit'] ) ) {
			$changes['rate_limit'] = (int) $assoc_args['rate-limit'];
		}
		if ( isset( $assoc_args['retention-days'] ) ) {
			$changes['retention_days'] = (int) $assoc_args['retention-days'];
		}
		foreach ( array( 'email', 'notice', 'allow-xmlrpc' ) as $flag ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$changes[ str_replace( '-', '_', $flag ) ] = in_array( strtolower( (string) $assoc_args[ $flag ] ), array( 'on', '1', 'yes', 'true' ), true );
			}
		}
		if ( isset( $assoc_args['webhook-url'] ) ) {
			$changes['webhook_url'] = (string) $assoc_args['webhook-url'];
			$changes['webhook_by']  = '' === $changes['webhook_url'] ? 0 : get_current_user_id();
		}
		if ( isset( $assoc_args['webhook-format'] ) ) {
			if ( ! in_array( $assoc_args['webhook-format'], array( 'json', 'slack' ), true ) ) {
				\WP_CLI::error( '--webhook-format must be json or slack.' );
			}
			$changes['webhook_format'] = (string) $assoc_args['webhook-format'];
		}
		if ( isset( $assoc_args['batch-minutes'] ) ) {
			$changes['batch_minutes'] = (int) $assoc_args['batch-minutes'];
		}
		if ( isset( $assoc_args['reminder-hours'] ) ) {
			$changes['reminder_hours'] = (int) $assoc_args['reminder-hours'];
		}
		$defaults = $this->settings->get( 'defaults' );
		foreach ( Settings::KINDS as $kind ) {
			if ( isset( $assoc_args[ $kind ] ) ) {
				if ( ! in_array( $assoc_args[ $kind ], Settings::ACTIONS, true ) ) {
					\WP_CLI::error( sprintf( '--%s must be allow, deny or require_approval.', $kind ) );
				}
				$defaults[ $kind ]   = (string) $assoc_args[ $kind ];
				$changes['defaults'] = $defaults;
			}
		}

		$settings = $changes ? $this->settings->update( $changes ) : $this->settings->all();
		$data     = array(
			'paused'         => $settings['paused'] ? 'yes' : 'no',
			'rate_limit'     => $settings['rate_limit'],
			'retention_days' => $settings['retention_days'],
			'email'          => $settings['email'] ? 'on' : 'off',
			'notice'         => $settings['notice'] ? 'on' : 'off',
			'webhook'        => '' === $settings['webhook_url'] ? 'off' : $settings['webhook_format'],
			'batch_minutes'  => $settings['batch_minutes'],
			'reminder_hours' => $settings['reminder_hours'],
			'allow_xmlrpc'   => $settings['allow_xmlrpc'] ? 'on' : 'off',
			'readonly'       => $settings['defaults']['readonly'],
			'write'          => $settings['defaults']['write'],
			'destructive'    => $settings['defaults']['destructive'],
			'unknown'        => $settings['defaults']['unknown'],
		);

		// Only under the table: a script reading json, csv or yaml gets the rows and nothing else.
		if ( $changes && 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::success( 'Settings saved.' );
		}
		self::format( $assoc_args, array( $data ), array_keys( $data ) );
	}

	/**
	 * Posts a test message to the webhook.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals notify-test
	 *
	 * @subcommand notify-test
	 */
	public function notify_test(): void {
		$webhook = new Webhook( $this->settings );
		if ( ! $webhook->configured() ) {
			\WP_CLI::error( 'No webhook is set. Use: wp axle-agent-approvals settings --webhook-url=<url>' );
		}

		if ( ! $webhook->test() ) {
			\WP_CLI::error( 'The test message was not delivered: ' . ( Webhook::status()['message'] ?? '' ) );
		}

		\WP_CLI::success( 'The test message was delivered.' );
	}

	/**
	 * Shows or changes one approver's notification settings.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email.
	 *
	 * [--email=<on|off>]
	 * : Email them when a request is held.
	 *
	 * [--reminder=<on|off>]
	 * : Email them before a waiting request expires.
	 *
	 * [--notice=<on|off>]
	 * : Show them the number of waiting requests in the toolbar.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals notify-user editor --reminder=off
	 *
	 * @subcommand notify-user
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function notify_user( $args, $assoc_args ): void {
		$user = get_user_by( 'id', (string) $args[0] );
		if ( ! $user ) {
			$user = get_user_by( 'login', (string) $args[0] );
		}
		if ( ! $user ) {
			$user = get_user_by( 'email', (string) $args[0] );
		}
		if ( ! $user ) {
			\WP_CLI::error( 'No user found.' );
		}

		$changes = array();
		foreach ( array( 'email', 'reminder', 'notice' ) as $flag ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$changes[ $flag ] = in_array( strtolower( (string) $assoc_args[ $flag ] ), array( 'on', '1', 'yes', 'true' ), true );
			}
		}

		$prefs = $changes ? Preferences::save( (int) $user->ID, $changes ) : Preferences::get( (int) $user->ID );
		// Only under the table: a script reading json, csv or yaml gets the rows and nothing else.
		if ( $changes && 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::success( 'Notification settings saved.' );
		}

		self::format(
			$assoc_args,
			array(
				array(
					'user'     => $user->user_login,
					'email'    => $prefs['email'] ? 'on' : 'off',
					'reminder' => $prefs['reminder'] ? 'on' : 'off',
					'notice'   => $prefs['notice'] ? 'on' : 'off',
				),
			),
			array( 'user', 'email', 'reminder', 'notice' )
		);
	}

	/**
	 * Sends reminders for requests that are close to expiring, now instead of at the next hourly run.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals remind
	 */
	public function remind(): void {
		if ( ! $this->notifier ) {
			\WP_CLI::error( 'Notifications are not available.' );
		}

		\WP_CLI::success( sprintf( '%d request(s) reminded.', $this->notifier->remind() ) );
	}

	/**
	 * Gives the approver capability back to the approver roles (Administrator by
	 * default), after something took it off every role.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-agent-approvals restore-capability
	 *
	 * @subcommand restore-capability
	 */
	public function restore_capability(): void {
		$roles = Capability::restore( get_current_user_id() );
		if ( ! $roles ) {
			\WP_CLI::warning( 'The approver roles already have the capability, or none of them exist.' );
			return;
		}

		\WP_CLI::success( sprintf( 'Gave %1$s to %2$s.', Schema::CAPABILITY, implode( ', ', $roles ) ) );
	}

	/**
	 * Expires overdue requests and deletes log rows past the retention period, now.
	 */
	public function cleanup(): void {
		$cleanup = new Cleanup( $this->settings, $this->log, $this->requests, $this->approvals );
		$result  = $cleanup->run();

		\WP_CLI::success( sprintf( 'Expired %d requests, deleted %d log rows and %d old requests.', $result['expired'], $result['log'], $result['requests'] ) );
	}

	/**
	 * A request as a row.
	 *
	 * @param array $row Request.
	 * @return array
	 */
	private static function request_row( array $row ): array {
		$preview = Requests::preview( $row );

		return array(
			'id'       => (int) $row['id'],
			'created'  => $row['created'],
			'agent'    => Log::identity_label( $row ),
			'identity' => $row['identity'],
			'call'     => trim( $row['method'] . ' ' . $row['target'] ),
			'status'   => Requests::is_overdue( $row ) ? Requests::EXPIRED : $row['status'],
			'preview'  => (string) ( $preview['summary'] ?? '' ),
			'expires'  => gmdate( 'Y-m-d H:i:s', Requests::expires_at( $row ) ),
			'session'  => $row['session'],
		);
	}

	/**
	 * An identity key from what the user typed.
	 *
	 * @param string $value UUID, app:<uuid>, user:<id>, or a user login.
	 * @return string
	 */
	public static function identity( string $value ): string {
		$value = trim( $value );
		if ( 0 === strpos( $value, 'app:' ) || 0 === strpos( $value, 'user:' ) ) {
			return $value;
		}
		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value ) ) {
			return 'app:' . strtolower( $value );
		}

		$user = get_user_by( 'login', $value );
		if ( ! $user && ctype_digit( $value ) ) {
			$user = get_user_by( 'id', (int) $value );
		}

		return $user ? 'user:' . $user->ID : $value;
	}

	/**
	 * Prints rows in the requested format.
	 *
	 * @param array    $assoc_args Options.
	 * @param array[]  $rows       Rows.
	 * @param string[] $fields     Default fields.
	 */
	private static function format( array $assoc_args, array $rows, array $fields ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( isset( $assoc_args['fields'] ) ) {
			$fields = array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) );
		}
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}
}
