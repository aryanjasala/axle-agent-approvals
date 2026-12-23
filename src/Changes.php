<?php
/**
 * Records what agent calls do to posts, so a session can be rolled back.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * While an agent call runs, every post it creates, updates, trashes or deletes
 * is recorded against the call.
 *
 * Before a post changes, its current state is saved as a revision (the revision
 * WordPress would compare against anyway) and that revision's ID is recorded,
 * with the status. Post types without revisions get a copy of the title,
 * content, excerpt and status instead.
 */
final class Changes implements Service {

	/**
	 * Request signals and frames.
	 *
	 * @var Context
	 */
	private Context $context;

	/**
	 * Sets up the recorder.
	 *
	 * @param Context $context Request signals and frames.
	 */
	public function __construct( Context $context ) {
		$this->context = $context;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'pre_post_update', array( $this, 'before_update' ), 1, 2 );
		add_action( 'wp_insert_post', array( $this, 'inserted' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'before_delete' ), 10, 2 );

		// Settings, custom fields and terms: the value before the call, and the value it left.
		add_filter( 'pre_update_option', array( $this, 'before_option' ), 1, 3 );
		add_action( 'add_option', array( $this, 'before_option_added' ), 1, 1 );
		add_action( 'delete_option', array( $this, 'before_option_deleted' ), 1, 1 );
		add_action( 'updated_option', array( $this, 'after_option' ), 10, 1 );
		add_action( 'added_option', array( $this, 'after_option' ), 10, 1 );
		add_action( 'deleted_option', array( $this, 'after_option' ), 10, 1 );
		add_filter( 'update_post_metadata', array( $this, 'before_meta' ), 1, 3 );
		add_filter( 'add_post_metadata', array( $this, 'before_meta' ), 1, 3 );
		add_filter( 'delete_post_metadata', array( $this, 'before_meta' ), 1, 3 );
		add_action( 'updated_post_meta', array( $this, 'after_meta' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'after_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'after_meta' ), 10, 3 );
		add_action( 'set_object_terms', array( $this, 'terms_set' ), 10, 6 );
	}

	/**
	 * Options whose changes are not recorded: housekeeping WordPress rewrites on
	 * its own, and the ones a restore could not carry out safely, such as the
	 * list of active plugins, which only changes through activation hooks.
	 *
	 * @return string[] Option names, or names ending in * for a prefix.
	 */
	public static function untracked_options(): array {
		/**
		 * Filters the options whose changes agent sessions do not record, so a
		 * rollback never touches them. A name ending in * is a prefix.
		 *
		 * This plugin's own options are never recorded, whatever this returns.
		 *
		 * @param string[] $options Default WordPress housekeeping options, the active plugins and the active theme.
		 */
		$options = (array) apply_filters( 'axle_agent_approvals_untracked_options', array( 'cron', 'rewrite_rules', 'recently_activated', 'active_plugins', 'active_sitewide_plugins', 'uninstall_plugins', 'template', 'stylesheet', 'current_theme', 'db_upgraded', 'fresh_site', 'auto_updater.lock', 'core_updater.lock', '_transient_*', '_site_transient_*', 'can_compress_scripts', 'widget_recent*' ) );

		return array_map( 'strval', $options );
	}

	/**
	 * Whether an option is left out of the record.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function option_untracked( string $name ): bool {
		if ( 0 === strpos( $name, 'axle_agent_approvals_' ) || 0 === strpos( $name, 'agent_governance_' ) ) {
			return true;
		}

		foreach ( self::untracked_options() as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ? 0 === strpos( $name, substr( $pattern, 0, -1 ) ) : $pattern === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Custom field keys whose changes are not recorded.
	 *
	 * @return string[] Meta keys, or keys ending in * for a prefix.
	 */
	public static function untracked_meta(): array {
		/**
		 * Filters the custom fields whose changes agent sessions do not record.
		 * A key ending in * is a prefix.
		 *
		 * @param string[] $keys Default the edit lock and the trash bookkeeping.
		 */
		$keys = (array) apply_filters( 'axle_agent_approvals_untracked_meta', array( '_edit_lock', '_edit_last', '_pingme', '_encloseme', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_wp_trash_meta_comments_status' ) );

		return array_map( 'strval', $keys );
	}

	/**
	 * The most bytes one recorded value may take, packed.
	 *
	 * @return int
	 */
	public static function value_limit(): int {
		/**
		 * Filters the most bytes of one setting, custom field or term list a
		 * session records to be able to restore it. Bigger ones are listed as not
		 * reversible here.
		 *
		 * @param int $bytes Default 16384. 512 to 1048576.
		 */
		return max( 512, min( 1048576, (int) apply_filters( 'axle_agent_approvals_change_value_limit', 16384 ) ) );
	}

	/**
	 * The most settings, custom fields and term lists one call records.
	 *
	 * @return int
	 */
	public static function data_limit(): int {
		/**
		 * Filters how many settings, custom fields and term lists one agent call
		 * records. A call that changes more keeps the first ones and lists a
		 * warning.
		 *
		 * @param int $count Default 100. 1 to 1000.
		 */
		return max( 1, min( 1000, (int) apply_filters( 'axle_agent_approvals_change_data_limit', 100 ) ) );
	}

	/**
	 * A value as text that survives JSON: serialized, then base64.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function pack( $value ): string {
		return base64_encode( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A value of this site, stored to put back; base64 keeps JSON valid.
	}

	/**
	 * The value pack() made. Objects are never rebuilt.
	 *
	 * @param string $packed Packed text.
	 * @return array{ok: bool, value: mixed}
	 */
	public static function unpack( string $packed ): array {
		$raw = base64_decode( $packed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Value stored by pack().
		if ( false === $raw || ! is_serialized( $raw ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- A value this plugin packed; objects are not allowed.
		$value = unserialize( $raw, array( 'allowed_classes' => false ) );

		return array(
			'ok'    => false !== $value || 'b:0;' === $raw,
			'value' => $value,
		);
	}

	/**
	 * A short fingerprint of a value, to tell later whether somebody changed it.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function fingerprint( $value ): string {
		return md5( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A fingerprint, never read back.
	}

	/**
	 * Why a value cannot be recorded, or an empty string when it can.
	 *
	 * @param string $name  Option name or meta key, for the secret check.
	 * @param mixed  $value Value.
	 * @return string secret, object or large.
	 */
	private static function unrecordable( string $name, $value ): string {
		$keys = Redactor::keys();
		if ( Redactor::matches( $name, $keys ) || Redactor::redact( $value, $keys ) !== $value ) {
			return 'secret';
		}
		if ( self::has_object( $value ) ) {
			return 'object';
		}

		return strlen( self::pack( $value ) ) > self::value_limit() ? 'large' : '';
	}

	/**
	 * Whether a value holds an object anywhere.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function has_object( $value ): bool {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_object( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether another change fits in this call's record.
	 *
	 * @return bool
	 */
	private function room(): bool {
		return $this->context->count_changes( array( 'option', 'meta', 'terms' ) ) < self::data_limit();
	}

	/**
	 * Records an option's value before an update.
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Old value.
	 * @return mixed The new value, untouched.
	 */
	public function before_option( $value, $option = '', $old_value = null ) {
		$name = (string) $option;
		$ref  = 'option:' . $name;
		if ( ! $this->context->has_frame() || '' === $name || self::option_untracked( $name ) || $this->context->has_change( $ref ) || ! $this->room() ) {
			return $value;
		}

		// update_option() on an option that does not exist yet adds it: an old value of false is then no value at all.
		$existed = ! ( false === $old_value && null === get_option( $name, null ) );
		$this->context->add_change( self::option_entry( $ref, $name, $existed, $old_value ) );

		return $value;
	}

	/**
	 * Records that an option did not exist before an add.
	 *
	 * @param string $option Option name.
	 */
	public function before_option_added( $option ): void {
		$name = (string) $option;
		$ref  = 'option:' . $name;
		if ( ! $this->context->has_frame() || '' === $name || self::option_untracked( $name ) || $this->context->has_change( $ref ) || ! $this->room() ) {
			return;
		}

		$this->context->add_change( self::option_entry( $ref, $name, false, null ) );
	}

	/**
	 * Records an option's value before it is deleted.
	 *
	 * @param string $option Option name.
	 */
	public function before_option_deleted( $option ): void {
		$name = (string) $option;
		$ref  = 'option:' . $name;
		if ( ! $this->context->has_frame() || '' === $name || self::option_untracked( $name ) || $this->context->has_change( $ref ) || ! $this->room() ) {
			return;
		}

		$this->context->add_change( self::option_entry( $ref, $name, true, get_option( $name ) ) );
	}

	/**
	 * Notes what an option holds once the call changed it.
	 *
	 * @param string $option Option name.
	 */
	public function after_option( $option ): void {
		$ref = 'option:' . (string) $option;
		if ( $this->context->has_frame() && $this->context->has_change( $ref ) ) {
			$this->context->set_change_field( $ref, 'after', self::fingerprint( get_option( (string) $option, null ) ) );
		}
	}

	/**
	 * The record of one option.
	 *
	 * @param string $ref     Reference.
	 * @param string $name    Option name.
	 * @param bool   $existed Whether it existed before.
	 * @param mixed  $old     Its value then.
	 * @return array
	 */
	private static function option_entry( string $ref, string $name, bool $existed, $old ): array {
		$entry = array(
			'action'  => 'option',
			'ref'     => $ref,
			'name'    => substr( $name, 0, 191 ),
			'existed' => $existed,
		);

		if ( $existed ) {
			$why = self::unrecordable( $name, $old );
			if ( '' !== $why ) {
				$entry['skipped'] = $why;
			} else {
				$entry['old'] = self::pack( $old );
			}
		}

		return $entry;
	}

	/**
	 * Records a post's custom field before it is added, updated or deleted.
	 *
	 * @param mixed  $check     The filter's value, returned untouched.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Key.
	 * @return mixed
	 */
	public function before_meta( $check, $object_id = 0, $meta_key = '' ) {
		$post_id = (int) $object_id;
		$key     = (string) $meta_key;
		$ref     = 'meta:' . $post_id . ':' . $key;
		if ( ! $this->context->has_frame() || $post_id < 1 || '' === $key || self::meta_untracked( $key ) || $this->context->has_change( $ref ) || ! $this->room() ) {
			return $check;
		}

		$type = get_post_type( $post_id );
		if ( ! $type || in_array( $type, self::untracked_types(), true ) ) {
			return $check;
		}

		$old   = get_post_meta( $post_id, $key, false );
		$entry = array(
			'action'    => 'meta',
			'ref'       => $ref,
			'object_id' => $post_id,
			'key'       => substr( $key, 0, 191 ),
			'existed'   => (bool) $old,
		);
		$why   = self::unrecordable( $key, $old );
		if ( '' !== $why ) {
			$entry['skipped'] = $why;
		} else {
			$entry['old'] = self::pack( array_values( (array) $old ) );
		}
		$this->context->add_change( $entry );

		return $check;
	}

	/**
	 * Whether a custom field is left out of the record.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function meta_untracked( string $key ): bool {
		foreach ( self::untracked_meta() as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ? 0 === strpos( $key, substr( $pattern, 0, -1 ) ) : $pattern === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Notes what a custom field holds once the call changed it.
	 *
	 * @param mixed $meta_id   Meta ID, or IDs.
	 * @param int   $object_id Post ID.
	 * @param mixed $meta_key  Key.
	 */
	public function after_meta( $meta_id, $object_id = 0, $meta_key = '' ): void {
		$ref = 'meta:' . (int) $object_id . ':' . (string) $meta_key;
		if ( $this->context->has_frame() && $this->context->has_change( $ref ) ) {
			$this->context->set_change_field( $ref, 'after', self::fingerprint( array_values( (array) get_post_meta( (int) $object_id, (string) $meta_key, false ) ) ) );
		}
	}

	/**
	 * Records the terms of a post before a call sets them, and what it left.
	 *
	 * @param int    $object_id Post ID.
	 * @param mixed  $terms     Terms passed, unused.
	 * @param array  $tt_ids    Term taxonomy IDs now set (only the added ones when appending).
	 * @param string $taxonomy  Taxonomy.
	 * @param bool   $append    Whether they were added to the existing ones.
	 * @param array  $old_tt_ids Term taxonomy IDs before.
	 */
	public function terms_set( $object_id, $terms = null, $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
		$post_id  = (int) $object_id;
		$taxonomy = (string) $taxonomy;
		$ref      = 'terms:' . $post_id . ':' . $taxonomy;
		if ( ! $this->context->has_frame() || $post_id < 1 || '' === $taxonomy ) {
			return;
		}

		$tt_ids = array_map( 'intval', (array) $tt_ids );
		if ( ! $this->context->has_change( $ref ) ) {
			$type = get_post_type( $post_id );
			if ( ! $type || in_array( $type, self::untracked_types(), true ) || ! $this->room() ) {
				return;
			}

			$old = array_map( 'intval', (array) $old_tt_ids );
			sort( $old );
			$this->context->add_change(
				array(
					'action'    => 'terms',
					'ref'       => $ref,
					'object_id' => $post_id,
					'taxonomy'  => substr( $taxonomy, 0, 32 ),
					'old'       => $old,
				)
			);
			$now = $old;
		} else {
			$now = (array) $this->context->change_field( $ref, 'now' );
		}

		$now = $append ? array_merge( $now, $tt_ids ) : $tt_ids;
		$now = array_values( array_unique( array_map( 'intval', $now ) ) );
		sort( $now );
		$this->context->set_change_field( $ref, 'now', $now );
		$this->context->set_change_field( $ref, 'after', self::fingerprint( $now ) );
	}

	/**
	 * Post types whose changes are not recorded.
	 *
	 * @return string[]
	 */
	public static function untracked_types(): array {
		/**
		 * Filters the post types whose changes agent sessions do not record.
		 *
		 * @param string[] $types Default revision, customize_changeset, oembed_cache and user_request.
		 */
		$types = (array) apply_filters( 'axle_agent_approvals_untracked_post_types', array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request' ) );

		return array_map( 'strval', $types );
	}

	/**
	 * Records a post's state before an agent call changes it.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    New data, unused.
	 */
	public function before_update( $post_id, $data = array() ): void {
		$post_id = (int) $post_id;
		if ( ! $this->context->has_frame() || $this->context->frame_has_post( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_type, self::untracked_types(), true ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		$this->context->add_change(
			array(
				'post_id'     => $post_id,
				'post_type'   => (string) $post->post_type,
				'title'       => (string) $post->post_title,
				'action'      => 'updated',
				'status'      => (string) $post->post_status,
				'revision_id' => $this->snapshot_revision( $post ),
				'fields'      => $this->snapshot_fields( $post ),
			)
		);
	}

	/**
	 * Records a post an agent call created.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @param bool     $update  Whether it was an update.
	 */
	public function inserted( $post_id, $post, $update ): void {
		if ( $update || ! $this->context->has_frame() ) {
			return;
		}
		if ( in_array( $post->post_type, self::untracked_types(), true ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		$this->context->add_change(
			array(
				'post_id'   => (int) $post_id,
				'post_type' => (string) $post->post_type,
				'title'     => (string) $post->post_title,
				'action'    => 'created',
			)
		);
	}

	/**
	 * Records a post an agent call deleted for good, which cannot be rolled back.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function before_delete( $post_id, $post = null ): void {
		if ( ! $this->context->has_frame() || ! is_object( $post ) || in_array( $post->post_type, self::untracked_types(), true ) ) {
			return;
		}

		$change = array(
			'post_id'   => (int) $post_id,
			'post_type' => (string) $post->post_type,
			'title'     => (string) $post->post_title,
			'action'    => 'deleted',
		);
		// A menu item is small and WordPress has no trash for it, so keep enough to create it again.
		if ( 'nav_menu_item' === $post->post_type ) {
			$change += self::snapshot_menu_item( $post );
		}
		$this->context->add_change( $change );
	}

	/**
	 * A menu item as it is: its post fields, custom fields and the menu it is in.
	 *
	 * @param \WP_Post $post The menu item.
	 * @return array menu_item (packed), or skipped with the reason it was not kept.
	 */
	private static function snapshot_menu_item( $post ): array {
		$meta = array();
		foreach ( array_keys( (array) get_post_meta( $post->ID ) ) as $key ) {
			if ( ! self::meta_untracked( (string) $key ) ) {
				$meta[ (string) $key ] = array_values( (array) get_post_meta( $post->ID, (string) $key, false ) );
			}
		}

		$menus    = wp_get_object_terms( $post->ID, 'nav_menu', array( 'fields' => 'tt_ids' ) );
		$snapshot = array(
			'post'  => array_intersect_key( get_object_vars( $post ), array_flip( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_author', 'post_date', 'post_date_gmt', 'post_parent', 'menu_order' ) ) ),
			'meta'  => $meta,
			'menus' => is_array( $menus ) ? array_map( 'intval', $menus ) : array(),
		);

		$why = self::unrecordable( 'menu_item', $snapshot );

		return '' !== $why ? array( 'skipped' => $why ) : array( 'menu_item' => self::pack( $snapshot ) );
	}

	/**
	 * Saves the post's current state as a revision and returns its ID.
	 *
	 * @param \WP_Post $post Post.
	 * @return int Revision ID, 0 when the post type has no revisions.
	 */
	private function snapshot_revision( $post ): int {
		if ( ! post_type_supports( $post->post_type, 'revisions' ) || ! wp_revisions_enabled( $post ) ) {
			return 0;
		}

		$saved = wp_save_post_revision( $post->ID );
		if ( $saved && ! is_wp_error( $saved ) ) {
			return (int) $saved;
		}

		// Nothing changed since the last revision, so that one is the current state.
		$latest = wp_get_post_revisions(
			$post->ID,
			array(
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		return $latest ? (int) reset( $latest ) : 0;
	}

	/**
	 * A copy of the main fields, for post types without revisions.
	 *
	 * @param \WP_Post $post Post.
	 * @return array|null
	 */
	private function snapshot_fields( $post ): ?array {
		if ( post_type_supports( $post->post_type, 'revisions' ) && wp_revisions_enabled( $post ) ) {
			return null;
		}

		$fields = array(
			'post_title'   => (string) $post->post_title,
			'post_content' => (string) $post->post_content,
			'post_excerpt' => (string) $post->post_excerpt,
		);
		if ( 'nav_menu_item' === $post->post_type ) {
			// Where the item sits in its menu.
			$fields['menu_order']  = (int) $post->menu_order;
			$fields['post_parent'] = (int) $post->post_parent;
		}

		return strlen( (string) wp_json_encode( $fields ) ) <= Settings::payload_limit( 'input' ) * 4 ? $fields : null;
	}
}
