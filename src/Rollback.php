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
 * Settings, custom fields and term lists it changed go back to what they held
 * before, and a second step puts the agent's version back. Everything else
 * (users, files, posts deleted for good) is listed as not reversible here.
 */
final class Rollback {

	public const REDO_OPTION = 'axle_agent_approvals_redo';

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
	 * @return array{posts: array[], data: array[], other: array[], rows: int[]} posts: post_id, title,
	 *               action (restore or trash), revision_id, status, fields, possible, note.
	 *               data: settings, custom fields and term lists to put back: id, type, label, possible, edited, note.
	 *               other: target, method, created, note. rows: log row IDs covered.
	 */
	public function plan( array $rows ): array {
		$posts = array();
		$meta  = array();
		$other = array();
		$ids   = array();
		$last  = array();
		$first = array();
		$final = array();
		$gone  = array();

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
				// A setting, custom field or term list: the earliest record holds what to go back to, the latest what the agent left.
				if ( in_array( $change['action'] ?? '', self::DATA_ACTIONS, true ) && ! empty( $change['ref'] ) ) {
					$ref = (string) $change['ref'];
					if ( ! isset( $first[ $ref ] ) ) {
						$first[ $ref ] = $change;
						$meta[ $ref ]  = $row;
					}
					$final[ $ref ] = $change;
					continue;
				}

				$post_id = (int) ( $change['post_id'] ?? 0 );
				if ( ! $post_id ) {
					continue;
				}
				if ( 'deleted' === ( $change['action'] ?? '' ) && ! empty( $change['menu_item'] ) ) {
					$gone[ $post_id ] = $change;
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

		// A deleted menu item is created again, unless the session is what created it.
		foreach ( $gone as $post_id => $change ) {
			if ( 'created' === ( $posts[ $post_id ]['action'] ?? '' ) ) {
				unset( $posts[ $post_id ] );
			} else {
				$posts[ $post_id ] = self::earliest_menu_item( $change, $posts[ $post_id ] ?? array(), $first, (int) $post_id );
			}
		}
		// Its custom fields and menu go back with the item itself, or leave with it.
		foreach ( $first as $ref => $change ) {
			$post_id = (int) ( $change['object_id'] ?? 0 );
			if ( isset( $gone[ $post_id ] ) || ( 'nav_menu_item' === ( $posts[ $post_id ]['post_type'] ?? '' ) && 'created' === $posts[ $post_id ]['action'] ) ) {
				unset( $first[ $ref ] );
			}
		}

		$data = array();
		foreach ( $first as $ref => $change ) {
			if ( ! empty( $change['skipped'] ) ) {
				$other[] = array(
					'target'  => (string) self::describe( $change ),
					'method'  => '',
					'created' => (string) $meta[ $ref ]['created'],
					'note'    => self::skipped_note( $change ),
				);
				continue;
			}
			$data[] = $this->data_item( $change, $final[ $ref ] );
		}

		$items = array();
		foreach ( $posts as $post_id => $change ) {
			$item = 'deleted' === $change['action'] ? self::menu_item( (int) $post_id, $change ) : $this->item( (int) $post_id, $change );
			$post = $item['possible'] ? get_post( (int) $post_id ) : null;
			if ( $post && isset( $last[ $post_id ] ) && self::edited_since( $post, $last[ $post_id ] ) ) {
				$item['edited'] = true;
				$item['note']  .= ' ' . __( 'Somebody saved this post after the agent did, so it is left alone unless you tick it. Ticking it keeps their version as a revision.', 'axle-agent-approvals' );
			}
			$items[] = $item;
		}

		return array(
			'posts' => $items,
			'data'  => $data,
			'other' => $other,
			'rows'  => $ids,
		);
	}

	/**
	 * A deleted menu item as it was before the session, not as it was when deleted:
	 * earlier changes of the same session to its fields, custom fields and menu are undone on it.
	 *
	 * @param array $deleted The record of the delete.
	 * @param array $updated The earliest record of an update of the item, or empty.
	 * @param array $first   Earliest records of custom fields and term lists, by reference.
	 * @param int   $post_id The item.
	 * @return array The record of the delete, with the snapshot adjusted.
	 */
	private static function earliest_menu_item( array $deleted, array $updated, array $first, int $post_id ): array {
		$kept = Changes::unpack( (string) $deleted['menu_item'] );
		if ( ! $kept['ok'] || ! is_array( $kept['value'] ) ) {
			return $deleted;
		}

		$snapshot         = $kept['value'];
		$snapshot['post'] = array_merge( (array) $snapshot['post'], (array) ( $updated['fields'] ?? array() ) );
		if ( ! empty( $updated['status'] ) ) {
			$snapshot['post']['post_status'] = $updated['status'];
		}
		foreach ( $first as $change ) {
			if ( (int) ( $change['object_id'] ?? 0 ) !== $post_id || ! empty( $change['skipped'] ) ) {
				continue;
			}
			if ( 'terms' === $change['action'] && 'nav_menu' === $change['taxonomy'] ) {
				$snapshot['menus'] = array_map( 'intval', (array) $change['old'] );
			} elseif ( 'meta' === $change['action'] ) {
				$old = Changes::unpack( (string) ( $change['old'] ?? '' ) );
				if ( empty( $change['existed'] ) ) {
					unset( $snapshot['meta'][ $change['key'] ] );
				} elseif ( $old['ok'] ) {
					$snapshot['meta'][ $change['key'] ] = (array) $old['value'];
				}
			}
		}
		$deleted['menu_item'] = Changes::pack( $snapshot );

		return $deleted;
	}

	/**
	 * A deleted menu item in the plan.
	 *
	 * @param int   $post_id The item.
	 * @param array $change  The record of the delete.
	 * @return array
	 */
	private static function menu_item( int $post_id, array $change ): array {
		$kept     = Changes::unpack( (string) $change['menu_item'] );
		$snapshot = $kept['ok'] && is_array( $kept['value'] ) ? $kept['value'] : null;
		$title    = (string) ( $snapshot['post']['post_title'] ?? '' );
		if ( '' === $title ) {
			/* translators: %d: post ID. */
			$title = sprintf( __( 'Menu item #%d', 'axle-agent-approvals' ), $post_id );
		}
		$item = array(
			'post_id'  => $post_id,
			'title'    => $title,
			'action'   => 'recreate',
			'status'   => '',
			'snapshot' => $snapshot,
			'possible' => false,
			'denied'   => false,
			'edited'   => false,
			'note'     => '',
		);

		if ( ! self::may( 'recreate', $post_id ) ) {
			$item['denied'] = true;
			/* translators: %d: post ID. */
			$item['title']    = sprintf( __( 'Post #%d', 'axle-agent-approvals' ), $post_id );
			$item['snapshot'] = null;
			$item['note']     = __( 'You are not allowed to change menus, so it stays deleted.', 'axle-agent-approvals' );
		} elseif ( get_post( $post_id ) ) {
			$item['note'] = __( 'It exists again, so it is left alone.', 'axle-agent-approvals' );
		} elseif ( null === $snapshot ) {
			$item['note'] = __( 'Nothing was saved to restore from.', 'axle-agent-approvals' );
		} elseif ( $snapshot['menus'] && count( self::menu_ids( (array) $snapshot['menus'] ) ) < count( (array) $snapshot['menus'] ) ) {
			$item['note'] = __( 'The menu it was in no longer exists.', 'axle-agent-approvals' );
		} else {
			$item['possible'] = true;
			$item['note']     = __( 'Deleted by the agent. It is created again with the same ID, in the menu it was in.', 'axle-agent-approvals' );
		}

		return $item;
	}

	/**
	 * The menus that still exist among some term taxonomy IDs.
	 *
	 * @param int[] $tt_ids Term taxonomy IDs.
	 * @return int[] Term IDs.
	 */
	private static function menu_ids( array $tt_ids ): array {
		$found = $tt_ids ? get_terms(
			array(
				'taxonomy'         => 'nav_menu',
				'term_taxonomy_id' => array_map( 'intval', $tt_ids ),
				'hide_empty'       => false,
				'fields'           => 'ids',
			)
		) : array();

		return is_array( $found ) ? array_map( 'intval', $found ) : array();
	}

	/**
	 * Creates a deleted menu item again under its old ID.
	 *
	 * @param array $item Plan item.
	 * @return bool
	 */
	private static function recreate( array $item ): bool {
		$post_id  = (int) $item['post_id'];
		$snapshot = (array) $item['snapshot'];
		$created  = wp_insert_post(
			wp_slash(
				array(
					'import_id' => $post_id,
					'post_type' => 'nav_menu_item',
				) + (array) $snapshot['post']
			),
			true
		);
		if ( is_wp_error( $created ) ) {
			return false;
		}
		// The links between items use the ID, so an item under another one would be wrong.
		if ( (int) $created !== $post_id ) {
			wp_delete_post( (int) $created, true );
			return false;
		}

		foreach ( (array) $snapshot['meta'] as $key => $values ) {
			delete_post_meta( $post_id, (string) $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $post_id, (string) $key, wp_slash( $value ) );
			}
		}

		$menus = self::menu_ids( (array) $snapshot['menus'] );

		return ! $menus || ! is_wp_error( wp_set_object_terms( $post_id, $menus, 'nav_menu', false ) );
	}

