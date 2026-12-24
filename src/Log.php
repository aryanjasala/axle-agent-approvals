<?php
/**
 * The audit log of agent calls.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * One row per agent call: allowed, denied, held, executed or failed. Rows of one
 * agent close together in time (or of one MCP session) share a session key, so
 * a whole session can be reviewed and rolled back.
 */
final class Log {

	public const CACHE_GROUP = 'axle_agent_approvals';

	/**
	 * Latest session per identity in this request.
	 *
	 * @var array<string, array{session: string, time: int}>
	 */
	private array $sessions = array();

	/**
	 * Seconds of quiet that start a new session.
	 *
	 * @return int
	 */
	public static function session_gap(): int {
		/**
		 * Filters how long an agent may be quiet before its next call starts a new session.
		 *
		 * MCP calls over HTTP are grouped by their MCP session instead.
		 *
		 * @param int $seconds Default 30 minutes. 60 to one week.
		 */
		return max( MINUTE_IN_SECONDS, min( WEEK_IN_SECONDS, (int) apply_filters( 'axle_agent_approvals_session_gap', 30 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Adds a row.
	 *
	 * @param array $row Columns. created, session and ip are filled in when missing.
	 * @return int Row ID, 0 on failure.
	 */
	public function add( array $row ): int {
		global $wpdb;

		$time = time();
		$row  = array_merge(
			array(
				'created'     => gmdate( 'Y-m-d H:i:s', $time ),
				'identity'    => '',
				'agent'       => '',
				'user_id'     => 0,
				'session'     => '',
				'via'         => '',
				'source'      => '',
				'target'      => '',
				'method'      => '',
				'kind'        => '',
				'decision'    => '',
				'reason'      => '',
				'result'      => '',
				'request_id'  => 0,
				'duration_ms' => 0,
				'ip'          => '',
				'input'       => null,
				'changes'     => null,
			),
			$row
		);

		if ( '' === $row['session'] ) {
			$row['session'] = $this->session_for( (string) $row['identity'], $time );
		}
		$this->sessions[ (string) $row['identity'] ] = array(
			'session' => (string) $row['session'],
			'time'    => $time,
		);

		foreach ( array( 'identity', 'agent', 'session', 'target', 'reason', 'result' ) as $column ) {
			$row[ $column ] = substr( (string) $row[ $column ], 0, 191 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table; counts are cached per minute at most.
		$ok = $wpdb->insert( Schema::log_table(), $row );
		if ( ! $ok ) {
			return 0;
		}

		$row['id'] = (int) $wpdb->insert_id;
		wp_cache_delete( 'identities', self::CACHE_GROUP );

		/**
		 * Fires after an agent call was written to the log.
		 *
		 * For sending agent activity to an outside log or alert channel.
		 *
		 * @param array $row The row: id, created, identity, agent, user_id, session,
		 *                   via, source, target, method, kind, decision, reason,
		 *                   result, request_id, duration_ms, ip, input and changes (JSON).
		 */
		do_action( 'axle_agent_approvals_call_logged', $row );

		return $row['id'];
	}

	/**
	 * One row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read when one change is undone.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::log_table(), $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Session key for the next call of an identity.
	 *
	 * Reuses the identity's last session when its last call was within the gap.
	 *
	 * @param string $identity Identity key.
	 * @param int    $time     Now.
	 * @return string
	 */
	public function session_for( string $identity, int $time ): string {
		global $wpdb;

		$last = $this->sessions[ $identity ] ?? null;
		if ( null === $last ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per identity per request; remembered below.
			$found = $wpdb->get_row( $wpdb->prepare( 'SELECT session, created FROM %i WHERE identity = %s ORDER BY id DESC LIMIT 1', Schema::log_table(), $identity ), ARRAY_A );
			if ( $found ) {
				$last = array(
					'session' => (string) $found['session'],
					'time'    => (int) strtotime( $found['created'] . ' UTC' ),
				);
			}
		}

		if ( $last && '' !== $last['session'] && 0 !== strpos( $last['session'], 'mcp:' ) && $time - $last['time'] <= self::session_gap() ) {
			return $last['session'];
		}

		return substr( $identity, 0, 170 ) . '@' . gmdate( 'Ymd\THis', $time );
	}

	/**
	 * Calls an identity made in the last minute that count towards its rate limit.
	 *
	 * Refused calls do not count.
	 *
	 * @param string $identity Identity key.
	 * @return int
	 */
	public function recent_calls( string $identity ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A rate limit has to see calls from other requests; indexed on identity and time.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE identity = %s AND created >= %s AND decision IN ('allowed','held')", Schema::log_table(), $identity, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Calls an identity started in the last minute, counted when each call is
	 * decided, so a burst of parallel requests sees its own calls before any of
	 * them is logged. Lives in the object cache, or in a transient without one.
	 *
	 * @param string $identity  Identity key.
	 * @param bool   $increment Count one more call.
	 * @return int Calls counted before this one.
	 */
	public function burst( string $identity, bool $increment = false ): int {
		$key = 'burst_' . md5( $identity );

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			$count = (int) wp_cache_get( $key, self::CACHE_GROUP );
			if ( $increment ) {
				// add() only sets it when missing, and incr() is atomic in a real cache.
				wp_cache_add( $key, 0, self::CACHE_GROUP, MINUTE_IN_SECONDS );
				wp_cache_incr( $key, 1, self::CACHE_GROUP );
			}

			return $count;
		}

		$state = get_transient( 'axle_agent_approvals_' . $key );
		$state = is_array( $state ) && isset( $state['start'], $state['n'] ) && time() - (int) $state['start'] < MINUTE_IN_SECONDS ? $state : array(
			'start' => time(),
			'n'     => 0,
		);
		if ( $increment ) {
			set_transient(
				'axle_agent_approvals_' . $key,
				array(
					'start' => (int) $state['start'],
					'n'     => (int) $state['n'] + 1,
				),
				MINUTE_IN_SECONDS
			);
		}

		return (int) $state['n'];
	}

	/**
	 * Seconds until an identity over its rate limit may call again: when the
	 * oldest call counted in the last minute drops out of the window.
	 *
	 * @param string $identity Identity key.
	 * @return int 1 to 60.
	 */
	public function retry_after( string $identity ): int {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same window as recent_calls(), only when a call is refused.
		$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created) FROM %i WHERE identity = %s AND created >= %s AND decision IN ('allowed','held')", Schema::log_table(), $identity, gmdate( 'Y-m-d H:i:s', $now - MINUTE_IN_SECONDS ) ) );
		$wait   = $oldest ? (int) strtotime( $oldest . ' UTC' ) + MINUTE_IN_SECONDS - $now : MINUTE_IN_SECONDS;

		return max( 1, min( MINUTE_IN_SECONDS, $wait ) );
	}

	/**
	 * Rows matching filters, newest first.
	 *
	 * @param array $args identity, decision, session, user_id, search, request_id, limit, offset.
	 * @return array{rows: array[], total: int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		list( $where, $values ) = $this->where( $args );
		$limit                  = max( 1, min( 1000, (int) ( $args['limit'] ?? 50 ) ) );
		$offset                 = max( 0, (int) ( $args['offset'] ?? 0 ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where only holds placeholders built in where(); the plugin's own table, read on its own screens.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( array( Schema::log_table() ), $values, array( $limit, $offset ) ) ), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( Schema::log_table() ), $values ) ) );
		// phpcs:enable

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Builds the WHERE clause for query().
	 *
	 * @param array $args Filters.
	 * @return array{0: string, 1: array}
	 */
	private function where( array $args ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$values = array();

		foreach ( array( 'identity', 'decision', 'session', 'source' ) as $column ) {
			if ( isset( $args[ $column ] ) && '' !== (string) $args[ $column ] ) {
				$where[]  = "{$column} = %s";
				$values[] = (string) $args[ $column ];
			}
		}
		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$values[] = (int) $args['user_id'];
		}
		if ( ! empty( $args['request_id'] ) ) {
			$where[]  = 'request_id = %d';
			$values[] = (int) $args['request_id'];
		}
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$where[]  = 'target LIKE %s';
			$values[] = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'created >= %s';
			$values[] = gmdate( 'Y-m-d H:i:s', (int) $args['since'] );
		}

		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * Whether the last session_rows() or identity_rows() stopped at the row limit,
	 * so there are calls it did not return.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Whether the last session or identity read left calls out because it was too long.
	 *
	 * A rollback built from such a read would restore only part of the calls and
	 * report it done, so callers refuse it.
	 *
	 * @return bool
	 */
	public function was_truncated(): bool {
		return $this->truncated;
	}

	/**
	 * Most rows a rollback reads.
	 *
	 * @return int
	 */
	public static function rollback_limit(): int {
		/**
		 * Filters the most calls one rollback reads. A longer session cannot be
		 * rolled back from the screen, so nothing is restored in part.
		 *
		 * @param int $rows Default 50000. 100 to 500000.
		 */
		return max( 100, min( 500000, (int) apply_filters( 'axle_agent_approvals_rollback_limit', 50000 ) ) );
	}

	/**
	 * Every row of a session, oldest first, read in pages of 5000.
	 *
	 * @param string $session Session key.
	 * @return array[]
	 */
	public function session_rows( string $session ): array {
		return $this->paged( 'session', $session, 0 );
	}

	/**
	 * Every row of an identity since a time, oldest first, read in pages of 5000.
	 *
	 * @param string $identity Identity key.
	 * @param int    $since    Unix time.
	 * @return array[]
	 */
	public function identity_rows( string $identity, int $since ): array {
		return $this->paged( 'identity', $identity, $since );
	}

	/**
	 * Reads rows page by page, up to the rollback limit.
	 *
	 * @param string $column session or identity.
	 * @param string $value  Its value.
	 * @param int    $since  Unix time for an identity, 0 for a session.
	 * @return array[]
	 */
	private function paged( string $column, string $value, int $since ): array {
		global $wpdb;

		$limit           = self::rollback_limit();
		$rows            = array();
		$last            = 0;
		$this->truncated = false;

		$size = 5000;
		do {
			if ( 'session' === $column ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, for a rollback review.
				$page = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE session = %s AND id > %d ORDER BY id ASC LIMIT 5000', Schema::log_table(), $value, $last ), ARRAY_A );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, for a rollback review.
				$page = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE identity = %s AND created >= %s AND id > %d ORDER BY id ASC LIMIT 5000', Schema::log_table(), $value, gmdate( 'Y-m-d H:i:s', $since ), $last ), ARRAY_A );
			}

			$page = is_array( $page ) ? $page : array();
			$got  = count( $page );
			foreach ( $page as $row ) {
				$rows[] = $row;
				$last   = (int) $row['id'];
			}
			if ( count( $rows ) >= $limit ) {
				// One more row tells a session of exactly the limit from a longer one.
				$this->truncated = $got >= $size || count( $rows ) > $limit;
				$rows            = array_slice( $rows, 0, $limit );
				break;
			}
		} while ( $got === $size );

		return $rows;
	}

	/**
	 * When an identity's latest session started.
	 *
	 * @param string $identity Identity key.
	 * @return int Unix time, 0 when the identity has no calls.
	 */
	public function latest_session_start( string $identity ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, for WP-CLI rollback.
		$session = $wpdb->get_var( $wpdb->prepare( 'SELECT session FROM %i WHERE identity = %s ORDER BY id DESC LIMIT 1', Schema::log_table(), $identity ) );
		if ( null === $session ) {
			return 0;
		}
		$first = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created) FROM %i WHERE session = %s', Schema::log_table(), $session ) );
		// phpcs:enable

		return $first ? (int) strtotime( $first . ' UTC' ) : 0;
	}

	/**
	 * The ID of the oldest row a replay should read: the start of the window, or
	 * the row that leaves `$cap` calls in it, whichever is newer.
	 *
	 * @param int $since Unix time the window starts.
	 * @param int $cap   Most calls to replay.
	 * @return array{start: int, truncated: bool} The first row ID to read, 0 when the window has no calls, and whether the cap cut the window short.
	 */
	public function replay_start( int $since, int $cap ): array {
		global $wpdb;

		$since = gmdate( 'Y-m-d H:i:s', $since );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read once per simulation; indexed on created.
		$first = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i WHERE created >= %s', Schema::log_table(), $since ) );
		if ( ! $first ) {
			return array(
				'start'     => 0,
				'truncated' => false,
			);
		}

		$nth = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE created >= %s ORDER BY id DESC LIMIT 1 OFFSET %d', Schema::log_table(), $since, max( 0, $cap - 1 ) ) );
		// phpcs:enable

		$start = null === $nth ? $first : max( $first, (int) $nth );

		return array(
			'start'     => $start,
			'truncated' => $start > $first,
		);
	}

	/**
	 * A chunk of the calls a replay decides again, oldest first: every call a
	 * policy decided (allowed, held or denied), not the runs of approved requests
	 * or the refusals by other plugins and of XML-RPC sign-ins.
	 *
	 * @param int $after_id Read rows with a higher ID.
	 * @param int $limit    Rows to read, 1 to 1000.
	 * @return array[]
	 */
	public function replay_rows( int $after_id, int $limit ): array {
		global $wpdb;

		$limit = max( 1, min( 1000, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read in chunks by ID for a simulation.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created, identity, agent, user_id, via, source, target, method, kind, decision FROM %i WHERE id > %d AND decision IN ('allowed','held','denied') AND source <> 'xmlrpc' ORDER BY id ASC LIMIT %d", Schema::log_table(), $after_id, $limit ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Sessions, most recent first.
	 *
	 * @param array $args identity, limit.
	 * @return array[] session, identity, agent, user_id, first, last, calls, writes, rolled_back.
	 */
	public function sessions( array $args = array() ): array {
		global $wpdb;

		$limit = max( 1, min( 500, (int) ( $args['limit'] ?? 50 ) ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read on its own screen.
		if ( ! empty( $args['identity'] ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT session, MAX(identity) AS identity, MAX(agent) AS agent, MAX(user_id) AS user_id, MIN(created) AS first, MAX(created) AS last, COUNT(*) AS calls, SUM(kind <> 'readonly' AND decision IN ('allowed','executed')) AS writes, MAX(rolled_back) AS rolled_back FROM %i WHERE identity = %s GROUP BY session ORDER BY last DESC LIMIT %d", Schema::log_table(), (string) $args['identity'], $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT session, MAX(identity) AS identity, MAX(agent) AS agent, MAX(user_id) AS user_id, MIN(created) AS first, MAX(created) AS last, COUNT(*) AS calls, SUM(kind <> 'readonly' AND decision IN ('allowed','executed')) AS writes, MAX(rolled_back) AS rolled_back FROM %i GROUP BY session ORDER BY last DESC LIMIT %d", Schema::log_table(), $limit ), ARRAY_A );
		}
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * When a connection was last used.
	 *
	 * @param array $filters via and/or source (exact), or targets (route or name prefixes).
	 * @return string GMT time of the newest matching row, or empty.
	 */
	public function last_seen( array $filters ): string {
		global $wpdb;

		$where  = array();
		$values = array( Schema::log_table() );
		foreach ( array( 'via', 'source' ) as $column ) {
			if ( ! empty( $filters[ $column ] ) ) {
				$where[]  = $column . ' = %s';
				$values[] = (string) $filters[ $column ];
			}
		}
		$likes = array();
		foreach ( (array) ( $filters['targets'] ?? array() ) as $target ) {
			$likes[]  = 'target LIKE %s';
			$values[] = $wpdb->esc_like( (string) $target ) . '%';
		}
		if ( $likes ) {
			$where[] = '(' . implode( ' OR ', $likes ) . ')';
		}
		if ( ! $where ) {
			return '';
		}

		$sql = 'SELECT MAX(created) FROM %i WHERE ' . implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The clauses are fixed strings with placeholders; the plugin's own table.
		return (string) $wpdb->get_var( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * Identities seen in the log, for filters.
	 *
	 * @return array<string, string> Key => label.
	 */
	public function identities(): array {
		global $wpdb;

		$cached = wp_cache_get( 'identities', self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table; cached until the next log row.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT identity, MAX(agent) AS agent, MAX(user_id) AS user_id FROM %i GROUP BY identity ORDER BY MAX(id) DESC LIMIT 200', Schema::log_table() ), ARRAY_A );
		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[ (string) $row['identity'] ] = self::identity_label( $row );
		}

		wp_cache_set( 'identities', $list, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return $list;
	}

	/**
	 * A readable name for the agent of a row.
	 *
	 * @param array $row Row with identity, agent and user_id.
	 * @return string
	 */
	public static function identity_label( array $row ): string {
		$user  = ! empty( $row['user_id'] ) ? get_userdata( (int) $row['user_id'] ) : false;
		$login = $user ? $user->user_login : '';
		$agent = (string) ( $row['agent'] ?? '' );

		if ( 0 === strpos( (string) $row['identity'], 'app:' ) ) {
			/* translators: 1: application password name, 2: user login. */
			return $login ? sprintf( __( '%1$s (%2$s)', 'axle-agent-approvals' ), $agent, $login ) : $agent;
		}

		return '' !== $agent ? $agent : (string) $row['identity'];
	}

	/**
	 * Marks rows as rolled back.
	 *
	 * @param int[] $ids Row IDs.
	 */
	public function mark_rolled_back( array $ids ): void {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is a list of %d; the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET rolled_back = %s WHERE id IN ({$placeholders})", array_merge( array( Schema::log_table(), gmdate( 'Y-m-d H:i:s' ) ), $ids ) ) );
	}

	/**
	 * Deletes rows older than the retention period, 1000 at a time until none are left or the time budget ends.
	 *
	 * @param int $days Days to keep.
	 * @return int Rows deleted.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		$deleted = Cleanup::batches(
			function () use ( $wpdb, $days ): int {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched clean-up of the plugin's own table.
				return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s ORDER BY id ASC LIMIT %d', Schema::log_table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), Cleanup::BATCH ) );
			}
		);
		if ( $deleted ) {
			wp_cache_delete( 'identities', self::CACHE_GROUP );
		}

		return $deleted;
	}

	/**
	 * A user's rows, for the personal data exporter.
	 *
	 * @param int $user_id User ID.
	 * @param int $page    Page, from 1.
	 * @param int $per     Rows per page.
	 * @return array[]
	 */
	public function for_user( int $user_id, int $page, int $per ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged export, run once per request.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', Schema::log_table(), $user_id, $per, ( max( 1, $page ) - 1 ) * $per ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Removes the personal data from a user's rows, keeping the record of the calls.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Rows per run.
	 * @return int Rows changed.
	 */
	public function anonymize_user( int $user_id, int $limit ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched erase on the plugin's own table.
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET user_id = 0, ip = '', agent = '', input = NULL, identity = IF(LEFT(identity, 5) = 'user:', 'user:0', identity) WHERE user_id = %d LIMIT %d", Schema::log_table(), $user_id, $limit ) );
		wp_cache_delete( 'identities', self::CACHE_GROUP );

		return $changed;
	}
}
