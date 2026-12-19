const { test, expect, wp, wpEval } = require( './utils' );
const { succeeds, one, option, agent, reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: starter rules', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'a site that has no rules starts with holds on plugin, user and settings changes', async () => {
		succeeds( 'option', 'delete', 'axle_agent_approvals_starter_rules' );
		wpEval( '\\AryanX\\Axle\\AgentApprovals\\Schema::seed_starter_rules();' );
		expect( option( 'axle_agent_approvals_rules' ).length ).toBeGreaterThan( 3 );

		const bot = await agent( 'defaults-bot' );
		try {
			expect( ( await bot.call( 'POST', '/wp/v2/plugins', { slug: 'hello-dolly', status: 'active' } ) ).status ).toBe( 202 );
			expect( ( await bot.call( 'POST', '/wp/v2/users', { username: 'sneaky', email: 'sneaky@example.com', password: 'sneaky-pass-123', roles: [ 'administrator' ] } ) ).status ).toBe( 202 );
			expect( ( await bot.call( 'POST', '/wp/v2/users/me/application-passwords', { name: 'second' } ) ).status ).toBe( 202 );
			expect( ( await bot.call( 'POST', '/wp/v2/settings', { default_role: 'administrator' } ) ).status ).toBe( 202 );
			expect( ( await bot.call( 'GET', '/wp/v2/plugins' ) ).status ).toBe( 200 );
			expect( succeeds( 'user', 'get', 'sneaky' ) ).toBe( false );
		} finally {
			await bot.context.dispose();
			wp( 'db', 'query', "DELETE FROM wp_axle_agent_approvals_requests WHERE identity LIKE 'app:%' AND status = 'pending'" );
		}
	} );

	test( 'the starter rules show on the Policies tab as ordinary rules', async ( { page } ) => {
		succeeds( 'option', 'delete', 'axle_agent_approvals_starter_rules' );
		wpEval( '\\AryanX\\Axle\\AgentApprovals\\Schema::seed_starter_rules();' );
		await page.goto( '/wp-admin/tools.php?page=axle-agent-approvals&tab=policies' );
		// A rule's pattern is the value of a text field, not text on the page.
		await expect( page.locator( '.axle-agent-approvals-rules input[name$="[pattern]"][value="POST|PUT|PATCH|DELETE /wp/v2/plugins*"]' ) ).toHaveCount( 1 );
		expect( one( "SELECT COUNT(*) FROM wp_options WHERE option_name = 'axle_agent_approvals_starter_rules'" ) ).toBe( '1' );
	} );
} );
