<?php
/**
 * Tables of deleted sites.
 *
 * @package AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\SiteTables;
use Brain\Monkey;
use PHPUnit\Framework\TestCase;

/**
 * Core drops only its own tables with a site.
 */
final class SiteTablesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$GLOBALS['wpdb'] = new class() {
			public $base_prefix = 'wp_';
			public $tables      = array();
			public $dropped     = array();

			public function get_blog_prefix( $id ) {
				return 'wp_' . $id . '_';
			}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

			public function prepare( $query, $value ) {
				return array( $query, $value );
			}

			public function get_col( $prepared ) {
				$regex = '';
				for ( $i = 0, $like = $prepared[1]; $i < strlen( $like ); $i++ ) {
					if ( '\\' === $like[ $i ] ) {
						$regex .= preg_quote( $like[ ++$i ], '/' );
					} elseif ( '%' === $like[ $i ] ) {
						$regex .= '.*';
					} else {
						$regex .= '_' === $like[ $i ] ? '.' : preg_quote( $like[ $i ], '/' );
					}
				}
				return array_values( preg_grep( '/^' . $regex . '$/', $this->tables ) );
			}

			public function query( $prepared ) {
				$this->dropped[] = $prepared[1];
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_tables_of_a_deleted_site_are_dropped_with_it(): void {
		$GLOBALS['wpdb']->tables = array(  );

		$tables = SiteTables::drop_with_site( array( 'wp_7_posts' ), 7 );

		foreach ( array( 'wp_7_posts', 'wp_7_axle_agent_approvals_log', 'wp_7_axle_agent_approvals_requests', 'wp_7_axle_agent_approvals_posts', 'wp_7_agent_governance_log', 'wp_7_agent_governance_requests', 'wp_7_agent_governance_posts' ) as $table ) {
			$this->assertContains( $table, $tables );
		}
		$this->assertNotContains( 'wp_7_axlt_old', $tables );
	}

	public function test_uninstall_drops_what_deleted_sites_left(): void {
		$GLOBALS['wpdb']->tables = array( 'wp_posts', 'wp_axle_agent_approvals_log', 'wp_9_axle_agent_approvals_log', 'wp_9_axle_agent_approvals_requests', 'wp_9_axle_agent_approvals_posts', 'wp_9_agent_governance_log', 'wp_9_agent_governance_requests', 'wp_9_agent_governance_posts', 'wp_old_axle_agent_approvals_log', 'wp_9_other_axle_agent_approvals_log', 'xx_9_axle_agent_approvals_log' );

		SiteTables::drop_orphaned();

		$this->assertEqualsCanonicalizing( array( 'wp_9_axle_agent_approvals_log', 'wp_9_axle_agent_approvals_requests', 'wp_9_axle_agent_approvals_posts', 'wp_9_agent_governance_log', 'wp_9_agent_governance_requests', 'wp_9_agent_governance_posts' ), $GLOBALS['wpdb']->dropped );
	}

	public function test_it_listens_for_site_deletion_on_a_network_only(): void {
		Monkey\Functions\when( 'is_multisite' )->justReturn( false );
		SiteTables::register();
		$this->assertFalse( has_filter( 'wpmu_drop_tables' ) );

		Monkey\Functions\when( 'is_multisite' )->justReturn( true );
		SiteTables::register();
		$this->assertNotFalse( has_filter( 'wpmu_drop_tables' ) );
	}
}
