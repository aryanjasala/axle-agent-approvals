const { test, expect, wp } = require( './utils' );
const { newPost, post, agent, reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: unlabelled abilities', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'an ability that does not say what it does waits for approval', async () => {
		expect( JSON.parse( wp( 'axle-agent-approvals', 'settings', '--format=json' ) )[ 0 ].unknown ).toBe( 'require_approval' );
		const bot = await agent( 'unlabelled-bot' );
		const id = newPost( 'Unlabelled target' );
		try {
			const held = await bot.ability( 'axle-agent-approvals-fixture/unlabelled', { id, title: 'Changed' } );
			expect( held.status ).toBe( 202 );
			expect( post( id, 'post_title' ) ).toBe( 'Unlabelled target' );
			wp( 'axle-agent-approvals', 'reject', String( held.body.data.request_id ), '--reason=Test' );
		} finally {
			await bot.context.dispose();
		}
	} );

	test( 'the Policies tab has a default for unlabelled abilities', async ( { page } ) => {
		await page.goto( '/wp-admin/tools.php?page=axle-agent-approvals&tab=policies' );
		await expect( page.getByLabel( 'Unlabelled abilities' ) ).toHaveValue( 'require_approval' );
	} );
} );
