<?php
/**
 * Tests for the ability that tells an agent what was decided.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Abilities;

/**
 * Only the agent that made a request reads its decision.
 */
final class Round8DecisionAbilityTest extends AgentTestCase {

	/**
	 * The ability service, with a caller that is user 2 on the Helper application password.
	 *
	 * @return Abilities
	 */
	private function abilities(): Abilities {
		$this->user_id = 2;
		$this->as_app_password();

		return new Abilities( $this->requests, $this->classifier );
	}

	/**
	 * A decided row.
	 *
	 * @param array $overrides Columns.
	 * @return array
	 */
	private function decided( array $overrides = array() ): array {
		return $this->request_row(
			array_merge(
				array(
					'identity' => $this->classifier->current()['key'],
					'user_id'  => 2,
					'status'   => 'executed',
					'reason'   => 'Approved without: Excerpt.',
					'dry_run'  => '{"left_out":["excerpt"],"supported":true,"summary":"x"}',
				),
				$overrides
			)
		);
	}

	public function test_the_agent_reads_the_reason_and_the_left_out_fields(): void {
		$abilities                        = $this->abilities();
		$this->wpdb->returns['get_row'][] = $this->decided();

		$this->assertSame(
			array(
				'request_id' => 7,
				'status'     => 'executed',
				'reason'     => 'Approved without: Excerpt.',
				'left_out'   => array( 'excerpt' ),
			),
			$abilities->decision( array( 'request_id' => 7 ) )
		);
	}

	public function test_another_agents_request_is_not_readable(): void {
		$abilities                        = $this->abilities();
		$this->wpdb->returns['get_row'][] = $this->decided( array( 'identity' => 'app:someone-else' ) );
		$this->wpdb->returns['get_row'][] = $this->decided( array( 'user_id' => 3 ) );

		$this->assertFalse( $abilities->can_read( array( 'request_id' => 7 ) ) );
		$this->assertSame( 'axle_agent_approvals_not_found', $abilities->decision( array( 'request_id' => 7 ) )->get_error_code() );
	}

	public function test_a_person_who_is_no_agent_gets_nothing(): void {
		$abilities = new Abilities( $this->requests, $this->classifier );

		$this->assertFalse( $abilities->can_read( array( 'request_id' => 7 ) ) );
	}
}
