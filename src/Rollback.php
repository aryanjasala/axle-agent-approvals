<?php
/**
 * Puts back what an agent session changed.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * Rolls back the posts an agent session changed: each post it edited goes back
 * to the revision saved just before its first change in the session, with its
 * old status, and each post it created goes to the trash.
 *
 * Everything else the session wrote (options, terms, users, posts deleted for
 * good) is listed as not reversible here.
 */
final class Rollback {

	/**
	 * The audit log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Sets up rollback.
	 *
	 * @param Log $log The audit log.
	 */
	public function __construct( Log $log ) {
		$this->log = $log;
	}

	/**
	 * What rolling back these rows would do.
	 *
	 * @param array[] $rows Log rows, oldest first.
	 * @return array{posts: array[], other: array[], rows: int[]} posts: post_id, title,
	 *               action (restore or trash), revision_id, status, fields, possible, note.
	 *               other: target, method, created, note. rows: log row IDs covered.
	 */
	public function plan( array $rows ): array {
		$posts = array();
		$other = array();
		$ids   = array();
		$last  = array();

		foreach ( $rows as $row ) {
			if ( ! empty( $row['rolled_back'] ) || 'readonly' === $row['kind'] || ! in_array( $row['decision'], array( 'allowed', 'executed' ), true ) ) {
				continue;
			}

			$ids[]   = (int) $row['id'];
			$changes = json_decode( (string) $row['changes'], true );
			$changes = is_array( $changes ) ? $changes : array();

			// A call that failed without touching a post changed nothing to undo.
			if ( ! $changes && 'ok' !== $row['result'] ) {
				continue;
			}

			if ( ! $changes ) {
				$other[] = array(
					'target'  => (string) $row['target'],
					'method'  => (string) $row['method'],
					'created' => (string) $row['created'],
					'note'    => __( 'Not reversible here: no post changes were recorded for this call.', 'axle-agent-approvals' ),
				);
				continue;
			}

			foreach ( $changes as $change ) {
				$post_id = (int) ( $change['post_id'] ?? 0 );
				if ( ! $post_id ) {
					continue;
				}
				if ( 'deleted' === ( $change['action'] ?? '' ) ) {
					$other[] = array(
						'target'  => (string) $row['target'],
						'method'  => (string) $row['method'],
						'created' => (string) $row['created'],
						/* translators: 1: post title, 2: post ID. */
						'note'    => sprintf( __( 'Not reversible here: "%1$s" (#%2$d) was deleted permanently.', 'axle-agent-approvals' ), (string) ( $change['title'] ?? '' ), $post_id ),
					);
					continue;
				}
				if ( ! isset( $posts[ $post_id ] ) ) {
					// The earliest change in the session holds the state to go back to.
					$posts[ $post_id ] = $change;
				}
				// The latest call that touched the post tells whether a person saved it after the agent.
				$last[ $post_id ] = $row;
			}
		}

		$items = array();
		foreach ( $posts as $post_id => $change ) {
			$item = $this->item( (int) $post_id, $change );
			$post = $item['possible'] ? get_post( (int) $post_id ) : null;
			if ( $post && isset( $last[ $post_id ] ) && self::edited_since( $post, $last[ $post_id ] ) ) {
				$item['edited'] = true;
				$item['note']  .= ' ' . __( 'Somebody saved this post after the agent did, so it is left alone unless you tick it. Ticking it keeps their version as a revision.', 'axle-agent-approvals' );
			}
			$items[] = $item;
		}

		return array(
			'posts' => $items,
			'other' => $other,
			'rows'  => $ids,
		);
	}

