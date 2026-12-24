<?php
/**
 * Runs a held call for real inside a database transaction, reports what it
 * changed and rolls everything back.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * A preview says what a call claims to do. A rehearsal runs the call, as the
 * agent's user, with its database writes inside a transaction that is always
 * rolled back, and says what it did: the tables and rows written, the settings
 * and posts touched, the web requests and emails it tried to send.
 *
 * What a rehearsal can and cannot do:
 *
 * - It only runs when every table of the site is InnoDB, so the rollback is real.
 * - Statements that would end the transaction (COMMIT, DDL such as CREATE TABLE)
 *   are replaced with a harmless one and counted, so they cannot make the
 *   rehearsal permanent.
 * - Calls that change plugin, theme or media files are not rehearsed at all.
 * - Web requests made with the WordPress HTTP API and emails sent with wp_mail()
 *   are blocked. So are file changes that go through WordPress: WP_Filesystem,
 *   uploads, the image editor and wp_delete_file(). They are listed in the report.
 * - A file written or deleted with plain PHP cannot be caught from WordPress, so
 *   it really happens. Other databases and code that talks to the network on its
 *   own are not seen and not stopped either. The screen and the report say so.
 * - The object cache is flushed afterwards, so it holds nothing from the rehearsal.
 */
final class Rehearsal {

	private const LOCK = 'axle_agent_approvals_rehearsing';
	private const KEPT = 'axle_agent_approvals_rehearsal_';

	/**
	 * Whether a transaction is open, for the shutdown safety net.
	 *
	 * @var bool
	 */
	private static bool $open = false;

	/**
	 * Requests.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Approvals, which know how to run a request.
	 *
	 * @var Approvals
	 */
	private Approvals $approvals;

	/**
	 * The WordPress filesystem object from before the rehearsal.
	 *
	 * @var mixed
	 */
	private $filesystem = null;