	/**
	 * Actions of changes to settings, custom fields and term lists.
	 */
	public const DATA_ACTIONS = array( 'option', 'meta', 'terms' );

	/**
	 * A short name for a recorded value that could not be kept.
	 *
	 * @param array $change The record.
	 * @return string
	 */
	private static function describe( array $change ): string {
		if ( 'option' === $change['action'] ) {
			return 'option ' . (string) ( $change['name'] ?? '' );
		}

		return 'custom field ' . (string) ( $change['key'] ?? '' ) . ' of post ' . (int) ( $change['object_id'] ?? 0 );
	}

	/**
	 * Why a value was not kept, in words.
	 *
	 * @param array $change The record.
	 * @return string
	 */
	private static function skipped_note( array $change ): string {
		switch ( $change['skipped'] ) {
			case 'secret':
				return __( 'Not reversible here: it looks like it holds a secret, so its old value was not kept.', 'axle-agent-approvals' );
			case 'large':
				return __( 'Not reversible here: its old value was too large to keep.', 'axle-agent-approvals' );
			default:
				return __( 'Not reversible here: its old value holds an object, which is not kept.', 'axle-agent-approvals' );
		}
	}

	/**
	 * One setting, custom field or term list in the plan.
	 *
	 * @param array $first The earliest record in the session: what to go back to.
	 * @param array $latest The latest record: what the agent left.
	 * @return array
	 */
	private function data_item( array $first, array $latest ): array {
		$type    = (string) $first['action'];
		$post_id = (int) ( $first['object_id'] ?? 0 );
		$item    = array(
			'id'       => 'd' . substr( md5( (string) $first['ref'] ), 0, 12 ),
			'type'     => $type,
			'ref'      => (string) $first['ref'],
			'entry'    => $first,
			'label'    => '',
			'possible' => true,
			'denied'   => false,
			'edited'   => false,
			'note'     => '',
		);

		if ( 'option' === $type ) {
			/* translators: %s: option name. */
			$item['label'] = sprintf( __( 'Setting %s', 'axle-agent-approvals' ), (string) $first['name'] );
		} else {
			$post = get_post( $post_id );
			if ( ! $post ) {
				$item['possible'] = false;
				$item['note']     = __( 'The post no longer exists.', 'axle-agent-approvals' );
				/* translators: %d: post ID. */
				$item['label'] = sprintf( __( 'Post #%d', 'axle-agent-approvals' ), $post_id );

				return $item;
			}
			if ( ! self::may_data( $item ) ) {
				$item['possible'] = false;
				$item['denied']   = true;
				/* translators: %d: post ID. */
				$item['label'] = sprintf( __( 'Post #%d', 'axle-agent-approvals' ), $post_id );
				$item['note']  = __( 'You are not allowed to change this post, so it stays as it is.', 'axle-agent-approvals' );

				return $item;
			}
			$title         = get_the_title( $post );
			$item['label'] = 'meta' === $type
				/* translators: 1: custom field key, 2: post title. */
				? sprintf( __( 'Custom field %1$s of "%2$s"', 'axle-agent-approvals' ), (string) $first['key'], $title )
				/* translators: 1: taxonomy name, 2: post title. */
				: sprintf( __( 'Terms (%1$s) of "%2$s"', 'axle-agent-approvals' ), (string) $first['taxonomy'], $title );
		}

		if ( 'option' === $type && ! self::may_data( $item ) ) {
			$item['possible'] = false;
			$item['denied']   = true;
			$item['note']     = __( 'You are not allowed to change site settings, so it stays as it is.', 'axle-agent-approvals' );

			return $item;
		}

		if ( 'terms' === $type && ! taxonomy_exists( (string) $first['taxonomy'] ) ) {
			$item['possible'] = false;
			$item['note']     = __( 'The taxonomy no longer exists.', 'axle-agent-approvals' );

			return $item;
		}

		$existed      = ! empty( $first['existed'] );
		$item['note'] = $existed
			? __( 'Puts the value it had before the agent changed it back.', 'axle-agent-approvals' )
			: __( 'Removes what the agent added.', 'axle-agent-approvals' );
		if ( 'terms' === $type ) {
			$item['note'] = __( 'Puts the terms it had before the agent changed them back.', 'axle-agent-approvals' );
		}

		$after = $latest['after'] ?? null;
		if ( null !== $after && self::fingerprint_now( $first ) !== $after ) {
			$item['edited'] = true;
			$item['note']  .= ' ' . __( 'It was changed again after the agent, so it is left alone unless you tick it.', 'axle-agent-approvals' );
		}

		return $item;
	}

