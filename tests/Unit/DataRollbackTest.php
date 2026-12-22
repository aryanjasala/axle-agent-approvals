<?php
/**
 * Tests for recording and rolling back settings, custom fields and term lists.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Changes;
use AryanX\Axle\AgentApprovals\Rollback;
use Brain\Monkey\Functions;

/**
 * Covers the recording of non-post changes and their rollback.
 */
final class DataRollbackTest extends AgentTestCase {

	/** @var array<string, mixed> Options the "site" holds. */
	private $site = array();

	/** @var array<int, array<string, array>> Custom fields. */
	private $meta = array();

	/** @var Changes */
	private Changes $changes;

	protected function setUp(): void {
		parent::setUp();

		$this->site    = array( 'blogdescription' => 'Old tagline' );
		$this->meta    = array( 5 => array( '_seo_description' => array( 'Old description' ) ) );
		$this->changes = new Changes( $this->context );

		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				return (object) array(
					'ID'         => (int) $id,
					'post_title' => 'A page',
				);
			}
		);
		Functions\when( 'get_the_title' )->justReturn( 'A page' );
		Functions\when( 'wp_slash' )->returnArg( 1 );
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->site ) ? $this->site[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->site[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->site[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key ) {
				return $this->meta[ (int) $id ][ $key ] ?? array();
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
		$this->caps['manage_options'] = true;
		$this->caps['edit_post']      = true;
		$this->user_id                = 0;
	}

	/**
	 * Runs a call that changes an option and a custom field, and returns what it recorded.
	 *
	 * @return array[]
	 */
	private function agent_call(): array {
		$this->context->push_frame( array( 'call' => array() ) );

		$this->changes->before_option( 'New tagline', 'blogdescription', $this->site['blogdescription'] );
		$this->site['blogdescription'] = 'New tagline';
		$this->changes->after_option( 'blogdescription' );

		$this->changes->before_meta( null, 5, '_seo_description' );
		$this->meta[5]['_seo_description'] = array( 'New description' );
		$this->changes->after_meta( 1, 5, '_seo_description' );

		return $this->context->pop_frame( 1 )['changes'];
	}

	/**
	 * A log row for the changes.
	 *
	 * @param array[] $changes Changes.
	 * @return array
	 */
	private function row( array $changes ): array {
		return $this->log_row(
			array(
				'id'      => 3,
				'changes' => (string) wp_json_encode( $changes ),
			)
		);
	}

	public function test_it_hooks_settings_fields_and_terms(): void {
		$this->changes->register();

		$this->assertSame( 1, has_filter( 'pre_update_option', array( $this->changes, 'before_option' ) ) );
		$this->assertSame( 1, has_filter( 'update_post_metadata', array( $this->changes, 'before_meta' ) ) );
		$this->assertSame( 10, has_action( 'set_object_terms', array( $this->changes, 'terms_set' ) ) );
	}

	public function test_a_setting_and_a_custom_field_are_recorded_once_with_their_old_values(): void {
		$recorded = $this->agent_call();

		$this->assertSame( array( 'option', 'meta' ), array_column( $recorded, 'action' ) );
		$this->assertSame( 'Old tagline', Changes::unpack( $recorded[0]['old'] )['value'] );
		$this->assertSame( array( 'Old description' ), Changes::unpack( $recorded[1]['old'] )['value'] );
		$this->assertNotEmpty( $recorded[0]['after'] );
		$this->assertNotEmpty( $recorded[1]['after'] );
	}

	public function test_nothing_is_recorded_outside_an_agent_call(): void {
		$this->changes->before_option( 'x', 'blogdescription', 'Old tagline' );
		$this->changes->before_meta( null, 5, '_seo_description' );

		$this->assertFalse( $this->context->has_frame() );
	}

	public function test_secrets_housekeeping_and_this_plugins_own_options_are_not_recorded(): void {
		$this->context->push_frame( array( 'call' => array() ) );

		$this->changes->before_option( 'v', 'axle_agent_approvals_settings', array() );
		$this->changes->before_option( 'v', 'cron', array() );
		$this->changes->before_option( 'v', 'active_plugins', array() );
		$this->changes->before_option( 'v', 'shop_stripe_secret', 'sk_live_abcdefghijklmnop' );
		$this->changes->before_meta( null, 5, '_edit_lock' );

		$recorded = $this->context->pop_frame( 1 )['changes'];
		$this->assertCount( 1, $recorded );
		$this->assertSame( 'secret', $recorded[0]['skipped'] );
		$this->assertArrayNotHasKey( 'old', $recorded[0], 'The secret is not kept.' );
	}

	public function test_a_value_that_is_too_large_is_listed_not_kept(): void {
		$this->context->push_frame( array( 'call' => array() ) );

		$this->changes->before_option( 'v', 'big_option', str_repeat( 'a', 40000 ) );

		$recorded = $this->context->pop_frame( 1 )['changes'];
		$this->assertSame( 'large', $recorded[0]['skipped'] );
	}

	public function test_one_call_records_a_limited_number_of_values(): void {
		\Brain\Monkey\Filters\expectApplied( 'axle_agent_approvals_change_data_limit' )->andReturn( 2 );
		$this->context->push_frame( array( 'call' => array() ) );

		foreach ( array( 'a_one', 'a_two', 'a_three' ) as $name ) {
			$this->changes->before_option( 'v', $name, 'old' );
		}

		$this->assertCount( 2, $this->context->pop_frame( 1 )['changes'] );
	}

	public function test_the_plan_lists_the_values_and_the_run_puts_them_back(): void {
		$rows = array( $this->row( $this->agent_call() ) );

		$plan = $this->rollback->plan( $rows );

		$this->assertCount( 2, $plan['data'] );
		$this->assertSame( array(), $plan['posts'] );
		$this->assertStringContainsString( 'blogdescription', $plan['data'][0]['label'] );
		$this->assertStringContainsString( 'A page', $plan['data'][1]['label'] );
		$this->assertFalse( $plan['data'][0]['edited'] );

		$result = $this->rollback->run( $plan, 's1' );

		$this->assertSame( 2, $result['values'] );
		$this->assertSame( 'Old tagline', $this->site['blogdescription'] );
		$this->assertSame( array( 'Old description' ), $this->meta[5]['_seo_description'] );
		$this->assertStringContainsString( 'SET rolled_back', $this->wpdb->queries[0] );
	}

	public function test_a_value_changed_again_after_the_agent_is_left_alone_unless_ticked(): void {
		$rows                          = array( $this->row( $this->agent_call() ) );
		$this->site['blogdescription'] = 'A person wrote this';

		$plan = $this->rollback->plan( $rows );

		$this->assertTrue( $plan['data'][0]['edited'] );
		$this->assertFalse( $plan['data'][1]['edited'] );

		$result = $this->rollback->run( $plan, 's1' );
		$this->assertSame( 1, $result['edited'] );
		$this->assertSame( 1, $result['values'] );
		$this->assertSame( 'A person wrote this', $this->site['blogdescription'] );
		$this->assertSame( array(), $this->wpdb->queries, 'The session stays open.' );

		$result = $this->rollback->run( $plan, 's1', array( $plan['data'][0]['id'] ) );
		$this->assertSame( 'Old tagline', $this->site['blogdescription'] );
		$this->assertSame( 0, $result['edited'] );
	}

	public function test_an_option_the_agent_added_is_removed(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		$this->changes->before_option_added( 'brand_new' );
		$this->site['brand_new'] = 'x';
		$this->changes->after_option( 'brand_new' );
		$rows = array( $this->row( $this->context->pop_frame( 1 )['changes'] ) );

		$plan = $this->rollback->plan( $rows );
		$this->rollback->run( $plan, 's1' );

		$this->assertArrayNotHasKey( 'brand_new', $this->site );
	}

	public function test_an_option_created_by_update_option_is_removed_not_set_to_false(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		// update_option() on a missing option passes false as the old value, then adds it.
		$this->changes->before_option( 'x', 'brand_new', false );
		$this->site['brand_new'] = 'x';
		$this->changes->after_option( 'brand_new' );
		$rows = array( $this->row( $this->context->pop_frame( 1 )['changes'] ) );

		$plan = $this->rollback->plan( $rows );
		$this->rollback->run( $plan, 's1' );

		$this->assertArrayNotHasKey( 'brand_new', $this->site );
	}

	public function test_a_person_who_may_not_edit_the_post_does_not_learn_its_title_or_roll_it_back(): void {
		$rows            = array( $this->row( $this->agent_call() ) );
		$this->user_id   = 2;
		$this->caps      = array(
			'axle_agent_approvals_approve' => true,
			'manage_options'               => true,
		);

		$plan = $this->rollback->plan( $rows );

		$this->assertTrue( $plan['data'][1]['denied'] );
		$this->assertStringNotContainsString( 'A page', $plan['data'][1]['label'] );
		$result = $this->rollback->run( $plan, 's1' );
		$this->assertSame( 1, $result['denied'] );
		$this->assertSame( array( 'New description' ), $this->meta[5]['_seo_description'] );
	}

	public function test_a_person_without_manage_options_cannot_roll_back_a_setting(): void {
		$rows          = array( $this->row( $this->agent_call() ) );
		$this->user_id = 2;
		$this->caps    = array(
			'axle_agent_approvals_approve' => true,
			'edit_post'                    => true,
			'edit_post_meta'               => true,
		);

		$plan   = $this->rollback->plan( $rows );
		$result = $this->rollback->run( $plan, 's1' );

		$this->assertTrue( $plan['data'][0]['denied'] );
		$this->assertSame( 'New tagline', $this->site['blogdescription'] );
		$this->assertSame( 1, $result['denied'] );
		$this->assertSame( 1, $result['values'] );
	}

	public function test_a_second_undo_puts_the_agents_version_back(): void {
		$rows = array( $this->row( $this->agent_call() ) );
		$plan = $this->rollback->plan( $rows );
		$this->rollback->run( $plan, 's1' );
		$this->assertSame( 2, Rollback::redo_count( 's1' ) );

		$result = $this->rollback->redo( 's1' );

		$this->assertSame( 2, $result['restored'] );
		$this->assertSame( 'New tagline', $this->site['blogdescription'] );
		$this->assertSame( array( 'New description' ), $this->meta[5]['_seo_description'] );
		$this->assertSame( 0, Rollback::redo_count( 's1' ), 'It can only be put back once.' );
		$this->assertInstanceOf( \WP_Error::class, $this->rollback->redo( 's1' ) );
	}

	public function test_values_that_could_not_be_kept_are_listed_as_not_reversible(): void {
		$this->context->push_frame( array( 'call' => array() ) );
		$this->changes->before_option( 'v', 'shop_api_key', 'abc' );
		$rows = array( $this->row( $this->context->pop_frame( 1 )['changes'] ) );

		$plan = $this->rollback->plan( $rows );

		$this->assertSame( array(), $plan['data'] );
		$this->assertStringContainsString( 'secret', $plan['other'][0]['note'] );
		$this->assertSame( 'option shop_api_key', $plan['other'][0]['target'] );
	}

	public function test_terms_are_recorded_from_the_old_list_and_the_final_one(): void {
		$this->context->push_frame( array( 'call' => array() ) );

		$this->changes->terms_set( 5, array( 'b' ), array( 12 ), 'category', false, array( 3, 1 ) );
		$this->changes->terms_set( 5, array( 'c' ), array( 14 ), 'category', true, array( 12 ) );

		$recorded = $this->context->pop_frame( 1 )['changes'];
		$this->assertCount( 1, $recorded );
		$this->assertSame( array( 1, 3 ), $recorded[0]['old'] );
		$this->assertSame( array( 12, 14 ), $recorded[0]['now'] );
		$this->assertSame( Changes::fingerprint( array( 12, 14 ) ), $recorded[0]['after'] );
	}

	public function test_pack_keeps_types_and_never_rebuilds_objects(): void {
		$value = array( 'a' => 1, 'b' => array( true, null, 'x' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( $value, Changes::unpack( Changes::pack( $value ) )['value'] );
		$this->assertFalse( Changes::unpack( '!!not base64!!' )['ok'] );
		$this->assertTrue( Changes::unpack( Changes::pack( false ) )['ok'] );

		$object = Changes::unpack( Changes::pack( new \ArrayObject( array( 1 ) ) ) )['value'];
		$this->assertNotInstanceOf( \ArrayObject::class, $object );
	}

	public function test_a_person_who_may_not_edit_that_custom_field_cannot_put_it_back(): void {
		$rows          = array( $this->row( $this->agent_call() ) );
		$this->user_id = 2;
		$this->caps    = array(
			'axle_agent_approvals_approve' => true,
			'manage_options'               => true,
			'edit_post'                    => true,
		);

		$plan   = $this->rollback->plan( $rows );
		$result = $this->rollback->run( $plan, 's1' );

		$this->assertSame( array( 'New description' ), $this->meta[5]['_seo_description'] );
		$this->assertSame( 1, $result['denied'] );
	}
}
