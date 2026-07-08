/**
 * ShipBG optimized-checkout mode — classic (shortcode) side.
 *
 * Wires the package-level sub-form (rendered server-side by
 * OptimizedSubFormRenderer) to the native WC shipping-method radio list:
 *
 *  - Toggles sub-form visibility when the chosen rate is a pickup kind.
 *  - Lets the customer search pickup points via the existing
 *    /wp-json/shipbg/v1/pickup-points REST endpoint.
 *  - Persists the selected pickup point into the hidden form inputs that
 *    SelectionSyncService syncs into WC session on update_order_review.
 *
 * Bridges the classic map modal into the same hidden pickup-point fields so
 * map selection and search selection share the same server-side session sync.
 *
 * @param {Object} $ jQuery.
 */
( function ( $ ) {
	'use strict';

	if ( typeof $ === 'undefined' ) {
		return;
	}

	var $document = $( document );
	var PICKUP_KINDS = [ 'office', 'locker', 'postbox' ];
	var SEARCH_DEBOUNCE_MS = 300;
	var SEARCH_MIN_CHARS = 2;
	var searchTimer = null;

	function params() {
		return window.shipbg_checkout_params || {};
	}

	function isShipbgRateId( rateId ) {
		return typeof rateId === 'string' && rateId.indexOf( 'shipbg_' ) === 0;
	}

	function stripInstance( rateId ) {
		return ( rateId || '' ).replace( /:\d+$/, '' );
	}

	function isPickupKindRateId( rateId ) {
		var base = stripInstance( rateId );
		if ( ! isShipbgRateId( base ) ) {
			return false;
		}
		var parts = base.split( '_' );
		var deliveryType = parts[ parts.length - 1 ];
		return PICKUP_KINDS.indexOf( deliveryType ) !== - 1;
	}

	function carrierFromRateId( rateId ) {
		var base = stripInstance( rateId );
		var parts = base.split( '_' );
		// Format: shipbg_<carrier>_<delivery_type>
		// When carrier is single-word: parts[1]. When delivery_type is multi-word
		// (e.g. "home_delivery") that breaks. For now we assume single-token delivery types.
		return parts[ 1 ] || '';
	}

	function nativePickupRateIdFromMapFields() {
		var pickupId = String( $( '#shipbg_pickup_point_id' ).val() || '' );
		var parts = pickupId.split( ':' );
		if ( parts.length < 4 || ! parts[ 0 ] || ! parts[ 2 ] ) {
			return '';
		}
		return 'shipbg_' + parts[ 0 ] + '_' + parts[ 2 ];
	}

	function checkNativePickupRateFromMapFields() {
		var rateId = nativePickupRateIdFromMapFields();
		if ( ! rateId ) {
			return;
		}

		var $radio = $( 'input[name^="shipping_method["]' )
			.filter( function () {
				return stripInstance( String( this.value || '' ) ) === rateId;
			} )
			.first();

		if ( $radio.length && ! $radio.prop( 'checked' ) ) {
			$radio.prop( 'checked', true );
		}
	}

	function chosenRateId() {
		var $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return '';
		}
		var $selected = $form.find( 'input[name^="shipping_method["]:checked' );
		return $selected.length ? String( $selected.val() || '' ) : '';
	}

	function $subformRoot() {
		return $( '.shipbg-optimized-subform-row' );
	}

	function showSubform() {
		var $row = $subformRoot();
		if ( ! $row.length ) {
			return;
		}
		$row.removeAttr( 'hidden' ).show();
		$row.find( '.shipbg-optimized-subform' ).attr( 'data-pickup-active', '1' );
	}

	function hideSubform() {
		var $row = $subformRoot();
		if ( ! $row.length ) {
			return;
		}
		$row.attr( 'hidden', 'hidden' ).hide();
		$row.find( '.shipbg-optimized-subform' ).attr( 'data-pickup-active', '0' );
	}

	function updateHiddenInputs( rateId ) {
		var $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return;
		}
		var isPickup = isPickupKindRateId( rateId );
		$form.find( 'input[name="shipbg_delivery_type"]' ).val( isPickup ? 'pickup' : 'address' );
	}

	function syncSubformToChosenRate() {
		var rateId = chosenRateId();
		updateHiddenInputs( rateId );
		if ( isPickupKindRateId( rateId ) ) {
			showSubform();
			$( 'body' ).addClass( 'shipbg-pickup-active' );
		} else {
			hideSubform();
			$( 'body' ).removeClass( 'shipbg-pickup-active' );
		}
	}

	/**
	 * Relocate the native WC shipping-method radio list out of the
	 * #order_review table (right column) and into #shipbg-optimized-picker-slot
	 * inside #customer_details (left column). WC's update_checkout AJAX
	 * cycle replaces #order_review on every refresh, so this MUST run on
	 * every `updated_checkout` event. The tr.shipping element stays in the
	 * DOM (CSS-hidden via `display: none`) so WC's internal references to
	 * it remain valid.
	 *
	 * Relocation is by detach-and-reattach — DOM identity is preserved so
	 * jQuery event handlers and the native form-submit reference remain
	 * intact (the inputs still live inside <form class="checkout">).
	 */
	function relocatePicker() {
		var $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length ) {
			return;
		}

		var $row = $( '#order_review tr.shipping' );
		if ( ! $row.length ) {
			return;
		}

		var $rateContents = $row.find( '> td' ).children().detach();

		// The sub-form is rendered by OptimizedSubFormRenderer on
		// woocommerce_review_order_after_shipping, which emits it as a
		// SEPARATE <tr> sibling of tr.shipping (not inside it). Pull that
		// row's <td> contents into the slot too, then hide the orphan <tr>.
		var $subformRow = $( '#order_review tr.shipbg-optimized-subform-row' );
		var $subformContents = $subformRow.length
			? $subformRow.find( '> td' ).children().detach()
			: $();

		if ( ! $rateContents.length && ! $subformContents.length ) {
			return;
		}

		$slot.empty();
		if ( $rateContents.length ) {
			$slot.append( $rateContents );
		}
		if ( $subformContents.length ) {
			$slot.append( $subformContents );
		}

		if ( $subformRow.length ) {
			$subformRow.hide();
		}
	}

	/**
	 * Relocate billing address fields into a sibling container BELOW the
	 * picker slot so the visual order is identity → picker → address.
	 * Container is created on first call and reused thereafter; subsequent
	 * relocations re-append the fields after WC's `updated_checkout` event
	 * (which doesn't actually rebuild billing fields, but we keep the call
	 * idempotent for safety).
	 *
	 * Country field is NOT relocated — it determines which carriers are
	 * eligible and must stay visible at the top regardless of chosen kind.
	 */
	function relocateAddressFieldsBelowPicker() {
		var $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length ) {
			return;
		}

		var addressSelectors = [
			'#billing_address_1_field',
			'#billing_address_2_field',
			'#billing_city_field',
			'#billing_state_field',
			'#billing_postcode_field'
		];

		var $container = $( '#shipbg-address-after-picker' );
		if ( ! $container.length ) {
			$container = $( '<div id="shipbg-address-after-picker" class="shipbg-address-after-picker" data-testid="shipbg-address-after-picker"></div>' );
			$slot.after( $container );
		}

		addressSelectors.forEach( function ( sel ) {
			var $field = $( sel ).first();
			if ( $field.length && $field.parent().attr( 'id' ) !== 'shipbg-address-after-picker' ) {
				$container.append( $field );
			}
		} );
	}

	function applyPickupPointSelection( point ) {
		var $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length || ! point ) {
			return;
		}

		var pointId = String( point.id || point.code || '' );
		var carrierPointId = String(
			point.carrier_point_id || point.id || point.code || ''
		);
		var pointName = String( point.name || point.location_name || '' );

		$form.find( 'input[name="shipbg_pickup_point_id"]' ).val( pointId );
		$form.find( 'input[name="shipbg_pickup_point_name"]' ).val( pointName );
		$form.find( 'input[name="shipbg_carrier_point_id"]' ).val( carrierPointId );

		var $summary = $( '.shipbg-optimized-subform__selected' );
		$summary.find( '.shipbg-optimized-subform__selected-name' ).text( pointName );
		$summary.removeAttr( 'hidden' );

		$( 'body' ).trigger( 'update_checkout' );
	}

	function renderResults( $list, items ) {
		$list.empty();
		if ( ! items || ! items.length ) {
			$list.append(
				'<li class="shipbg-optimized-subform__results-empty">' +
				( ( params().labels && params().labels.no_results ) || 'No results' ) +
				'</li>'
			);
			return;
		}
		items.forEach( function ( point ) {
			var name = String( point.name || point.location_name || '' );
			var address = String( point.address || '' );
			var li = $( '<li></li>' );
			li.text( name + ( address ? ' — ' + address : '' ) );
			li.attr( 'data-point-id', String( point.id || point.code || '' ) );
			li.attr( 'data-point-name', name );
			li.on( 'click', function () {
				applyPickupPointSelection( point );
			} );
			$list.append( li );
		} );
	}

	function fetchPickupPoints( query, carrier, $list ) {
		var p = params();
		if ( ! p.pickup_points_url || ! carrier ) {
			return;
		}

		var queryParams = {
			carrier: carrier,
			// Plugin endpoint param is `query`, not `q`. Submitting `q`
			// silently drops the text filter and returns unfiltered carrier
			// results (e.g. DPD-Romania for a Speedy locker search).
			query: query,
			per_page: 10
		};

		// Pickup search is intentionally billing-independent (Google-autocomplete
		// UX): customer in Sofia may pick a Varna locker. The backend's `city`
		// filter is exact-match against the carrier's own city nomenclature
		// (Cyrillic for BG carriers), and binding it to #billing_city silently
		// returns `reason=no_results_in_city` even when matching points exist.
		// The carrier filter alone is enough to scope correctly; freeform text
		// in `query` handles the rest.

		var url = p.pickup_points_url +
			( p.pickup_points_url.indexOf( '?' ) === -1 ? '?' : '&' ) +
			$.param( queryParams );

		$list.html( '<li class="shipbg-optimized-subform__results-empty">' +
			( ( p.labels && p.labels.searching ) || 'Searching...' ) +
			'</li>' );

		$.ajax( {
			url: url,
			method: 'GET',
			headers: p.rest_nonce ? { 'X-WP-Nonce': p.rest_nonce } : {},
			dataType: 'json'
		} ).done( function ( response ) {
			// Backend response shape: {data: {items: [...]}, meta, reason}
			var items = [];
			if ( response && response.data && Array.isArray( response.data.items ) ) {
				items = response.data.items;
			} else if ( response && Array.isArray( response.data ) ) {
				items = response.data;
			}
			renderResults( $list, items );
		} ).fail( function () {
			$list.html( '<li class="shipbg-optimized-subform__results-error">' +
				( ( p.labels && p.labels.error ) || 'Error fetching pickup points' ) +
				'</li>' );
		} );
	}

	function bindSearch() {
		var $input = $( '#shipbg-pickup-search' );
		if ( ! $input.length ) {
			return;
		}

		var $list = $( '.shipbg-optimized-subform__results' );
		if ( ! $list.length ) {
			$list = $( '<ul class="shipbg-optimized-subform__results"></ul>' );
			$input.closest( '.shipbg-optimized-subform__pickup' ).append( $list );
		}

		$input.off( 'input.shipbg-optimized' ).on( 'input.shipbg-optimized', function () {
			var query = String( this.value || '' ).trim();
			if ( searchTimer ) {
				clearTimeout( searchTimer );
				searchTimer = null;
			}
			if ( query.length < SEARCH_MIN_CHARS ) {
				$list.empty();
				return;
			}
			var rateId = chosenRateId();
			var carrier = carrierFromRateId( rateId );
			searchTimer = setTimeout( function () {
				fetchPickupPoints( query, carrier, $list );
			}, SEARCH_DEBOUNCE_MS );
		} );
	}

	function bindRateChange() {
		$document.off( 'change.shipbg-optimized', 'input[name^="shipping_method["]' )
			.on( 'change.shipbg-optimized', 'input[name^="shipping_method["]', function () {
				syncSubformToChosenRate();
				// Belt-and-suspenders: WC's frontend/checkout.js binds the
				// update_checkout trigger on the form's `change` delegation
				// (line 174 of WC core). After our DOM relocation that delegation
				// is sometimes silent in practice; firing the event ourselves
				// guarantees a fragment refresh.
				$( 'body' ).trigger( 'update_checkout' );
			} );

		// Make the entire card (LI) clickable. WC's native rate list relies on
		// the user clicking the radio or label; our `cursor: pointer` on the
		// LI invites clicks anywhere on the card, but only the label changes
		// the radio. Proxy the click to the contained radio when the click
		// landed on neutral chrome (LI border/padding/extras text).
		$document.off( 'click.shipbg-optimized-card' );
		$document.on(
			'click.shipbg-optimized-card',
			'body.shipbg-checkout-optimized .woocommerce-shipping-methods li',
			function ( e ) {
				var $target = $( e.target );
				if (
					$target.is( 'input, label, a, button' ) ||
					$target.closest( 'label, a, button' ).length
				) {
					return;
				}
				var $radio = $( this ).find(
					'input[name^="shipping_method"]'
				);
				if ( $radio.length && ! $radio.prop( 'checked' ) ) {
					$radio.prop( 'checked', true ).trigger( 'change' );
				}
			}
		);
	}

	/**
	 * After the classic MapModal's selectPickupAtPoint writes to our hidden
	 * inputs (#shipbg_pickup_point_id, #shipbg_carrier_point_id, etc.) it never
	 * triggers update_checkout in optimized mode because the binary radio it
	 * tries to check doesn't exist. Bridge that gap: when the bare pickup id
	 * changes (writes from the map modal), re-fetch rates so the backend
	 * receives the updated pickup_point preference + the selected summary
	 * UI shows the new name.
	 */
	function bindPickupOverrideFromMap() {
		var lastPickupId = '';
		$document.off( 'input.shipbg-optimized change.shipbg-optimized-pickup', '#shipbg_carrier_point_id' );
		$document.off( 'click.shipbg-optimized-map-select' );

		function syncPickupOverrideFromMap() {
			var value = String( $( '#shipbg_carrier_point_id' ).val() || '' );
			if ( value === '' || value === lastPickupId ) {
				return;
			}
			lastPickupId = value;
			checkNativePickupRateFromMapFields();

			var $summary = $( '.shipbg-optimized-subform__selected' );
			var pointName = String( $( '#shipbg_pickup_point_name' ).val() || '' );
			if ( pointName !== '' ) {
				$summary.find( '.shipbg-optimized-subform__selected-name' ).text( pointName );
				$summary.removeAttr( 'hidden' );
			}

			$( 'body' ).trigger( 'update_checkout' );
		}

		$document.on(
			'input.shipbg-optimized change.shipbg-optimized-pickup',
			'#shipbg_carrier_point_id',
			syncPickupOverrideFromMap
		);

		// MapModal writes hidden fields with jQuery.val(), which does not emit
		// input/change. Read the values after its delegated click handler runs.
		$document.on(
			'click.shipbg-optimized-map-select',
			'.shipbg-point-select-btn, .shipbg-map-select-btn, .shipbg-map-search-btn, .shipbg-smart-search-results .shipbg-search-result-item[data-pickup-type]',
			function () {
				window.setTimeout( syncPickupOverrideFromMap, 0 );
			}
		);
	}

	/**
	 * Wrap #order_review_heading + #order_review into a single grid item so
	 * the form's grid layout treats them as one column entry. Without this
	 * each is a separate grid child and the auto-row sizing leaves a
	 * vertical gap below the heading when the left-column #customer_details
	 * is taller than the right-column content combined.
	 *
	 * Idempotent — wraps once on first ready, leaves the wrapper in place
	 * across `updated_checkout` cycles.
	 */
	function wrapOrderReviewColumn() {
		var $form = $( 'form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return;
		}
		if ( $form.find( '> #shipbg-order-column' ).length ) {
			return;
		}
		var $heading = $form.find( '> #order_review_heading' );
		var $review = $form.find( '> #order_review' );
		if ( ! $heading.length || ! $review.length ) {
			return;
		}
		var $wrap = $(
			'<div id="shipbg-order-column" class="shipbg-order-column"></div>'
		);
		$heading.before( $wrap );
		$wrap.append( $heading ).append( $review );
	}

	$document.ready( function () {
		wrapOrderReviewColumn();
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		bindRateChange();
		bindSearch();
		bindPickupOverrideFromMap();
		syncSubformToChosenRate();
	} );

	$document.on( 'updated_checkout', function () {
		wrapOrderReviewColumn();
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		bindSearch();
		bindPickupOverrideFromMap();
		syncSubformToChosenRate();
	} );

} )( window.jQuery );