	/**
	 * One post in the plan.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $change  Its earliest recorded change.
	 * @return array
	 */
	private function item( int $post_id, array $change ): array {
		$post = get_post( $post_id );
		$item = array(
			'post_id'     => $post_id,
			'title'       => $post ? get_the_title( $post ) : (string) ( $change['title'] ?? '' ),
			'action'      => 'created' === $change['action'] ? 'trash' : 'restore',
			'revision_id' => (int) ( $change['revision_id'] ?? 0 ),
			'status'      => (string) ( $change['status'] ?? '' ),
			'fields'      => isset( $change['fields'] ) && is_array( $change['fields'] ) ? $change['fields'] : null,
			'possible'    => true,
			'denied'      => false,
			'edited'      => false,
			'note'        => '',
		);

		if ( ! $post ) {
			$item['possible'] = false;
			$item['note']     = __( 'The post no longer exists.', 'axle-agent-approvals' );
		} elseif ( ! self::may( (string) $item['action'], $post_id ) ) {
			// Whoever rolls back may only touch what they could edit themselves, and may not read titles of the rest.
			$item['possible'] = false;
			$item['denied']   = true;
			/* translators: %d: post ID. */
			$item['title'] = sprintf( __( 'Post #%d', 'axle-agent-approvals' ), $post_id );
			$item['note']  = __( 'You are not allowed to change this post, so it stays as it is.', 'axle-agent-approvals' );
		} elseif ( 'trash' === $item['action'] ) {
			$item['note'] = 'trash' === $post->post_status ? __( 'Already in the trash.', 'axle-agent-approvals' ) : __( 'Created by the agent. Moves to the trash.', 'axle-agent-approvals' );
			if ( 'trash' === $post->post_status ) {
				$item['possible'] = false;
			}
		} elseif ( $item['revision_id'] && ! wp_get_post_revision( $item['revision_id'] ) ) {
			$item['possible'] = false;
			$item['note']     = __( 'The revision saved before the change was deleted.', 'axle-agent-approvals' );
		} elseif ( ! $item['revision_id'] && ! $item['fields'] ) {
			$item['possible'] = false;
			$item['note']     = __( 'Nothing was saved to restore from.', 'axle-agent-approvals' );
		} else {
			$item['note'] = $item['revision_id']
				/* translators: %s: post status, such as publish. */
				? sprintf( __( 'Restores the title, content and excerpt from the revision saved before the agent changed it, with status "%s". Custom fields, categories, tags, the featured image, the slug and the menu order stay as they are.', 'axle-agent-approvals' ), $item['status'] )
				/* translators: %s: post status, such as publish. */
				: sprintf( __( 'Restores the title, content and excerpt saved before the agent changed it, with status "%s". Custom fields, categories, tags and the featured image stay as they are.', 'axle-agent-approvals' ), $item['status'] );
		}

		return $item;
	}

	/**
	 * Carries out a plan.
	 *
	 * @param array  $plan    From plan().
	 * @param string $scope   What is rolled back, for the action: a session key or an identity.
	 * @param int[]  $also    IDs of posts a person saved after the agent that the person chose to roll back anyway.
	 * @return array{restored: int, trashed: int, failed: int, skipped: int, denied: int, edited: int}
	 */
	public function run( array $plan, string $scope, array $also = array() ): array {
		$also   = array_map( 'intval', $also );
		$result = array(
			'restored' => 0,
			'trashed'  => 0,
			'failed'   => 0,
			'skipped'  => count( $plan['other'] ),
			'denied'   => 0,
			'edited'   => 0,
		);

		foreach ( $plan['posts'] as $item ) {
			// The plan may be old: check the person's rights on each post again as it is changed.
			if ( ! empty( $item['denied'] ) || ( $item['possible'] && ! self::may( (string) $item['action'], (int) $item['post_id'] ) ) ) {
				++$result['denied'];
				continue;
			}

			if ( ! $item['possible'] ) {
				++$result['skipped'];
				continue;
			}

			// A person saved it after the agent did: only a ticked post is rolled back.
			if ( ! empty( $item['edited'] ) && ! in_array( (int) $item['post_id'], $also, true ) ) {
				++$result['edited'];
				continue;
			}

			// What the post is now stays in its revisions, so the rollback can be undone.
			$current = get_post( (int) $item['post_id'] );
			if ( 'restore' === $item['action'] && ! empty( $item['edited'] ) && $current && post_type_supports( $current->post_type, 'revisions' ) && wp_revisions_enabled( $current ) ) {
				wp_save_post_revision( (int) $item['post_id'] );
			}

			if ( 'trash' === $item['action'] ) {
				$done = (bool) wp_trash_post( (int) $item['post_id'] );
				++$result[ $done ? 'trashed' : 'failed' ];
				continue;
			}

			++$result[ $this->restore( $item ) ? 'restored' : 'failed' ];
		}

		// A session with posts the person may not touch, or that they left alone, is not done: leave it open.
		if ( ! $result['denied'] && ! $result['edited'] ) {
			$this->log->mark_rolled_back( $plan['rows'] );
		}

		/**
		 * Fires after an agent session was rolled back.
		 *
		 * @param string $scope  The session key, or the identity for WP-CLI rollbacks by time.
		 * @param array  $result restored, trashed, failed, skipped, denied and edited (left alone because a person saved them since) counts.
		 * @param array  $plan   What was planned: posts, other and rows.
		 */
		do_action( 'axle_agent_approvals_session_rolled_back', $scope, $result, $plan );

		return $result;
	}

