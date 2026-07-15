/**
 * ShipBG optimized-checkout mode — classic (shortcode) side.
 *
 * Wires the package-level sub-form (rendered server-side by
 * OptimizedSubFormRenderer) to the native WC shipping-method radio list:
 *
 *  - Toggles sub-form visibility when the chosen rate is a pickup kind.
 *  - Turns the pickup field into WooCommerce's SelectWoo AJAX control backed
 *    by the existing /wp-json/shipbg/v1/pickup-points REST endpoint.
 *  - Persists the selected pickup point into the hidden form inputs that
 *    SelectionSyncService syncs into WC session on update_order_review.
 *
 * @param {Object} $ jQuery.
 */
( function ( $ ) {
	'use strict';

	if ( typeof $ === 'undefined' ) {
		return;
	}

	const $document = $( document );
	const PICKUP_KINDS = [ 'office', 'locker', 'postbox' ];
	let countryChangePending = false;
	let countryUpdateObserved = false;
	const REQUIRED_ADDRESS_FIELDS = [
		'#billing_address_1',
		'#billing_city',
		'#billing_postcode',
	];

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
		const base = stripInstance( rateId );
		if ( ! isShipbgRateId( base ) ) {
			return false;
		}
		const parts = base.split( '_' );
		const deliveryType = parts[ parts.length - 1 ];
		return PICKUP_KINDS.indexOf( deliveryType ) !== -1;
	}

	function carrierFromRateId( rateId ) {
		const base = stripInstance( rateId );
		const parts = base.split( '_' );
		// Format: shipbg_<carrier>_<delivery_type>
		// When carrier is single-word: parts[1]. When delivery_type is multi-word
		// (e.g. "home_delivery") that breaks. For now we assume single-token delivery types.
		return parts[ 1 ] || '';
	}

	function deliveryTypeFromRateId( rateId ) {
		const parts = stripInstance( rateId ).split( '_' );
		return parts[ parts.length - 1 ] || '';
	}

	function chosenRateId() {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return '';
		}
		const $selected = $form.find(
			'input[name^="shipping_method["]:checked'
		);
		return $selected.length ? String( $selected.val() || '' ) : '';
	}

	function $subformRoot() {
		return $( '.shipbg-optimized-subform-row' );
	}

	function showSubform() {
		const $row = $subformRoot();
		if ( ! $row.length ) {
			return;
		}
		$row.removeAttr( 'hidden' ).show();
		$row.find( '.shipbg-optimized-subform' ).attr(
			'data-pickup-active',
			'1'
		);
		$row.find( '#shipbg-pickup-select' )
			.prop( 'required', true )
			.attr( 'aria-required', 'true' );
	}

	function hideSubform() {
		const $row = $subformRoot();
		if ( ! $row.length ) {
			return;
		}
		$row.attr( 'hidden', 'hidden' ).hide();
		$row.find( '.shipbg-optimized-subform' ).attr(
			'data-pickup-active',
			'0'
		);
		$row.find( '#shipbg-pickup-select' )
			.prop( 'required', false )
			.removeAttr( 'aria-required' );
	}

	function updateHiddenInputs( rateId ) {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return;
		}
		const isPickup = isPickupKindRateId( rateId );
		$form
			.find( 'input[name="shipbg_delivery_type"]' )
			.val( isPickup ? 'pickup' : 'address' );
	}

	function syncSubformToChosenRate() {
		const rateId = chosenRateId();
		const isPickup = isPickupKindRateId( rateId );
		updateHiddenInputs( rateId );
		syncAddressRequirements( isPickup );
		if ( isPickup ) {
			showSubform();
			configurePickupSelect( rateId );
			$( 'body' ).addClass( 'shipbg-pickup-active' );
		} else {
			clearPickupSelection();
			hideSubform();
			$( 'body' ).removeClass( 'shipbg-pickup-active' );
		}
	}

	/**
	 * Keep browser and Woo validation aligned with the active delivery kind.
	 * PHP owns server-side required state; this only prevents hidden address
	 * inputs from blocking native browser submission while pickup is active.
	 *
	 * @param {boolean} isPickup Whether a pickup rate is selected.
	 */
	function syncAddressRequirements( isPickup ) {
		REQUIRED_ADDRESS_FIELDS.forEach( function ( selector ) {
			const $field = $( selector ).first();
			if ( ! $field.length ) {
				return;
			}

			const $row = $field.closest( '.form-row' );
			const wasRequired =
				$field.is( '[required]' ) ||
				$field.attr( 'data-shipbg-address-required' ) === '1' ||
				$row.hasClass( 'validate-required' );

			if ( isPickup ) {
				if ( wasRequired ) {
					$field.attr( 'data-shipbg-address-required', '1' );
				}
				$field.removeAttr( 'required aria-required' );
				$row.removeClass( 'validate-required' );
				return;
			}

			if ( $field.attr( 'data-shipbg-address-required' ) === '1' ) {
				$field.attr( {
					required: 'required',
					'aria-required': 'true',
				} );
				$row.addClass( 'validate-required' );
			}
		} );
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
		const $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length ) {
			return;
		}

		const $row = $( '#order_review tr.shipping' );
		if ( ! $row.length ) {
			return;
		}

		const $cell = $row.find( '> td' );
		let $rateContents = $cell.children();
		if (
			! $rateContents.find( 'input[name^="shipping_method["]' ).length
		) {
			return;
		}
		$rateContents = $rateContents.detach();

		// The sub-form is rendered by OptimizedSubFormRenderer on
		// woocommerce_review_order_after_shipping, which emits it as a
		// SEPARATE <tr> sibling of tr.shipping (not inside it). Pull that
		// row's <td> contents into the slot too, then hide the orphan <tr>.
		const $subformRow = $(
			'#order_review tr.shipbg-optimized-subform-row'
		);
		const $subformContents = $subformRow.length
			? $subformRow.find( '> td' ).children().detach()
			: $();

		if ( ! $rateContents.length && ! $subformContents.length ) {
			return;
		}

		const $summary = selectedShippingSummary( $rateContents );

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

		$cell.empty().append( $summary );
	}

	/**
	 * Build a compact order-summary value from the checked native rate label.
	 *
	 * @param {Object} $rateContents Native shipping-list contents.
	 * @return {Object} Summary element.
	 */
	function selectedShippingSummary( $rateContents ) {
		const $checked = $rateContents
			.find( 'input[name^="shipping_method["]:checked' )
			.first();
		const $summary = $(
			'<span class="shipbg-enhanced-shipping-summary"></span>'
		);

		if ( ! $checked.length ) {
			return $summary;
		}

		const inputId = String( $checked.attr( 'id' ) || '' );
		const $label = inputId
			? $rateContents
					.find( 'label[for="' + inputId + '"]' )
					.first()
					.clone()
			: $();
		$label.find( '.shipbg-rate-extras' ).remove();

		const $amount = $label
			.find( '.amount, .woocommerce-Price-amount' )
			.last();
		if ( $amount.length ) {
			$summary.append( $amount.clone() );
		} else {
			$summary.text( String( $label.text() || '' ).trim() );
		}

		return $summary;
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
		const $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length ) {
			return;
		}

		const addressSelectors = [
			'#billing_address_1_field',
			'#billing_address_2_field',
			'#billing_city_field',
			'#billing_state_field',
			'#billing_postcode_field',
		];

		let $container = $( '#shipbg-address-after-picker' );
		if ( ! $container.length ) {
			$container = $(
				'<div id="shipbg-address-after-picker" class="shipbg-address-after-picker" data-testid="shipbg-address-after-picker"></div>'
			);
			$slot.after( $container );
		}

		addressSelectors.forEach( function ( sel ) {
			const $field = $( sel ).first();
			if (
				$field.length &&
				$field.parent().attr( 'id' ) !== 'shipbg-address-after-picker'
			) {
				$container.append( $field );
			}
		} );
	}

	function pickupPointLabel( point ) {
		const name = String( point.name || point.location_name || '' );
		const address = String( point.address || '' );
		const city = String( point.city || '' );
		const location = [ address, city ].filter( Boolean ).join( ', ' );

		return name + ( location ? ' — ' + location : '' );
	}

	function clearPickupSelection() {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return;
		}

		$form
			.find(
				'input[name="shipbg_pickup_point_id"], input[name="shipbg_pickup_point_name"], input[name="shipbg_carrier_point_id"]'
			)
			.val( '' );
	}

	function applyPickupPointSelection( point ) {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length || ! point ) {
			return;
		}

		const pointId = String( point.id || point.code || '' );
		const carrierPointId = String(
			point.carrier_point_id || point.id || point.code || ''
		);
		const pointName = String(
			point.name || point.location_name || point.text || ''
		);

		$form.find( 'input[name="shipbg_pickup_point_id"]' ).val( pointId );
		$form.find( 'input[name="shipbg_pickup_point_name"]' ).val( pointName );
		$form
			.find( 'input[name="shipbg_carrier_point_id"]' )
			.val( carrierPointId );

		$( 'body' ).trigger( 'update_checkout' );
	}

	function pickupPointResults( response ) {
		let items = [];
		if (
			response &&
			response.data &&
			Array.isArray( response.data.items )
		) {
			items = response.data.items;
		} else if ( response && Array.isArray( response.data ) ) {
			items = response.data;
		}

		return {
			results: items.map( function ( point ) {
				return Object.assign( {}, point, {
					id: String( point.id || point.carrier_point_id || '' ),
					text: pickupPointLabel( point ),
				} );
			} ),
		};
	}

	function configurePickupSelect( rateId ) {
		const $select = $( '#shipbg-pickup-select' );
		if ( ! $select.length ) {
			return;
		}

		const carrier = carrierFromRateId( rateId );
		const deliveryType = deliveryTypeFromRateId( rateId );
		const previousCarrier = String( $select.attr( 'data-carrier' ) || '' );
		const previousType = String( $select.attr( 'data-type' ) || '' );

		if (
			previousCarrier &&
			( previousCarrier !== carrier || previousType !== deliveryType )
		) {
			clearPickupSelection();
			$select.val( null ).trigger( 'change' );
		}

		$select.attr( 'data-carrier', carrier );
		$select.attr( 'data-type', deliveryType );
	}

	function bindPickupSelect() {
		const $select = $( '#shipbg-pickup-select' );
		const p = params();
		if (
			! $select.length ||
			$select.data( 'shipbgSelectWoo' ) ||
			! p.pickup_points_url ||
			! $.fn.selectWoo
		) {
			return;
		}

		$select.data( 'shipbgSelectWoo', true );
		$select.selectWoo( {
			width: '100%',
			placeholder: String( $select.attr( 'data-placeholder' ) || '' ),
			minimumInputLength: 2,
			language: {
				searching() {
					return ( p.labels && p.labels.searching ) || 'Searching...';
				},
				noResults() {
					return ( p.labels && p.labels.no_results ) || 'No results';
				},
			},
			ajax: {
				url: p.pickup_points_url,
				dataType: 'json',
				delay: 250,
				headers: p.rest_nonce ? { 'X-WP-Nonce': p.rest_nonce } : {},
				data( query ) {
					return {
						carrier: String( $select.attr( 'data-carrier' ) || '' ),
						type: String( $select.attr( 'data-type' ) || '' ),
						query: query.term || '',
						per_page: 10,
					};
				},
				processResults: pickupPointResults,
			},
		} );
		$select
			.next( '.select2-container' )
			.find( '.select2-selection' )
			.attr(
				'aria-label',
				String( $select.prev( 'label' ).text() || '' ).trim()
			);

		$select
			.off( '.shipbg-optimized' )
			.on( 'select2:open.shipbg-optimized', function () {
				$( '.select2-container--open .select2-search__field' ).attr(
					'aria-label',
					( p.labels && p.labels.search_point ) ||
						'Search for a pickup point'
				);
			} )
			.on( 'select2:select.shipbg-optimized', function ( event ) {
				applyPickupPointSelection( event.params.data );
			} )
			.on( 'select2:clear.shipbg-optimized', function () {
				clearPickupSelection();
				$( 'body' ).trigger( 'update_checkout' );
			} );
	}

	function bindRateChange() {
		$document
			.off( 'change.shipbg-optimized', 'input[name^="shipping_method["]' )
			.on(
				'change.shipbg-optimized',
				'input[name^="shipping_method["]',
				function () {
					syncSubformToChosenRate();
				}
			);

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
				const $target = $( e.target );
				if (
					$target.is( 'input, label, a, button' ) ||
					$target.closest( 'label, a, button' ).length
				) {
					return;
				}
				const $radio = $( this ).find(
					'input[name^="shipping_method"]'
				);
				if ( $radio.length && ! $radio.prop( 'checked' ) ) {
					$radio.prop( 'checked', true ).trigger( 'change' );
				}
			}
		);
	}

	/**
	 * Woo normally refreshes checkout when an address-country select changes.
	 * Its `maybe_update_checkout` guard deliberately suppresses that refresh
	 * while another required address input is empty. Enhanced checkout still
	 * needs the country immediately because it determines carrier eligibility.
	 *
	 * Capture phase marks the country event before Woo's delegated handlers run.
	 * If Woo emits `update_checkout` during the normal bubble phase we observe it
	 * and do nothing; otherwise the zero-delay fallback emits exactly one update.
	 */
	function bindCountryChangeRefresh() {
		$( 'body' )
			.off( 'update_checkout.shipbg-country' )
			.on( 'update_checkout.shipbg-country', function () {
				if ( countryChangePending ) {
					countryUpdateObserved = true;
				}
			} );

		document.addEventListener(
			'change',
			function ( event ) {
				const target = event.target;
				if (
					! target ||
					( target.id !== 'billing_country' &&
						target.id !== 'shipping_country' )
				) {
					return;
				}

				countryChangePending = true;
				countryUpdateObserved = false;

				window.setTimeout( function () {
					if ( countryChangePending && ! countryUpdateObserved ) {
						$( 'body' ).trigger( 'update_checkout' );
					}
					countryChangePending = false;
				}, 0 );
			},
			true
		);
	}

	/**
	 * Mirror WooCommerce's native order-review loading treatment on the
	 * relocated shipping methods. No custom spinner or palette is introduced;
	 * the same jQuery BlockUI integration used by wc-checkout owns the overlay.
	 */
	function startShippingMethodsLoading() {
		const $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length || ! $slot.children().length ) {
			return;
		}

		$slot.attr( 'aria-busy', 'true' ).addClass( 'processing' );
		if ( typeof $slot.block === 'function' ) {
			$slot.block( {
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6,
				},
			} );
		}
	}

	function stopShippingMethodsLoading() {
		const $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length ) {
			return;
		}

		$slot.removeAttr( 'aria-busy' ).removeClass( 'processing' );
		if ( typeof $slot.unblock === 'function' ) {
			$slot.unblock();
		}
	}

	$document.ready( function () {
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		bindRateChange();
		bindCountryChangeRefresh();
		syncSubformToChosenRate();
		bindPickupSelect();
	} );

	$document.on( 'update_checkout', startShippingMethodsLoading );
	$document.on( 'checkout_error', stopShippingMethodsLoading );

	$document.on( 'updated_checkout', function () {
		stopShippingMethodsLoading();
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		syncSubformToChosenRate();
		bindPickupSelect();
	} );
} )( window.jQuery );
