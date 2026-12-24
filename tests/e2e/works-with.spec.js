// The "Works well with" line above the footer.
const { test, expect } = require( './utils' );
const { expectNoSeriousA11yViolations } = require( './utils/a11y' );

const SCREEN = '/wp-admin/tools.php?page=axle-agent-approvals';

test.describe( 'Works well with', () => {
	test( 'links the plugin it works with, only on its own screen', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( '.axle-family' ) ).toHaveText( "Works well with Axle Sessions: a reported sign-in ends that person's waiting requests." );
		await expect( page.locator( '.axle-family a' ) ).toHaveAttribute( 'href', 'https://axlewp.com/plugins/axle-sessions/' );
		await expectNoSeriousA11yViolations( page, { name: 'the works with line', include: [ '.axle-family' ] } );

		await page.setViewportSize( { width: 360, height: 740 } );
		await expect( page.locator( '.axle-family' ) ).toBeVisible();
		expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBe( 0 );

		for ( const url of [ '/wp-admin/plugins.php', '/wp-admin/index.php' ] ) {
			await page.goto( url );
			await expect( page.locator( '.axle-family' ) ).toHaveCount( 0 );
		}
	} );
} );
