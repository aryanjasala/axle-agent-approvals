const { test, expect, wp } = require( './utils' );
const { one, reset, installFixture, cleanUp } = require( './utils/agent-client' );

/** Signs in over XML-RPC and returns the response body. */
async function signIn( context, username, password ) {
	const response = await context.post( '/xmlrpc.php', {
		headers: { 'Content-Type': 'text/xml' },
		data: `<?xml version="1.0"?><methodCall><methodName>wp.getUsersBlogs</methodName><params><param><value><string>${ username }</string></value></param><param><value><string>${ password }</string></value></param></params></methodCall>`,
	} );
	return response.text();
}

test.describe( 'Axle Agent Approvals: application passwords over XML-RPC', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'refused until the setting allows it, and logged once', async ( { playwright, baseURL } ) => {
		const password = wp( 'user', 'application-password', 'create', 'admin', 'xmlrpc-raw', '--porcelain' );
		const uuid = wp( 'user', 'application-password', 'list', 'admin', '--name=xmlrpc-raw', '--field=uuid' );
		const context = await playwright.request.newContext( { baseURL } );
		try {
			for ( let i = 0; i < 2; i++ ) {
				expect( await signIn( context, 'admin', password ) ).toContain( 'refuses application passwords over XML-RPC' );
			}
			expect( one( `SELECT COUNT(*) FROM wp_axle_agent_approvals_log WHERE identity = 'app:${ uuid }' AND source = 'xmlrpc' AND decision = 'denied'` ) ).toBe( '1' );

			wp( 'axle-agent-approvals', 'settings', '--allow-xmlrpc=on' );
			expect( await signIn( context, 'admin', password ) ).toContain( 'blogid' );
		} finally {
			await context.dispose();
			wp( 'user', 'application-password', 'delete', 'admin', uuid );
		}
	} );
} );
