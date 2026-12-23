const { test, expect, wp, wpEval } = require( './utils' );

test.describe( 'Axle Agent Approvals: unreadable held input', () => {
	test( 'a request whose input cannot be opened can only be rejected', async ( { page } ) => {
		wp( 'db', 'query', 'DELETE FROM wp_axle_agent_approvals_requests' );
		const id = wpEval( 'global $wpdb; $wpdb->insert( $wpdb->prefix . "axle_agent_approvals_requests", array( "created" => gmdate( "Y-m-d H:i:s" ), "identity" => "app:sealed-test", "agent" => "sealed", "user_id" => 1, "session" => "sealed", "via" => "app-password", "source" => "rest", "target" => "/wp/v2/posts", "method" => "POST", "kind" => "write", "input" => "aa1:" . base64_encode( str_repeat( "x", 60 ) ), "status" => "pending" ) ); \\AryanX\\Axle\\AgentApprovals\\Requests::flush(); echo $wpdb->insert_id;' ).trim();
		try {
			await page.goto( `/wp-admin/tools.php?page=axle-agent-approvals&tab=requests&axle_agent_approvals_request=${ id }` );
			await expect( page.locator( '.axle-agent-approvals-unreadable' ) ).toContainText( 'can no longer be read' );
			await expect( page.locator( '.axle-agent-approvals-approve' ) ).toHaveCount( 0 );
			await expect( page.locator( '.axle-agent-approvals-reject-button' ) ).toBeVisible();
		} finally {
			wp( 'db', 'query', "DELETE FROM wp_axle_agent_approvals_requests WHERE identity = 'app:sealed-test'" );
		}
	} );
} );
