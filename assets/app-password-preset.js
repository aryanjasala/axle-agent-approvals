/**
 * Sends the preset chosen on the profile screen with the request that creates
 * an application password.
 */
( function ( $ ) {
	'use strict';

	var PARAM = 'axle_agent_approvals_preset';

	$.ajaxPrefilter( function ( options ) {
		var select = document.getElementById( 'axle-agent-approvals-preset' );
		var type = String( options.type || options.method || '' ).toUpperCase();

		if ( ! select || ! select.value || 'POST' !== type || ! /\/application-passwords(\?|$)/.test( String( options.url || '' ) ) ) {
			return;
		}

		if ( 'string' === typeof options.data && '{' === options.data.charAt( 0 ) ) {
			try {
				var body = JSON.parse( options.data );
				body[ PARAM ] = select.value;
				options.data = JSON.stringify( body );
			} catch ( error ) {
				return;
			}
		} else {
			options.data = ( options.data ? options.data + '&' : '' ) + encodeURIComponent( PARAM ) + '=' + encodeURIComponent( select.value );
		}
	} );
}( window.jQuery ) );