	/**
	 * The fingerprint of what a recorded value holds now.
	 *
	 * @param array $entry The record.
	 * @return string
	 */
	private static function fingerprint_now( array $entry ): string {
		return Changes::fingerprint( self::current_state( $entry ) );
	}

	/**
	 * What a recorded value holds now, in the shape the record keeps.
	 *
	 * @param array $entry The record.
	 * @return mixed
	 */
	private static function current_state( array $entry ) {
		switch ( $entry['action'] ) {
			case 'option':
				return get_option( (string) $entry['name'], null );
			case 'meta':
				return array_values( (array) get_post_meta( (int) $entry['object_id'], (string) $entry['key'], false ) );
			default:
				$ids = wp_get_object_terms( (int) $entry['object_id'], (string) $entry['taxonomy'], array( 'fields' => 'tt_ids' ) );
				$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
				sort( $ids );

				return $ids;
		}
	}

	/**
	 * Whether the signed-in person may put back a setting, custom field or term
	 * list. WP-CLI and cron have no signed-in person and are trusted.
	 *
	 * @param array $item Plan item.
	 * @return bool
	 */
	private static function may_data( array $item ): bool {
		if ( ! get_current_user_id() ) {
			return true;
		}

		if ( 'option' === $item['type'] ) {
			return current_user_can( 'manage_options' );
		}

		$post_id = (int) $item['entry']['object_id'];
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		if ( 'terms' === $item['type'] ) {
			$taxonomy = get_taxonomy( (string) $item['entry']['taxonomy'] );

			return $taxonomy && current_user_can( (string) $taxonomy->cap->assign_terms );
		}

		// Core marks a menu item's own fields protected and lets whoever edits menus write them.
		$post = get_post( $post_id );
		if ( $post && 'nav_menu_item' === ( get_object_vars( $post )['post_type'] ?? '' ) && 0 === strpos( (string) $item['entry']['key'], '_menu_item_' ) ) {
			return current_user_can( 'edit_theme_options' );
		}

		// A custom field is put back only if this person could edit that key themselves, so a protected key stays out of reach.
		return current_user_can( 'edit_post_meta', $post_id, (string) $item['entry']['key'] );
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
			$item['note'] = 'nav_menu_item' === $post->post_type
				? __( 'Puts the title, description and place in the menu back. Its link settings go back only if this plan lists them.', 'axle-agent-approvals' )
				: ( $item['revision_id']
				/* translators: %s: post status, such as publish. */
				? sprintf( __( 'Restores the title, content and excerpt from the revision saved before the agent changed it, with status "%s". Custom fields, categories, tags and the featured image go back only if this plan lists them. The slug and the menu order stay as they are.', 'axle-agent-approvals' ), $item['status'] )
				/* translators: %s: post status, such as publish. */
				: sprintf( __( 'Restores the title, content and excerpt saved before the agent changed it, with status "%s". Custom fields, categories, tags and the featured image go back only if this plan lists them.', 'axle-agent-approvals' ), $item['status'] ) );
		}

