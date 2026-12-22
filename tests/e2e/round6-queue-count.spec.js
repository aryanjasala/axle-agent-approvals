const { test, expect, wp, wpEval } = require( './utils' );
const { reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: waiting count', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'a queue of 300 held requests does not slow the admin screens down', async ( { page } ) => {
		// Requests other specs left waiting would add to the count.
		wp( 'db', 'query', 'DELETE FROM wp_axle_agent_approvals_requests' );
		wp( 'axle-agent-approvals', 'add-rule', 'POST /wp/v2/posts*', 'require_approval' );
		wpEval( 'global $wpdb; for ( $i = 0; $i < 300; $i++ ) { $wpdb->insert( $wpdb->prefix . "axle_agent_approvals_requests", array( "created" => gmdate( "Y-m-d H:i:s" ), "identity" => "app:load-test", "agent" => "load", "user_id" => 1, "session" => "load", "via" => "app-password", "source" => "rest", "target" => "/wp/v2/posts", "method" => "POST", "kind" => "write", "input" => "{}", "status" => "pending" ) ); } \\AryanX\\Axle\\AgentApprovals\\Requests::flush();' );
		try {
			const started = Date.now();
			await page.goto( '/wp-admin/index.php' );
			await expect( page.locator( '#wp-admin-bar-axle-agent-approvals' ) ).toContainText( '300 agent requests waiting' );
			expect( Date.now() - started ).toBeLessThan( 15000 );
			// A second page load reads the kept number.
			await page.goto( '/wp-admin/index.php' );
			await expect( page.locator( '#wp-admin-bar-axle-agent-approvals' ) ).toContainText( '300 agent requests waiting' );
		} finally {
			wp( 'db', 'query', "DELETE FROM wp_axle_agent_approvals_requests WHERE identity = 'app:load-test'" );
		}
	} );
} );
