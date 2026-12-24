const { test, expect, wp, wpEval } = require( './utils' );
const { one, agent, reset, cleanUp, succeeds } = require( './utils/agent-client' );

const FIXTURE = 'round9-mcp-servers.php';
const install = () => wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . "/axle-agent-approvals/tests/e2e/fixtures/${ FIXTURE }", WPMU_PLUGIN_DIR . "/${ FIXTURE }" ); delete_transient( "axle_agent_approvals_unknown_servers" );` );
const remove = () => wpEval( `@unlink( WPMU_PLUGIN_DIR . "/${ FIXTURE }" ); delete_transient( "axle_agent_approvals_unknown_servers" );` );
const runs = () => Number( one( "SELECT option_value FROM wp_options WHERE option_name = 'axle_agent_approvals_fixture_tool_runs'" ) || 0 );
const rows = ( uuid ) => Number( one( `SELECT COUNT(*) FROM wp_axle_agent_approvals_log WHERE identity = 'app:${ uuid }'` ) );
const message = ( method ) => ( { jsonrpc: '2.0', id: 1, method, params: { name: 'delete_everything', arguments: {} } } );

test.describe( 'Axle Agent Approvals: agent connections', () => {
	test.beforeAll( () => install() );
	test.beforeEach( () => reset() );
	test.afterAll( () => {
		remove();
		succeeds( 'option', 'delete', 'axle_agent_approvals_fixture_tool_runs' );
		cleanUp();
	} );

	test( 'the Policies tab says which connections are covered', async ( { page } ) => {
		await page.goto( '/wp-admin/tools.php?page=axle-agent-approvals&tab=policies' );
		const card = page.locator( '#axle-agent-approvals-connections' );
		await expect( card.locator( 'tr', { hasText: 'mcp/acme-test' } ) ).toContainText( 'Partly covered' );
		await expect( card.locator( 'tr', { hasText: 'acme-test/v1' } ) ).toContainText( 'Not covered' );
		await expect( card.locator( 'tr', { hasText: 'Application passwords' } ) ).toContainText( 'Covered' );

		await page.setViewportSize( { width: 360, height: 800 } );
		expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );

		expect( succeeds( 'axle-agent-approvals', 'connections' ) ).toBe( false );
	} );

	test( 'a tool call to an MCP server waits for approval and the protocol does not', async () => {
		wp( 'axle-agent-approvals', 'add-rule', '/mcp/acme-test/mcp', 'require_approval' );
		const client = await agent( 'round9-tools' );
		try {
			const before = runs();
			expect( ( await client.call( 'POST', '/mcp/acme-test/mcp', message( 'tools/list' ) ) ).status ).toBe( 200 );
			expect( rows( client.uuid ) ).toBe( 0 );

			const held = await client.call( 'POST', '/mcp/acme-test/mcp', message( 'tools/call' ) );
			expect( held.body.result.isError ).toBe( true );
			expect( runs() ).toBe( before );
			expect( rows( client.uuid ) ).toBe( 1 );
		} finally {
			await client.context.dispose();
		}
	} );
} );
