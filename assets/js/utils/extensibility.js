/**
 * ShipBG checkout extensibility surface, shared by classic, optimized-classic
 * and Blocks checkout.
 *
 * - DOM events: `document` CustomEvents named `shipbg:*` with a frozen, plain
 *   snapshot in `detail` (see docs/js-hooks.md).
 * - Filters: `wp.hooks` filters named `shipbg.checkout.*`. Every filter is
 *   display-only: it receives clones, the return value is validated, and an
 *   invalid return falls back to the unfiltered input. Nothing a filter returns
 *   can reach the server.
 *
 * Loaded as a classic script (handle `shipbg-extend`, depends on `wp-hooks`)
 * and imported for its side effect by the Blocks bundle.
 */
( function ( root ) {
	'use strict';

	if ( root.ShipBGExtend ) {
		return;
	}

	const FILTER_NS = 'shipbg.checkout.';
	const EVENT_NS = 'shipbg:';

	function isPlainObject( value ) {
		return (
			value !== null &&
			typeof value === 'object' &&
			! Array.isArray( value ) &&
			Object.getPrototypeOf( value ) === Object.prototype
		);
	}

	function clone( value ) {
		if ( value === undefined ) {
			return undefined;
		}
		return JSON.parse( JSON.stringify( value ) );
	}

	function deepFreeze( value ) {
		if ( value && typeof value === 'object' ) {
			Object.keys( value ).forEach( function ( key ) {
				deepFreeze( value[ key ] );
			} );
			Object.freeze( value );
		}
		return value;
	}

	function warn( message ) {
		if ( root.console && typeof root.console.warn === 'function' ) {
			root.console.warn( '[shipbg] ' + message );
		}
	}

	/**
	 * Dispatch `shipbg:<name>` on `document`.
	 *
	 * @param {string} name   Event name without the `shipbg:` prefix.
	 * @param {Object} detail Plain data; cloned and frozen.
	 */
	function emit( name, detail ) {
		document.dispatchEvent(
			new root.CustomEvent( EVENT_NS + name, {
				detail: deepFreeze( clone( detail ) ),
			} )
		);
	}

	function hooks() {
		return root.wp &&
			root.wp.hooks &&
			typeof root.wp.hooks.applyFilters === 'function'
			? root.wp.hooks
			: null;
	}

	const REJECTED = {};

	/**
	 * Apply a `shipbg.checkout.*` filter to clones of its inputs.
	 *
	 * @param {string} name  Filter name without the namespace.
	 * @param {*}      input Value handed to callbacks (cloned).
	 * @param {Array}  args  Extra read-only arguments (cloned).
	 * @return {*} Filtered value, or REJECTED when unavailable or it threw.
	 */
	function run( name, input, args ) {
		const wpHooks = hooks();
		if ( ! wpHooks ) {
			return REJECTED;
		}
		if (
			typeof wpHooks.hasFilter === 'function' &&
			! wpHooks.hasFilter( FILTER_NS + name )
		) {
			return input;
		}
		try {
			return wpHooks.applyFilters.apply(
				wpHooks,
				[ FILTER_NS + name, clone( input ) ].concat(
					( args || [] ).map( clone )
				)
			);
		} catch ( error ) {
			warn( FILTER_NS + name + ' filter threw: ' + error.message );
			return REJECTED;
		}
	}

	/**
	 * Filter `value`; keep it unless the result passes `normalize`, which
	 * returns the accepted value or `undefined` to reject it.
	 *
	 * @param {string}   name      Filter name without the namespace.
	 * @param {*}        value     Original value (never mutated).
	 * @param {Function} normalize Validator/normalizer for the result.
	 * @param {Array}    args      Extra read-only arguments for callbacks.
	 * @return {*} Accepted result or the original value.
	 */
	function filter( name, value, normalize, args ) {
		const result = run( name, value, args );
		if ( result === REJECTED || result === value ) {
			return value;
		}
		const accepted = normalize( result, value );
		if ( accepted === undefined ) {
			warn( FILTER_NS + name + ' returned an invalid value; ignored.' );
			return value;
		}
		return accepted;
	}

	function text( value ) {
		return value === null || value === undefined ? '' : String( value );
	}

	// ---------------------------------------------------------------------
	// Filters
	// ---------------------------------------------------------------------

	/**
	 * `shipbg.checkout.labels` — same keys, string values only.
	 *
	 * @param {Object} labels Localized UI strings.
	 * @return {Object} Labels.
	 */
	function labels( defaults ) {
		return filter( 'labels', defaults, function ( result ) {
			if ( ! isPlainObject( result ) ) {
				return undefined;
			}
			const out = {};
			Object.keys( defaults ).forEach( function ( key ) {
				out[ key ] =
					typeof result[ key ] === 'string'
						? result[ key ]
						: defaults[ key ];
			} );
			return out;
		} );
	}

	/**
	 * `shipbg.checkout.optionTitle` — plain text title of an option card/row.
	 *
	 * @param {string} title  Title the plugin renders.
	 * @param {Object} option Option snapshot.
	 * @return {string} Title (text, not HTML).
	 */
	function optionTitle( title, option ) {
		return filter(
			'optionTitle',
			title,
			function ( result ) {
				return typeof result === 'string' && result !== ''
					? result
					: undefined;
			},
			[ option ]
		);
	}

	/**
	 * `shipbg.checkout.pickupPointDetails` — `{label, value}` text rows.
	 *
	 * @param {Array}  rows  Default rows.
	 * @param {Object} point Pickup point snapshot.
	 * @param {Object} where `{surface, view}` context.
	 * @return {Array} Rows.
	 */
	function pickupPointDetails( rows, point, where ) {
		return filter(
			'pickupPointDetails',
			rows,
			function ( result ) {
				if ( ! Array.isArray( result ) ) {
					return undefined;
				}
				const out = [];
				for ( let i = 0; i < result.length; i++ ) {
					const row = result[ i ];
					if (
						! isPlainObject( row ) ||
						( typeof row.value !== 'string' &&
							typeof row.value !== 'number' )
					) {
						return undefined;
					}
					out.push( {
						label: text( row.label ),
						value: text( row.value ),
					} );
				}
				return out;
			},
			[ point, where ]
		);
	}

	/**
	 * Plain-text line for rows: `label: value` (or just `value`), joined.
	 *
	 * @param {Array}  rows      Rows from pickupPointDetails().
	 * @param {string} separator Row separator.
	 * @return {string} Text; escape it before putting it in HTML.
	 */
	function rowsText( rows, separator ) {
		return rows
			.filter( function ( row ) {
				return row.value !== '';
			} )
			.map( function ( row ) {
				return row.label ? row.label + ': ' + row.value : row.value;
			} )
			.join( separator );
	}

	function finite( value ) {
		return typeof value === 'number' && isFinite( value );
	}

	/**
	 * `shipbg.checkout.mapOptions`.
	 *
	 * Shape: `{ map: {}, center: [lat, lng], zoom, fitBounds: {padding, maxZoom}|null,
	 * tile: { url, options: { attribution } } }`. Invalid parts are ignored
	 * individually.
	 *
	 * @param {Object} options Defaults the surface uses.
	 * @param {Object} context `{surface, ...}` read-only context.
	 * @return {Object} Options.
	 */
	function mapOptions( options, context ) {
		return filter(
			'mapOptions',
			options,
			function ( result ) {
				if ( ! isPlainObject( result ) ) {
					return undefined;
				}
				const out = clone( options );
				if ( isPlainObject( result.map ) ) {
					out.map = clone( result.map );
				}
				if (
					Array.isArray( result.center ) &&
					result.center.length === 2 &&
					result.center.every( finite )
				) {
					out.center = result.center.slice();
				}
				if ( finite( result.zoom ) ) {
					out.zoom = result.zoom;
				}
				if ( result.fitBounds === null ) {
					out.fitBounds = null;
				} else if ( isPlainObject( result.fitBounds ) ) {
					const fit = {};
					if (
						Array.isArray( result.fitBounds.padding ) &&
						result.fitBounds.padding.length === 2 &&
						result.fitBounds.padding.every( finite )
					) {
						fit.padding = result.fitBounds.padding.slice();
					}
					if ( finite( result.fitBounds.maxZoom ) ) {
						fit.maxZoom = result.fitBounds.maxZoom;
					}
					out.fitBounds = Object.assign(
						{},
						options.fitBounds || {},
						fit
					);
				}
				if (
					isPlainObject( result.tile ) &&
					typeof result.tile.url === 'string' &&
					result.tile.url !== ''
				) {
					out.tile = {
						url: result.tile.url,
						options: isPlainObject( result.tile.options )
							? clone( result.tile.options )
							: out.tile.options,
					};
				}
				return out;
			},
			[ context ]
		);
	}

	const KNOWN_POINT_KEYS = [
		'id',
		'carrier_point_id',
		'name',
		'address',
		'city',
		'carrier',
		'type',
		'lat',
		'lng',
		'extra',
	];

	function extraOf( point ) {
		if ( isPlainObject( point.extra ) ) {
			return point.extra;
		}
		const rest = {};
		Object.keys( point ).forEach( function ( key ) {
			if ( KNOWN_POINT_KEYS.indexOf( key ) === -1 ) {
				rest[ key ] = point[ key ];
			}
		} );
		return rest;
	}

	/**
	 * `shipbg.checkout.pickupPoints` — hide/reorder only. Callbacks get a display
	 * projection; the accepted ids are mapped back to the ORIGINAL point objects,
	 * so no content can change. An id that was not in the input (or a duplicate)
	 * rejects the whole result.
	 *
	 * @param {Array}  points  Points with an `id`.
	 * @param {Object} context `{surface, view, carrier?}`.
	 * @return {Array} Subset of `points` (original objects).
	 */
	function pickupPoints( points, context ) {
		const wpHooks = hooks();
		if (
			! wpHooks ||
			( typeof wpHooks.hasFilter === 'function' &&
				! wpHooks.hasFilter( FILTER_NS + 'pickupPoints' ) )
		) {
			return points;
		}
		const byId = new Map();
		points.forEach( function ( point ) {
			byId.set( String( point.id ), point );
		} );
		const display = points.map( function ( point ) {
			return {
				id: String( point.id ),
				carrier_point_id: text( point.carrier_point_id ),
				name: text( point.name ),
				address: text( point.address ),
				city: text( point.city ),
				carrier: text( point.carrier ),
				type: text( point.type ),
				lat: finite( point.lat ) ? point.lat : null,
				lng: finite( point.lng ) ? point.lng : null,
				extra: extraOf( point ),
			};
		} );
		const result = run( 'pickupPoints', display, [ context ] );
		if ( result === REJECTED ) {
			return points;
		}
		const seen = new Set();
		const out = [];
		const valid =
			Array.isArray( result ) &&
			result.every( function ( item ) {
				const id = item ? String( item.id ) : '';
				if ( ! byId.has( id ) || seen.has( id ) ) {
					return false;
				}
				seen.add( id );
				out.push( byId.get( id ) );
				return true;
			} );
		if ( ! valid ) {
			warn(
				FILTER_NS +
					'pickupPoints may only hide or reorder the given points; ignored.'
			);
			return points;
		}
		return out;
	}

	// ---------------------------------------------------------------------
	// Snapshots (shape shared by events and filter arguments)
	// ---------------------------------------------------------------------

	function optionSnapshot( option ) {
		return {
			id: text( option.id ),
			carrier: text( option.carrier ),
			delivery_type: text( option.delivery_type ),
			label: text( option.label ),
			amount: finite( option.amount ) ? option.amount : null,
			currency: option.currency ? text( option.currency ) : null,
		};
	}

	function pickupPointSnapshot( point ) {
		return {
			id: text( point.id ),
			name: text( point.name ),
			address: text( point.address ),
			city: text( point.city ),
			type: text( point.type ),
		};
	}

	root.ShipBGExtend = Object.freeze( {
		emit,
		labels,
		optionTitle,
		pickupPointDetails,
		rowsText,
		mapOptions,
		pickupPoints,
		optionSnapshot,
		pickupPointSnapshot,
	} );
} )( window );
