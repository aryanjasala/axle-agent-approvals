<?php
/**
 * Tests for rehearsing a held request in a transaction that is rolled back.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Rehearsal;
use AryanX\Axle\AgentApprovals\Requests;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Rehearsal.
 */
final class RehearsalTest extends AgentTestCase {

	/**
	 * The rehearsal.
	 *
	 * @var Rehearsal
	 */
	private Rehearsal $rehearsal;

	/**
	 * Transients.
	 *
	 * @var array<string, mixed>
	 */
	private array $kept = array();

	protected function setUp(): void {
		parent::setUp();
		$this->kept = array();
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return $this->kept[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->kept[ $key ] = $value;
				return true;
			}
		);
		$this->rehearsal = new Rehearsal( $this->requests, $this->approvals );
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->kept[ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_cache_flush' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			}
		);
	}

	/**
	 * Lets the engine check pass.
	 */
	private function innodb(): void {
		$this->wpdb->returns['get_var'] = array( '0' );
	}

	public function test_it_is_available_when_every_table_is_innodb(): void {
		$this->innodb();

		$this->assertTrue( Rehearsal::available()['ok'] );
	}

	public function test_it_declines_when_a_table_is_not_innodb(): void {
		$this->wpdb->returns['get_var'] = array( '2' );

		$available = Rehearsal::available();

		$this->assertFalse( $available['ok'] );
		$this->assertStringContainsString( 'InnoDB', $available['reason'] );
	}

	public function test_it_declines_when_the_engine_cannot_be_read(): void {
		$this->wpdb->returns['get_var'] = array( null );

		$this->assertFalse( Rehearsal::available()['ok'] );
	}

	public function test_a_site_can_turn_it_off(): void {
		Filters\expectApplied( 'axle_agent_approvals_rehearsal_enabled' )->once()->andReturn( false );

		$this->assertFalse( Rehearsal::available()['ok'] );
	}

	public function test_writes_are_counted_per_table_and_kind(): void {
		$this->rehearsal->watch_query( "UPDATE `wp_posts` SET post_title = 'x' WHERE ID = 5" );
		$this->rehearsal->watch_query( "INSERT INTO wp_postmeta (post_id) VALUES (5), (6)" );
		$this->rehearsal->watch_query( 'DELETE FROM wp_options WHERE option_name = "a"' );
		$this->rehearsal->watch_query( 'REPLACE INTO wp_options (option_name) VALUES ("b")' );
		$this->rehearsal->watch_query( 'SELECT * FROM wp_posts' );

		$report = $this->report_of( $this->rehearsal );

		$this->assertSame( 1, $report['tables']['wp_posts']['update'] );
		$this->assertSame( 1, $report['tables']['wp_postmeta']['insert'] );
		$this->assertSame( 1, $report['tables']['wp_options']['delete'] );
		$this->assertSame( 1, $report['tables']['wp_options']['insert'] );
		$this->assertArrayNotHasKey( 'SELECT', $report['tables'] );
	}

	public function test_a_statement_that_would_end_the_transaction_or_change_the_schema_is_swapped_out(): void {
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( 'COMMIT' ) );
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( 'start transaction' ) );
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( 'SET autocommit = 1' ) );
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( 'CREATE TABLE wp_x (id int)' ) );
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( ' ALTER TABLE wp_posts ADD x int' ) );
		$this->assertSame( 'SELECT 1', $this->rehearsal->watch_query( 'TRUNCATE wp_options' ) );
		$this->assertSame( 'SELECT * FROM wp_posts', $this->rehearsal->watch_query( 'SELECT * FROM wp_posts' ) );

		$report = $this->report_of( $this->rehearsal );

		$this->assertSame( 3, $report['neutralised']['transaction'] );
		$this->assertSame( 3, $report['neutralised']['ddl'] );
	}

	public function test_web_requests_and_emails_are_blocked_and_listed(): void {
		$blocked = $this->rehearsal->block_http( false, array( 'method' => 'post' ), 'https://api.example.com/v1/charge?x=1' );
		$this->rehearsal->block_http( false, array(), 'https://api.example.com/v1/charge' );
		$this->rehearsal->block_http( false, array( 'method' => 'post' ), 'https://api.example.com/other' );

		$this->assertSame( 'axle_agent_approvals_rehearsal_blocked', $blocked->get_error_code() );
		$this->assertFalse( $this->rehearsal->block_mail() );

		$report = $this->report_of( $this->rehearsal );

		$this->assertSame( array( 'POST api.example.com', 'GET api.example.com' ), $report['http'] );
		$this->assertSame( 1, $report['mail'] );
	}

	public function test_a_request_that_does_not_exist_or_is_decided_is_not_rehearsed(): void {
		$this->assertSame( 'axle_agent_approvals_not_found', $this->rehearsal->run( 7, 1 )->get_error_code() );

		$this->wpdb->returns['get_row'][] = $this->request_row( array( 'status' => Requests::EXECUTED ) );
		$this->assertSame( 'axle_agent_approvals_already_decided', $this->rehearsal->run( 7, 1 )->get_error_code() );
	}

	public function test_it_refuses_while_another_rehearsal_runs_and_when_tables_cannot_roll_back(): void {
		$this->wpdb->returns['get_row'][] = $this->request_row();
		$this->wpdb->returns['get_var']   = array( '1' );
		$this->assertSame( 'axle_agent_approvals_rehearsal_unavailable', $this->rehearsal->run( 7, 1 )->get_error_code() );

		$this->wpdb->returns['get_row'][] = $this->request_row();
		$this->innodb();
		$this->kept['axle_agent_approvals_rehearsing'] = 1;
		$this->assertSame( 'axle_agent_approvals_rehearsal_busy', $this->rehearsal->run( 7, 1 )->get_error_code() );
	}

	public function test_a_rehearsal_runs_the_call_inside_a_transaction_and_rolls_it_back(): void {
		$ability      = new \Agg_Ability_Double();
		$seen_user    = null;
		$ability->run = function ( $input ) use ( &$seen_user ) {
			$seen_user = $this->user_id;
			return array( 'ok' => true );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $this->request_row();
		$this->innodb();
		Actions\expectDone( 'axle_agent_approvals_request_rehearsed' )->once()->with( Mockery::type( 'array' ), Mockery::type( 'array' ) );
		Actions\expectDone( 'axle_agent_approvals_request_approved' )->never();

		$report = $this->rehearsal->run( 7, 1 );

		$this->assertSame( 'ok', $report['status'] );
		$this->assertSame( 2, $seen_user, 'It ran as the user the agent signed in as.' );
		$this->assertSame( 1, $this->user_id, 'The approver is back afterwards.' );
		$queries = array_values( array_filter( $this->wpdb->queries, static function ( $q ) { return in_array( $q, array( 'START TRANSACTION', 'ROLLBACK' ), true ); } ) ); // phpcs:ignore
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $queries );
		$this->assertSame( array(), $this->wpdb->updated, 'The request itself is not decided.' );
		$this->assertSame( $report, Rehearsal::last( 7 ) );
		$this->assertArrayNotHasKey( 'axle_agent_approvals_rehearsing', $this->kept, 'The lock is released.' );
	}

	public function test_a_failing_call_is_reported_not_thrown_and_still_rolled_back(): void {
		$ability      = new \Agg_Ability_Double();
		$ability->run = static function () {
			throw new \RuntimeException( 'boom' );
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
		$this->wpdb->returns['get_row'][] = $this->request_row();
		$this->innodb();

		$report = $this->rehearsal->run( 7, 1 );

		$this->assertSame( 'failed', $report['status'] );
		$this->assertSame( 'boom', $report['result'] );
		$this->assertContains( 'ROLLBACK', $this->wpdb->queries );
	}

	/**
	 * Reads the report the rehearsal would give for what it has seen, through its filter.
	 *
	 * @param Rehearsal $rehearsal The rehearsal.
	 * @return array
	 */
	private function report_of( Rehearsal $rehearsal ): array {
		$method = new \ReflectionMethod( $rehearsal, 'report' );
		$method->setAccessible( true );

		return $method->invoke( $rehearsal, $this->request_row(), array( 'ok' => true ), 5 );
	}

	public function test_a_call_that_changes_plugin_theme_or_media_files_is_never_run(): void {
		Functions\when( 'get_post_types' )->justReturn( array() );
		Functions\when( 'get_taxonomies' )->justReturn( array() );
		$this->innodb();
		foreach ( array( array( '/wp/v2/plugins/akismet/akismet', 'DELETE' ), array( '/wp/v2/themes/twentytwentyfive', 'DELETE' ), array( '/wp/v2/media/5', 'DELETE' ) ) as $call ) {
			$this->wpdb->returns['get_row'][] = $this->request_row(
				array(
					'source' => 'rest',
					'target' => $call[0],
					'method' => $call[1],
				)
			);
			$result = $this->rehearsal->run( 7, 1 );

			$this->assertSame( 'axle_agent_approvals_rehearsal_unsafe', $result->get_error_code(), $call[0] );
		}
		$this->assertNotContains( 'START TRANSACTION', $this->wpdb->queries );
	}
}
