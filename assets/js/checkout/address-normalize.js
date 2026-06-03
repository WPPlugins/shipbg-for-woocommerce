/* global jQuery */

// ShipBG AI Address Normalization — classic checkout.
//
// Lifecycle
// ---------
//   1. Customer types into #billing_address_1 (or shipping_*).
//   2. On `change` / `blur` (debounced 600ms), if all four required fields
//      (address, city, postcode, country) are non-empty, POST to the plugin
//      REST endpoint `/wp-json/shipbg/v1/address/normalize`.
//   3. Plugin proxies to the backend; backend tries the AI provider chain
//      (or merchant's BYOK, if configured) and returns `{normalized, address,
//      confidence, provider}`.
//   4. If `normalized === true` AND the suggested fields actually differ from
//      what the customer typed:
//        - confidence >= threshold (default 0.85)   → silently apply
//        - confidence <  threshold                  → show "Did you mean?" UI
//   5. Accept/Reject buttons either write the suggestion into the WC fields
//      and trigger `update_checkout`, or just dismiss the suggestion banner.
//
// Reads window.shipbgAddressNormalize (set via wp_localize_script):
//   { endpoint, nonce, threshold, i18n }

( function ( $ ) {
	'use strict';

	const cfg = window.shipbgAddressNormalize || {};
	if ( ! cfg.endpoint ) {
		return;
	}

	if ( isBlocksCheckout() ) {
		return;
	}

	const DEBOUNCE_MS = 600;
	const PREFIXES    = [ 'billing', 'shipping' ];
	const FIELDS      = [ 'address_1', 'city', 'postcode', 'country' ];
	const SUGGESTION_ID_PREFIX = 'shipbg-address-suggestion-';
	const RECENT_SIGNATURES    = {};

	function isBlocksCheckout() {
		return !! document.querySelector(
			'.wp-block-woocommerce-checkout, .wc-block-checkout, [data-block-name="woocommerce/checkout"]'
		);
	}

	function fieldEl( prefix, field ) {
		let $el = $( '#' + prefix + '_' + field );
		if ( $el.length === 0 ) {
			$el = $( '[name="' + prefix + '_' + field + '"]' );
		}
		return $el;
	}

	function getFieldValue( prefix, field ) {
		return fieldEl( prefix, field ).val() || '';
	}

	function setFieldValue( prefix, field, value ) {
		const $el = fieldEl( prefix, field );
		if ( ! $el.length ) {
			return false;
		}
		const previous = String( $el.val() || '' );
		const next = String( value === null || value === undefined ? '' : value );
		if ( previous === next ) {
			return false;
		}
		if ( field === 'country' && $el.is( 'select' ) ) {
			$el.val( next ).trigger( 'change' );
			return true;
		}
		$el.val( next ).trigger( 'change' );
		return true;
	}

	function readPrefix( prefix ) {
		return {
			address     : ( getFieldValue( prefix, 'address_1' ) || '' ).trim(),
			city        : ( getFieldValue( prefix, 'city' ) || '' ).trim(),
			postal_code : ( getFieldValue( prefix, 'postcode' ) || '' ).trim(),
			country     : ( getFieldValue( prefix, 'country' ) || '' ).trim(),
		};
	}

	function isComplete( payload ) {
		return payload.address.length >= 2
			&& payload.city.length >= 1
			&& payload.postal_code.length >= 1
			&& payload.country.length === 2;
	}

	function signature( payload ) {
		return [
			payload.address.toLowerCase(),
			payload.city.toLowerCase(),
			payload.postal_code,
			payload.country.toUpperCase(),
		].join( '|' );
	}

	function diffsExist( original, suggestion ) {
		const keys = [ 'address', 'city', 'postal_code', 'country' ];
		for ( let i = 0; i < keys.length; i++ ) {
			const a = String( original[ keys[ i ] ] || '' ).trim().toLowerCase();
			const b = String( suggestion[ keys[ i ] ] || '' ).trim().toLowerCase();
			if ( a !== b ) {
				return true;
			}
		}
		return false;
	}

	function clearSuggestion( prefix ) {
		$( '#' + SUGGESTION_ID_PREFIX + prefix ).remove();
	}

	function applySuggestion( prefix, suggested ) {
		const map = {
			address     : 'address_1',
			city        : 'city',
			postal_code : 'postcode',
			country     : 'country',
		};
		let mutated = false;
		Object.keys( map ).forEach( function ( srcKey ) {
			const value = suggested[ srcKey ];
			if ( value === null || value === undefined || value === '' ) {
				return;
			}
			const next = srcKey === 'country' ? String( value ).toUpperCase() : String( value );
			if ( setFieldValue( prefix, map[ srcKey ], next ) ) {
				mutated = true;
			}
		} );
		if ( mutated ) {
			$( document.body ).trigger( 'update_checkout' );
		}
	}

	function escapeHtml( str ) {
		const div = document.createElement( 'div' );
		div.textContent = String( str === null || str === undefined ? '' : str );
		return div.innerHTML;
	}

	function renderFormattedAddress( suggested ) {
		const parts = [];
		if ( suggested.address ) parts.push( escapeHtml( suggested.address ) );
		const line2Parts = [];
		if ( suggested.postal_code ) line2Parts.push( escapeHtml( suggested.postal_code ) );
		if ( suggested.city )        line2Parts.push( escapeHtml( suggested.city ) );
		if ( suggested.country )     line2Parts.push( escapeHtml( String( suggested.country ).toUpperCase() ) );
		if ( line2Parts.length ) parts.push( line2Parts.join( ' ' ) );
		return parts.join( '<br>' );
	}

	function showSuggestion( prefix, original, suggested, provider, confidence ) {
		clearSuggestion( prefix );

		const i18n = cfg.i18n || {};
		const heading = i18n.did_you_mean || 'Did you mean?';
		const acceptLabel = i18n.accept || 'Use this address';
		const rejectLabel = i18n.reject || 'Keep what I typed';
		const providerTpl = i18n.provider_note || '';
		const providerNote = providerTpl && provider
			? providerTpl.replace( '%s', escapeHtml( provider ) )
			: '';

		const $anchor = $( '#' + prefix + '_address_1_field' );
		if ( ! $anchor.length ) {
			return;
		}

		const id = SUGGESTION_ID_PREFIX + prefix;
		const html =
			'<div class="shipbg-address-suggestion" id="' + id + '" role="status" aria-live="polite">' +
				'<div class="shipbg-address-suggestion__heading">' + escapeHtml( heading ) + '</div>' +
				'<div class="shipbg-address-suggestion__body">' + renderFormattedAddress( suggested ) + '</div>' +
				( providerNote ? '<div class="shipbg-address-suggestion__provider">' + providerNote +
					' <span class="shipbg-address-suggestion__confidence">(' + Math.round( ( confidence || 0 ) * 100 ) + '%)</span></div>' : '' ) +
				'<div class="shipbg-address-suggestion__actions">' +
					'<button type="button" class="button button-primary shipbg-address-suggestion__accept" data-prefix="' + escapeHtml( prefix ) + '">' + escapeHtml( acceptLabel ) + '</button>' +
					'<button type="button" class="button shipbg-address-suggestion__reject" data-prefix="' + escapeHtml( prefix ) + '">' + escapeHtml( rejectLabel ) + '</button>' +
				'</div>' +
			'</div>';

		$anchor.after( html );

		// Stash the suggested payload on the DOM node so the click handler
		// doesn't need a closure (jQuery may swap the fragment under us).
		$( '#' + id ).data( 'suggested', suggested );
	}

	function requestNormalization( prefix ) {
		const payload = readPrefix( prefix );
		if ( ! isComplete( payload ) ) {
			clearSuggestion( prefix );
			return;
		}

		const sig = signature( payload );
		if ( RECENT_SIGNATURES[ prefix ] === sig ) {
			return; // Already evaluated this exact input.
		}
		RECENT_SIGNATURES[ prefix ] = sig;

		$.ajax( {
			url      : cfg.endpoint,
			method   : 'POST',
			dataType : 'json',
			headers  : { 'X-WP-Nonce': cfg.nonce || '' },
			data     : payload,
		} )
			.done( function ( response ) {
				const data = ( response && response.data ) || response || {};
				if ( ! data || true !== data.normalized ) {
					clearSuggestion( prefix );
					return;
				}
				const suggested = data.address || {};
				if ( ! diffsExist( payload, suggested ) ) {
					clearSuggestion( prefix );
					return;
				}
				const threshold = typeof cfg.threshold === 'number' ? cfg.threshold : 0.85;
				const confidence = typeof data.confidence === 'number' ? data.confidence : 0;
				if ( confidence >= threshold ) {
					applySuggestion( prefix, suggested );
					RECENT_SIGNATURES[ prefix ] = signature( {
						address     : String( suggested.address || payload.address ),
						city        : String( suggested.city || payload.city ),
						postal_code : String( suggested.postal_code || payload.postal_code ),
						country     : String( suggested.country || payload.country ),
					} );
					return;
				}
				showSuggestion( prefix, payload, suggested, data.provider, confidence );
			} )
			.fail( function () {
				// Silent — normalization MUST NOT block checkout.
				clearSuggestion( prefix );
			} );
	}

	const debouncers = {};
	function scheduleNormalization( prefix ) {
		if ( debouncers[ prefix ] ) {
			clearTimeout( debouncers[ prefix ] );
		}
		debouncers[ prefix ] = setTimeout( function () {
			requestNormalization( prefix );
		}, DEBOUNCE_MS );
	}

	function bind() {
		PREFIXES.forEach( function ( prefix ) {
			FIELDS.forEach( function ( field ) {
				const selector =
					'#' + prefix + '_' + field +
					', [name="' + prefix + '_' + field + '"]';
				$( document ).on( 'change blur', selector, function () {
					scheduleNormalization( prefix );
				} );
			} );
		} );

		$( document ).on( 'click', '.shipbg-address-suggestion__accept', function ( e ) {
			e.preventDefault();
			const $btn = $( this );
			const prefix = String( $btn.data( 'prefix' ) || 'billing' );
			const $card = $( '#' + SUGGESTION_ID_PREFIX + prefix );
			const suggested = $card.data( 'suggested' ) || null;
			if ( suggested ) {
				applySuggestion( prefix, suggested );
			}
			clearSuggestion( prefix );
		} );

		$( document ).on( 'click', '.shipbg-address-suggestion__reject', function ( e ) {
			e.preventDefault();
			const prefix = String( $( this ).data( 'prefix' ) || 'billing' );
			clearSuggestion( prefix );
		} );
	}

	$( function () {
		bind();
	} );
}( jQuery ) );
