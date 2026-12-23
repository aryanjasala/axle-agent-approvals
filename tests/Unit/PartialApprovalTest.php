<?php
/**
 * Tests for approving part of a request.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Approvals;
use AryanX\Axle\AgentApprovals\Requests;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Covers approving some fields of a held request.
 */
final class PartialApprovalTest extends AgentTestCase {

	/**
	 * A held ability call whose preview names the input key of each row.
	 *
	 * @param array $overrides Columns.
	 * @return array
	 */
	private function held( array $overrides = array() ): array {
		return $this->request_row(
			array_merge(
				array(
					'input'   => '{"id":5,"title":"New title","excerpt":"New excerpt","status":"publish"}',
					'dry_run' => (string) wp_json_encode(
						array(
							'supported' => true,
							'summary'   => 'Changes 3 fields.',
							'changes'   => array(
								array(
									'field'  => 'Title',
									'before' => 'Old',
									'after'  => 'New title',
									'key'    => 'title',
								),
								array(
									'field'  => 'Excerpt',
									'before' => '',
									'after'  => 'New excerpt',
									'key'    => 'excerpt',
								),
								array(
									'field'  => 'Status',
									'before' => 'Draft',
									'after'  => 'Published',
									'key'    => 'status',
								),
							),
						)
					),
				),
				$overrides
			)
		);
	}

