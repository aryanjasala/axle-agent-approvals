<?php
/**
 * Held agent calls waiting for a person.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * The approval queue table: one row per held call, from pending to approved
 * and executed (or failed), rejected or expired.
 */
final class Requests {

	public const PENDING    = 'pending';
	public const APPROVED   = 'approved';
	public const REJECTED   = 'rejected';
	public const EXPIRED    = 'expired';
	public const EXECUTED   = 'executed';
	public const FAILED     = 'failed';
	public const GEN_OPTION = 'axle_agent_approvals_pending_gen';
	public const STATUSES   = array( self::PENDING, self::APPROVED, self::REJECTED, self::EXPIRED, self::EXECUTED, self::FAILED );

	/**
	 * Stores a held call.
	 *
	 * @param array $row identity, agent, user_id, session, via, source, target, method, kind, input (JSON), dry_run (JSON).
	 * @return int Request ID, 0 on failure.
	 */
	public function create( array $row ): int {
		global $wpdb;

		$row = array_merge(
			array(
				'created'  => gmdate( 'Y-m-d H:i:s' ),
				'identity' => '',
				'agent'    => '',
				'user_id'  => 0,
				'session'  => '',
				'via'      => '',
				'source'   => '',
				'target'   => '',
				'method'   => '',
				'kind'     => '',
				'input'    => null,
				'status'   => self::PENDING,
				'dry_run'  => null,
			),
			$row
		);

		foreach ( array( 'identity', 'agent', 'session', 'target' ) as $column ) {
			$row[ $column ] = substr( (string) $row[ $column ], 0, 191 );
		}

		// Which object the preview names, so a post can find the requests held on it.
		if ( ! isset( $row['object_type'] ) ) {
			$object             = self::object_of( $row['dry_run'] );
			$row['object_type'] = $object['type'];
			$row['object_id']   = $object['id'];
		}

		// What the agent sent waits sealed, so a copy of the database does not carry keys or passwords in the clear.
		if ( is_string( $row['input'] ) ) {
			$row['input'] = Vault::seal( $row['input'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table; the pending count cache is cleared below.
		if ( ! $wpdb->insert( Schema::requests_table(), $row ) ) {
			return 0;
		}

		// Read before flush(), which can insert an option row of its own.
		$id = (int) $wpdb->insert_id;

		self::flush();

		return $id;
	}

	/**
	 * A row with its input opened, for every reader of a request.
	 *
	 * @param array $row Request row.
	 * @return array
	 */
	public static function open_row( array $row ): array {
		if ( isset( $row['input'] ) && is_string( $row['input'] ) && Vault::is_sealed( $row['input'] ) ) {
			$row['input'] = Vault::open( $row['input'] );
			// A sealed input that did not open, such as after the salts changed: the request must not run on an empty input.
			$row['input_unreadable'] = '' === $row['input'];
		}

		return $row;
	}

	/**
	 * Rows with their input opened.
	 *
	 * @param array[] $rows Request rows.
	 * @return array[]
	 */
	public static function open_rows( array $rows ): array {
		return array_map( array( self::class, 'open_row' ), $rows );
	}

	/**
	 * The object a stored preview names.
	 *
	 * @param mixed $dry_run The preview, as JSON or an array.
	 * @return array{type: string, id: int}
	 */
	public static function object_of( $dry_run ): array {
		$preview = is_array( $dry_run ) ? $dry_run : json_decode( (string) $dry_run, true );
		$object  = is_array( $preview ) && isset( $preview['object'] ) && is_array( $preview['object'] ) ? $preview['object'] : array();

		return array(
			'type' => substr( (string) ( $object['type'] ?? '' ), 0, 40 ),
			'id'   => (int) ( $object['id'] ?? 0 ),
		);
	}

	/**
	 * The stored preview of a request, with secrets hidden again on the way out,
	 * for every screen, email, webhook message and command that shows it.
	 *
	 * @param array $row The request row.
	 * @return array supported, summary, object and changes. Empty when there is none.
	 */
	public static function preview( array $row ): array {
		$preview = json_decode( (string) ( $row['dry_run'] ?? '' ), true );

		return is_array( $preview ) ? Redactor::preview( $preview ) : array();
	}

	/**
	 * One request.
	 *
	 * @param int $id Request ID.
	 * @return array|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A request changes status from other requests; always read fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::requests_table(), $id ), ARRAY_A );

		return is_array( $row ) ? self::open_row( $row ) : null;
	}

	/**
	 * Several requests by ID, keyed by ID.
	 *
	 * @param int[] $ids Request IDs.
	 * @return array<int, array>
	 */
	public function get_many( array $ids ): array {
		global $wpdb;

		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 1000 );
		if ( ! $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $placeholders is a list of %d; the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created, status, decided_by, decided_at, reason FROM %i WHERE id IN ({$placeholders})", array_merge( array( Schema::requests_table() ), $ids ) ), ARRAY_A );
		// phpcs:enable

		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (int) $row['id'] ] = $row;
		}

		return $found;
	}

	/**
	 * Whole request rows by ID, at most 200, oldest first.
	 *
	 * @param int[] $ids Request IDs.
	 * @return array[]
	 */
	public function rows( array $ids ): array {
		global $wpdb;

		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 200 );
		if ( ! $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $placeholders is a list of %d; the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$placeholders}) ORDER BY id ASC", array_merge( array( Schema::requests_table() ), $ids ) ), ARRAY_A );
		// phpcs:enable

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Pending requests that expire within the lead time, at most 100.
	 *
	 * @param int $lead Seconds before expiry.
	 * @return array[]
	 */
	public function expiring( int $lead ): array {
		global $wpdb;

		$ttl = Settings::request_ttl();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hourly check of the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND created >= %s AND created < %s ORDER BY id ASC LIMIT 100', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - $ttl ), gmdate( 'Y-m-d H:i:s', time() - $ttl + $lead ) ), ARRAY_A );

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Changes columns of a request.
	 *
	 * @param int         $id      Request ID.
	 * @param array       $changes Columns.
	 * @param string|null $only_if_status Only change it while it has this status.
	 * @return bool Whether a row changed.
	 */
	public function update( int $id, array $changes, ?string $only_if_status = null ): bool {
		global $wpdb;

		$where = array( 'id' => $id );
		if ( null !== $only_if_status ) {
			$where['status'] = $only_if_status;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the pending count cache is cleared below.
		$changed = (int) $wpdb->update( Schema::requests_table(), $changes, $where );
		self::flush();

		return $changed > 0;
	}

	/**
	 * Approved tool calls that wait for their agent to send them again.
	 *
	 * @param string $target  Target.
	 * @param int    $user_id The agent's user.
	 * @return array[]
	 */
	public function waiting_for_agent( string $target, int $user_id ): array {
		global $wpdb;

		$table = Schema::requests_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; a used approval must never come from a cache.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s AND source = %s AND target = %s AND user_id = %d ORDER BY id LIMIT 20", self::APPROVED, ToolServers\Servers::SOURCE, $target, $user_id ), ARRAY_A );
	}

	/**
	 * Requests matching filters, newest first.
	 *
	 * @param array $args status, identity, user_id, limit, offset.
	 * @return array{rows: array[], total: int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$values = array();
		foreach ( array( 'status', 'identity' ) as $column ) {
			if ( isset( $args[ $column ] ) && '' !== (string) $args[ $column ] ) {
				$where[]  = "{$column} = %s";
				$values[] = (string) $args[ $column ];
			}
		}
		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$values[] = (int) $args['user_id'];
		}

		$where  = implode( ' AND ', $where );
		$limit  = max( 1, min( 1000, (int) ( $args['limit'] ?? 50 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where only holds placeholders built above; the plugin's own table.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( array( Schema::requests_table() ), $values, array( $limit, $offset ) ) ), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( Schema::requests_table() ), $values ) ) );
		// phpcs:enable

		return array(
			'rows'  => self::open_rows( is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * How decided requests came out, per agent and call, for suggesting rules.
	 *
	 * @param int $since Unix time to start from.
	 * @return array[] identity, agent, user_id, kind, source, method, target, status and n (how many).
	 */
	public function decisions_since( int $since ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the result is cached for a few minutes by the caller.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT identity, MAX(agent) AS agent, MAX(user_id) AS user_id, MAX(kind) AS kind, source, method, target, status, COUNT(*) AS n FROM %i WHERE created >= %s AND status IN ('executed','failed','rejected') GROUP BY identity, source, method, target, status ORDER BY n DESC LIMIT 1000", Schema::requests_table(), gmdate( 'Y-m-d H:i:s', $since ) ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many requests wait for a decision, on the whole site. Cached until one changes.
	 *
	 * Only for WP-CLI and other trusted callers. A screen shows pending_count_for(),
	 * which counts what that person may decide.
	 *
	 * @return int
	 */
	public function pending_count(): int {
		global $wpdb;

		$cached = wp_cache_get( 'pending_count', Log::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table; cached below until a request changes.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND created >= %s', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ) ) );
		wp_cache_set( 'pending_count', $count, Log::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

		return $count;
	}

	/**
	 * How many requests wait for this person to decide: only those they may open
	 * and decide, never the site-wide number. Cached per person until one changes.
	 *
	 * Counts at most the newest 500 waiting requests (axle_agent_approvals_count_scan_limit).
	 *
	 * @param int $user_id User, 0 for the current one.
	 * @return int
	 */
	public function pending_count_for( int $user_id = 0 ): int {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		if ( $user_id < 1 ) {
			return 0;
		}

		$key    = 'pending_count_' . (string) wp_cache_get( 'pending_gen', Log::CACHE_GROUP ) . '_' . $user_id;
		$cached = wp_cache_get( $key, Log::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Without a persistent object cache the cache above lives for one request, so a short transient carries the number between pages.
		$transient = self::count_transient( $user_id );
		if ( '' !== $transient ) {
			$stored = get_transient( $transient );
			if ( false !== $stored ) {
				wp_cache_set( $key, (int) $stored, Log::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
				return (int) $stored;
			}
		}

		$count = count( $this->pending_for( $user_id ) );
		wp_cache_set( $key, $count, Log::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
		if ( '' !== $transient ) {
			set_transient( $transient, $count, self::count_transient_ttl() );
		}

		return $count;
	}

	/**
	 * Name of the transient that holds a person's waiting count, or an empty string
	 * when a persistent object cache already keeps it between requests.
	 *
	 * @param int $user_id User.
	 * @return string
	 */
	private static function count_transient( int $user_id ): string {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || wp_using_ext_object_cache() ) {
			return '';
		}

		return 'axle_agent_approvals_pc_' . (string) get_option( self::GEN_OPTION, '0' ) . '_' . $user_id;
	}

	/**
	 * Seconds a waiting count is kept between requests on a site with no persistent object cache.
	 *
	 * @return int
	 */
	private static function count_transient_ttl(): int {
		/**
		 * Filters the seconds a person's waiting-request count is kept between page
		 * loads on a site with no persistent object cache. Any change to the queue
		 * drops it sooner.
		 *
		 * @param int $seconds Default 60. 0 to 3600, 0 keeps nothing between requests.
		 */
		return max( 0, min( HOUR_IN_SECONDS, (int) apply_filters( 'axle_agent_approvals_count_cache_ttl', MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * The waiting requests this person may open and decide, newest first.
	 *
	 * @param int $user_id User, 0 for the current one.
	 * @param int $limit   At most this many, 0 for all that were scanned.
	 * @return array[] Request rows with the columns the access check reads: id, source, target, method, identity, user_id, object_type, object_id and input.
	 */
	public function pending_for( int $user_id = 0, int $limit = 0 ): array {
		global $wpdb;

		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		/**
		 * Filters how many of the newest waiting requests are checked when counting
		 * what a person may decide.
		 *
		 * @param int $limit Default 500. 10 to 5000.
		 */
		$scan = max( 10, min( 5000, (int) apply_filters( 'axle_agent_approvals_count_scan_limit', 500 ) ) );

		// Only what the access check reads: the preview, which can be large, stays in the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the count built from it is cached per person.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, target, method, identity, user_id, object_type, object_id, input FROM %i WHERE status = %s AND created >= %s ORDER BY id DESC LIMIT %d', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ), $scan ), ARRAY_A );

		$found = array();
		foreach ( self::open_rows( is_array( $rows ) ? $rows : array() ) as $row ) {
			if ( Review::can( $row, $user_id ) ) {
				$found[] = $row;
				if ( $limit > 0 && count( $found ) >= $limit ) {
					break;
				}
			}
		}

		return $found;
	}

	/**
	 * Waiting requests held on one object, such as a post.
	 *
	 * Rows are returned whole: the caller decides who may see them.
	 *
	 * @param string $type Object type, a post type.
	 * @param int    $id   Object ID.
	 * @return array[] Request rows, newest first, at most 20.
	 */
	public function pending_on( string $type, int $id ): array {
		global $wpdb;

		if ( '' === $type || $id < 1 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, indexed on the object; read when an editor opens the post.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_id = %d AND object_type = %s AND status = %s AND created >= %s ORDER BY id DESC LIMIT 20', Schema::requests_table(), $id, $type, self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ) ), ARRAY_A );

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Waiting requests that agents made with a user's application passwords, at most 500.
	 *
	 * @param int $user_id The user.
	 * @return array[] Request rows.
	 */
	public function pending_for_app_passwords( int $user_id ): array {
		global $wpdb;

		if ( $user_id < 1 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read when a session report names the user.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND user_id = %d AND identity LIKE %s ORDER BY id ASC LIMIT 500', Schema::requests_table(), self::PENDING, $user_id, $wpdb->esc_like( 'app:' ) . '%' ), ARRAY_A );

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * When the oldest pending request was made.
	 *
	 * @return int Unix time, 0 when nothing waits.
	 */
	public function oldest_pending(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, for Site Health.
		$created = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created) FROM %i WHERE status = %s AND created >= %s', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ) ) );

		return $created ? (int) strtotime( $created . ' UTC' ) : 0;
	}

	/**
	 * How many waiting requests hold an input that can no longer be opened, such
	 * as after the site's salts changed. Looks at the 50 oldest sealed ones.
	 *
	 * @return int
	 */
	public function unreadable_pending(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, for Site Health.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, input FROM %i WHERE status = %s AND created >= %s AND input LIKE %s ORDER BY id ASC LIMIT 50', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ), $wpdb->esc_like( 'aa1:' ) . '%' ), ARRAY_A );

		$count = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! empty( self::open_row( $row )['input_unreadable'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Pending requests older than the waiting time, at most 200.
	 *
	 * @return array[]
	 */
	public function overdue(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched clean-up of the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND created < %s ORDER BY id ASC LIMIT 200', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - Settings::request_ttl() ) ), ARRAY_A );

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Whether a pending request has waited too long.
	 *
	 * @param array $row Request.
	 * @return bool
	 */
	public static function is_overdue( array $row ): bool {
		return self::PENDING === $row['status'] && (int) strtotime( $row['created'] . ' UTC' ) + Settings::request_ttl() < time();
	}

	/**
	 * When a request stops waiting, as Unix time.
	 *
	 * @param array $row Request.
	 * @return int
	 */
	public static function expires_at( array $row ): int {
		return (int) strtotime( $row['created'] . ' UTC' ) + Settings::request_ttl();
	}

	/**
	 * Deletes decided requests older than the retention period.
	 *
	 * @param int $days Days to keep.
	 * @return int Rows deleted, in batches of 1000 until none are left or the time budget ends.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		return Cleanup::batches(
			function () use ( $wpdb, $days ): int {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched clean-up of the plugin's own table.
				return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status <> %s AND created < %s ORDER BY id ASC LIMIT %d', Schema::requests_table(), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), Cleanup::BATCH ) );
			}
		);
	}

	/**
	 * A user's requests, for the personal data exporter.
	 *
	 * @param int $user_id User ID.
	 * @param int $page    Page, from 1.
	 * @param int $per     Rows per page.
	 * @return array[]
	 */
	public function for_user( int $user_id, int $page, int $per ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged export, run once per request.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', Schema::requests_table(), $user_id, $per, ( max( 1, $page ) - 1 ) * $per ), ARRAY_A );

		return self::open_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Removes the personal data from a user's requests. Pending ones are rejected,
	 * since they could not run without their input.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Rows per run.
	 * @return int Rows changed.
	 */
	public function anonymize_user( int $user_id, int $limit ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched erase on the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, decided_at = %s, reason = %s WHERE user_id = %d AND status = %s', Schema::requests_table(), self::REJECTED, gmdate( 'Y-m-d H:i:s' ), 'Personal data erased.', $user_id, self::PENDING ) );
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET user_id = 0, agent = '', input = NULL, result = NULL, identity = IF(LEFT(identity, 5) = 'user:', 'user:0', identity) WHERE user_id = %d LIMIT %d", Schema::requests_table(), $user_id, $limit ) );
		// phpcs:enable
		self::flush();

		return $changed;
	}

	/**
	 * Clears the cached pending counts, the site's and each person's.
	 */
	public static function flush(): void {
		wp_cache_delete( 'pending_count', Log::CACHE_GROUP );
		// Per-person counts carry this number in their key, so changing it drops them all.
		$gen = (string) microtime( true );
		wp_cache_set( 'pending_gen', $gen, Log::CACHE_GROUP );

		// The same number names the short transients, which only exist without a persistent object cache.
		if ( function_exists( 'wp_using_ext_object_cache' ) && ! wp_using_ext_object_cache() ) {
			update_option( self::GEN_OPTION, $gen, true );
		}
	}

	/**
	 * Readable status.
	 *
	 * @param string     $status Status.
	 * @param array|null $row    The request, to tell a running call from one that
	 *                           waits for its agent.
	 * @return string
	 */
	public static function status_label( string $status, ?array $row = null ): string {
		if ( self::APPROVED === $status && ToolServers\Servers::SOURCE === ( $row['source'] ?? '' ) ) {
			$pass = (array) json_decode( (string) ( $row['result'] ?? '' ), true );
			if ( isset( $pass['until'] ) ) {
				return (int) $pass['until'] < time() ? __( 'Approved, not used in time', 'axle-agent-approvals' ) : __( 'Approved, waiting for the agent', 'axle-agent-approvals' );
			}
		}

		$labels = array(
			self::PENDING  => __( 'Waiting for approval', 'axle-agent-approvals' ),
			self::APPROVED => __( 'Approved, running', 'axle-agent-approvals' ),
			self::REJECTED => __( 'Rejected', 'axle-agent-approvals' ),
			self::EXPIRED  => __( 'Expired', 'axle-agent-approvals' ),
			self::EXECUTED => __( 'Approved and executed', 'axle-agent-approvals' ),
			self::FAILED   => __( 'Approved, but it failed', 'axle-agent-approvals' ),
		);

		return $labels[ $status ] ?? $status;
	}
}