		return $item;
	}

	/**
	 * Carries out a plan.
	 *
	 * @param array  $plan    From plan().
	 * @param string $scope   What is rolled back, for the action: a session key or an identity.
	 * @param array  $also    IDs of posts, and IDs of settings and fields, that were changed after the agent and that the person chose to roll back anyway.
	 * @return array{restored: int, trashed: int, failed: int, skipped: int, denied: int, edited: int, values: int}
	 */
	public function run( array $plan, string $scope, array $also = array() ): array {
		$also   = array_map( 'strval', $also );
		$result = array(
			'restored' => 0,
			'trashed'  => 0,
			'failed'   => 0,
			'skipped'  => count( $plan['other'] ),
			'denied'   => 0,
			'edited'   => 0,
			'values'   => 0,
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
			if ( ! empty( $item['edited'] ) && ! in_array( (string) $item['post_id'], $also, true ) ) {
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

			if ( 'recreate' === $item['action'] ) {
				++$result[ self::recreate( $item ) ? 'restored' : 'failed' ];
				continue;
			}

			++$result[ $this->restore( $item ) ? 'restored' : 'failed' ];
		}

		$replaced = array();
		foreach ( (array) ( $plan['data'] ?? array() ) as $item ) {
			if ( ! empty( $item['denied'] ) || ( $item['possible'] && ! self::may_data( $item ) ) ) {
				++$result['denied'];
				continue;
			}
			if ( ! $item['possible'] ) {
				++$result['skipped'];
				continue;
			}
			if ( ! empty( $item['edited'] ) && ! in_array( (string) $item['id'], $also, true ) ) {
				++$result['edited'];
				continue;
			}

			// What it holds now is kept, so a second undo can put the agent's version back.
			$replaced[] = array(
				'entry' => $item['entry'],
				'state' => Changes::pack( self::current_state( $item['entry'] ) ),
			);
			if ( self::apply( $item['entry'], self::old_state( $item['entry'] ) ) ) {
				++$result['values'];
			} else {
				++$result['failed'];
			}
		}
		$this->keep_replaced( $scope, $replaced );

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
	 * The state a recorded value goes back to.
	 *
	 * @param array $entry The record.
	 * @return mixed
	 */
	private static function old_state( array $entry ) {
		$old = Changes::unpack( (string) ( $entry['old'] ?? '' ) );

		switch ( $entry['action'] ) {
			case 'option':
				return empty( $entry['existed'] ) ? null : $old['value'];
			case 'meta':
				return is_array( $old['value'] ) ? $old['value'] : array();
			default:
				return array_map( 'intval', (array) ( $entry['old'] ?? array() ) );
		}
	}

	/**
	 * Puts a setting, custom field or term list into a state.
	 *
	 * @param array $entry The record.
	 * @param mixed $state The state: from old_state() or current_state().
	 * @return bool
	 */
	private static function apply( array $entry, $state ): bool {
		switch ( $entry['action'] ) {
			case 'option':
				if ( null === $state ) {
					delete_option( (string) $entry['name'] );
				} else {
					update_option( (string) $entry['name'], $state );
				}

				return true;
			case 'meta':
				$post_id = (int) $entry['object_id'];
				delete_post_meta( $post_id, (string) $entry['key'] );
				foreach ( (array) $state as $value ) {
					add_post_meta( $post_id, (string) $entry['key'], wp_slash( $value ) );
				}

				return true;
			default:
				$ids = array();
				if ( $state ) {
					$found = get_terms(
						array(
							'taxonomy'         => (string) $entry['taxonomy'],
							'term_taxonomy_id' => array_map( 'intval', (array) $state ),
							'hide_empty'       => false,
							'fields'           => 'ids',
						)
					);
					$ids   = is_array( $found ) ? array_map( 'intval', $found ) : array();
				}

				return ! is_wp_error( wp_set_object_terms( (int) $entry['object_id'], $ids, (string) $entry['taxonomy'], false ) );
		}
	}

	/**
	 * Keeps what a rollback replaced, for the last few rollbacks, so it can be undone.
	 *
	 * @param string $scope    Session key or identity.
	 * @param array  $replaced Entries with the state they held before the rollback.
	 */
	private function keep_replaced( string $scope, array $replaced ): void {
		if ( ! $replaced ) {
			return;
		}

		$all = get_option( self::REDO_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		unset( $all[ $scope ] );
		$all[ $scope ] = array(
			'time'  => time(),
			'items' => array_slice( $replaced, 0, 200 ),
		);
		$all           = array_slice( $all, -5, null, true );
		update_option( self::REDO_OPTION, $all, false );
	}

	/**
	 * How many settings, custom fields and term lists a rollback of this session
	 * or identity replaced and can put back.
	 *
	 * @param string $scope Session key or identity.
	 * @return int
	 */
	public static function redo_count( string $scope ): int {
		$all = get_option( self::REDO_OPTION, array() );

		return is_array( $all ) && isset( $all[ $scope ]['items'] ) ? count( (array) $all[ $scope ]['items'] ) : 0;
	}

	/**
	 * Undoes a rollback of settings, custom fields and term lists: puts back
	 * what the agent had left. Posts are not part of this, their previous
	 * versions stay in the revisions.
	 *
	 * @param string $scope Session key or identity.
	 * @return array{restored: int, failed: int, denied: int}|\WP_Error
	 */
	public function redo( string $scope ) {
		$all = get_option( self::REDO_OPTION, array() );
		if ( ! is_array( $all ) || empty( $all[ $scope ]['items'] ) ) {
			return new \WP_Error( 'axle_agent_approvals_nothing_to_redo', __( 'There is nothing to put back for this session.', 'axle-agent-approvals' ), array( 'status' => 404 ) );
		}

		$result = array(
			'restored' => 0,
			'failed'   => 0,
			'denied'   => 0,
		);
		foreach ( (array) $all[ $scope ]['items'] as $kept ) {
			$entry = (array) $kept['entry'];
			$item  = array(
				'type'  => (string) $entry['action'],
				'entry' => $entry,
			);
			if ( ! self::may_data( $item ) ) {
				++$result['denied'];
				continue;
			}

			$state = Changes::unpack( (string) $kept['state'] );
			if ( $state['ok'] && self::apply( $entry, $state['value'] ) ) {
				++$result['restored'];
			} else {
				++$result['failed'];
			}
		}

		if ( ! $result['denied'] ) {
			unset( $all[ $scope ] );
			update_option( self::REDO_OPTION, $all, false );
		}

		/**
		 * Fires after a rollback of settings, custom fields and term lists was undone.
		 *
		 * @param string $scope  The session key, or the identity.
		 * @param array  $result restored, failed and denied counts.
		 */
		do_action( 'axle_agent_approvals_session_rollback_undone', $scope, $result );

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

		// Menu items are part of the menus, which are managed with the theme options.
		$post = 'recreate' === $action ? null : get_post( $post_id );
		if ( 'recreate' === $action || ( $post && 'nav_menu_item' === ( get_object_vars( $post )['post_type'] ?? '' ) ) ) {
			return current_user_can( 'edit_theme_options' );
		}

		return current_user_can( 'trash' === $action ? 'delete_post' : 'edit_post', $post_id );
	}

	/**
	 * Restores one post.
	 *
	 * With nobody signed in, as under WP-CLI without --user, WordPress filters
	 * what it saves. That would strip embeds and scripts out of the saved version
	 * being put back, so the filter is off while it is written.
	 *
	 * @param array $item Plan item.
	 * @return bool
	 */
	private function restore( array $item ): bool {
		if ( get_current_user_id() || false === has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
			return $this->write_post( $item );
		}

		kses_remove_filters();
		try {
			return $this->write_post( $item );
		} finally {
			kses_init_filters();
		}
	}

	/**
	 * Writes the saved version and status to one post.
	 *
	 * @param array $item Plan item.
	 * @return bool
	 */
	private function write_post( array $item ): bool {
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
