/* global shipbg_rest */
window.ShipBGRestClient = window.ShipBGRestClient || ( function ( $ ) {
	'use strict';

	const config = window.shipbg_rest || {};
	const baseUrl = ( config.base_url || '/wp-json/shipbg/v1/' ).replace( /\/$/, '' ) + '/';
	const nonce = config.rest_nonce || '';

	function request( method, route, data ) {
		const url = baseUrl + route.replace( /^\//, '' );
		const settings = {
			method: method.toUpperCase(),
			headers: {
				'X-WP-Nonce': nonce,
				Accept: 'application/json',
			},
		};

		if ( data && [ 'POST', 'PATCH', 'PUT' ].includes( settings.method ) ) {
			settings.headers['Content-Type'] = 'application/json';
			settings.data = JSON.stringify( data );
		} else if ( data && settings.method === 'GET' ) {
			return $.ajax( {
				url: url + ( url.includes( '?' ) ? '&' : '?' ) + $.param( data ),
				...settings,
			} )
				.then( normalizeResponse )
				.catch( normalizeError );
		}

		return $.ajax( { url, ...settings } )
			.then( normalizeResponse )
			.catch( normalizeError );
	}

	function normalizeResponse( response ) {
		return response;
	}

	function normalizeError( jqXHR ) {
		let message = 'Error connecting to server.';
		let errors = null;
		const body = jqXHR.responseJSON || {};

		if ( body.message ) {
			message = body.message;
		} else if ( body.error ) {
			message = body.error;
		} else if ( body.data && body.data.message ) {
			message = body.data.message;
		} else if ( jqXHR.statusText ) {
			message = jqXHR.statusText;
		}

		if ( body.errors && typeof body.errors === 'object' ) {
			errors = body.errors;
		} else if ( body.data && body.data.errors && typeof body.data.errors === 'object' ) {
			errors = body.data.errors;
		}

		return Promise.reject( {
			success: false,
			message,
			errors,
			type: body.type || null,
			retry_after: body.retry_after ? body.retry_after : null,
		} );
	}

	return {
		get: ( route, data ) => request( 'GET', route, data ),
		post: ( route, data ) => request( 'POST', route, data ),
		patch: ( route, data ) => request( 'PATCH', route, data ),
		del: ( route, data ) => request( 'DELETE', route, data ),
	};
}( jQuery ) );
