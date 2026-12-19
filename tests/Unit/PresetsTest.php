<?php
/**
 * Tests for the presets that scope an application password.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Presets;
use AryanX\Axle\AgentApprovals\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Presets.
 */
final class PresetsTest extends AgentTestCase {

	/**
	 * The presets service.
	 *
	 * @var Presets
	 */
	private Presets $presets;

	protected function setUp(): void {
		parent::setUp();
		$this->presets = new Presets( $this->settings );
	}

	public function test_it_hooks_the_profile_field_the_rest_request_and_the_revoke(): void {
		$this->presets->register();

		$this->assertNotFalse( has_action( 'wp_create_application_password_form', array( $this->presets, 'render_field' ) ) );
		$this->assertNotFalse( has_action( 'rest_after_insert_application_password', array( $this->presets, 'after_insert' ) ) );
		$this->assertNotFalse( has_action( 'wp_delete_application_password', array( $this->presets, 'after_delete' ) ) );
	}

	public function test_the_default_presets_only_deny_or_hold(): void {
		$presets = Presets::all();

		$this->assertSame( array( 'reader', 'drafts', 'shop' ), array_keys( $presets ) );
		foreach ( $presets as $preset ) {
			foreach ( $preset['rules'] as $rule ) {
				$this->assertContains( $rule['action'], array( Settings::DENY, Settings::REQUIRE_APPROVAL ) );
			}
		}
	}

	public function test_a_filtered_preset_cannot_allow_anything(): void {
		Filters\expectApplied( 'axle_agent_approvals_credential_presets' )->once()->andReturn(
			array(
				'Mine'  => array(
					'label' => 'Mine',
					'rules' => array(
						array(
							'pattern' => 'GET *',
							'action'  => 'allow',
						),
						array(
							'pattern' => 'DELETE *',
							'action'  => 'deny',
						),
					),
				),
				'empty' => array(
					'label' => 'Only allows',
					'rules' => array(
						array(
							'pattern' => '*',
							'action'  => 'allow',
						),
					),
				),
				'bad'   => 'not an array',
			)
		);

		$presets = Presets::all();

		$this->assertSame( array( 'mine' ), array_keys( $presets ) );
		$this->assertCount( 1, $presets['mine']['rules'] );
		$this->assertSame( 'deny', $presets['mine']['rules'][0]['action'] );
	}

	public function test_applying_a_preset_saves_rules_for_that_password_only(): void {
		Actions\expectDone( 'axle_agent_approvals_preset_applied' )->once()->with( 'aaaa-1111', 'reader', Mockery::type( 'array' ) );

		$saved = $this->presets->apply( 'aaaa-1111', 'reader' );

		$this->assertCount( 1, $saved );
		$rules = $this->settings->rules();
		$this->assertSame( 'agent', $rules[0]['scope'] );
		$this->assertSame( 'aaaa-1111', $rules[0]['subject'] );
		$this->assertSame( 'POST|PUT|PATCH|DELETE *', $rules[0]['pattern'] );
		$this->assertSame( Settings::DENY, $rules[0]['action'] );
	}

	public function test_a_preset_denies_what_it_says_and_leaves_the_rest_to_the_policy(): void {
		$this->presets->apply( 'aaaa-1111', 'reader' );
		$rules    = $this->settings->rules();
		$identity = array(
			'key'     => 'app:aaaa-1111',
			'user_id' => 2,
		);

		$write = array(
			'source' => 'rest',
			'target' => '/wp/v2/posts',
			'method' => 'POST',
			'kind'   => 'write',
		);
		$read  = array(
			'source' => 'rest',
			'target' => '/wp/v2/posts',
			'method' => 'GET',
			'kind'   => 'readonly',
		);

		$this->assertSame( Settings::DENY, \AryanX\Axle\AgentApprovals\Policy::first_match( $write, $identity, $rules )['action'] );
		$this->assertNull( \AryanX\Axle\AgentApprovals\Policy::first_match( $read, $identity, $rules ) );
		$this->assertNull( \AryanX\Axle\AgentApprovals\Policy::first_match( $write, array( 'key' => 'app:other', 'user_id' => 2 ), $rules ), 'Another password is not touched.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_an_unknown_preset_is_an_error_and_saves_nothing(): void {
		$result = $this->presets->apply( 'aaaa-1111', 'nope' );

		$this->assertSame( 'axle_agent_approvals_unknown_preset', $result->get_error_code() );
		$this->assertSame( array(), $this->settings->rules() );
	}

	public function test_revoking_a_password_removes_its_rules_and_only_its_rules(): void {
		$this->presets->apply( 'aaaa-1111', 'drafts' );
		$this->presets->apply( 'bbbb-2222', 'reader' );
		$this->settings->add_rule(
			array(
				'scope'   => 'default',
				'pattern' => 'DELETE *',
				'action'  => 'require_approval',
			)
		);
		Actions\expectDone( 'axle_agent_approvals_preset_forgotten' )->once()->with( 'aaaa-1111', 5 );

		$this->presets->after_delete( 2, array( 'uuid' => 'aaaa-1111' ) );

		$left = $this->settings->rules();
		$this->assertCount( 2, $left );
		$this->assertSame( array( 'bbbb-2222', '' ), array_column( $left, 'subject' ) );
	}

	public function test_the_choice_is_applied_when_a_password_is_created_and_not_when_it_is_updated(): void {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->with( Presets::PARAM )->andReturn( 'reader' );

		$this->presets->after_insert( array( 'uuid' => 'aaaa-1111' ), $request, false );
		$this->assertSame( array(), $this->settings->rules() );

		$this->presets->after_insert( array( 'uuid' => 'aaaa-1111' ), $request, true );
		$this->assertCount( 1, $this->settings->rules() );
	}

	public function test_no_choice_adds_no_rules(): void {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->with( Presets::PARAM )->andReturn( null );

		$this->presets->after_insert( array( 'uuid' => 'aaaa-1111' ), $request, true );

		$this->assertSame( array(), $this->settings->rules() );
	}

	public function test_the_field_lists_the_presets(): void {
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();

		ob_start();
		$this->presets->render_field();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="axle_agent_approvals_preset"', $html );
		$this->assertStringContainsString( '<option value="reader">', $html );
		$this->assertStringContainsString( '<option value="">', $html );
	}
}
