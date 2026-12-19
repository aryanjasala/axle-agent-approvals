// Helpers for specs that talk to the plugin as an agent would.
const { wp, wpEval, appPasswordClient } = require( './index' );

/** Options a spec starts each test without. */
const RESET_OPTIONS = [
	'axle_agent_approvals_settings',
	'axle_agent_approvals_rules',
	'axle_agent_approvals_outbox',
	'axle_agent_approvals_last_notified',
	'axle_agent_approvals_reminded',
	'axle_agent_approvals_webhook_status',
	'axle_agent_approvals_fixture_mail',
	'axle_agent_approvals_fixture_hooks',
];

/** Application passwords a spec made, removed again at the end. */
const madePasswords = new Set();

/** Whether a WP-CLI command succeeds. */
const succeeds = ( ...args ) => {
	try {
		wp( ...args );
		return true;
	} catch ( error ) {
		return false;
	}
};

/** Runs SQL and returns the rows as arrays of strings. */
const sql = ( query ) =>
	wp( 'db', 'query', query, '--skip-column-names' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => line.split( '\t' ) );
const one = ( query ) => ( sql( query )[ 0 ] || [] )[ 0 ];
const option = ( name ) => {
	try {
		return JSON.parse( wp( 'option', 'get', name, '--format=json' ) );
	} catch ( error ) {
		return null;
	}
};
const post = ( id, field ) => wp( 'post', 'get', String( id ), `--field=${ field }` );
const newPost = ( title, extra = [] ) => Number( wp( 'post', 'create', `--post_title=${ title }`, '--post_status=publish', '--porcelain', ...extra ) );

/**
 * Creates an application password for admin and returns a REST client signed in with it, and only with it.
 *
 * @param {string} name Application password name.
 */
async function agent( name ) {
	const client = await appPasswordClient( 'admin', name );
	madePasswords.add( client.uuid );
	const call = ( method, route, data, query = '' ) => client.call( method, query ? `${ route }?${ query }` : route, data );

	return {
		uuid: client.uuid,
		identity: `app:${ client.uuid }`,
		context: client.context,
		call,
		ability: ( ability, input, method = 'POST' ) =>
			'GET' === method
				? call( 'GET', `/wp-abilities/v1/abilities/${ ability }/run`, null, Object.entries( input ).map( ( [ k, v ] ) => `input[${ k }]=${ encodeURIComponent( v ) }` ).join( '&' ) )
				: call( method, `/wp-abilities/v1/abilities/${ ability }/run`, { input } ),
	};
}

/** Back to the defaults: no rules, not paused, no rate limit in the way. */
function reset() {
	for ( const name of RESET_OPTIONS ) {
		succeeds( 'option', 'delete', name );
	}
	wp( 'axle-agent-approvals', 'settings', '--rate-limit=0' );
}

/** Installs the fixture abilities and the mail catcher. */
function installFixture() {
	wpEval( 'wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( WP_PLUGIN_DIR . "/axle-agent-approvals/tests/e2e/fixtures/axle-agent-approvals-fixture.php", WPMU_PLUGIN_DIR . "/axle-agent-approvals-fixture.php" );' );
}

/** Leaves the site as the spec found it. */
function cleanUp() {
	for ( const name of RESET_OPTIONS ) {
		succeeds( 'option', 'delete', name );
	}
	for ( const uuid of madePasswords ) {
		succeeds( 'user', 'application-password', 'delete', 'admin', uuid );
	}
	madePasswords.clear();
	wpEval( '@unlink( WPMU_PLUGIN_DIR . "/axle-agent-approvals-fixture.php" );' );
	succeeds( 'cap', 'add', 'administrator', 'axle_agent_approvals_approve' );
}

module.exports = { madePasswords, succeeds, sql, one, option, post, newPost, agent, reset, installFixture, cleanUp };
