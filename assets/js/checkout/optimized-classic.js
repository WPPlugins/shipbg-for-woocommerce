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
	let compatibilityAddressRefreshBound = false;
	let compatibilityAddressUpdateTimer = null;
	let destinationChangePending = false;
	let destinationUpdateObserved = false;
	// The address fields that decide the rates: the country picks the
	// carriers, the city and postcode the prices and the nearby offices and
	// lockers. The street matters only for delivery to the door.
	const DESTINATION_FIELD_IDS = [
		'billing_country',
		'shipping_country',
		'billing_city',
		'shipping_city',
		'billing_postcode',
		'shipping_postcode',
	];
	const NATIVE_REQUIRED_ADDRESS_FIELDS = [
		'#billing_address_1',
		'#billing_city',
		'#billing_postcode',
		'#shipping_postcode',
	];

	const extend = window.ShipBGExtend;
	const SURFACE = 'optimized-classic';
	let filteredLabels = null;
	let lastOptionsKey = null;
	let lastConfirmedKey = '';
	let lastSearchQuery = '';

	function params() {
		return window.shipbg_checkout_params || {};
	}

	function emit( name, detail ) {
		extend.emit( name, Object.assign( { surface: SURFACE }, detail ) );
	}

	function label( key, fallback ) {
		if ( ! filteredLabels ) {
			filteredLabels = extend.labels( params().labels || {} );
		}
		return filteredLabels[ key ] || fallback || '';
	}

	function rateOptionSnapshot( input ) {
		const rateId = String( input.value || '' );
		const inputId = String( input.id || '' );
		const $label = inputId
			? $( 'label[for="' + inputId + '"]' ).first().clone()
			: $();
		$label.find( '.shipbg-rate-extras' ).remove();
		return extend.optionSnapshot( {
			id: rateId,
			carrier: carrierFromRateId( rateId ),
			delivery_type: renderedDeliveryType( rateId ),
			label: String( $label.text() || '' ).trim(),
		} );
	}

	function shipbgRateInputs() {
		return $(
			'form.checkout input[name^="shipping_method["], form.woocommerce-checkout input[name^="shipping_method["]'
		).filter( function () {
			return isShipbgRateId( String( this.value || '' ) );
		} );
	}

	function announceOptions() {
		const snapshots = shipbgRateInputs().get().map( rateOptionSnapshot );
		const key = snapshots
			.map( function ( o ) {
				return o.id;
			} )
			.join( '|' );
		if ( key === lastOptionsKey ) {
			return;
		}
		const hadOptions = lastOptionsKey;
		lastOptionsKey = key;
		if ( snapshots.length || hadOptions ) {
			emit( 'options-loaded', {
				options: snapshots,
				count: snapshots.length,
			} );
		}
	}

	function announceConfirmed() {
		const rateId = chosenRateId();
		if ( ! isShipbgRateId( rateId ) ) {
			lastConfirmedKey = '';
			return;
		}
		const pointId = String(
			$( 'input[name="shipbg_carrier_point_id"]' ).first().val() || ''
		);
		const key = rateId + '|' + pointId;
		if ( key === lastConfirmedKey ) {
			return;
		}
		lastConfirmedKey = key;
		emit( 'selection-confirmed', {
			option_id: rateId,
			carrier: carrierFromRateId( rateId ),
			delivery_type: renderedDeliveryType( rateId ),
			pickup_point_id: pointId || null,
		} );
	}

	function compatibilityAdapters() {
		const configured = params().compatibility_adapters;
		if ( ! Array.isArray( configured ) ) {
			return [];
		}

		return configured.filter( function ( adapter ) {
			const rootSelector = String(
				( adapter && adapter.root_selector ) || ''
			);
			return rootSelector && $( rootSelector ).length;
		} );
	}

	function adapterSelector( adapter, key ) {
		return String( ( adapter && adapter[ key ] ) || '' );
	}

	function adapterSelectorList( adapter, key ) {
		const selectors = adapter && adapter[ key ];
		return Array.isArray( selectors )
			? selectors.map( String ).filter( Boolean )
			: [];
	}

	function isShipbgRateId( rateId ) {
		return typeof rateId === 'string' && rateId.indexOf( 'shipbg_' ) === 0;
	}

	function stripInstance( rateId ) {
		return ( rateId || '' ).replace( /:\d+$/, '' );
	}

	function carrierFromRateId( rateId ) {
		const base = stripInstance( rateId );
		const parts = base.split( '_' );
		// Format: shipbg_<carrier>_<delivery_type>
		// When carrier is single-word: parts[1]. When delivery_type is multi-word
		// (e.g. "home_delivery") that breaks. For now we assume single-token delivery types.
		return parts[ 1 ] || '';
	}

	/**
	 * The delivery type PHP rendered for a rate (`data-delivery-type` on its
	 * `.shipbg-rate-extras`), or null when the row does not expose it. The rate
	 * id suffix is not a delivery type (it can be a hash or a multi-word type).
	 *
	 * @param {string} rateId Rate id (value of the radio).
	 * @return {string|null} Delivery type.
	 */
	function renderedDeliveryType( rateId ) {
		const $input = $( 'input[name^="shipping_method["]' ).filter(
			function () {
				return String( this.value || '' ) === rateId;
			}
		);
		const $extras = $input
			.first()
			.closest( 'li' )
			.find( '.shipbg-rate-extras' )
			.first();
		return String( $extras.attr( 'data-delivery-type' ) || '' ) || null;
	}

	function isPickupKindRateId( rateId ) {
		if ( ! isShipbgRateId( stripInstance( rateId ) ) ) {
			return false;
		}
		return PICKUP_KINDS.indexOf( renderedDeliveryType( rateId ) ) !== -1;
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
		// relocatePicker() moves the sub-form into the picker slot and hides
		// this row; shown again empty, it is a blank line in the order summary.
		if ( $row.find( '.shipbg-optimized-subform' ).length ) {
			$row.removeAttr( 'hidden' ).show();
		}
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

	function syncCompatibilityShippingSelection( rateId ) {
		compatibilityAdapters().forEach( function ( adapter ) {
			const rootSelector = adapterSelector( adapter, 'root_selector' );
			const mirrorSelector = adapterSelector(
				adapter,
				'shipping_selection_mirror_selector'
			);
			if ( ! rootSelector || ! mirrorSelector ) {
				return;
			}

			$( rootSelector ).find( mirrorSelector ).first().val( rateId );
		} );
	}

	function syncSubformToChosenRate() {
		const rateId = chosenRateId();
		const isPickup = isPickupKindRateId( rateId );
		updateHiddenInputs( rateId );
		syncCompatibilityShippingSelection( rateId );
		syncAddressRequirements( isPickup, rateId );
		if ( isPickup ) {
			showSubform();
			configurePickupSelect( rateId );
			$( 'body' ).addClass( 'shipbg-pickup-active' );
		} else {
			clearPickupSelection( 'delivery_type_changed' );
			hideSubform();
			$( 'body' ).removeClass( 'shipbg-pickup-active' );
		}
	}

	function syncPostcodeLabel( $row, required ) {
		const labels = window.wc_address_i18n_params;
		if ( ! labels ) {
			return;
		}
		const $label = $row.find( 'label' ).first();
		$label.find( required ? '.optional' : '.required' ).remove();
		if ( ! $label.find( required ? '.required' : '.optional' ).length ) {
			$label.append( ' ' ).append(
				$(
					'<span>',
					required
						? {
								class: 'required',
								'aria-hidden': 'true',
								text: '*',
						  }
						: {
								class: 'optional',
								text: '(' + labels.i18n_optional_text + ')',
						  }
				)
			);
		}
	}

	/**
	 * Keep browser and Woo validation aligned with the active delivery kind.
	 * PHP owns server-side required state; this only prevents hidden address
	 * inputs from blocking native browser submission while pickup is active.
	 *
	 * @param {boolean} isPickup Whether a pickup rate is selected.
	 * @param {string}  rateId   Selected native WooCommerce rate ID.
	 */
	function syncAddressRequirements( isPickup, rateId ) {
		const adapters = compatibilityAdapters();
		const optionalEcontPostcode =
			$( '.shipbg-optimized-subform' ).first().attr(
				'data-econt-bg-city-postcode'
			) === '1' &&
			/^shipbg_econt_home_delivery(?:_[a-f0-9]+)?$/.test(
				stripInstance( rateId )
			) && deliveryField( 'country' ).val() === 'BG';
		let requiredSelectors = [];
		let requiredRowClasses = [ 'validate-required' ];

		adapters.forEach( function ( adapter ) {
			requiredSelectors = requiredSelectors.concat(
				adapterSelectorList(
					adapter,
					'required_address_field_selectors'
				)
			);
			requiredRowClasses = requiredRowClasses.concat(
				adapterSelectorList( adapter, 'required_row_classes' )
			);
		} );

		if ( ! requiredSelectors.length ) {
			requiredSelectors = NATIVE_REQUIRED_ADDRESS_FIELDS;
		}
		requiredSelectors = [
			...new Set(
				requiredSelectors.concat( [
					'#billing_postcode',
					'#shipping_postcode',
				] )
			),
		];
		requiredRowClasses = [ ...new Set( requiredRowClasses ) ];

		requiredSelectors.forEach( function ( selector ) {
			const $field = $( selector ).first();
			if ( ! $field.length ) {
				return;
			}

			const $row = $field.closest( '.form-row' );
			const wasRequired =
				$field.is( '[required]' ) ||
				$field.attr( 'data-shipbg-address-required' ) === '1' ||
				requiredRowClasses.some( function ( className ) {
					return $row.hasClass( className );
				} );

			if ( wasRequired ) {
				$field.attr( 'data-shipbg-address-required', '1' );
			}

			const isPostcode = $field.is(
				'#billing_postcode, #shipping_postcode'
			);
			const activeEcontPostcode =
				isPostcode &&
				optionalEcontPostcode &&
				$field.is( deliveryField( 'postcode' ) );
			if ( isPostcode ) {
				$row.toggleClass(
					'shipbg-econt-postcode-hidden',
					activeEcontPostcode
				);
				if ( activeEcontPostcode ) {
					$field.val( '' );
				}
			}
			const relaxed = isPickup || activeEcontPostcode;
			if ( relaxed ) {
				$field.removeAttr( 'required aria-required' );
				$row.removeClass( requiredRowClasses.join( ' ' ) );
				if ( isPostcode ) {
					$row.removeClass(
						'woocommerce-invalid woocommerce-invalid-required-field'
					);
					syncPostcodeLabel( $row, false );
				}
				return;
			}

			if ( $field.attr( 'data-shipbg-address-required' ) === '1' ) {
				$field.attr( {
					required: 'required',
					'aria-required': 'true',
				} );
				$row.addClass( requiredRowClasses.join( ' ' ) );
				if ( isPostcode ) {
					syncPostcodeLabel( $row, true );
				}
			}
		} );
	}

	/**
	 * Close the pickup picker that is about to be replaced and take the focus
	 * out of it first. SelectWoo keeps its open and focus state on the
	 * instance and listens for Space, Enter and Down on the whole document. A
	 * focused picker removed from the page never sees its blur, so the next
	 * Space typed anywhere (the street field) opens its detached dropdown at
	 * the top of the page and moves the focus into its search box.
	 *
	 * @param {Object} $slot Picker slot whose contents are replaced.
	 */
	function releasePickupSelect( $slot ) {
		$slot
			.find( '#shipbg-pickup-select.select2-hidden-accessible' )
			.selectWoo( 'close' );
		const slot = $slot.get( 0 );
		const active = slot.ownerDocument.activeElement;
		if ( active && $.contains( slot, active ) ) {
			active.blur();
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

		releasePickupSelect( $slot );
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
	 * relocations run after WC's `updated_checkout` event and move nothing
	 * while the order is already right, so a field being typed in keeps focus.
	 *
	 * Fields keep WooCommerce's order, by each row's `data('priority')`.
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

		const priority = function ( row ) {
			return Number( $( row ).data( 'priority' ) ) || 0;
		};
		// Array#sort is stable, so rows without a priority keep their order.
		const fields = addressSelectors
			.map( function ( sel ) {
				return $( sel ).get( 0 );
			} )
			.filter( Boolean )
			.sort( function ( a, b ) {
				return priority( a ) - priority( b );
			} );
		const current = $container.children().get();
		if (
			current.length === fields.length &&
			fields.every( function ( field, index ) {
				return current[ index ] === field;
			} )
		) {
			return;
		}

		$container.append( fields );
	}

	function pickupPointLabel( point ) {
		const name = String( point.name || point.location_name || '' );
		const address = String( point.address || '' );
		const city = String( point.city || '' );
		const location = extend.rowsText(
			extend.pickupPointDetails(
				[
					{ label: '', value: address },
					{ label: '', value: city },
				],
				extend.pickupPointSnapshot( {
					id: point.id,
					name,
					address,
					city,
					type: point.type,
				} ),
				{ surface: SURFACE, view: 'search-result' }
			),
			', '
		);

		return name + ( location ? ' — ' + location : '' );
	}

	function pickupPointSelectionLabel( point ) {
		return String( point.name || point.location_name || point.text || '' );
	}

	/**
	 * A field of the address the order ships to: the shipping address when
	 * "Ship to a different address?" is ticked, the billing one otherwise.
	 *
	 * @param {string} name Field name without the section, e.g. `country`.
	 * @return {jQuery} The field.
	 */
	function deliveryField( name ) {
		const section = $( '#ship-to-different-address-checkbox' ).is(
			':checked'
		)
			? 'shipping'
			: 'billing';

		return $( '#' + section + '_' + name );
	}

	function clearPickupSelection( reason ) {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length ) {
			return;
		}

		const $inputs = $form.find(
			'input[name="shipbg_pickup_point_id"], input[name="shipbg_pickup_point_name"], input[name="shipbg_carrier_point_id"]'
		);
		const hadSelection = $inputs.filter( function () {
			return String( $( this ).val() || '' ) !== '';
		} ).length;
		$inputs.val( '' );
		if ( hadSelection ) {
			lastConfirmedKey = '';
			emit( 'selection-cleared', { reason } );
		}
	}

	// An office or locker belongs to the delivery locality it was chosen in.
	// The tracker (utils/pickup-locality.js) holds the rule; this checkout keeps
	// no home selection in these inputs, so clearing the point is all it does.
	const pickupLocality = window.ShipBGPickupLocality.create( {
		readLocality() {
			return {
				city: deliveryField( 'city' ).val(),
				postcode: deliveryField( 'postcode' ).val(),
			};
		},
		readPoint() {
			return String(
				$( 'input[name="shipbg_pickup_point_id"]' ).first().val() || ''
			);
		},
		clear() {
			clearPickupSelection( 'address_changed' );
		},
	} );

	function applyPickupPointSelection( point ) {
		const $form = $( 'form.checkout, form.woocommerce-checkout' ).first();
		if ( ! $form.length || ! point ) {
			return;
		}

		const pointId = String( point.id || point.code || '' );
		const carrierPointId = String(
			point.carrier_point_id || point.id || point.code || ''
		);
		// "name, address", as Classic checkout stores it, so the order shows
		// where the office is. A point rendered by the server carries both.
		const name = pickupPointSelectionLabel( point );
		const address = String( point.address || '' );
		const pointName = address ? name + ', ' + address : name;

		emit( 'pickup-point-selected', {
			carrier:
				String( point.carrier || '' ) ||
				carrierFromRateId( chosenRateId() ),
			pickup_point: extend.pickupPointSnapshot( {
				id: carrierPointId,
				name,
				address,
				city: point.city,
				type: point.type,
			} ),
		} );

		$form.find( 'input[name="shipbg_pickup_point_id"]' ).val( pointId );
		$form.find( 'input[name="shipbg_pickup_point_name"]' ).val( pointName );
		$form
			.find( 'input[name="shipbg_carrier_point_id"]' )
			.val( carrierPointId );
		pickupLocality.bind();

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

		items = extend.pickupPoints( items, {
			surface: SURFACE,
			view: 'search',
		} );
		emit( 'pickup-search-completed', {
			carrier: String( $( '#shipbg-pickup-select' ).attr( 'data-carrier' ) || '' ) || null,
			count: items.length,
		} );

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
		const deliveryType = renderedDeliveryType( rateId ) || '';
		const previousCarrier = String( $select.attr( 'data-carrier' ) || '' );
		const previousType = String( $select.attr( 'data-type' ) || '' );

		if (
			previousCarrier &&
			( previousCarrier !== carrier || previousType !== deliveryType )
		) {
			clearPickupSelection( 'rate_changed' );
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

		// With the city already entered, the picker opens on the points of
		// that city, as if the customer had typed it, instead of asking for a
		// city the checkout already has. It is the same text search as typing,
		// so the backend's spelling handling (Varna / Варна) applies.
		const knownCity = String( deliveryField( 'city' ).val() || '' ).trim();

		$select.data( 'shipbgSelectWoo', true );
		$select.selectWoo( {
			width: '100%',
			placeholder: String( $select.attr( 'data-placeholder' ) || '' ),
			minimumInputLength: knownCity !== '' ? 0 : 2,
			language: {
				searching() {
					return label( 'searching', 'Searching...' );
				},
				noResults() {
					return label( 'no_results', 'No results' );
				},
			},
			ajax: {
				url: p.pickup_points_url,
				dataType: 'json',
				delay: 250,
				headers: p.rest_nonce ? { 'X-WP-Nonce': p.rest_nonce } : {},
				transport( ajaxParams, success, failure ) {
					const request = $.ajax( ajaxParams );
					request.then( success );
					request.fail( function ( _jqXHR, textStatus ) {
						if ( textStatus !== 'abort' ) {
							emit( 'pickup-search-failed', {
								carrier:
									String( $select.attr( 'data-carrier' ) || '' ) || null,
							} );
						}
						failure();
					} );
					return request;
				},
				data( query ) {
					lastSearchQuery = query.term || '';
					// The country leaves out points abroad (Speedy's partner lockers).
					return {
						carrier: String( $select.attr( 'data-carrier' ) || '' ),
						type: String( $select.attr( 'data-type' ) || '' ),
						query: query.term ? query.term : knownCity,
						recipient_country_code: String(
							deliveryField( 'country' ).val() || ''
						),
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
					label( 'search_point', 'Search for a pickup point' )
				);
			} )
			.on( 'select2:select.shipbg-optimized', function ( event ) {
				applyPickupPointSelection( event.params.data );
			} )
			.on( 'select2:clear.shipbg-optimized', function () {
				clearPickupSelection( 'cleared' );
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
					const rateId = String( this.value || '' );
					if ( isShipbgRateId( rateId ) ) {
						emit( 'option-selected', {
							option_id: rateId,
							carrier: carrierFromRateId( rateId ),
							delivery_type: renderedDeliveryType( rateId ),
						} );
					}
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
	 * ShipBG rates can differ by payment method (for example, COD).
	 * WooCommerce emits `payment_method_selected` for the native gateway
	 * controls but does not recalculate shipping from that event.
	 */
	function bindPaymentMethodRefresh() {
		$( 'body' )
			.off( 'payment_method_selected.shipbg-optimized' )
			.on( 'payment_method_selected.shipbg-optimized', function () {
				$( this ).trigger( 'update_checkout' );
			} );
	}

	function bindCompatibilityAddressRefresh() {
		const adapters = compatibilityAdapters();
		const recalculationSelectors = [
			...new Set(
				adapters.flatMap( function ( adapter ) {
					return adapterSelectorList(
						adapter,
						'recalculation_field_selectors'
					);
				} )
			),
		];

		if (
			compatibilityAddressRefreshBound ||
			! recalculationSelectors.length
		) {
			return;
		}
		compatibilityAddressRefreshBound = true;

		document.addEventListener(
			'input',
			function ( event ) {
				const target = event.target;
				if (
					! target ||
					! target.matches( recalculationSelectors.join( ',' ) )
				) {
					return;
				}

				window.clearTimeout( compatibilityAddressUpdateTimer );
				compatibilityAddressUpdateTimer = window.setTimeout(
					function () {
						const requiredFieldsReady = adapters.every(
							function ( adapter ) {
								return adapterSelectorList(
									adapter,
									'required_address_field_selectors'
								).every( function ( selector ) {
									const $field = $( selector ).first();
									return (
										! $field.length ||
										! $field.is( ':visible[required]' ) ||
										String( $field.val() || '' ).trim() !==
											''
									);
								} );
							}
						);
						if ( requiredFieldsReady ) {
							$( 'body' ).trigger( 'update_checkout' );
						}
					},
					300
				);
			},
			true
		);
	}

	/**
	 * Woo normally refreshes checkout when an address field changes. Its
	 * `maybe_update_checkout` guard deliberately suppresses that refresh while
	 * another required address input next to it is empty — here the street,
	 * which Enhanced checkout moves next to the city. The destination fields
	 * must refresh at once: the country decides which carriers qualify, and the
	 * city and postcode bring the offices and lockers, which need no street.
	 *
	 * Capture phase marks the change before Woo's delegated handlers run.
	 * If Woo emits `update_checkout` during the normal bubble phase we observe it
	 * and do nothing; otherwise the zero-delay fallback emits exactly one update.
	 */
	function bindDestinationChangeRefresh() {
		$( 'body' )
			.off( 'update_checkout.shipbg-destination' )
			.on( 'update_checkout.shipbg-destination', function () {
				if ( destinationChangePending ) {
					destinationUpdateObserved = true;
				}
			} );

		document.addEventListener(
			'change',
			function ( event ) {
				const target = event.target;
				if (
					! target ||
					DESTINATION_FIELD_IDS.indexOf( target.id ) === -1
				) {
					return;
				}

				destinationChangePending = true;
				destinationUpdateObserved = false;

				window.setTimeout( function () {
					if (
						destinationChangePending &&
						! destinationUpdateObserved
					) {
						$( 'body' ).trigger( 'update_checkout' );
					}
					destinationChangePending = false;
				}, 0 );
			},
			true
		);
	}

	/**
	 * Find the checkout-owned element that displays the shipping rates.
	 *
	 * Compatibility adapters own their native AJAX fragments. Native Enhanced
	 * checkout falls back to ShipBG's relocated picker slot.
	 *
	 * @return {Object} Loading targets.
	 */
	function shippingMethodsLoadingTargets() {
		let $targets = $();

		compatibilityAdapters().forEach( function ( adapter ) {
			const rootSelector = adapterSelector( adapter, 'root_selector' );
			const loadingSelector = adapterSelector(
				adapter,
				'loading_target_selector'
			);
			if ( ! rootSelector || ! loadingSelector ) {
				return;
			}

			const $target = $( rootSelector ).find( loadingSelector ).first();
			if ( $target.length ) {
				$target.data(
					'shipbg-visible-loading-indicator',
					true === adapter.visible_loading_indicator
				);
				$targets = $targets.add( $target );
			}
		} );

		if ( $targets.length ) {
			return $targets;
		}

		const $slot = $( '#shipbg-optimized-picker-slot' );
		if ( ! $slot.length || ! $slot.children().length ) {
			return $targets;
		}

		return $targets.add( $slot );
	}

	function addVisibleShippingMethodsLoadingIndicator( $target ) {
		if ( $target.children( '.shipbg-shipping-methods-loading' ).length ) {
			return;
		}

		const $indicator = $( '<span>', {
			'aria-label': label(
				'updating_rates',
				'Updating delivery prices…'
			),
			class: 'shipbg-shipping-methods-loading',
			role: 'status',
		} ).append(
			$( '<span>', {
				'aria-hidden': 'true',
				class: 'shipbg-shipping-methods-loading__spinner',
			} )
		);

		$target
			.addClass( 'shipbg-shipping-methods-loading-target' )
			.append( $indicator );
	}

	/**
	 * Mirror WooCommerce's native order-review loading treatment on the
	 * visible shipping methods.
	 */
	function startShippingMethodsLoading() {
		shippingMethodsLoadingTargets().each( function () {
			const $target = $( this );
			$target.attr( 'aria-busy', 'true' ).addClass( 'processing' );
			if ( $target.data( 'shipbg-visible-loading-indicator' ) ) {
				addVisibleShippingMethodsLoadingIndicator( $target );
				return;
			}
			if ( typeof $target.block === 'function' ) {
				$target.block( {
					message: null,
					overlayCSS: {
						background: '#fff',
						opacity: 0.6,
					},
				} );
			}
		} );
	}

	function stopShippingMethodsLoading() {
		shippingMethodsLoadingTargets().each( function () {
			const $target = $( this );
			$target
				.removeAttr( 'aria-busy' )
				.removeClass(
					'processing shipbg-shipping-methods-loading-target'
				)
				.children( '.shipbg-shipping-methods-loading' )
				.remove();
			if ( typeof $target.unblock === 'function' ) {
				$target.unblock();
			}
		} );
	}

	/**
	 * Recover when the order review changes outside WooCommerce's own
	 * update_checkout → updated_checkout cycle (themes that remove cart items
	 * via their own AJAX and swap the review HTML in). Without a native cycle
	 * the relocated picker keeps the previous cart's prices and the freshly
	 * injected native shipping list shows up a second time.
	 *
	 * Loop guards: never trigger while a native update is in flight (tracked
	 * from update_checkout to updated_checkout/checkout_error, with a stale
	 * timeout), debounce, and a minimum interval between automatic refreshes.
	 * Our own relocation leaves no `shipping_method[]` input inside
	 * `#order_review tr.shipping`, so it never looks like a stray list.
	 */
	const OUTSIDE_REFRESH_DEBOUNCE_MS = 150;
	const OUTSIDE_REFRESH_MIN_INTERVAL_MS = 1000;
	const UPDATE_IN_FLIGHT_STALE_MS = 15000;
	let updateStartedAt = 0;
	let outsideRefreshTimer = null;
	let lastOutsideRefreshAt = 0;
	let reviewObserver = null;

	function nativeUpdateInFlight() {
		return (
			updateStartedAt > 0 &&
			Date.now() - updateStartedAt < UPDATE_IN_FLIGHT_STALE_MS
		);
	}

	function strayShippingListInReview() {
		return (
			$( '#shipbg-optimized-picker-slot' ).length > 0 &&
			$( '#order_review tr.shipping input[name^="shipping_method["]' )
				.length > 0
		);
	}

	function scheduleOutsideRefresh( requireStray ) {
		window.clearTimeout( outsideRefreshTimer );
		outsideRefreshTimer = window.setTimeout( function () {
			if (
				nativeUpdateInFlight() ||
				Date.now() - lastOutsideRefreshAt <
					OUTSIDE_REFRESH_MIN_INTERVAL_MS ||
				( requireStray && ! strayShippingListInReview() ) ||
				! $( '#shipbg-optimized-picker-slot' ).length
			) {
				return;
			}
			lastOutsideRefreshAt = Date.now();
			$( document.body ).trigger( 'update_checkout' );
		}, OUTSIDE_REFRESH_DEBOUNCE_MS );
	}

	function observeReviewForStrayShippingList() {
		const form = document.querySelector(
			'form.checkout, form.woocommerce-checkout'
		);
		if ( reviewObserver || ! form || ! window.MutationObserver ) {
			return;
		}
		reviewObserver = new window.MutationObserver( function () {
			if ( strayShippingListInReview() ) {
				scheduleOutsideRefresh( true );
			}
		} );
		reviewObserver.observe( form, { childList: true, subtree: true } );
	}

	$document.on( 'update_checkout', function () {
		updateStartedAt = Date.now();
	} );
	$document.on( 'updated_checkout checkout_error', function () {
		updateStartedAt = 0;
	} );
	$document.on(
		'removed_from_cart updated_wc_div',
		function () {
			scheduleOutsideRefresh( false );
		}
	);

	// An office or locker belongs to the city it was chosen in. Checked before
	// WooCommerce serializes the form (its update_checkout handler waits on a
	// timer) and before the submit (checkout_place_order, fired with
	// triggerHandler, so the form itself is bound).
	$document.on( 'update_checkout', pickupLocality.drop );
	$document.ready( function () {
		pickupLocality.bind();
		$( 'form.checkout, form.woocommerce-checkout' )
			.first()
			.on( 'checkout_place_order', function () {
				pickupLocality.drop();
			} );
		observeReviewForStrayShippingList();
		announceOptions();
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		bindRateChange();
		bindPaymentMethodRefresh();
		bindCompatibilityAddressRefresh();
		bindDestinationChangeRefresh();
		syncSubformToChosenRate();
		bindPickupSelect();
	} );

	$document.on( 'update_checkout', startShippingMethodsLoading );
	$document.on( 'checkout_error', stopShippingMethodsLoading );
	$document.on(
		'country_to_state_changing',
		function ( event, country, $wrapper ) {
			$wrapper
				.find( '#billing_postcode, #shipping_postcode' )
				.each( function () {
					const $field = $( this );
					const required = $field
						.closest( '.form-row' )
						.hasClass( 'validate-required' );
					$field.attr(
						'data-shipbg-address-required',
						required ? '1' : '0'
					);
					if ( ! required ) {
						$field.removeAttr( 'required aria-required' );
					}
				} );
			syncAddressRequirements(
				isPickupKindRateId( chosenRateId() ),
				chosenRateId()
			);
		}
	);
	$document.on( 'change', '#ship-to-different-address-checkbox', function () {
		syncAddressRequirements(
			isPickupKindRateId( chosenRateId() ),
			chosenRateId()
		);
	} );

	$document.on( 'updated_checkout', function () {
		// The delivery locality changed after the request that rendered this
		// fragment was sent: its point belongs to the old locality.
		if ( pickupLocality.isStale() ) {
			pickupLocality.clear();
		} else {
			pickupLocality.bindRendered();
		}
		stopShippingMethodsLoading();
		relocatePicker();
		relocateAddressFieldsBelowPicker();
		bindCompatibilityAddressRefresh();
		syncSubformToChosenRate();
		bindPickupSelect();
		announceOptions();
		announceConfirmed();
	} );
} )( window.jQuery );
