const { test, expect, wp, appPasswordClient } = require( './utils' );
const { one, madePasswords, reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: rolling back menu items', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'an edited and then deleted menu item comes back as it was', async () => {
		const menu = Number( wp( 'menu', 'create', 'Round8 menu', '--porcelain' ) );
		const item = Number( wp( 'menu', 'item', 'add-custom', String( menu ), 'About', 'https://example.com/about', '--porcelain' ) );
		wp( 'axle-agent-approvals', 'add-rule', '/wp/v2/menu-items/*', 'allow' );
		const client = await appPasswordClient( 'admin', 'menu-bot' );
		madePasswords.add( client.uuid );
		try {
			expect( ( await client.call( 'POST', `/wp/v2/menu-items/${ item }`, { title: 'Changed', url: 'https://example.com/changed' } ) ).status ).toBe( 200 );
			expect( ( await client.call( 'DELETE', `/wp/v2/menu-items/${ item }?force=true` ) ).status ).toBe( 200 );

			wp( 'axle-agent-approvals', 'rollback', client.uuid, '--yes' );

			expect( wp( 'post', 'get', String( item ), '--field=post_title' ) ).toBe( 'About' );
			expect( wp( 'post', 'meta', 'get', String( item ), '_menu_item_url' ) ).toBe( 'https://example.com/about' );
			expect( one( `SELECT COUNT(*) FROM wp_term_relationships r JOIN wp_term_taxonomy t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.term_id = ${ menu } AND r.object_id = ${ item }` ) ).toBe( '1' );
		} finally {
			await client.context.dispose();
			wp( 'menu', 'delete', String( menu ) );
		}
	} );
} );
