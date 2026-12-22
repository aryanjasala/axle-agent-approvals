<?php
/**
 * Tests for abilities that do not say whether they read or change data.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Settings;

/**
 * Tests for abilities that do not say whether they read or change data.
 */
final class UnlabelledAbilityTest extends AgentTestCase {

	private function agent(): array {
		return array(
			'key'     => 'app:aaaa-1111',
			'user_id' => 2,
		);
	}

	public function test_an_unlabelled_ability_is_held_by_default(): void {
		$call     = array(
			'source' => 'ability',
			'target' => 'shop/delete-everything',
			'method' => '',
			'kind'   => 'unknown',
			'input'  => array(),
		);
		$decision = $this->policy->decide( $call, $this->agent() + array( 'label' => 'Helper', 'via' => 'app-password', 'session' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( Settings::REQUIRE_APPROVAL, $decision['action'] );
		$this->assertSame( 'default', $decision['reason'] );
	}
}
