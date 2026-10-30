/* global shipbg_rest */
( function () {
	'use strict';

	const i18n = ( window.shipbg_rest || {} ).i18n || {};
	const TRANSPORT_TYPE = 'shipbg_unreachable';

	// A usable backend answer: a JSON object with a string `type` and `title`.
	function isProblem( body ) {
		return !! body && typeof body === 'object' && typeof body.type === 'string' && body.type !== '' && typeof body.title === 'string' && body.title.trim() !== '';
	}

	// The one failure the plugin words itself: ShipBG gave no usable answer.
	function transport() {
		return { type: TRANSPORT_TYPE, status: 0, title: i18n.transport, message: i18n.transport, errors: [], actions: [] };
	}

	function element( tag, className, text ) {
		const node = document.createElement( tag );
		if ( className ) { node.className = className; }
		if ( text !== undefined ) { node.textContent = text; }
		return node;
	}

	/**
	 * Render a normalized failure exactly as the backend sent it.
	 *
	 * Anything that is not a usable problem (a thrown Error, a rejected promise from elsewhere) is the transport failure.
	 *
	 * @param {Element} container          Notice element; emptied and shown.
	 * @param {Object}  failure            Normalized failure ({ type, title, detail, errors, carrier_message, actions }).
	 * @param {Object}  [options]
	 * @param {Element} [options.fields]   Root holding `[data-field-key]` groups; field errors go under the matching control.
	 * @param {Function} [options.retry]   Adds a "Try again" button that calls it.
	 * @param {Function} [options.renderAction] Called as (action, actionsElement) for every action of the problem.
	 * @return {Element} The container.
	 */
	function renderProblem( container, failure, options ) {
		const opts = options || {};
		const problem = isProblem( failure ) ? failure : transport();
		container.textContent = '';
		container.hidden = false;
		container.classList.add( 'notice', 'notice-error', 'inline' );
		container.appendChild( element( 'p', '', problem.title ) );
		if ( typeof problem.detail === 'string' && problem.detail !== '' ) {
			container.appendChild( element( 'p', 'shipbg-problem-detail', problem.detail ) );
		}
		if ( problem.carrier_message && typeof problem.carrier_message.display === 'string' && problem.carrier_message.display !== '' ) {
			container.appendChild( element( 'p', 'shipbg-problem-carrier', problem.carrier_message.display ) );
		}

		const unmatched = [];
		( Array.isArray( problem.errors ) ? problem.errors : [] ).forEach( function ( issue ) {
			if ( ! issue || typeof issue.message !== 'string' ) { return; }
			const group = opts.fields && typeof issue.field === 'string'
				? Array.from( opts.fields.querySelectorAll( '[data-field-key]' ) ).find( function ( node ) { return node.getAttribute( 'data-field-key' ) === issue.field; } )
				: null;
			if ( ! group ) {
				unmatched.push( issue.message );
				return;
			}
			group.querySelectorAll( '[name]' ).forEach( function ( control ) { control.setAttribute( 'aria-invalid', 'true' ); } );
			const note = element( 'div', 'shipbg-field-error' );
			note.appendChild( element( 'p', '', issue.message ) );
			group.appendChild( note );
		} );
		if ( unmatched.length ) {
			const list = element( 'ul', 'shipbg-problem-errors' );
			unmatched.forEach( function ( text ) { list.appendChild( element( 'li', '', text ) ); } );
			container.appendChild( list );
		}

		const actions = element( 'div', 'shipbg-loop-actions' );
		if ( opts.renderAction ) {
			( Array.isArray( problem.actions ) ? problem.actions : [] ).forEach( function ( action ) { opts.renderAction( action, actions ); } );
		}
		if ( opts.retry ) {
			const retry = element( 'button', 'button-link', i18n.retry );
			retry.type = 'button';
			retry.addEventListener( 'click', opts.retry );
			actions.appendChild( retry );
		}
		if ( actions.childNodes.length ) { container.appendChild( actions ); }

		return container;
	}

	window.ShipBGProblem = { render: renderProblem, isProblem, transport };
}() );

window.ShipBGRestClient = window.ShipBGRestClient || ( function ( $ ) {
	'use strict';

	const config = window.shipbg_rest || {};
	const baseUrl = ( config.base_url || '/wp-json/shipbg/v1/' ).replace( /\/$/, '' ) + '/';
	const nonce = config.rest_nonce || '';
	const TIMEOUT_MS = 45000;

	function request( method, route, data ) {
		const url = baseUrl + route.replace( /^\//, '' );
		const settings = {
			method: method.toUpperCase(),
			timeout: TIMEOUT_MS,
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

	// WordPress's own error object ({ code, message }) from the plugin's REST layer: the plugin answered, ShipBG was not involved.
	function isWordPressError( body ) {
		return !! body && typeof body === 'object' && typeof body.code === 'string' && typeof body.message === 'string' && body.message.trim() !== '';
	}

	function normalizeError( jqXHR ) {
		const body = jqXHR.responseJSON;
		let problem;

		if ( window.ShipBGProblem.isProblem( body ) ) {
			problem = { ...body, errors: Array.isArray( body.errors ) ? body.errors : [], actions: Array.isArray( body.actions ) ? body.actions : [] };
		} else if ( isWordPressError( body ) ) {
			problem = { type: body.code, status: jqXHR.status, title: body.message, errors: [], actions: [] };
		} else {
			// HTML, empty, unreadable JSON, timeout, no network: never surface the raw body.
			problem = window.ShipBGProblem.transport();
		}

		// `message` is the legacy alias screens outside the wizard read: `detail` when the backend sent one (its
		// `title` is a fixed English heading there), else `title`. `code` is the type's last segment.
		const hasDetail = typeof problem.detail === 'string' && problem.detail.trim() !== '';
		return Promise.reject( {
			...problem,
			success: false,
			message: hasDetail ? problem.detail : problem.title,
			code: problem.type.split( '/' ).pop(),
			retry_after: problem.retry_after ? problem.retry_after : null,
		} );
	}

	return {
		get: ( route, data ) => request( 'GET', route, data ),
		post: ( route, data ) => request( 'POST', route, data ),
		put: ( route, data ) => request( 'PUT', route, data ),
		patch: ( route, data ) => request( 'PATCH', route, data ),
		del: ( route, data ) => request( 'DELETE', route, data ),
	};
}( jQuery ) );
