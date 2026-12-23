<?php
/**
 * Tests for rolling back menu item changes.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Changes;
use AryanX\Axle\AgentApprovals\Rollback;
use Brain\Monkey\Functions;

/**
 * Menu items a session changed, added or deleted.
 */
final class Round8MenuRollbackTest extends AgentTestCase {

	/** @var array<int, object> */
	private $posts = array();

	/** @var array<int, array<string, array>> */
	private $meta = array();

	/** @var array<int, int[]> Menus of each item. */
	private $menus = array();

	/** @var Changes */
	private Changes $changes;

	protected function setUp(): void {
		parent::setUp();

		$this->posts   = array(
			9 => $this->item_post( 9, 'About', 2 ),
		);
		$this->meta    = array(
			9 => array(
				'_menu_item_type' => array( 'custom' ),
				'_menu_item_url'  => array( 'https://example.com/about' ),
			),
		);
		$this->menus   = array( 9 => array( 31 ) );
		$this->changes = new Changes( $this->context );

		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return $this->posts[ (int) $id ] ?? null;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( $id ) {
				return isset( $this->posts[ (int) $id ] ) ? $this->posts[ (int) $id ]->post_type : false;
			}
		);
		Functions\when( 'get_the_title' )->alias(
			static function ( $post ) {
				return $post->post_title;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key = '' ) {
				return '' === $key ? ( $this->meta[ (int) $id ] ?? array() ) : ( $this->meta[ (int) $id ][ $key ] ?? array() );
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ (int) $id ][ $key ] );
				return true;
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ][] = $value;
				return true;
			}
		);
		Functions\when( 'wp_get_object_terms' )->alias(
			function ( $id ) {
				return $this->menus[ (int) $id ] ?? array();
			}
		);
		Functions\when( 'get_terms' )->justReturn( array( 30 ) );
		Functions\when( 'wp_set_object_terms' )->alias(
			function ( $id, $ids ) {
				$this->menus[ (int) $id ] = $ids;
				return $ids;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $data ) {
				$id                 = $data['import_id'];
				$this->posts[ $id ] = (object) ( array( 'ID' => $id ) + $data );
				return $id;
			}
		);
		Functions\when( 'wp_slash' )->returnArg( 1 );
		Functions\when( 'post_type_supports' )->justReturn( false );
		Functions\when( 'wp_revisions_enabled' )->justReturn( false );
		$this->user_id = 0;
	}

	private function item_post( int $id, string $title, int $order ): object {
		return (object) array(
			'ID'            => $id,
			'post_type'     => 'nav_menu_item',
			'post_title'    => $title,
			'post_content'  => '',
			'post_excerpt'  => '',
			'post_status'   => 'publish',
			'post_author'   => 1,
			'post_date'     => '2026-12-01 10:00:00',
			'post_date_gmt' => '2026-12-01 10:00:00',
			'post_parent'   => 0,
			'menu_order'    => $order,
		);
	}

	/**
	 * A log row holding what the open frame recorded.
	 *
	 * @return array
	 */
	private function row(): array {
		return array(
			'id'          => 1,
			'created'     => '2026-12-20 10:00:00',
			'kind'        => 'destructive',
			'decision'    => 'allowed',
			'result'      => 'ok',
			'target'      => '/wp/v2/menu-items/9',
			'method'      => 'DELETE',
			'rolled_back' => 0,
			'changes'     => (string) wp_json_encode( $this->context->pop_frame( 1 )['changes'] ),
		);
	}

	public function test_an_update_keeps_the_place_in_the_menu(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		$this->changes->before_update( 9 );

		$fields = $this->context->pop_frame( 1 )['changes'][0]['fields'];

		$this->assertSame( 2, $fields['menu_order'] );
		$this->assertSame( 0, $fields['post_parent'] );
	}

	public function test_a_deleted_item_is_created_again_with_its_fields_and_menu(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		// An earlier change in the same session, then the delete and the meta core removes with it.
		$this->changes->before_meta( null, 9, '_menu_item_url' );
		$this->meta[9]['_menu_item_url'] = array( 'https://evil.example' );
		$this->changes->before_delete( 9, $this->posts[9] );
		$this->changes->before_meta( null, 9, '_menu_item_type' );
		unset( $this->posts[9], $this->meta[9], $this->menus[9] );

		$rollback = new Rollback( $this->log );
		$plan     = $rollback->plan( array( $this->row() ) );

		$this->assertSame( 'recreate', $plan['posts'][0]['action'] );
		$this->assertTrue( $plan['posts'][0]['possible'] );
		$this->assertSame( array(), $plan['data'], 'The fields come back with the item.' );
		$this->assertSame( array(), $plan['other'] );

		$result = $rollback->run( $plan, 'session' );

		$this->assertSame( 1, $result['restored'] );
		$this->assertSame( 'About', $this->posts[9]->post_title );
		$this->assertSame( 2, $this->posts[9]->menu_order );
		$this->assertSame( array( 'https://example.com/about' ), $this->meta[9]['_menu_item_url'] );
		$this->assertSame( array( 'custom' ), $this->meta[9]['_menu_item_type'] );
		$this->assertSame( array( 30 ), $this->menus[9] );
	}

	public function test_an_item_whose_menu_is_gone_is_not_created(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		$this->changes->before_delete( 9, $this->posts[9] );
		unset( $this->posts[9] );
		Functions\when( 'get_terms' )->justReturn( array() );

		$plan = ( new Rollback( $this->log ) )->plan( array( $this->row() ) );

		$this->assertFalse( $plan['posts'][0]['possible'] );
	}

	public function test_menu_fields_follow_the_right_to_edit_menus(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		$this->changes->before_meta( null, 9, '_menu_item_url' );
		$this->meta[9]['_menu_item_url'] = array( 'https://evil.example' );
		$this->changes->after_meta( 1, 9, '_menu_item_url' );
		$row = $this->row();

		$this->user_id                    = 1;
		$this->caps['edit_post']          = true;
		$this->caps['edit_theme_options'] = true;
		// As core answers for a protected key with no auth callback.
		$this->caps['edit_post_meta'] = false;

		$plan = ( new Rollback( $this->log ) )->plan( array( $row ) );

		$this->assertFalse( $plan['data'][0]['denied'] );
	}
}
