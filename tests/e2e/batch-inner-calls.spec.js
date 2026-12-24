const { test, expect, wp } = require( './utils' );
const { agent, sql, post, newPost, reset, installFixture, cleanUp } = require( './utils/agent-client' );

test.describe( 'Axle Agent Approvals: calls inside a REST batch', () => {
	test.beforeAll( () => installFixture() );
	test.beforeEach( () => reset() );
	test.afterAll( () => cleanUp() );

	test( 'each call gets its own answer and its own log row', async () => {
		const allowed = newPost( 'Batch allowed' );
		const invalid = newPost( 'Batch invalid' );
		const blocked = newPost( 'Batch blocked' );
		const last = newPost( 'Batch last' );
		wp( 'axle-agent-approvals', 'add-rule', `/wp/v2/posts/${ blocked }`, 'deny' );
		const client = await agent( 'batch-bot' );

		try {
			const request = ( id, body ) => ( { method: 'POST', path: `/wp/v2/posts/${ id }`, body } );
			const response = await client.call( 'POST', '/batch/v1', {
				requests: [ request( allowed, { title: 'Changed' } ), request( invalid, { status: 'nope' } ), request( blocked, { title: 'Changed' } ), request( last, { title: 'Changed' } ) ],
			} );

			expect( response.status ).toBe( 207 );
			expect( post( allowed, 'post_title' ) ).toBe( 'Changed' );
			expect( post( blocked, 'post_title' ) ).toBe( 'Batch blocked' );
			expect( post( last, 'post_title' ) ).toBe( 'Changed' );
			expect( sql( `SELECT target, decision, result FROM wp_axle_agent_approvals_log WHERE identity = '${ client.identity }' ORDER BY id` ) ).toEqual( [
				[ `/wp/v2/posts/${ allowed }`, 'allowed', 'ok' ],
				[ `/wp/v2/posts/${ invalid }`, 'allowed', 'rest_invalid_param' ],
				[ `/wp/v2/posts/${ blocked }`, 'denied', 'axle_agent_approvals_denied' ],
				[ `/wp/v2/posts/${ last }`, 'allowed', 'ok' ],
			] );
		} finally {
			await client.context.dispose();
		}
	} );
} );
