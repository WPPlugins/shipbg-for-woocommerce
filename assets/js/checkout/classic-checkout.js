/* global jQuery, L, OverlappingMarkerSpiderfier */

// ShipBG classic checkout integration.
//
// Architectural contract
// ----------------------
//   • The hidden form inputs rendered inside `#shipbg-delivery-container`
//     (shipbg_delivery_type, shipbg_pickup_point_id, shipbg_carrier_point_id,
//     shipbg_pickup_point_name, shipbg_selected_option_id) are the *only*
//     source of truth for the current selection. WooCommerce serializes them
//     on every update_checkout AJAX call; the server parses them back into the
//     session before recalculating shipping rates.
//
//   • The PHP side (ClassicCheckoutHandler) renders the recommendations, the
//     delivery-type toggle, and the "selected" highlight inside the WC review
//     order fragment. This file never generates delivery UI HTML — it only
//     reads server-rendered markup, binds event listeners, and drives changes
//     back through update_checkout.
//
//   • There is no custom session endpoint. Selection changes flow:
//        user clicks   → SelectionController.select(id)
//                      → hidden inputs updated, matching WC radio checked
//                      → $(body).trigger('update_checkout')
//                      → WC AJAX posts form data
//                      → woocommerce_checkout_update_order_review syncs session
//                      → rates recalculated, review fragment re-rendered
//                      → updated_checkout event fires
//                      → SelectionController.sync() re-reads fragment, modules repaint
( function ( $ ) {
	'use strict';

	const params = window.shipbg_checkout_params || {};
	const extend = window.ShipBGExtend;
	const SURFACE = 'classic';
	let filteredLabels = null;

	function emit( name, detail ) {
		extend.emit( name, Object.assign( { surface: SURFACE }, detail ) );
	}

	function optionSnapshot( option ) {
		const price = ( option && option.price ) || {};
		return extend.optionSnapshot( {
			id: option.id,
			carrier: option.carrier,
			delivery_type: option.delivery_type,
			label: option.location_name || option.name || option.carrier,
			amount: Number.isFinite( Number( price.amount ) )
				? Number( price.amount )
				: null,
			currency: price.currency,
		} );
	}

	// A synthetic composite id (`carrier:service:type:pointId`) has no option
	// in the list until the next /checkout/options round-trip.
	function optionFromId( id, options ) {
		const found = options.findOption( id );
		if ( found ) {
			return optionSnapshot( found );
		}
		const parts = String( id ).split( ':' );
		return extend.optionSnapshot( {
			id,
			carrier: parts[ 0 ],
			delivery_type: parts[ 2 ],
		} );
	}

	function detailText( rows, snapshot, view, separator ) {
		return extend.rowsText(
			extend.pickupPointDetails( rows, snapshot, {
				surface: SURFACE,
				view,
			} ),
			separator
		);
	}

	// ---------------------------------------------------------------------
	// Utilities
	// ---------------------------------------------------------------------

	// Text for an HTML string, inside an element or a quoted attribute. Every
	// value from the catalog, the geocoder or the customer goes through it;
	// Leaflet popups and tooltips given a string render it as HTML too.
	function esc( str ) {
		return String( str === null || str === undefined ? '' : str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function optionCoordinates( option ) {
		return option && option.coordinates ? option.coordinates : null;
	}

	function isPickupDeliveryOption( option ) {
		return [ 'office', 'locker', 'postbox' ].includes(
			String( ( option && option.delivery_type ) || '' )
		);
	}

	const PICKUP_TYPE_WILDCARD = 'pickup';

	function matchesPickupType( optionDeliveryType, markerType ) {
		const o = String( optionDeliveryType || '' ).toLowerCase();
		const m = String( markerType || '' ).toLowerCase();
		if ( o === '' || m === '' ) {
			return false;
		}
		return o === m || o === PICKUP_TYPE_WILDCARD;
	}

	// Mirrors ServiceSelectionContract::lists_every_service(): contract ids are
	// ISO dates, so string order is contract order.
	const EVERY_SERVICE_SINCE = '2026-10-28';

	function listsEveryService( options ) {
		const version = String( ( options && options._api_version ) || '' );
		return version !== '' && version >= EVERY_SERVICE_SINCE;
	}

	function label( key, fallback ) {
		if ( ! filteredLabels ) {
			filteredLabels = extend.labels( params.labels || {} );
		}
		return filteredLabels[ key ] || fallback || '';
	}

	/**
	 * Replace the visible text of an element with `value`, keeping child
	 * elements (icons). Text only, never HTML.
	 *
	 * @param {Element} el    Element holding the text.
	 * @param {string}  value New text.
	 */
	function setElementText( el, value ) {
		const nodes = Array.prototype.filter.call(
			el.childNodes,
			function ( child ) {
				return child.nodeType === 3 && child.nodeValue.trim() !== '';
			}
		);
		if ( nodes.length ) {
			const node = nodes[ nodes.length - 1 ];
			const lead = node.nodeValue.match( /^\s*/ )[ 0 ];
			const trail = node.nodeValue.match( /\s*$/ )[ 0 ];
			node.nodeValue = lead + value + trail;
		} else if ( ! el.children.length ) {
			el.textContent = value;
		}
	}

	// Server-rendered (templates/checkout/*.php) elements showing a published
	// label key: [ selector, key, attribute or '' for text ].
	const SERVER_LABEL_TARGETS = [
		[ '.shipbg-pickup-autocomplete', 'search_placeholder', 'placeholder' ],
		[ '.shipbg-pickup-search .shipbg-browse-map-btn', 'browse_map', '' ],
		[ '#shipbg-map-modal-title', 'select_point', '' ],
		[ '#shipbg-map-modal .shipbg-map-close', 'close', 'aria-label' ],
		[ '.shipbg-smart-search-input', 'search_or_address', 'placeholder' ],
		[ '.shipbg-map-search-btn', 'search', '' ],
		[ '.shipbg-toggle-list', 'list', '' ],
		[ '.shipbg-toggle-map', 'map', '' ],
		[ '.shipbg-no-options', 'no_options', '' ],
	];

	/**
	 * Apply the filtered `shipbg.checkout.labels` to server-rendered markup.
	 * A key is touched only when the filter changed it from the PHP value, so
	 * with no callback the PHP output stays exactly as rendered.
	 */
	function applyServerLabels() {
		const original = params.labels || {};
		SERVER_LABEL_TARGETS.forEach( function ( target ) {
			const value = label( target[ 1 ] );
			if ( value === '' || value === original[ target[ 1 ] ] ) {
				return;
			}
			$( target[ 0 ] ).each( function () {
				if ( target[ 2 ] ) {
					this.setAttribute( target[ 2 ], value );
				} else {
					setElementText( this, value );
				}
			} );
		} );
		$( '.shipbg-recommendation__tag' ).each( function () {
			const tag = $( this )
				.closest( '.shipbg-recommendation' )
				.attr( 'data-tag' );
			const value = tag ? label( 'tag_' + tag ) : '';
			if ( value !== '' && value !== original[ 'tag_' + tag ] ) {
				setElementText( this, value );
			}
		} );
	}

	/**
	 * Country of the address the order ships to. Sent with every pickup-point
	 * search so points abroad (Speedy's partner lockers) are left out.
	 *
	 * @return {string} Two-letter country code, '' while none is chosen.
	 */
	function deliveryCountry() {
		const section = $( '#ship-to-different-address-checkbox' ).is(
			':checked'
		)
			? 'shipping'
			: 'billing';

		return String( $( '#' + section + '_country' ).val() || '' ).trim();
	}

	function pickupPointValue() {
		return String( $( '#shipbg_pickup_point_id' ).val() || '' );
	}

	// An office or locker belongs to the delivery locality it was chosen in:
	// the shipping fields when "Ship to a different address" is checked,
	// otherwise billing. The tracker (utils/pickup-locality.js) holds the rule.
	const pickupLocality = window.ShipBGPickupLocality.create( {
		readLocality() {
			const section = $( '#ship-to-different-address-checkbox' ).is(
				':checked'
			)
				? 'shipping'
				: 'billing';

			return {
				city: $( '#' + section + '_city' ).val(),
				postcode: $( '#' + section + '_postcode' ).val(),
			};
		},
		readPoint: pickupPointValue,
		clear() {
			SelectionController.clearPickup();
		},
	} );

	function carrierIcon( carrier ) {
		const icons = params.carrier_icons || {};
		return icons[ carrier ] || '';
	}

	// Carrier slug → display name from CarrierService (e.g. "Econt Express");
	// an unknown slug is shown as it is.
	function carrierName( carrier ) {
		const names = params.carrier_names || {};
		return names[ carrier ] || carrier;
	}

	const CARRIER_MAP_OFFSETS = {
		econt: { lat: 0.00005, lng: 0 },
		speedy: { lat: -0.00005, lng: 0 },
		boxnow: { lat: 0, lng: 0.00007 },
		sameday: { lat: 0, lng: -0.00007 },
		postone: { lat: 0.000035, lng: 0.00005 },
		bgpost: { lat: -0.000035, lng: 0.00005 },
		a1post: { lat: 0.000035, lng: -0.00005 },
	};

	function carrierMapOffset( carrier ) {
		return (
			CARRIER_MAP_OFFSETS[ String( carrier || '' ).toLowerCase() ] || {
				lat: 0,
				lng: 0,
			}
		);
	}

	function normaliseSearchText( value ) {
		return String( value || '' )
			.toLowerCase()
			.replace( /\s+/g, ' ' )
			.trim();
	}

	function looksLikePickupDisplayLabel( value ) {
		return /^to\s+(office|pickup(?:\s+point)?|locker)\s*:/i.test(
			String( value || '' ).trim()
		);
	}

	function formatAddressFeature( feature ) {
		const p = ( feature && feature.properties ) || {};
		const streetBits = [];
		if ( p.street ) streetBits.push( p.street );
		if ( p.housenumber ) streetBits.push( p.housenumber );
		const street = streetBits.join( ' ' );
		const locality = p.city || p.town || p.village || p.county || '';
		const primary = street || p.name || '';
		return primary && locality
			? primary + ', ' + locality
			: primary || locality;
	}

	function buildAddressResultHtml( feature ) {
		const geom =
			( feature && feature.geometry && feature.geometry.coordinates ) ||
			null;
		if ( ! geom || geom.length < 2 ) {
			return '';
		}
		const lng = geom[ 0 ];
		const lat = geom[ 1 ];
		const display = formatAddressFeature( feature );
		if ( ! display ) {
			return '';
		}
		const p = feature.properties || {};
		const detailParts = [];
		if ( p.postcode ) detailParts.push( p.postcode );
		if ( p.country && p.country !== ( p.city || p.town || '' ) ) {
			detailParts.push( p.country );
		}
		const detail = detailParts.join( ' · ' );
		return (
			'<div class="shipbg-search-result-item shipbg-search-location"' +
			' data-type="address"' +
			' data-lat="' +
			esc( lat ) +
			'"' +
			' data-lng="' +
			esc( lng ) +
			'"' +
			' data-display="' +
			esc( display ) +
			'">' +
			'<div class="shipbg-search-result-icon">&#128205;</div>' +
			'<div>' +
			'<div class="shipbg-search-result-name">' +
			esc( display ) +
			'</div>' +
			( detail
				? '<div class="shipbg-search-result-detail">' +
				  esc( detail ) +
				  '</div>'
				: '' ) +
			'</div></div>'
		);
	}

	// ---------------------------------------------------------------------
	// SelectionController — reads/writes the hidden inputs (source of truth).
	// ---------------------------------------------------------------------

	const SelectionController = {
		_options: {},
		_lastAutoSelectedId: '',
		_suppressShippingMethodChange: false,
		_lastLoadedHash: null,
		_lastFallbackHash: '',
		_lastConfirmedKey: '',

		init() {
			this.readOptions();
		},

		readOptions() {
			const $container = $( '#shipbg-delivery-container' );
			if ( ! $container.length ) {
				this._options = {};
				return;
			}
			const raw = $container.attr( 'data-options' );
			if ( ! raw ) {
				this._options = {};
				return;
			}
			try {
				this._options = JSON.parse( raw );
			} catch ( e ) {
				this._options = {};
			}
		},

		getOptions() {
			return this._options || {};
		},

		getDeliveryType() {
			return $( '#shipbg_delivery_type' ).val() || 'address';
		},

		getSelectedId() {
			return $( '#shipbg_selected_option_id' ).val() || '';
		},

		findOption( id ) {
			if ( id === '' || id === null || id === undefined ) {
				return null;
			}
			const stringId = String( id );
			const groups = [ 'home_options', 'pickup_options' ];
			for ( let g = 0; g < groups.length; g++ ) {
				const list = this._options[ groups[ g ] ] || [];
				for ( let i = 0; i < list.length; i++ ) {
					if ( list[ i ] && String( list[ i ].id ) === stringId ) {
						return list[ i ];
					}
				}
			}
			return null;
		},

		/**
		 * Select an option because the customer chose it.
		 *
		 * @param {string|number} optionId
		 */
		selectByCustomer( optionId ) {
			this.readOptions();
			const option = this.findOption( optionId );
			if ( ! option ) {
				return;
			}
			const snapshot = optionSnapshot( option );
			emit( 'option-selected', {
				option_id: snapshot.id,
				carrier: snapshot.carrier,
				delivery_type: snapshot.delivery_type,
			} );
			this.select( optionId );
		},

		/**
		 * The `wcMethod` radio of the package where ShipBG is chosen. Before
		 * ShipBG is chosen anywhere it is the only package that offers the
		 * method. Another method the customer chose on another package of a
		 * split cart stays chosen; with several candidate packages none is guessed.
		 *
		 * @param {string} wcMethod
		 * @return {jQuery} The radio to check, or an empty set.
		 */
		shipbgPackageRadios( wcMethod ) {
			const methodOf = ( el ) => ( el.value || '' ).split( ':' )[ 0 ];
			const isShipbg = ( el ) =>
				'shipbg' === methodOf( el ) ||
				0 === methodOf( el ).indexOf( 'shipbg_' );
			// A package with a single rate renders it as a hidden input.
			const isChosen = ( el ) => el.checked || 'hidden' === el.type;
			const packages = {};
			$( 'input[name^="shipping_method"]' ).each( function () {
				( packages[ this.name ] = packages[ this.name ] || [] ).push(
					this
				);
			} );
			const all = Object.values( packages );
			const chosen = all.filter( ( radios ) =>
				radios.some( ( el ) => isChosen( el ) && isShipbg( el ) )
			);
			const candidates = chosen.length
				? chosen
				: all.filter( ( radios ) =>
						radios.some( ( el ) => methodOf( el ) === wcMethod )
				  );
			if ( 1 !== candidates.length ) {
				return $();
			}
			return $(
				candidates[ 0 ].filter( ( el ) => methodOf( el ) === wcMethod )
			);
		},

		/**
		 * Select a delivery option. Writes hidden inputs and triggers update_checkout.
		 *
		 * @param {string|number} optionId
		 */
		select( optionId ) {
			this.readOptions();
			const option = this.findOption( optionId );
			if ( ! option ) {
				return;
			}

			const isPickup = isPickupDeliveryOption( option );
			const wcMethod = isPickup
				? 'shipbg_pickup_point'
				: 'shipbg_to_address';
			const deliveryType = isPickup ? 'pickup' : 'address';

			$( '#shipbg_delivery_type' ).val( deliveryType );
			$( '#shipbg_selected_option_id' ).val( String( option.id ) );

			if ( isPickup ) {
				const carrierPointId =
					option.pickup_point_id ||
					( option.metadata && option.metadata.pickup_point_id ) ||
					( option.metadata && option.metadata.carrier_point_id ) ||
					'';
				const name = option.location_name || option.name || '';
				const address = option.address || '';
				const composedName = address ? name + ', ' + address : name;
				$( '#shipbg_pickup_point_id' ).val( String( option.id ) );
				$( '#shipbg_carrier_point_id' ).val( String( carrierPointId ) );
				$( '#shipbg_pickup_point_name' ).val( composedName );
			} else {
				$( '#shipbg_pickup_point_id' ).val( '' );
				$( '#shipbg_carrier_point_id' ).val( '' );
				$( '#shipbg_pickup_point_name' ).val( '' );
			}
			pickupLocality.bind();

			// Check the matching WC shipping method radio (if present) — .trigger('change')
			// lets WooCommerce's own handler fire update_checkout. If the radio was already
			// checked, the change event is a no-op, so we trigger update_checkout ourselves.
			const $radios = this.shipbgPackageRadios( wcMethod );
			if ( ! $radios.length ) {
				$( document.body ).trigger( 'update_checkout' );
				return;
			}
			const wasAlreadyChecked = $radios.filter( ':checked' ).length > 0;
			$radios.prop( 'checked', true );
			if ( wasAlreadyChecked ) {
				$( document.body ).trigger( 'update_checkout' );
			} else {
				this._suppressShippingMethodChange = true;
				try {
					$radios.trigger( 'change' );
				} finally {
					this._suppressShippingMethodChange = false;
				}
			}
		},

		selectPickupAtPoint( spec ) {
			const carrier = spec && spec.carrier ? String( spec.carrier ) : '';
			const type = spec && spec.type ? String( spec.type ) : '';
			const pointId = spec && spec.pointId ? String( spec.pointId ) : '';
			if ( carrier === '' || type === '' || pointId === '' ) {
				return;
			}

			const list = ( this._options && this._options.pickup_options ) || [];
			// From contract 2026-10-28 on the customer chose a carrier service:
			// the new office keeps it instead of the carrier's first option.
			const selected = listsEveryService( this._options )
				? this.findOption( this.getSelectedId() )
				: null;
			const keepService =
				selected && String( selected.carrier ) === carrier
					? String( selected.service_code || '' )
					: '';
			let template = null;
			for ( let i = 0; i < list.length; i++ ) {
				const o = list[ i ];
				if ( ! o || String( o.carrier ) !== carrier ) {
					continue;
				}
				if ( ! matchesPickupType( o.delivery_type, type ) ) {
					continue;
				}
				if (
					keepService !== '' &&
					String( o.service_code || '' ) !== keepService
				) {
					continue;
				}
				template = o;
				break;
			}

			// Synthetic composite when the carrier hasn't quoted yet (empty
			// service_code segment). Plugin re-resolves by carrier+pickup_point_id
			// after the next /checkout/options round-trip.
			const serviceCode = template ? String( template.service_code || '' ) : '';
			const deliveryType = template
				? String( template.delivery_type || type )
				: type;
			const newOptionId =
				carrier + ':' + serviceCode + ':' + deliveryType + ':' + pointId;

			const pointName = spec.pointName ? String( spec.pointName ) : '';
			const pointAddress = spec.pointAddress
				? String( spec.pointAddress )
				: '';
			const composedName = pointAddress
				? pointName + ', ' + pointAddress
				: pointName;

			emit( 'option-selected', {
				option_id: newOptionId,
				carrier,
				delivery_type: deliveryType,
			} );
			emit( 'pickup-point-selected', {
				carrier,
				pickup_point: extend.pickupPointSnapshot( {
					id: pointId,
					name: pointName,
					address: pointAddress,
					type: deliveryType,
				} ),
			} );

			$( '#shipbg_delivery_type' ).val( 'pickup' );
			$( '#shipbg_selected_option_id' ).val( newOptionId );
			$( '#shipbg_pickup_point_id' ).val( newOptionId );
			$( '#shipbg_carrier_point_id' ).val( pointId );
			$( '#shipbg_pickup_point_name' ).val( composedName );
			pickupLocality.bind();

			const $radios = this.shipbgPackageRadios( 'shipbg_pickup_point' );
			if ( ! $radios.length ) {
				$( document.body ).trigger( 'update_checkout' );
				return;
			}
			const wasAlreadyChecked = $radios.filter( ':checked' ).length > 0;
			$radios.prop( 'checked', true );

			if ( wasAlreadyChecked ) {
				$( document.body ).trigger( 'update_checkout' );
			} else {
				this._suppressShippingMethodChange = true;
				try {
					$radios.trigger( 'change' );
				} finally {
					this._suppressShippingMethodChange = false;
				}
			}
		},

		/**
		 * Drop the office or locker and, only when it is a pickup option, the
		 * selected option. A home or address selection is never cleared.
		 */
		clearPickup() {
			const selectedId = SelectionController.getSelectedId();
			const selected = SelectionController.findOption( selectedId );
			if (
				selectedId &&
				( selectedId === pickupPointValue() ||
					( selected && isPickupDeliveryOption( selected ) ) )
			) {
				emit( 'selection-cleared', { reason: 'address_changed' } );
				$( '#shipbg_selected_option_id' ).val( '' );
				SelectionController._lastAutoSelectedId = '';
				SelectionController._lastConfirmedKey = '';
			}
			$( '#shipbg_pickup_point_id' ).val( '' );
			$( '#shipbg_carrier_point_id' ).val( '' );
			$( '#shipbg_pickup_point_name' ).val( '' );
		},

		/**
		 * Called after WC swaps in the refreshed review fragment.
		 * The fragment is authoritative — re-read the delivery options.
		 */
		onSynced() {
			// The form's delivery locality changed after the request that
			// rendered this fragment was sent: its point belongs to the old
			// locality. Drop it, bind nothing, and let the pending refresh
			// render the new options.
			if ( pickupLocality.isStale() ) {
				pickupLocality.clear();
				return;
			}
			pickupLocality.bindRendered();
			this.readOptions();
			this.announceOptions();
			this.retitleCards();
			applyServerLabels();

			// If we have options but no selection, auto-select the server's
			// top recommendation. Prefer `data-default-id` (rendered by
			// ClassicCheckoutHandler::build_recommendations — Closest for
			// pickup, Cheapest for address) over `list[0]`, which is just
			// whatever order the backend API returned. `_lastAutoSelectedId`
			// prevents an infinite loop if the server keeps rejecting our pick.
			const selectedId = this.getSelectedId();
			if ( ! selectedId ) {
				const defaultId = (
					$( '#shipbg-delivery-container' ).attr(
						'data-default-id'
					) || ''
				).toString();
				let candidate = defaultId && this.findOption( defaultId );
				if ( ! candidate ) {
					const type = this.getDeliveryType();
					const list =
						type === 'pickup'
							? this._options.pickup_options || []
							: this._options.home_options || [];
					candidate = list[ 0 ];
				}
				if (
					candidate &&
					candidate.id &&
					String( candidate.id ) !== this._lastAutoSelectedId
				) {
					this._lastAutoSelectedId = String( candidate.id );
					this.select( candidate.id );
					return;
				}
			} else {
				this._lastAutoSelectedId = selectedId;
			}

			this.announceConfirmed( selectedId );
			$( document.body ).trigger( 'shipbg:synced' );
		},

		allOptions() {
			return ( this._options.home_options || [] ).concat(
				this._options.pickup_options || []
			);
		},

		announceOptions() {
			const all = this.allOptions();
			const hash = all
				.map( function ( o ) {
					return o.id;
				} )
				.join( '|' );
			if ( hash === this._lastLoadedHash ) {
				return;
			}
			const hadOptions = this._lastLoadedHash;
			this._lastLoadedHash = hash;
			if ( all.length ) {
				emit( 'options-loaded', {
					options: all.map( optionSnapshot ),
					count: all.length,
				} );
				if ( this._options.is_fallback ) {
					emit( 'fallback-shown', {
						option_ids: all.map( function ( o ) {
							return String( o.id );
						} ),
					} );
				}
			} else if ( hadOptions ) {
				emit( 'options-loaded', { options: [], count: 0 } );
			}
		},

		announceConfirmed( selectedId ) {
			if ( ! selectedId ) {
				return;
			}
			const pointId = $( '#shipbg_carrier_point_id' ).val() || '';
			const key = selectedId + '|' + pointId;
			if ( key === this._lastConfirmedKey ) {
				return;
			}
			this._lastConfirmedKey = key;
			const snapshot = optionFromId( selectedId, this );
			emit( 'selection-confirmed', {
				option_id: snapshot.id,
				carrier: snapshot.carrier,
				delivery_type: snapshot.delivery_type,
				pickup_point_id: pointId || null,
			} );
		},

		retitleCards() {
			const self = this;
			$( '.shipbg-recommendation' ).each( function () {
				const option = self.findOption( $( this ).attr( 'data-id' ) );
				const nameEl = $( this )
					.find( '.shipbg-recommendation__name' )
					.get( 0 );
				if (
					! option ||
					! nameEl ||
					String( option.id ).indexOf( 'fallback_' ) === 0
				) {
					return;
				}
				const node = Array.prototype.find.call(
					nameEl.childNodes,
					function ( child ) {
						return (
							child.nodeType === 3 && child.nodeValue.trim() !== ''
						);
					}
				);
				if ( ! node ) {
					return;
				}
				const current = node.nodeValue.trim();
				const title = extend.optionTitle(
					current,
					optionSnapshot( option )
				);
				if ( title !== current ) {
					node.nodeValue = title;
				}
			} );
		},
	};

	// ---------------------------------------------------------------------
	// Recommendations — thin click handler (PHP renders the cards).
	// ---------------------------------------------------------------------

	const Recommendations = {
		init() {
			// Native WooCommerce shipping method radios are the delivery-type
			// toggle — when the USER clicks one, clear the current selected
			// option so onSynced auto-picks the top recommendation of the
			// new type. We must NOT wipe when the radio change was caused by
			// SelectionController.select() itself (it triggers `change` to
			// notify WC's own `update_checkout` handler) — otherwise select()
			// erases the option_id it just wrote and onSynced loops forever.
			$( document ).on(
				'change',
				'input[name^="shipping_method"]',
				function () {
					if ( SelectionController._suppressShippingMethodChange ) {
						return;
					}

					const rateId = ( this.value || '' ).split( ':' )[ 0 ];
					if (
						rateId !== 'shipbg_pickup_point' &&
						rateId !== 'shipbg_to_address'
					) {
						return;
					}
					const newType =
						rateId === 'shipbg_pickup_point' ? 'pickup' : 'address';
					$( '#shipbg_delivery_type' ).val( newType );
					if ( newType === 'address' ) {
						$( '#shipbg_pickup_point_id' ).val( '' );
						$( '#shipbg_carrier_point_id' ).val( '' );
						$( '#shipbg_pickup_point_name' ).val( '' );
					}
					if ( SelectionController.getSelectedId() ) {
						emit( 'selection-cleared', {
							reason: 'delivery_type_changed',
						} );
					}
					$( '#shipbg_selected_option_id' ).val( '' );
					SelectionController._lastAutoSelectedId = '';
					SelectionController._lastConfirmedKey = '';
				}
			);

			// An office or locker belongs to the city it was chosen in. The
			// check runs before WooCommerce serializes the form (its
			// update_checkout handler waits on a timer) and before the submit
			// (it fires checkout_place_order with triggerHandler, so the form
			// itself is bound).
			pickupLocality.bind();
			$( document.body ).on( 'update_checkout', pickupLocality.drop );
			$( 'form.checkout' ).on( 'checkout_place_order', function () {
				pickupLocality.drop();
			} );

			$( document )
				.on( 'click', '.shipbg-recommendation', function ( e ) {
					e.preventDefault();
					const id = $( this ).data( 'id' );
					if ( id !== null && id !== undefined && id !== '' ) {
						SelectionController.selectByCustomer( id );
					}
				} )
				.on( 'keydown', '.shipbg-recommendation', function ( e ) {
					if ( e.key === 'Enter' || e.key === ' ' ) {
						e.preventDefault();
						const id = $( this ).data( 'id' );
						if ( id !== null && id !== undefined && id !== '' ) {
							SelectionController.selectByCustomer( id );
						}
					}
				} );

			// Payment-method changes affect shipping pricing (COD surcharges,
			// carriers that forbid COD, etc.). The server-side hook
			// `add_payment_method_to_packages` rolls the chosen payment into
			// the shipping package hash so WC recalculates rates, but that
			// only fires when update_checkout is dispatched — WC doesn't trigger
			// it on its own for payment-method changes. Do it here.
			$( document.body ).on(
				'change',
				'input[name="payment_method"]',
				function () {
					$( document.body ).trigger( 'update_checkout' );
				}
			);
		},
	};

	// ---------------------------------------------------------------------
	// Pickup search (Select2 ajax).
	// ---------------------------------------------------------------------

	const PickupSearch = {
		_searchTimeout: null,
		_searchXhr: null,

		init() {
			const self = this;

			$( document ).on(
				'input',
				'.shipbg-pickup-autocomplete',
				function () {
					self.onInput( $( this ).val() );
				}
			);

			$( document ).on(
				'click',
				'.shipbg-pickup-search-results .shipbg-search-result-item',
				function ( e ) {
					e.preventDefault();
					self.onResultClick( $( this ) );
				}
			);

			$( document ).on( 'click', function ( e ) {
				if (
					! $( e.target ).closest( '.shipbg-pickup-search' ).length
				) {
					$( '.shipbg-pickup-search-results' ).removeClass( 'open' );
				}
			} );
		},

		/**
		 * Called after every updated_checkout — keeps no state, so nothing to
		 * re-sync. Kept as a no-op hook for symmetry with MapModal.onSynced().
		 */
		sync() {},

		onInput( rawQuery ) {
			const query = ( rawQuery || '' ).trim();
			const $results = $( '.shipbg-pickup-search-results' );

			if ( this._searchTimeout ) {
				clearTimeout( this._searchTimeout );
			}
			if ( this._searchXhr && this._searchXhr.abort ) {
				this._searchXhr.abort();
				this._searchXhr = null;
			}

			if ( query.length < 2 ) {
				$results.removeClass( 'open' ).empty();
				return;
			}

			const self = this;
			this._searchTimeout = setTimeout( function () {
				self.fetchResults( query );
			}, 250 );
		},

		/**
		 * AJAX against /pickup-points for the current query only. We don't
		 * forward the billing city — some carriers' backends apply strict
		 * city-string matching and asymmetrically prune whole carriers from
		 * the dropdown (e.g. Speedy disappears when Econt's records happen
		 * to match "varna" literally and Speedy's don't). The query text is
		 * enough; the user can disambiguate with street or office name.
		 *
		 * @param {string} query Raw (non-lowercased) search query.
		 */
		fetchResults( query ) {
			const $results = $( '.shipbg-pickup-search-results' );
			$results
				.addClass( 'open' )
				.html(
					'<div class="shipbg-search-empty">' +
						esc( label( 'searching', 'Searching…' ) ) +
						'</div>'
				);

			const self = this;
			this._searchXhr = $.ajax( {
				url: params.pickup_points_url,
				method: 'GET',
				dataType: 'json',
				headers: { 'X-WP-Nonce': params.rest_nonce || '' },
				data: {
					query,
					recipient_country_code: deliveryCountry(),
					per_page: 15,
				},
			} )
				.done( function ( response ) {
					self.renderResults( response, query );
				} )
				.fail( function ( _jqXHR, textStatus ) {
					if ( textStatus === 'abort' ) {
						return;
					}
					emit( 'pickup-search-failed', { carrier: null } );
					$results.html(
						'<div class="shipbg-search-empty">' +
							esc( label( 'error', 'Search failed' ) ) +
							'</div>'
					);
				} );
		},

		renderResults( response, query ) {
			const $results = $( '.shipbg-pickup-search-results' );
			const payload = ( response && response.data ) || {};
			const items = extend.pickupPoints(
				Array.isArray( payload.items ) ? payload.items : [],
				{ surface: SURFACE, view: 'search' }
			);
			emit( 'pickup-search-completed', {
				carrier: null,
				count: items.length,
			} );

			const rows = items.map( function ( item ) {
				const address = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
				const label = item.name + ( address ? ' — ' + address : '' );
				return buildRemoteResultRowHtml( {
					pointId: item.carrier_point_id || item.id,
					label: label,
					carrier: item.carrier || '',
					type: item.type || '',
					name: item.name || '',
					pointAddress: address,
					address: address,
					city: item.city || '',
					street: item.address || '',
				} );
			} );

			if ( ! rows.length ) {
				$results.html(
					'<div class="shipbg-search-empty">' +
						esc(
							label( 'no_results', 'No results found' ) +
								( query ? ' (' + query + ')' : '' )
						) +
						'</div>'
				);
				return;
			}
			$results.html( rows.join( '' ) );
		},

		onResultClick( $item ) {
			const $results = $( '.shipbg-pickup-search-results' );
			const carrier = String( $item.data( 'carrier' ) || '' );
			const type = String( $item.data( 'type' ) || '' );
			const pointId = String( $item.data( 'point-id' ) || '' );
			if ( carrier && type && pointId ) {
				SelectionController.selectPickupAtPoint( {
					carrier,
					type,
					pointId,
					pointName: String( $item.data( 'point-name' ) || '' ),
					pointAddress: String(
						$item.data( 'point-address' ) || ''
					),
				} );
			}
			$results.removeClass( 'open' ).empty();
			$( '.shipbg-pickup-autocomplete' ).val( '' );
		},
	};

	function buildRemoteResultRowHtml( data ) {
		const carrier = data.carrier || '';
		const icon = carrierIcon( carrier );
		const iconHtml = icon
			? '<img class="shipbg-search-result-icon" src="' +
			  esc( icon ) +
			  '" width="16" height="16" alt="">'
			: '';
		const labelText = data.label || '';
		const address = data.address || '';
		const pointName = data.name || labelText;
		const pointAddress = data.pointAddress || address;
		const detail = detailText(
			[
				{ label: '', value: address },
				{ label: '', value: carrierName( carrier ) },
			],
			extend.pickupPointSnapshot( {
				id: data.pointId,
				name: pointName,
				address: data.street,
				city: data.city,
				type: data.type,
			} ),
			'search-result',
			' · '
		);
		return (
			'<button type="button" class="shipbg-search-result-item"' +
			' data-testid="shipbg-pickup-result"' +
			' data-point-id="' + esc( data.pointId ) + '"' +
			' data-carrier="' + esc( carrier ) + '"' +
			' data-type="' + esc( data.type || '' ) + '"' +
			' data-point-name="' + esc( pointName ) + '"' +
			' data-point-address="' + esc( pointAddress ) + '"' +
			'>' +
			iconHtml +
			'<div class="shipbg-search-result-body">' +
			'<div class="shipbg-search-result-name">' +
			esc( labelText ) +
			'</div>' +
			'<div class="shipbg-search-result-detail">' +
			esc( detail ) +
			'</div>' +
			'</div>' +
			'</button>'
		);
	}

	// ---------------------------------------------------------------------
	// Map modal — Leaflet.
	// ---------------------------------------------------------------------

	const MapModal = {
		map: null,
		markers: [],
		userMarker: null,
		oms: null,
		_loadedPointIds: {},
		_lastBoundsHash: '',
		_lazyLoading: false,
		_lazyTimeout: null,
		_lastOptionsHash: '',
		_smartSearchTimeout: null,
		_smartSearchReq: null,

		init() {
			const self = this;

			$( document ).on(
				'click',
				'.shipbg-browse-map-btn, .shipbg-show-all-points',
				function ( e ) {
					e.preventDefault();
					self.open();
				}
			);

			$( document ).on(
				'click',
				'.shipbg-map-close, .shipbg-map-overlay',
				function ( e ) {
					e.preventDefault();
					self.close();
				}
			);

			$( document ).on(
				'click',
				'#shipbg-map-modal .shipbg-point-item',
				function () {
					self.onSidebarItemClick( $( this ).data( 'id' ) );
				}
			);

			$( document ).on(
				'click',
				'.shipbg-point-select-btn, .shipbg-map-select-btn',
				function ( e ) {
					e.stopPropagation();
					const $btn = $( this );
					const carrier = $btn.data( 'carrier' );
					const type = $btn.data( 'type' );
					const pointId = $btn.data( 'point-id' );
					if ( carrier && type && pointId ) {
						SelectionController.selectPickupAtPoint( {
							carrier: String( carrier ),
							type: String( type ),
							pointId: String( pointId ),
							pointName: String( $btn.data( 'point-name' ) || '' ),
							pointAddress: String(
								$btn.data( 'point-address' ) || ''
							),
						} );
						self.close();
					}
				}
			);

			$( document ).on(
				'click',
				'.shipbg-map-toggle button',
				function () {
					const view = $( this ).data( 'view' );
					self.toggleView( view );
				}
			);

			$( document ).on(
				'input',
				'.shipbg-smart-search-input',
				function () {
					self.onSmartSearch( $( this ).val() );
				}
			);

			// Enter key → geocode the typed query directly.
			$( document ).on(
				'keydown',
				'.shipbg-smart-search-input',
				function ( e ) {
					if ( e.key === 'Enter' ) {
						e.preventDefault();
						self.searchOrActivate( $( this ).val() );
					}
				}
			);

			$( document ).on(
				'click',
				'.shipbg-map-search-btn',
				function ( e ) {
					e.preventDefault();
					self.searchOrActivate( $( '.shipbg-smart-search-input' ).val() );
				}
			);

			$( document ).on(
				'click',
				'.shipbg-smart-search-results .shipbg-search-result-item',
				function () {
					self.onSmartSearchResult( $( this ) );
				}
			);

			$( document ).on( 'click', function ( e ) {
				if (
					! $( e.target ).closest(
						'.shipbg-map-smart-search, .shipbg-smart-search-results'
					).length
				) {
					$( '.shipbg-smart-search-results' ).removeClass( 'open' );
				}
			} );

			$( document ).on( 'keydown', function ( e ) {
				if (
					e.key === 'Escape' &&
					$( '#shipbg-map-modal' ).is( ':visible' )
				) {
					self.close();
				}
			} );
		},

		open() {
			const address = $( '#billing_address_1' ).val() || '';
			const city = $( '#billing_city' ).val() || '';
			const prefill = [ address, city ].filter( Boolean ).join( ', ' );

			$( '#shipbg-map-modal' ).show();
			$( 'body' ).addClass( 'shipbg-map-open' );
			emit( 'map-opened', { carrier: null } );
			this.initLeaflet();
			$( '.shipbg-smart-search-input' ).val( prefill );
			this.setMobileView( 'list' );
			this.focusSelected();
		},

		close() {
			const wasOpen = $( '#shipbg-map-modal' ).is( ':visible' );
			$( '#shipbg-map-modal' ).hide();
			if ( wasOpen ) {
				emit( 'map-closed', { carrier: null } );
			}
			$( 'body' ).removeClass( 'shipbg-map-open' );
		},

		toggleView( view ) {
			$( '.shipbg-map-toggle button' ).removeClass( 'active' );
			$( '.shipbg-map-toggle [data-view="' + view + '"]' ).addClass(
				'active'
			);
			$( '.shipbg-map-body' ).attr( 'data-view', view );
			if ( view === 'map' && this.map ) {
				const self = this;
				setTimeout( function () {
					self.map.invalidateSize();
				}, 100 );
			}
		},

		setMobileView( view ) {
			if ( window.innerWidth > 768 ) {
				return;
			}
			this.toggleView( view );
		},

		initLeaflet() {
			if ( typeof L === 'undefined' ) {
				return;
			}

			const options = SelectionController.getOptions();
			const points = options.pickup_options || [];
			if ( ! points.length ) {
				$( '#shipbg-map-modal .shipbg-map-points-list' ).html(
					'<p class="shipbg-map-empty">' +
						esc( label( 'no_options' ) ) +
						'</p>'
				);
				return;
			}

			const pointsHash = points
				.map( function ( p ) {
					return p.id;
				} )
				.join( '|' );

			if ( this.map && pointsHash === this._lastOptionsHash ) {
				this.map.invalidateSize();
				this.renderSidebar();
				return;
			}
			this._lastOptionsHash = pointsHash;

			if ( this.map ) {
				this.map.remove();
				this.map = null;
				this.markers = [];
				this.userMarker = null;
				this.oms = null;
			}

			const customerCoords = options.customer_coordinates || null;
			const customerLat = customerCoords && customerCoords.latitude;
			const customerLng = customerCoords && customerCoords.longitude;
			const bounds = [];
			if ( customerLat && customerLng ) {
				bounds.push( [ customerLat, customerLng ] );
			}

			const sorted = points.slice().sort( function ( a, b ) {
				const da =
					typeof a.distance_meters === 'number'
						? a.distance_meters
						: 9e9;
				const db =
					typeof b.distance_meters === 'number'
						? b.distance_meters
						: 9e9;
				return da - db;
			} );
			sorted.slice( 0, 5 ).forEach( function ( p ) {
				const coords = optionCoordinates( p );
				if ( coords && coords.latitude && coords.longitude ) {
					bounds.push( [ coords.latitude, coords.longitude ] );
				}
			} );

			const mapOptions = extend.mapOptions(
				{
					map: {},
					center: bounds.length === 1 ? bounds[ 0 ] : [ 42.6977, 23.3219 ],
					zoom: bounds.length === 1 ? 15 : 12,
					fitBounds:
						bounds.length > 1
							? { padding: [ 30, 30 ], maxZoom: 16 }
							: null,
					tile: {
						url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
						options: { attribution: '© OpenStreetMap' },
					},
				},
				{ surface: SURFACE, view: 'map', point_count: points.length }
			);
			this.map = L.map( 'shipbg-leaflet-map', mapOptions.map );
			this.map.setView( mapOptions.center, mapOptions.zoom );
			if ( mapOptions.fitBounds && bounds.length > 1 ) {
				this.map.fitBounds(
					L.latLngBounds( bounds ),
					mapOptions.fitBounds
				);
			}

			L.tileLayer(
				mapOptions.tile.url,
				mapOptions.tile.options
			).addTo( this.map );

			this.oms =
				typeof OverlappingMarkerSpiderfier === 'function'
					? new OverlappingMarkerSpiderfier( this.map, {
							keepSpiderfied: true,
							nearbyDistance: 20,
							circleSpiralSwitchover: 9,
					  } )
					: null;
			if ( this.oms ) {
				this.map.off( 'click' );
				this.oms.addListener( 'click', function ( marker ) {
					marker.openPopup();
				} );
				this.oms.addListener( 'spiderfy', function ( markers ) {
					markers.forEach( function ( m ) {
						if ( m._icon && m._icon.classList ) {
							m._icon.classList.add( 'oms-spiderfied' );
						}
					} );
				} );
				this.oms.addListener( 'unspiderfy', function ( markers ) {
					markers.forEach( function ( m ) {
						if ( m._icon && m._icon.classList ) {
							m._icon.classList.remove( 'oms-spiderfied' );
						}
					} );
				} );
			}

			if ( customerLat && customerLng ) {
				this.userMarker = L.marker( [ customerLat, customerLng ], {
					icon: this.pulseIcon(),
					zIndexOffset: 1000,
				} )
					.addTo( this.map )
					.bindTooltip(
						esc( label( 'you_are_here', 'You are here' ) ),
						{
							permanent: true,
							direction: 'top',
							offset: [ 0, -12 ],
							className: 'shipbg-customer-tooltip',
						}
					);
			}

			this.markers = [];
			this._loadedPointIds = {};
			const self = this;

			this._lastBoundsHash = '';
			this._lazyLoading = false;
			this.map.on( 'moveend', function () {
				if ( self._lazyLoading ) {
					return;
				}
				if ( self._lazyTimeout ) {
					clearTimeout( self._lazyTimeout );
				}
				self._lazyTimeout = setTimeout( function () {
					self.lazyLoadPoints();
				}, 500 );
			} );

			this.renderSidebar();
			this.lazyLoadPoints();
		},

		renderSidebar() {
			const selectedId = SelectionController.getSelectedId();
			const selectedCarrierPointId =
				$( '#shipbg_carrier_point_id' ).val() || '';
			let html = '';
			this.markers.forEach( function ( m ) {
				const option = m.option || {};
				const pointName = option.location_name || option.name || '';
				const pointAddress = option.address || '';
				const carrier = option.carrier || '';
				const type = option.delivery_type || '';
				const pointId = option.pickup_point_id || m.id || '';
				const isSelected =
					( selectedId && String( m.id ) === String( selectedId ) ) ||
					( !! selectedCarrierPointId &&
						String( pointId ) === String( selectedCarrierPointId ) );
				html += pointListItemHtml( {
					id: m.id,
					name: pointName,
					address: mapPointAddressText(
						pointId,
						pointName,
						pointAddress,
						type,
						'sidebar'
					),
					carrier,
					carrierType: type,
					pointId,
					pointName,
					pointAddress,
					iconSrc: m.carrierIcon || carrierIcon( carrier ),
					distanceText: option.distance_formatted || '',
					isSelected: !! isSelected,
				} );
			} );
			$( '#shipbg-map-modal .shipbg-map-points-list' ).html( html );
		},

		buildPinIcon( iconSrc, isSelected ) {
			if ( ! iconSrc ) {
				return new L.Icon.Default();
			}
			return L.divIcon( {
				className:
					'shipbg-carrier-pin' + ( isSelected ? ' selected' : '' ),
				html:
					'<div class="shipbg-pin-body"><img src="' +
					iconSrc +
					'" alt=""></div><div class="shipbg-pin-tip"></div>',
				iconSize: [ 36, 44 ],
				iconAnchor: [ 18, 44 ],
				popupAnchor: [ 0, -44 ],
			} );
		},

		pulseIcon() {
			return L.divIcon( {
				className: 'shipbg-customer-marker',
				html: '<div class="shipbg-pulse-ring"></div><div class="shipbg-pulse-dot"></div>',
				iconSize: [ 24, 24 ],
				iconAnchor: [ 12, 12 ],
			} );
		},

		focusSelected() {
			const selectedId = SelectionController.getSelectedId();
			if ( ! selectedId ) {
				return;
			}
			let match = null;
			for ( let i = 0; i < this.markers.length; i++ ) {
				if ( String( this.markers[ i ].id ) === String( selectedId ) ) {
					match = this.markers[ i ];
					break;
				}
			}
			if ( ! match || ! this.map ) {
				return;
			}
			this.map.setView( match.marker.getLatLng(), 16 );
			match.marker.openPopup();

			const $item = $(
				'#shipbg-map-modal .shipbg-point-item[data-id="' +
					selectedId +
					'"]'
			);
			if ( $item.length && $item[ 0 ].scrollIntoView ) {
				$item.addClass( 'selected' );
				$item[ 0 ].scrollIntoView( {
					behavior: 'smooth',
					block: 'center',
				} );
			}
		},

		onSidebarItemClick( id ) {
			let match = null;
			for ( let i = 0; i < this.markers.length; i++ ) {
				if ( String( this.markers[ i ].id ) === String( id ) ) {
					match = this.markers[ i ];
					break;
				}
			}
			if ( ! match || ! this.map ) {
				return;
			}
			$( '#shipbg-map-modal .shipbg-point-item' ).removeClass(
				'selected'
			);
			$(
				'#shipbg-map-modal .shipbg-point-item[data-id="' + id + '"]'
			).addClass( 'selected' );
			this.map.setView( match.marker.getLatLng(), 15 );
			match.marker.openPopup();
		},

		onSmartSearch( query ) {
			const $results = $( '.shipbg-smart-search-results' );

			if ( this._smartSearchTimeout ) {
				clearTimeout( this._smartSearchTimeout );
			}
			if ( ! query || query.length < 2 ) {
				$results.removeClass( 'open' ).empty();
				return;
			}

			const self = this;
			this._smartSearchTimeout = setTimeout( function () {
				$results
					.addClass( 'open' )
					.html(
						'<div class="shipbg-search-loading">' +
							esc( label( 'searching', 'Searching...' ) ) +
							'</div>'
					);

				const country = $( '#billing_country' ).val() || '';
				const addressUrl = params.autocomplete_url || params.geocode_url;
				const addressReq = addressUrl
					? $.ajax( {
							url: addressUrl,
							method: 'GET',
							dataType: 'json',
							headers: { 'X-WP-Nonce': params.rest_nonce || '' },
							data: {
								q: query,
								country,
								limit: 5,
							},
					  } )
					: $.Deferred().resolve( null ).promise();

				const officeReq = $.ajax( {
					url: params.pickup_points_url,
					method: 'GET',
					dataType: 'json',
					headers: { 'X-WP-Nonce': params.rest_nonce || '' },
					data: {
						query,
						recipient_country_code: deliveryCountry(),
						per_page: 8,
					},
				} );

				$.when( addressReq, officeReq ).then(
					function ( addrResult, officeResult ) {
						const addrPayload =
							addrResult &&
							addrResult[ 0 ] &&
							addrResult[ 0 ].data
								? addrResult[ 0 ].data
								: {};
						const addrFeatures = addrPayload.features || [];

						const officeResponse =
							officeResult && officeResult[ 0 ];
						const officePayload =
							( officeResponse && officeResponse.data ) || {};
						const officeItems = extend.pickupPoints(
							Array.isArray( officePayload.items )
								? officePayload.items
								: [],
							{ surface: SURFACE, view: 'map-search' }
						);
						emit( 'pickup-search-completed', {
							carrier: null,
							count: officeItems.length,
						} );
						const officeDropdown = officeItems.map( function ( i ) {
							return {
								id: i.carrier_point_id || i.id,
								label:
									( i.name || '' ) +
									( i.city || i.address
										? ' — ' +
										  ( i.city ? i.city + ', ' : '' ) +
										  ( i.address || '' )
										: '' ),
							};
						} );
						const officeMarkers = officeItems.map( function ( i ) {
							const address =
								( i.city ? i.city + ', ' : '' ) +
								( i.address || '' );
							return {
								id: i.carrier_point_id || i.id,
								carrier: i.carrier || '',
								pickupType: i.type || '',
								pointName: i.name || '',
								pointAddress: address,
								lat: i.lat || i.latitude || '',
								lng: i.lng || i.longitude || '',
							};
						} );
						const markerMap = {};
						officeMarkers.forEach( function ( m ) {
							markerMap[ m.id ] = m;
						} );

						const addressHtml = addrFeatures
							.slice( 0, 5 )
							.map( buildAddressResultHtml )
							.join( '' );
						const officeHtml = officeDropdown
							.map( function ( point ) {
								const marker = markerMap[ point.id ] || {};
								return searchResultItemHtml( {
									pointId: point.id,
									label: point.label || '',
									carrier: marker.carrier || '',
									type: 'office',
									pickupType: marker.pickupType || '',
									pointName: marker.pointName || '',
									pointAddress: marker.pointAddress || '',
									lat: marker.lat || '',
									lng: marker.lng || '',
									detail: detailText(
										[
											{
												label: '',
												value: marker.carrier || '',
											},
										],
										extend.pickupPointSnapshot( {
											id: point.id,
											name: marker.pointName,
											address: marker.pointAddress,
											type: marker.pickupType,
										} ),
										'search-result',
										' · '
									),
								} );
							} )
							.join( '' );

						let html = '';
						if ( addressHtml ) {
							html +=
								'<div class="shipbg-smart-search-group">' +
								esc( label( 'addresses', 'Addresses' ) ) +
								'</div>' +
								addressHtml;
						}
						if ( officeHtml ) {
							html +=
								'<div class="shipbg-smart-search-group">' +
								esc( label( 'offices', 'Offices' ) ) +
								'</div>' +
								officeHtml;
						}
						if ( ! html ) {
							html =
								'<div class="shipbg-search-loading">' +
								esc(
									label( 'no_results', 'No results found' )
								) +
								'</div>';
						}
						$results.html( html );
					},
					function () {
						emit( 'pickup-search-failed', { carrier: null } );
						addressReq.done( function ( addrResp ) {
							const addrFeatures =
								( addrResp &&
									addrResp.data &&
									addrResp.data.features ) ||
								[];
							if ( ! addrFeatures.length ) {
								$results.html(
									'<div class="shipbg-search-loading">' +
										esc(
											label( 'error', 'Search failed' )
										) +
										'</div>'
								);
								return;
							}
							$results.html(
								'<div class="shipbg-smart-search-group">' +
									esc( label( 'addresses', 'Addresses' ) ) +
									'</div>' +
									addrFeatures
										.slice( 0, 5 )
										.map( buildAddressResultHtml )
										.join( '' )
							);
						} );
					}
				);
				self._smartSearchReq = { addressReq, officeReq };
			}, 250 );
		},

		searchOrActivate( rawQuery ) {
			if ( this.activateSearchResultForQuery( rawQuery ) ) {
				return;
			}

			this.geocode( rawQuery );
		},

		activateSearchResultForQuery( rawQuery ) {
			const $results = $( '.shipbg-smart-search-results.open' );
			if ( ! $results.length ) {
				return false;
			}

			const $items = $results.find( '.shipbg-search-result-item' );
			if ( ! $items.length ) {
				return false;
			}

			const $officeItems = $items.filter( function () {
				return String( $( this ).data( 'type' ) || '' ) === 'office';
			} );
			if ( looksLikePickupDisplayLabel( rawQuery ) && $officeItems.length ) {
				this.onSmartSearchResult( $officeItems.first() );
				return true;
			}

			let $exact = $();
			const query = normaliseSearchText( rawQuery );
			$items.each( function () {
				if ( $exact.length ) {
					return;
				}
				const text = normaliseSearchText(
					$( this ).data( 'label' ) ||
						$( this ).find( '.shipbg-search-result-name' ).text()
				);
				if ( text !== '' && text === query ) {
					$exact = $( this );
				}
			} );

			if ( $exact.length ) {
				this.onSmartSearchResult( $exact );
				return true;
			}

			return false;
		},

		onSmartSearchResult( $item ) {
			const type = $item.data( 'type' );
			const $results = $( '.shipbg-smart-search-results' );

			if ( type === 'address' ) {
				const lat = parseFloat( $item.data( 'lat' ) );
				const lng = parseFloat( $item.data( 'lng' ) );
				const displayName = $item.data( 'display' ) || '';
				$results.removeClass( 'open' );
				if ( isNaN( lat ) || isNaN( lng ) ) {
					return;
				}
				$( '.shipbg-smart-search-input' ).val( displayName );
				this.recenterMap( lat, lng, displayName );
				return;
			}

			$results.removeClass( 'open' );
			const carrier = String( $item.data( 'carrier' ) || '' );
			const pickupType = String( $item.data( 'pickup-type' ) || '' );
			const pointId = String( $item.data( 'point-id' ) || '' );
			if ( carrier && pickupType && pointId ) {
				SelectionController.selectPickupAtPoint( {
					carrier,
					type: pickupType,
					pointId,
					pointName: String( $item.data( 'point-name' ) || '' ),
					pointAddress: String( $item.data( 'point-address' ) || '' ),
				} );
				this.close();
				return;
			}
			let pointMatch = null;
			for ( let i = 0; i < this.markers.length; i++ ) {
				if ( String( this.markers[ i ].id ) === String( pointId ) ) {
					pointMatch = this.markers[ i ];
					break;
				}
			}
			if ( pointMatch && this.map ) {
				this.map.setView( pointMatch.marker.getLatLng(), 16 );
				pointMatch.marker.openPopup();
				this.setMobileView( 'map' );
			}
		},

		recenterMap( lat, lng, displayName ) {
			if ( ! this.map ) {
				return;
			}
			this.map.setView( [ lat, lng ], 16 );
			if ( this.userMarker ) {
				this.userMarker.setLatLng( [ lat, lng ] );
			} else {
				this.userMarker = L.marker( [ lat, lng ], {
					icon: this.pulseIcon(),
					zIndexOffset: 1000,
				} ).addTo( this.map );
			}
			if ( displayName ) {
				this.userMarker.bindTooltip( esc( displayName ), {
					permanent: true,
					direction: 'top',
					offset: [ 0, -12 ],
					className: 'shipbg-customer-tooltip',
				} );
			}
			this.setMobileView( 'map' );
			this._lastBoundsHash = '';
			this.lazyLoadPoints();
		},

		geocode( rawQuery ) {
			const query = ( rawQuery || '' ).trim();
			if ( query.length < 3 || ! this.map || ! params.geocode_url ) {
				return;
			}
			const self = this;
			const country = $( '#billing_country' ).val() || '';
			const city = $( '#billing_city' ).val() || '';
			const postcode = $( '#billing_postcode' ).val() || '';
			$( '.shipbg-smart-search-results' ).removeClass( 'open' );
			$.ajax( {
				url: params.geocode_url,
				method: 'GET',
				dataType: 'json',
				headers: { 'X-WP-Nonce': params.rest_nonce || '' },
				data: { q: query, country, city, postcode, limit: 1 },
			} ).done( function ( response ) {
				const features =
					( response && response.data && response.data.features ) ||
					[];
				if ( ! features.length || ! features[ 0 ].geometry ) {
					return;
				}
				const coords = features[ 0 ].geometry.coordinates;
				const lng = coords[ 0 ];
				const lat = coords[ 1 ];
				const displayName = formatAddressFeature( features[ 0 ] );
				$( '.shipbg-smart-search-input' ).val( displayName );
				self.recenterMap( lat, lng, displayName );
			} );
		},

		lazyLoadPoints() {
			if ( ! this.map ) {
				return;
			}
			const bounds = this.map.getBounds();
			const center = bounds.getCenter();
			const northEast = bounds.getNorthEast();
			const radiusKm = Math.min(
				center.distanceTo( northEast ) / 1000,
				100
			);
			const boundsHash =
				center.lat.toFixed( 3 ) +
				',' +
				center.lng.toFixed( 3 ) +
				',' +
				radiusKm.toFixed( 1 );

			if ( boundsHash === this._lastBoundsHash || radiusKm < 0.5 ) {
				return;
			}
			this._lastBoundsHash = boundsHash;
			this._lazyLoading = true;

			const self = this;
			const selectedCarrierPointId =
				$( '#shipbg_carrier_point_id' ).val() || '';

			$.ajax( {
				url: params.pickup_points_url,
				method: 'GET',
				dataType: 'json',
				headers: { 'X-WP-Nonce': params.rest_nonce || '' },
				data: {
					lat: center.lat,
					lng: center.lng,
					radius_km: radiusKm,
					recipient_country_code: deliveryCountry(),
					per_page: 100,
				},
			} )
				.done( function ( response ) {
					const payload = ( response && response.data ) || {};
					const points = extend.pickupPoints(
						Array.isArray( payload.items ) ? payload.items : [],
						{ surface: SURFACE, view: 'map' }
					);
					const $list = $(
						'#shipbg-map-modal .shipbg-map-points-list'
					);

					if ( ! points.length ) {
						if ( ! self.markers.length ) {
							$list.html(
								'<p class="shipbg-map-empty">' +
									esc( label( 'no_options' ) ) +
								'</p>'
							);
						}
						return;
					}

					$list.find( '.shipbg-map-empty' ).remove();

					points.forEach( function ( point ) {
						// Dedup by UUID (carrier_point_id collides across carriers,
						// e.g. speedy:871 and econt:871). Selection composite must
						// use carrier_point_id — matches the autocomplete path.
						const uuid = String( point.id );
						if ( self._loadedPointIds[ uuid ] ) {
							return;
						}
						if ( ! point.lat || ! point.lng ) {
							return;
						}

						self._loadedPointIds[ uuid ] = true;

						const carrierPointId = String(
							point.carrier_point_id || point.id
						);
						const carrier = point.carrier || '';
						const type = point.type || PICKUP_TYPE_WILDCARD;
						const name = point.name || '';
						const address = point.address || '';
						const iconSrc = carrierIcon( carrier );
						const isSelected =
							carrierPointId === String( selectedCarrierPointId );

						const offset = carrierMapOffset( carrier );
						const marker = L.marker(
							[ point.lat + offset.lat, point.lng + offset.lng ],
							{ icon: self.buildPinIcon( iconSrc, isSelected ) }
						).addTo( self.map );

						const btnHtml = isSelected
							? '<span class="shipbg-map-selected-label">&#10003; ' +
							  esc( label( 'selected', 'Selected' ) ) +
							  '</span>'
							: '<button type="button" class="button shipbg-map-select-btn"' +
							  ' data-carrier="' + esc( carrier ) + '"' +
							  ' data-type="' + esc( type ) + '"' +
							  ' data-point-id="' + esc( carrierPointId ) + '"' +
							  ' data-point-name="' + esc( name ) + '"' +
							  ' data-point-address="' + esc( address ) + '"' +
							  '>' +
							  esc( label( 'select', 'Select' ) ) +
							  '</button>';

						const carrierHtml = carrier
							? '<span class="shipbg-map-popup-carrier">' +
							  ( iconSrc
									? '<img class="shipbg-map-popup-logo" src="' +
									  esc( iconSrc ) +
									  '" alt="" />'
									: '' ) +
							  esc( carrierName( carrier ) ) +
							  '</span>'
							: '';

						marker.bindPopup(
							'<div class="shipbg-map-popup">' +
								carrierHtml +
								'<span class="shipbg-map-popup-name">' +
								esc( name ) +
								'</span>' +
								'<span class="shipbg-map-popup-address">' +
								esc(
									mapPointAddressText(
										carrierPointId,
										name,
										address,
										type,
										'popup'
									)
								) +
								'</span>' +
								btnHtml +
								'</div>'
						);

						if ( self.oms ) {
							self.oms.addMarker( marker );
						}

						self.markers.push( {
							id: carrierPointId,
							marker,
							carrierIcon: iconSrc,
							point,
							option: {
								location_name: name,
								name,
								address: ( point.city ? point.city + ', ' : '' ) + address,
								carrier,
								delivery_type: type,
								pickup_point_id: carrierPointId,
							},
						} );

						$list.append(
							pointListItemHtml( {
								id: carrierPointId,
								name,
								address: mapPointAddressText(
									carrierPointId,
									name,
									address,
									type,
									'sidebar'
								),
								carrier,
								iconSrc,
								carrierType: type,
								pointId: carrierPointId,
								pointName: name,
								pointAddress: address,
								isSelected,
							} )
						);
					} );
				} )
				.always( function () {
					self._lazyLoading = false;
				} );
		},

		/**
		 * Called after updated_checkout — if the delivery options changed, the
		 * previously-initialized map is stale. Drop it; it'll be re-initialized
		 * on next open().
		 */
		onSynced() {
			const points =
				SelectionController.getOptions().pickup_options || [];
			const hash = points
				.map( function ( p ) {
					return p.id;
				} )
				.join( '|' );
			if ( hash !== this._lastOptionsHash && this.map ) {
				this.map.remove();
				this.map = null;
				this.markers = [];
				this.userMarker = null;
				this.oms = null;
				this._lastOptionsHash = '';
			}
		},
	};

	function mapPointAddressText( id, name, address, type, view ) {
		return detailText(
			[ { label: '', value: address } ],
			extend.pickupPointSnapshot( { id, name, address, type } ),
			view,
			' · '
		);
	}

	function pointListItemHtml( data ) {
		let cls = 'shipbg-point-item';
		if ( data.isSelected ) {
			cls += ' selected';
		}
		const logoHtml = data.iconSrc
			? '<img src="' +
			  data.iconSrc +
			  '" width="16" height="16" alt="" class="shipbg-point-item__icon">'
			: '';

		const parts = [];
		parts.push(
			'<div class="' +
				cls +
				'" data-id="' +
				esc( data.id ) +
				'" data-testid="shipbg-point-item">'
		);
		parts.push( '<div class="point-name">' + esc( data.name ) + '</div>' );
		parts.push(
			'<div class="point-address">' + esc( data.address ) + '</div>'
		);
		parts.push(
			'<div class="point-type">' + logoHtml + esc( data.carrier )
		);
		if ( data.distanceText ) {
			parts.push(
				' · <span class="point-distance">&#128205; ' +
					esc( data.distanceText ) +
					'</span>'
			);
		}
		parts.push( '</div>' );
		if ( data.isSelected ) {
			parts.push(
				'<div class="shipbg-point-selected-btn">&#10003; ' +
					esc( label( 'selected', 'Selected' ) ) +
					'</div>'
			);
		} else {
			parts.push(
				'<button type="button" class="shipbg-point-select-btn"' +
					' data-id="' + esc( data.id ) + '"' +
					' data-carrier="' + esc( data.carrier || '' ) + '"' +
					' data-type="' + esc( data.carrierType || '' ) + '"' +
					' data-point-id="' + esc( data.pointId || '' ) + '"' +
					' data-point-name="' + esc( data.pointName || data.name || '' ) + '"' +
					' data-point-address="' + esc( data.pointAddress || data.address || '' ) + '"' +
					' data-testid="shipbg-point-select-btn">' +
					esc( label( 'select', 'Select' ) ) +
					'</button>'
			);
		}
		parts.push( '</div>' );
		return parts.join( '' );
	}

	function searchResultDetail( data ) {
		return data.detail !== undefined ? data.detail : data.carrier;
	}

	function searchResultItemHtml( data ) {
		let cls = 'shipbg-search-result-item';
		if ( data.type === 'location' ) {
			cls += ' shipbg-search-location';
		}
		let iconHtml = '';
		if ( data.icon === 'pin' ) {
			iconHtml = '<div class="shipbg-search-result-icon">&#128205;</div>';
		} else {
			const icon = carrierIcon( data.carrier );
			if ( icon ) {
				iconHtml =
					'<div class="shipbg-search-result-icon"><img src="' +
					icon +
					'" alt=""></div>';
			}
		}
		let dataAttrs = '';
		if ( data.type ) {
			dataAttrs += ' data-type="' + esc( data.type ) + '"';
		}
		if ( data.pointId !== null && data.pointId !== undefined ) {
			dataAttrs += ' data-point-id="' + esc( data.pointId ) + '"';
		}
		if ( data.query ) {
			dataAttrs += ' data-query="' + esc( data.query ) + '"';
		}
		if ( data.carrier ) {
			dataAttrs += ' data-carrier="' + esc( data.carrier ) + '"';
		}
		if ( data.pickupType ) {
			dataAttrs += ' data-pickup-type="' + esc( data.pickupType ) + '"';
		}
		if ( data.pointName ) {
			dataAttrs += ' data-point-name="' + esc( data.pointName ) + '"';
		}
		if ( data.pointAddress ) {
			dataAttrs += ' data-point-address="' + esc( data.pointAddress ) + '"';
		}
		if ( data.label ) {
			dataAttrs += ' data-label="' + esc( data.label ) + '"';
		}
		if ( data.lat ) {
			dataAttrs += ' data-lat="' + esc( data.lat ) + '"';
		}
		if ( data.lng ) {
			dataAttrs += ' data-lng="' + esc( data.lng ) + '"';
		}
		return (
			'<div class="' +
			cls +
			'"' +
			dataAttrs +
			'>' +
			iconHtml +
			'<div>' +
			'<div class="shipbg-search-result-name">' +
			esc( data.label ) +
			'</div>' +
			( searchResultDetail( data )
				? '<div class="shipbg-search-result-detail">' +
				  esc( searchResultDetail( data ) ) +
				  '</div>'
				: '' ) +
			'</div></div>'
		);
	}

	// ---------------------------------------------------------------------
	// RecipientGeocoder — pre-warm recipient lat/lng so the backend doesn't
	// block on Photon during /checkout/options. Resolves once per unique
	// (country, postcode, city) tuple; results live in sessionStorage so a
	// page reload doesn't re-query the geocoder.
	// ---------------------------------------------------------------------

	const RecipientGeocoder = {
		_inflight: false,
		_lastAddressKey: '',

		init() {
			// Re-evaluate after each WC update_checkout. WC's own debounce on
			// address inputs means update_checkout already fires at the
			// right moment — no extra timers here.
			$( document.body ).on( 'updated_checkout', () => {
				this.maybeResolve();
			} );
			this.maybeResolve();
		},

		readAddress() {
			return {
				country: ( $( '#billing_country' ).val() || '' )
					.toString()
					.trim()
					.toUpperCase(),
				postcode: ( $( '#billing_postcode' ).val() || '' )
					.toString()
					.trim(),
				city: ( $( '#billing_city' ).val() || '' ).toString().trim(),
				address: ( $( '#billing_address_1' ).val() || '' )
					.toString()
					.trim(),
			};
		},

		addressKey( a ) {
			return [ a.country, a.postcode, a.city, a.address ]
				.join( '|' )
				.toLowerCase();
		},

		coordsEqual( a, b ) {
			const left = parseFloat( a );
			const right = parseFloat( b );
			if ( Number.isNaN( left ) || Number.isNaN( right ) ) {
				return String( a || '' ) === String( b || '' );
			}
			return Math.abs( left - right ) < 0.000001;
		},

		writeCoordsIfChanged( lat, lng ) {
			const $lat = $( '#shipbg_recipient_lat' );
			const $lng = $( '#shipbg_recipient_lng' );
			if ( ! $lat.length || ! $lng.length ) {
				return false;
			}

			const currentLat = $lat.val() || '';
			const currentLng = $lng.val() || '';
			if (
				this.coordsEqual( currentLat, lat ) &&
				this.coordsEqual( currentLng, lng )
			) {
				return false;
			}

			$lat.val( lat );
			$lng.val( lng );
			return true;
		},

		clearCoordsIfChanged() {
			const $lat = $( '#shipbg_recipient_lat' );
			const $lng = $( '#shipbg_recipient_lng' );
			if ( ! $lat.length || ! $lng.length ) {
				return false;
			}

			const changed = $lat.val() !== '' || $lng.val() !== '';
			if ( changed ) {
				$lat.val( '' );
				$lng.val( '' );
			}
			return changed;
		},

		readCache( key ) {
			try {
				const raw = window.sessionStorage.getItem(
					'shipbg_geocode_' + key
				);
				if ( ! raw ) {
					return null;
				}
				const parsed = JSON.parse( raw );
				if (
					parsed &&
					typeof parsed.lat === 'number' &&
					typeof parsed.lng === 'number'
				) {
					return parsed;
				}
				return null;
			} catch ( e ) {
				return null;
			}
		},

		writeCache( key, lat, lng ) {
			try {
				window.sessionStorage.setItem(
					'shipbg_geocode_' + key,
					JSON.stringify( { lat, lng } )
				);
			} catch ( e ) {
				// Storage may be unavailable (private mode, full quota); silently skip.
			}
		},

		maybeResolve() {
			if ( ! params.geocode_url ) {
				return;
			}
			const a = this.readAddress();
			if ( ! a.country || ! a.postcode || ! a.city ) {
				return;
			}

			const key = this.addressKey( a );
			if ( key === this._lastAddressKey ) {
				return;
			}

			const cached = this.readCache( key );
			if ( cached ) {
				this._lastAddressKey = key;
				if ( this.writeCoordsIfChanged( cached.lat, cached.lng ) ) {
					$( document.body ).trigger( 'update_checkout' );
				}
				return;
			}

			if ( this._inflight ) {
				return;
			}
			this._inflight = true;
			this._lastAddressKey = key;

			const self = this;
			$.ajax( {
				url: params.geocode_url,
				method: 'GET',
				dataType: 'json',
				headers: { 'X-WP-Nonce': params.rest_nonce || '' },
				data: {
					q: a.address || a.city,
					country: a.country,
					city: a.city,
					postcode: a.postcode,
					limit: 1,
				},
			} )
				.done( function ( response ) {
					const features =
						( response &&
							response.data &&
							response.data.features ) ||
						[];
					if ( ! features.length || ! features[ 0 ].geometry ) {
						if ( self.clearCoordsIfChanged() ) {
							$( document.body ).trigger( 'update_checkout' );
						}
						return;
					}
					const coords = features[ 0 ].geometry.coordinates;
					if ( ! coords || coords.length < 2 ) {
						if ( self.clearCoordsIfChanged() ) {
							$( document.body ).trigger( 'update_checkout' );
						}
						return;
					}
					const lng = coords[ 0 ];
					const lat = coords[ 1 ];
					self.writeCache( key, lat, lng );
					if ( self.writeCoordsIfChanged( lat, lng ) ) {
						$( document.body ).trigger( 'update_checkout' );
					}
				} )
				.fail( function () {
					if ( self.clearCoordsIfChanged() ) {
						$( document.body ).trigger( 'update_checkout' );
					}
				} )
				.always( function () {
					self._inflight = false;
				} );
		},
	};

	// ---------------------------------------------------------------------
	// Boot
	// ---------------------------------------------------------------------

	$( function () {
		applyServerLabels();
		SelectionController.init();
		Recommendations.init();
		MapModal.init();
		PickupSearch.init();
		RecipientGeocoder.init();

		// WC fires `updated_checkout` after every order-review fragment swap.
		$( document.body ).on( 'updated_checkout', function () {
			applyServerLabels();
			SelectionController.onSynced();
			MapModal.onSynced();
		} );

		// On first load, if we already have options and no selection, pick the top recommendation.
		SelectionController.onSynced();
	} );
} )( jQuery );