	/**
	 * Queues what get() returns, and an ability that records what it ran with.
	 *
	 * @param array $row Held row.
	 * @return \Agg_Ability_Double
	 */
	private function queue( array $row ): \Agg_Ability_Double {
		$ability      = new \Agg_Ability_Double();
		$ability->run = static function () {
			return array( 'ok' => true );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $row;
		$this->wpdb->returns['get_row'][] = array_merge( $row, array( 'status' => Requests::EXECUTED ) );

		return $ability;
	}

	public function test_the_fields_that_can_be_allowed_one_by_one_come_from_the_preview(): void {
		$fields = Approvals::partial_fields( $this->held() );

		$this->assertSame(
			array(
				'title'   => 'Title',
				'excerpt' => 'Excerpt',
				'status'  => 'Status',
			),
			$fields
		);
	}

	public function test_a_rest_preview_with_one_field_or_no_keys_is_all_or_nothing(): void {
		$one  = $this->held( array( 'source' => 'rest', 'dry_run' => '{"supported":true,"summary":"x","changes":[{"field":"Title","before":"","after":"a","key":"title"}]}' ) );
		$none = $this->held( array( 'source' => 'rest', 'dry_run' => '{"supported":true,"summary":"x","changes":[{"field":"Title","before":"","after":"a"},{"field":"Status","before":"","after":"b"}]}' ) );

		$this->assertSame( array(), Approvals::partial_fields( $one ) );
		$this->assertSame( array(), Approvals::partial_fields( $none ) );
	}

	public function test_an_ability_without_keyed_rows_is_split_by_its_input_fields(): void {
		$row = $this->held( array( 'dry_run' => '{"supported":false,"summary":"No preview."}' ) );

		$this->assertSame( array( 'id', 'title', 'excerpt', 'status' ), array_keys( Approvals::partial_fields( $row ) ) );
	}

	public function test_a_list_or_single_field_input_stays_whole(): void {
		$none = array( 'dry_run' => '{"supported":false,"summary":"No preview."}' );

		$this->assertSame( array(), Approvals::partial_fields( $this->held( $none + array( 'input' => '[1,2,3]' ) ) ) );
		$this->assertSame( array(), Approvals::partial_fields( $this->held( $none + array( 'input' => '{"id":5}' ) ) ) );
		$this->assertSame( array(), Approvals::partial_fields( $this->held( $none + array( 'input' => '"text"' ) ) ) );
	}

	public function test_an_ability_without_keyed_rows_runs_with_the_ticked_input_and_records_what_was_left_out(): void {
		$ability = $this->queue( $this->held( array( 'dry_run' => '{"supported":false,"summary":"No preview."}' ) ) );

		$this->approvals->approve( 7, 1, array( 'id', 'title' ) );

		$this->assertSame( array( 'id' => 5, 'title' => 'New title' ), $ability->executed[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$preview = json_decode( $this->wpdb->updated[0]['data']['dry_run'], true );
		$this->assertSame( array( 'excerpt', 'status' ), $preview['left_out'] );
		$this->assertSame( 'No preview.', $preview['summary'] );
	}

	public function test_only_the_ticked_fields_run_and_the_rest_is_on_record(): void {
		$ability = $this->queue( $this->held() );
		Actions\expectDone( 'axle_agent_approvals_request_partly_approved' )->once();

		$result = $this->approvals->approve( 7, 1, array( 'title', 'excerpt' ) );

		$this->assertSame( Requests::EXECUTED, $result['status'] );
		$this->assertSame( array( array( 'id' => 5, 'title' => 'New title', 'excerpt' => 'New excerpt' ) ), $ability->executed ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$first = $this->wpdb->updated[0]['data'];
		$this->assertSame( 'Approved without: Status.', $first['reason'] );

		$final = end( $this->wpdb->updated )['data'];
		$this->assertStringContainsString( '"status":"publish"', $final['input'], 'What the agent asked for stays on record.' );
	}

	public function test_ticking_every_field_is_a_plain_approval(): void {
		$ability = $this->queue( $this->held() );
		Actions\expectDone( 'axle_agent_approvals_request_partly_approved' )->never();

		$this->approvals->approve( 7, 1, array( 'title', 'excerpt', 'status' ) );

		$this->assertCount( 1, $ability->executed );
		$this->assertSame( 'publish', $ability->executed[0]['status'] );
		$this->assertArrayNotHasKey( 'reason', $this->wpdb->updated[0]['data'] );
	}

	public function test_nothing_ticked_is_refused_and_nothing_runs(): void {
		$ability = $this->queue( $this->held() );

		$result = $this->approvals->approve( 7, 1, array() );

		$this->assertSame( 'axle_agent_approvals_nothing_allowed', $result->get_error_code() );
		$this->assertSame( array(), $ability->executed );
		$this->assertSame( array(), $this->wpdb->updated, 'The request is still pending.' );
	}

	public function test_a_key_the_preview_does_not_list_is_ignored(): void {
		$ability = $this->queue( $this->held() );

		$result = $this->approvals->approve( 7, 1, array( 'title', 'role' ) );

		$this->assertSame( Requests::EXECUTED, $result['status'] );
		$this->assertSame( array( 'id' => 5, 'title' => 'New title' ), $ability->executed[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_a_request_without_keyed_fields_cannot_be_approved_in_part(): void {
		$this->queue( $this->held( array( 'input' => '{"id":5}', 'dry_run' => '{"supported":false,"summary":"No preview."}' ) ) );

		$result = $this->approvals->approve( 7, 1, array( 'title' ) );

		$this->assertSame( 'axle_agent_approvals_not_partial', $result->get_error_code() );
	}

	public function test_a_call_that_would_be_invalid_without_the_left_out_fields_does_not_run(): void {
		$ability = new class() extends \Agg_Ability_Double {
			public function validate_input( $input = null ) {
				return isset( $input['status'] ) ? true : new \WP_Error( 'ability_invalid_input', 'status is required' );
			}
		};
		$ability->run = static function () {
			return array( 'ok' => true );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $this->held();

		$result = $this->approvals->approve( 7, 1, array( 'title' ) );

		$this->assertSame( 'axle_agent_approvals_partial_invalid', $result->get_error_code() );
		$this->assertSame( array(), $ability->executed );
		$this->assertSame( array(), $this->wpdb->updated );
	}

	public function test_a_rest_call_loses_the_left_out_fields_from_query_and_body(): void {
		$row = $this->held(
			array(
				'source' => 'rest',
				'target' => '/wp/v2/posts/5',
				'method' => 'POST',
				'input'  => '{"query":{"status":"publish"},"body":{"title":"New title","excerpt":"New excerpt"}}',
			)
		);
		$this->wpdb->returns['get_row'][] = $row;

		// Everything but the input check needs a server; the check stands down without one, so only the input is under test.
		$partial = ( new \ReflectionClass( $this->approvals ) )->getMethod( 'partial' );
		$partial->setAccessible( true );
		$done = $partial->invoke( $this->approvals, $row, array( 'title' ) );

		$this->assertSame( '{"query":[],"body":{"title":"New title"}}', $done['input'] );
		$this->assertSame( array( 'Excerpt', 'Status' ), $done['left_out'] );
	}
}