	/**
	 * What the current rehearsal has seen.
	 *
	 * @var array{tables: array, options: string[], posts: int[], http: string[], mail: int, files: array, ddl: int, transaction: int}
	 */
	private array $seen = array(
		'tables'      => array(),
		'options'     => array(),
		'posts'       => array(),
		'http'        => array(),
		'mail'        => 0,
		'files'       => array(),
		'ddl'         => 0,
		'transaction' => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param Requests  $requests  The queue.
	 * @param Approvals $approvals Approvals.
	 */
	public function __construct( Requests $requests, Approvals $approvals ) {
		$this->requests  = $requests;
		$this->approvals = $approvals;
	}

	/**
	 * Whether a rehearsal can run on this site, and why not.
	 *
	 * @return array{ok: bool, reason: string}
	 */
	public static function available(): array {
		global $wpdb;

		/**
		 * Filters whether held requests can be rehearsed. Return false to turn it off.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'axle_agent_approvals_rehearsal_enabled', true ) ) {
			return array(
				'ok'     => false,
				'reason' => __( 'Rehearsing is turned off on this site.', 'axle-agent-approvals' ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the storage engines, once per rehearsal.
		$others = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = %s AND TABLE_NAME LIKE %s AND ENGINE <> %s', 'BASE TABLE', $wpdb->esc_like( $wpdb->prefix ) . '%', 'InnoDB' ) );
		if ( null === $others ) {
			return array(
				'ok'     => false,
				'reason' => __( 'The storage engine of the tables could not be read, so a rollback cannot be promised.', 'axle-agent-approvals' ),
			);
		}
		if ( (int) $others > 0 ) {
			return array(
				'ok'     => false,
				'reason' => __( 'Some tables of this site do not support transactions (they are not InnoDB), so a rehearsal could not be rolled back.', 'axle-agent-approvals' ),
			);
		}

		return array(
			'ok'     => true,
			'reason' => '',
		);
	}

	/**
	 * Why a request must not be rehearsed, or an empty string when it may.
	 *
	 * A rollback cannot bring back files, so a call that installs, changes or deletes
	 * plugin, theme or media files is never run, even in rehearsal.
	 *
	 * @param array $request The request row.
	 * @return string
	 */
	public static function unsafe_reason( array $request ): string {
		if ( ToolServers\Servers::SOURCE === ( $request['source'] ?? '' ) ) {
			return __( 'A tool of another plugin cannot be rehearsed. Read what the agent sent, then approve or reject it.', 'axle-agent-approvals' );
		}

		$unsafe = false;
		if ( 'rest' === ( $request['source'] ?? '' ) ) {
			$route  = (string) ( $request['target'] ?? '' );
			$method = strtoupper( (string) ( $request['method'] ?? '' ) );
			$unsafe = (bool) preg_match( '#^/wp/v2/(plugins|themes)(/|$)#i', $route ) || ( 'GET' !== $method && (bool) preg_match( '#^/wp/v2/media(/|$)#i', $route ) );
		}

		/**
		 * Filters whether a held request is kept out of rehearsal because it changes
		 * files, which a database rollback cannot bring back.
		 *
		 * @param bool  $unsafe  Default true for REST calls to plugins, themes and media.
		 * @param array $request The request row.
		 */
		$unsafe = (bool) apply_filters( 'axle_agent_approvals_rehearsal_unsafe', $unsafe, $request );

		return $unsafe ? __( 'This call changes files, such as a plugin, a theme or a media file, which a rehearsal cannot put back, so it cannot be rehearsed. Read the preview, then approve or reject it.', 'axle-agent-approvals' ) : '';
	}

	/**
	 * The report of the last rehearsal of a request, kept for ten minutes.
	 *
	 * @param int $id Request ID.
	 * @return array|null
	 */
	public static function last( int $id ): ?array {
		$report = get_transient( self::KEPT . $id );

		return is_array( $report ) ? $report : null;
	}

	/**
	 * Rehearses a request.
	 *
	 * @param int $id          Request ID.
	 * @param int $approver_id Who asked, who has to be allowed to decide it.
	 * @return array|\WP_Error The report, or an error when it could not run.
	 */
	public function run( int $id, int $approver_id ) {
		global $wpdb;

		$request = $this->requests->get( $id );
		if ( ! $request ) {
			return new \WP_Error( 'axle_agent_approvals_not_found', __( 'No request with that ID.', 'axle-agent-approvals' ), array( 'status' => 404 ) );
		}
		if ( ! Review::can( $request, $approver_id ) ) {
			return new \WP_Error( 'axle_agent_approvals_forbidden', __( 'This call touches something you are not allowed to change, so you cannot rehearse it.', 'axle-agent-approvals' ), array( 'status' => 403 ) );
		}
		if ( Requests::PENDING !== $request['status'] ) {
			return new \WP_Error( 'axle_agent_approvals_already_decided', __( 'Only a request that is still waiting can be rehearsed.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}
		if ( ! empty( $request['input_unreadable'] ) ) {
			return new \WP_Error( 'axle_agent_approvals_input_unreadable', __( 'What the agent sent can no longer be read, so it cannot be rehearsed.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}

		$unsafe = self::unsafe_reason( $request );
		if ( '' !== $unsafe ) {
			return new \WP_Error( 'axle_agent_approvals_rehearsal_unsafe', $unsafe, array( 'status' => 409 ) );
		}

		$available = self::available();
		if ( ! $available['ok'] ) {
			return new \WP_Error( 'axle_agent_approvals_rehearsal_unavailable', $available['reason'], array( 'status' => 409 ) );
		}

		if ( get_transient( self::LOCK ) ) {
			return new \WP_Error( 'axle_agent_approvals_rehearsal_busy', __( 'Another rehearsal is running. Try again in a moment.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );

		$this->seen = array(
			'tables'      => array(),
			'options'     => array(),
			'posts'       => array(),
			'http'        => array(),
			'mail'        => 0,
			'files'       => array(),
			'ddl'         => 0,
			'transaction' => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opens the transaction the rehearsal is rolled back from.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			delete_transient( self::LOCK );

			return new \WP_Error( 'axle_agent_approvals_rehearsal_unavailable', __( 'A database transaction could not be started.', 'axle-agent-approvals' ), array( 'status' => 500 ) );
		}
		self::$open = true;
		register_shutdown_function( array( self::class, 'rollback_open' ) );

		$this->listen( true );
		$started = microtime( true );
		try {
			$result = $this->approvals->execute( $request );
		} catch ( \Throwable $error ) {
			$result = new \WP_Error( 'axle_agent_approvals_exception', $error->getMessage() );
		} finally {
			$this->listen( false );
			self::rollback_open();
			wp_cache_flush();
			delete_transient( self::LOCK );
		}

		$report = $this->report( $request, $result, (int) round( ( microtime( true ) - $started ) * 1000 ) );
		set_transient( self::KEPT . $id, $report, 10 * MINUTE_IN_SECONDS );

		/**
		 * Fires after a held request was rehearsed and rolled back.
		 *
		 * @param array $request The request row.
		 * @param array $report  What the call did: status, tables, options, posts, http, mail, files, neutralised and notes.
		 */
		do_action( 'axle_agent_approvals_request_rehearsed', $request, $report );

		return $report;
	}

	/**
	 * Rolls back the open transaction, if there is one. Also runs at shutdown, in case
	 * the call ended the request.
	 */
	public static function rollback_open(): void {
		global $wpdb;

		if ( self::$open ) {
			self::$open = false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Undoes the rehearsal.
			$wpdb->query( 'ROLLBACK' );
		}
	}

	/**
	 * Starts or stops watching and blocking.
	 *
	 * @param bool $on On or off.
	 */
	private function listen( bool $on ): void {
		$toggle = $on ? 'add_filter' : 'remove_filter';
		$action = $on ? 'add_action' : 'remove_action';

		$toggle( 'query', array( $this, 'watch_query' ), 1 );
		$toggle( 'pre_http_request', array( $this, 'block_http' ), 1, 3 );
		$toggle( 'pre_wp_mail', array( $this, 'block_mail' ), 1 );
		// A file change cannot be rolled back: refuse the ones WordPress lets us see.
		$toggle( 'wp_delete_file', array( $this, 'block_delete' ), PHP_INT_MAX );
		$toggle( 'wp_upload_bits', array( $this, 'block_upload_bits' ), PHP_INT_MAX );
		$toggle( 'wp_handle_upload_prefilter', array( $this, 'block_upload' ), PHP_INT_MAX );
		$toggle( 'wp_handle_sideload_prefilter', array( $this, 'block_upload' ), PHP_INT_MAX );
		$toggle( 'wp_image_editors', array( $this, 'block_image_editors' ), PHP_INT_MAX );
		$toggle( 'flush_rewrite_rules_hard', '__return_false', PHP_INT_MAX );
		$toggle( 'filesystem_method', array( $this, 'filesystem_method' ), PHP_INT_MAX );
		// Without this, code that asks for credentials first would print an FTP form and give up.
		$toggle( 'request_filesystem_credentials', '__return_true', PHP_INT_MAX );
		$this->swap_filesystem( $on );
		$action( 'added_option', array( $this, 'saw_option' ) );
		$action( 'updated_option', array( $this, 'saw_option' ) );
		$action( 'deleted_option', array( $this, 'saw_option' ) );
		$action( 'wp_insert_post', array( $this, 'saw_post' ) );
		$action( 'before_delete_post', array( $this, 'saw_post' ) );
		$action( 'wp_trash_post', array( $this, 'saw_post' ) );
	}

	/**
	 * Puts the recording filesystem in place of the real one, or back.
	 *
	 * @param bool $on On or off.
	 */
	private function swap_filesystem( bool $on ): void {
		global $wp_filesystem;

		if ( ! $on ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back what was there before the rehearsal.
			$wp_filesystem                 = $this->filesystem;
			RehearsalFilesystem::$recorder = null;
			return;
		}

		if ( ! class_exists( '\WP_Filesystem_Direct', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		$name = 'WP_Filesystem_' . RehearsalFilesystem::METHOD;
		if ( ! class_exists( $name, false ) ) {
			class_alias( RehearsalFilesystem::class, $name );
		}
		RehearsalFilesystem::$recorder = array( $this, 'saw_file' );
		$this->filesystem              = $wp_filesystem;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Code that already set up the filesystem must get the recording one.
		$wp_filesystem = new RehearsalFilesystem( null );
	}

	/**
	 * Makes WP_Filesystem() build the recording filesystem.
	 *
	 * @return string
	 */
	public function filesystem_method(): string {
		return RehearsalFilesystem::METHOD;
	}

	/**
	 * Notes a file change that was refused.
	 *
	 * @param string $action write, move, delete, folder, permissions, upload or image.
	 * @param string $path   File or folder. Empty when there is none to name.
	 */
	public function saw_file( string $action, string $path = '' ): void {
		if ( '' !== $path && defined( 'ABSPATH' ) && 0 === strpos( $path, ABSPATH ) ) {
			$path = substr( $path, strlen( ABSPATH ) );
		}
		$entry = array(
			'action' => $action,
			'path'   => $path,
		);
		if ( count( $this->seen['files'] ) < 100 && ! in_array( $entry, $this->seen['files'], true ) ) {
			$this->seen['files'][] = $entry;
		}
	}

	/**
	 * Keeps a file that wp_delete_file() was about to remove.
	 *
	 * @param mixed $file Path.
	 * @return string Empty, so core deletes nothing.
	 */
	public function block_delete( $file ): string {
		if ( is_string( $file ) && '' !== $file ) {
			$this->saw_file( 'delete', $file );
		}

		return '';
	}

	/**
	 * Stops wp_upload_bits().
	 *
	 * @param mixed $upload Name, bits and time.
	 * @return string The error core returns to the caller.
	 */
	public function block_upload_bits( $upload ): string {
		$this->saw_file( 'upload', is_array( $upload ) ? (string) ( $upload['name'] ?? '' ) : '' );

		return __( 'Files are not written while a call is rehearsed.', 'axle-agent-approvals' );
	}

	/**
	 * Stops an upload or a sideload.
	 *
	 * @param array $file The $_FILES entry.
	 * @return array The entry with an error, which core returns to the caller.
	 */
	public function block_upload( $file ) {
		$file = (array) $file;
		$this->saw_file( 'upload', (string) ( $file['name'] ?? '' ) );
		$file['error'] = __( 'Files are not written while a call is rehearsed.', 'axle-agent-approvals' );

		return $file;
	}

	/**
	 * Takes the image editors away, so no image is resized or saved.
	 *
	 * @return array
	 */
	public function block_image_editors(): array {
		$this->saw_file( 'image' );

		return array();
	}

	/**
	 * Counts each write, and swaps a statement that would end the transaction or
	 * change the schema for a harmless one.
	 *
	 * @param string $query SQL.
	 * @return string SQL to run.
	 */
	public function watch_query( $query ): string {
		$query = (string) $query;
		$sql   = ltrim( $query, " \t\n\r(" );

		if ( preg_match( '/^(COMMIT|BEGIN|START\s+TRANSACTION|ROLLBACK|SAVEPOINT|RELEASE|SET\s+(?:SESSION\s+|GLOBAL\s+)?(?:autocommit|TRANSACTION))\b/i', $sql ) ) {
			++$this->seen['transaction'];

			return 'SELECT 1';
		}

		if ( preg_match( '/^(CREATE|ALTER|DROP|TRUNCATE|RENAME|OPTIMIZE|REPAIR|LOCK|UNLOCK|GRANT|REVOKE)\b/i', $sql ) ) {
			++$this->seen['ddl'];

			return 'SELECT 1';
		}

		if ( preg_match( '/^(INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE|DELETE(?:\s+[A-Z_]+)*\s+FROM)\s+`?([A-Za-z0-9_$]+)`?/i', $sql, $match ) ) {
			$verb  = strtoupper( (string) strtok( $match[1], " \t" ) );
			$kind  = in_array( $verb, array( 'INSERT', 'REPLACE' ), true ) ? 'insert' : ( 'UPDATE' === $verb ? 'update' : 'delete' );
			$table = $match[2];

			if ( ! isset( $this->seen['tables'][ $table ] ) ) {
				$this->seen['tables'][ $table ] = array(
					'insert' => 0,
					'update' => 0,
					'delete' => 0,
				);
			}
			++$this->seen['tables'][ $table ][ $kind ];
		}

		return $query;
	}

	/**
	 * Stops a web request made with the WordPress HTTP API.
	 *
	 * @param mixed  $pre  Earlier answer.
	 * @param array  $args Arguments.
	 * @param string $url  URL.
	 * @return \WP_Error
	 */
	public function block_http( $pre, array $args, $url ) {
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$host   = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$entry  = $method . ' ' . ( '' !== $host ? $host : '?' );
		if ( count( $this->seen['http'] ) < 20 && ! in_array( $entry, $this->seen['http'], true ) ) {
			$this->seen['http'][] = $entry;
		}

		return new \WP_Error( 'axle_agent_approvals_rehearsal_blocked', __( 'Web requests are blocked while a call is rehearsed.', 'axle-agent-approvals' ) );
	}

	/**
	 * Stops an email.
	 *
	 * @return bool False, as wp_mail() answers when nothing was sent.
	 */
	public function block_mail(): bool {
		++$this->seen['mail'];

		return false;
	}

	/**
	 * Notes a setting that was written.
	 *
	 * @param string $name Option name.
	 */
	public function saw_option( $name ): void {
		$name = (string) $name;
		if ( count( $this->seen['options'] ) < 100 && ! in_array( $name, $this->seen['options'], true ) ) {
			$this->seen['options'][] = $name;
		}
	}

	/**
	 * Notes a post that was written.
	 *
	 * @param int $post_id Post ID.
	 */
	public function saw_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id && count( $this->seen['posts'] ) < 100 && ! in_array( $post_id, $this->seen['posts'], true ) ) {
			$this->seen['posts'][] = $post_id;
		}
	}

	/**
	 * What a rehearsal cannot stop, in one sentence or three.
	 *
	 * @return string
	 */
	public static function limits_note(): string {
		return __( 'Only file changes made through WordPress are blocked and listed. A file the call writes or deletes with plain PHP cannot be caught: that change really happens and is not listed. Other databases and network calls that do not use WordPress are not stopped either.', 'axle-agent-approvals' );
	}

	/**
	 * Builds the report.
	 *
	 * @param array $request     The request.
	 * @param mixed $result      What the call returned.
	 * @param int   $duration_ms How long it took.
	 * @return array
	 */
	private function report( array $request, $result, int $duration_ms ): array {
		$code  = Gate::result_code( $result );
		$notes = array();

		if ( $this->seen['ddl'] ) {
			$notes[] = __( 'The call tried to change the database structure. That was skipped, so what it did afterwards may differ from a real run.', 'axle-agent-approvals' );
		}
		if ( $this->seen['transaction'] ) {
			$notes[] = __( 'The call managed its own database transaction. That was skipped so the rehearsal could be rolled back.', 'axle-agent-approvals' );
		}
		$notes[] = self::limits_note();

		$tables = $this->seen['tables'];
		ksort( $tables );

		$report = array(
			'request'     => (int) $request['id'],
			'at'          => time(),
			'status'      => 'ok' === $code ? 'ok' : 'failed',
			'code'        => $code,
			'result'      => is_wp_error( $result ) ? $result->get_error_message() : '',
			'tables'      => $tables,
			'options'     => $this->seen['options'],
			'posts'       => $this->seen['posts'],
			'http'        => $this->seen['http'],
			'mail'        => $this->seen['mail'],
			'files'       => $this->seen['files'],
			'neutralised' => array(
				'ddl'         => $this->seen['ddl'],
				'transaction' => $this->seen['transaction'],
			),
			'duration_ms' => $duration_ms,
			'notes'       => $notes,
		);

		/**
		 * Filters the report of a rehearsal before it is shown.
		 *
		 * @param array $report  The report.
		 * @param array $request The request row.
		 */
		return (array) apply_filters( 'axle_agent_approvals_rehearsal_report', $report, $request );
	}
}