	/**
	 * Undoes what one agent call did to one post: puts it back as it was just
	 * before that call, or moves a post the call created to the trash.
	 *
	 * Refuses when the person is not allowed to change the post (they may not even
	 * learn its title from the error), and, unless forced, when somebody saved the
	 * post after the call. A forced undo keeps that later version as a revision first.
	 *
	 * @param array $row     The log row of the call.
	 * @param int   $post_id The post.
	 * @param bool  $force   Undo although the post was edited since.
	 * @return array{action: string, post_id: int}|\WP_Error
	 */
	public function undo_post( array $row, int $post_id, bool $force = false ) {
		$changes = json_decode( (string) ( $row['changes'] ?? '' ), true );
		$found   = null;
		foreach ( is_array( $changes ) ? $changes : array() as $change ) {
			if ( (int) ( $change['post_id'] ?? 0 ) === $post_id && 'deleted' !== ( $change['action'] ?? '' ) ) {
				$found = $change;
				break;
			}
		}

		$post = get_post( $post_id );
		if ( ! $found || ! $post ) {
			return new \WP_Error( 'axle_agent_approvals_nothing_to_undo', __( 'There is nothing to undo for this post.', 'axle-agent-approvals' ), array( 'status' => 404 ) );
		}

		$item = $this->item( $post_id, $found );
		if ( ! empty( $item['denied'] ) ) {
			return new \WP_Error( 'axle_agent_approvals_forbidden', __( 'You are not allowed to change this post.', 'axle-agent-approvals' ), array( 'status' => 403 ) );
		}
		if ( ! $item['possible'] ) {
			return new \WP_Error( 'axle_agent_approvals_cannot_undo', (string) $item['note'], array( 'status' => 409 ) );
		}

		if ( ! $force && self::edited_since( $post, $row ) ) {
			return new \WP_Error( 'axle_agent_approvals_edited_since', __( 'Somebody saved this post after the agent changed it. Undoing now would also remove their changes.', 'axle-agent-approvals' ), array( 'status' => 409 ) );
		}

		if ( 'trash' === $item['action'] ) {
			if ( ! wp_trash_post( $post_id ) ) {
				return new \WP_Error( 'axle_agent_approvals_undo_failed', __( 'The post could not be moved to the trash.', 'axle-agent-approvals' ), array( 'status' => 500 ) );
			}

			return array(
				'action'  => 'trashed',
				'post_id' => $post_id,
			);
		}

		// What the post is now stays in its revisions, so the undo can be undone.
		if ( post_type_supports( $post->post_type, 'revisions' ) && wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $post_id );
		}

		if ( ! $this->restore( $item ) ) {
			return new \WP_Error( 'axle_agent_approvals_undo_failed', __( 'The post could not be restored.', 'axle-agent-approvals' ), array( 'status' => 500 ) );
		}

		return array(
			'action'  => 'restored',
			'post_id' => $post_id,
		);
	}

	/**
	 * Whether the post was saved after an agent call finished, by somebody else.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $row  The log row of the call.
	 * @return bool
	 */
	public static function edited_since( $post, array $row ): bool {
		/**
		 * Filters how many seconds after a call was logged a save still counts as the call's own.
		 *
		 * @param int $seconds Default 5.
		 */
		$slack    = max( 0, (int) apply_filters( 'axle_agent_approvals_edited_since_slack', 5 ) );
		$stamp    = (string) ( get_object_vars( $post )['post_modified_gmt'] ?? '' );
		$modified = '' === $stamp ? 0 : (int) strtotime( $stamp . ' UTC' );
		$logged   = (int) strtotime( (string) $row['created'] . ' UTC' );

		return $modified > $logged + $slack;
	}

	/**
	 * Whether the signed-in person may roll this post back. WP-CLI and cron have
	 * no signed-in person and are trusted, as they are everywhere else.
	 *
	 * @param string $action restore or trash.
	 * @param int    $post_id Post ID.
	 * @return bool
	 */
	private static function may( string $action, int $post_id ): bool {
		if ( ! get_current_user_id() ) {
			return true;
		}

		return current_user_can( 'trash' === $action ? 'delete_post' : 'edit_post', $post_id );
	}

	/**
	 * Restores one post.
	 *
	 * @param array $item Plan item.
	 * @return bool
	 */
	private function restore( array $item ): bool {
		$post_id = (int) $item['post_id'];
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		if ( 'trash' === $post->post_status && 'trash' !== $item['status'] ) {
			wp_untrash_post( $post_id );
		}

		if ( $item['revision_id'] ) {
			if ( ! wp_restore_post_revision( (int) $item['revision_id'] ) ) {
				return false;
			}
		} elseif ( $item['fields'] ) {
			$updated = wp_update_post( array_merge( array( 'ID' => $post_id ), wp_slash( $item['fields'] ) ), true );
			if ( is_wp_error( $updated ) ) {
				return false;
			}
		}

		$post = get_post( $post_id );
		if ( $post && '' !== $item['status'] && $post->post_status !== $item['status'] ) {
			$updated = wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => $item['status'],
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Where to undo other changes: Activity Log with Undo, when it is active.
	 *
	 * @return string URL, or empty.
	 */
	public static function undo_url(): string {
		$url = class_exists( '\AryanX\Axle\ActivityLogWithUndo\Plugin' ) ? admin_url( 'tools.php?page=activity-log-with-undo' ) : '';

		/**
		 * Filters the link offered for changes a session rollback cannot undo.
		 *
		 * @param string $url Default Activity Log with Undo's screen when it is active, otherwise empty.
		 */
		return sanitize_url( (string) apply_filters( 'axle_agent_approvals_undo_url', $url ) );
	}
}
