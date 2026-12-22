const { test, expect, wp, appPasswordClient } = require( './utils' );
const { succeeds, one, madePasswords, reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: route permission before a hold', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'a call the route would refuse is not queued and gets the route own answer', async () => {
		succeeds( 'user', 'delete', 'lowbie', '--yes', '--reassign=1' );
		wp( 'user', 'create', 'lowbie', 'lowbie@example.com', '--role=subscriber', '--user_pass=lowbie-pass-123' );
		wp( 'axle-agent-approvals', 'add-rule', 'DELETE /wp/v2/users/*', 'require_approval' );
		const client = await appPasswordClient( 'lowbie', 'low-bot' );
		madePasswords.add( client.uuid );
		try {
			const before = Number( one( 'SELECT COUNT(*) FROM wp_axle_agent_approvals_requests' ) );
			const response = await client.call( 'DELETE', '/wp/v2/users/1?force=true&reassign=2' );
			expect( [ 401, 403 ] ).toContain( response.status );
			expect( Number( one( 'SELECT COUNT(*) FROM wp_axle_agent_approvals_requests' ) ) ).toBe( before );
		} finally {
			await client.context.dispose();
			succeeds( 'user', 'delete', 'lowbie', '--yes', '--reassign=1' );
		}
	} );
} );
