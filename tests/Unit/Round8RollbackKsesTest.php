<?php
/**
 * Tests that a rollback from WP-CLI, with nobody signed in, puts the saved content back whole.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Rollback;
use Brain\Monkey\Functions;

/**
 * Covers Rollback::run() under the content filter WordPress adds for a request with no user.
 */
final class Round8RollbackKsesTest extends AgentTestCase {

	/** @var string What the post holds after the last write. */
	private $content = '';

	public function test_embeds_survive_a_rollback_with_nobody_signed_in(): void {
		$this->user_id = 0;
		$saved         = '<p>Video</p><iframe src="https://example.com/v"></iframe>';

		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
		Functions\when( 'kses_remove_filters' )->alias(
			static function () {
				remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			static function () {
				add_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return (object) array(
					'ID'           => (int) $id,
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_content' => $this->content,
				);
			}
		);
		// As core does: what is saved goes through content_save_pre.
		Functions\when( 'wp_update_post' )->alias(
			function ( $post ) {
				$content       = stripslashes( $post['post_content'] );
				$this->content = has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ? strip_tags( $content, '<p>' ) : $content; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
				return $post['ID'];
			}
		);
		Functions\when( 'wp_slash' )->alias(
			static function ( $value ) {
				return is_array( $value ) ? array_map( 'addslashes', $value ) : addslashes( $value );
			}
		);

		$result = $this->rollback->run(
			array(
				'posts' => array(
					array(
						'post_id'     => 5,
						'action'      => 'restore',
						'revision_id' => 0,
						'status'      => 'publish',
						'fields'      => array( 'post_content' => $saved ),
						'possible'    => true,
					),
				),
				'other' => array(),
				'data'  => array(),
				'rows'  => array(),
			),
			'scope'
		);

		$this->assertSame( 1, $result['restored'] );
		$this->assertSame( $saved, $this->content );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'The filter is back afterwards.' );
	}
}
