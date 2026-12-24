const { test, expect, wp, wpEval } = require( './utils' );
const { one, post, newPost, agent, reset, cleanUp } = require( './utils/agent-client' );

const FIXTURE = 'round9-tool-server.php';
const rows = ( target ) => wp( 'db', 'query', `SELECT decision FROM wp_axle_agent_approvals_log WHERE target = '${ target }' ORDER BY id`, '--skip-column-names' ).split( '\n' ).filter( Boolean );
const call = ( name, ID ) => ( { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: { ID } } } );

test.describe( 'Axle Agent Approvals: tools of another MCP server', () => {
	test.beforeAll( () => wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . "/axle-agent-approvals/tests/e2e/fixtures/${ FIXTURE }", WPMU_PLUGIN_DIR . "/${ FIXTURE }" );` ) );
	test.beforeEach( () => reset() );
	test.afterAll( () => {
		wpEval( `@unlink( WPMU_PLUGIN_DIR . "/${ FIXTURE }" );` );
		cleanUp();
	} );

	test( 'a delete waits, runs once it is approved and is logged once, and a read passes', async ( { page } ) => {
		const id = newPost( 'Round9 tool' );
		const client = await agent( 'round9-server' );
		try {
			const read = await client.call( 'POST', '/mcp/v1/http', call( 'wp_get_post', id ) );
			expect( read.body.result.content[ 0 ].text ).toBe( 'Round9 tool' );
			expect( rows( 'ai-engine:wp_get_post' ) ).toEqual( [ 'allowed' ] );

			const held = await client.call( 'POST', '/mcp/v1/http', call( 'wp_delete_post', id ) );
			expect( held.body.result.isError ).toBe( true );
			expect( post( id, 'post_status' ) ).toBe( 'publish' );

			const request = one( `SELECT MAX(id) FROM wp_axle_agent_approvals_requests WHERE target = 'ai-engine:wp_delete_post'` );
			await page.goto( `/wp-admin/tools.php?page=axle-agent-approvals&tab=requests&axle_agent_approvals_request=${ request }` );
			await expect( page.locator( '#wpbody-content' ) ).toContainText( 'through AI Engine' );

			wp( 'axle-agent-approvals', 'approve', String( request ), '--user=admin' );
			expect( post( id, 'post_status' ) ).toBe( 'trash' );
			expect( rows( 'ai-engine:wp_delete_post' ) ).toEqual( [ 'held', 'executed' ] );
		} finally {
			await client.context.dispose();
		}
	} );
} );
