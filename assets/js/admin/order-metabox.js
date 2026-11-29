/**
 * ShipBG Order Meta Box
 *
 * Handles shipment creation, label generation, tracking display,
 * cancellation, and return creation via AJAX from the WooCommerce
 * order edit page. Sends requests to the ShipBG REST API with
 * proper nonce authentication.
 *
 * @package
 * @since   1.0.0
 */

/* global jQuery, shipbgMetabox */

( function ( $ ) {
	'use strict';

	/**
	 * Width of every select2 in the order box: the width of WooCommerce's
	 * `.short` fields. Explicit, because select2 measures 0 on a row that is
	 * hidden when it is set up.
	 *
	 * @type {string}
	 */
	const SELECT_WIDTH = '50%';

	/**
	 * The Service select's blank value: shown in the closed select (its text
	 * carries a message such as "Choose the office first…"), never offered in
	 * the list.
	 *
	 * @type {string}
	 */
	const SERVICE_PLACEHOLDER = '<option value="" selected disabled hidden></option>';

	/**
	 * How an office or locker reads in the order box's pickers: its name,
	 * then its address after a dash. Shared by Pickup Location and the
	 * Hand-over point.
	 *
	 * @param {string} name    Point name.
	 * @param {string} address Address line ('' for none).
	 * @return {string}
	 */
	function pointText( name, address ) {
		return name + ( address ? ' — ' + address : '' );
	}

	/**
	 * ShipBG Meta Box controller.
	 *
	 * @type {Object}
	 */
	/**
	 * Whether a keyed field contributes to the posted/read state.
	 *
	 * A disabled field is skipped, except a prepaid-locked payer: it is greyed
	 * out for display only and is still sent, unless applies-when hid its
	 * `.form-field` wrapper. `data-shipbg-locked` (a shipment already exists)
	 * stays a plain disabled field.
	 *
	 * @param {Element} el Keyed form control.
	 * @return {boolean}
	 */
	function isSubmittable( el ) {
		if ( ! el.disabled ) {
			return true;
		}
		if ( el.getAttribute( 'data-shipbg-prepaid-locked' ) !== '1' ) {
			return false;
		}
		const wrap = el.closest( '.form-field' );
		return ! wrap || window.getComputedStyle( wrap ).display !== 'none';
	}

	/**
	 * A JSON object from a data attribute the server emits; absent or malformed reads as {}.
	 *
	 * @param {Element} el   Element carrying the attribute.
	 * @param {string}  name Attribute name.
	 * @return {Object} Parsed object.
	 */
	function jsonAttribute( el, name ) {
		try {
			return JSON.parse( el.getAttribute( name ) || '{}' );
		} catch ( e ) {
			return {};
		}
	}

	/**
	 * Whether every field a condition names holds one of the values it allows.
	 *
	 * @param {Object} cond  Map of data-shipbg-key → value or list of values.
	 * @param {Object} state Map of data-shipbg-key → current value (readState).
	 * @return {boolean} True when every named field matches.
	 */
	function conditionMet( cond, state ) {
		return Object.keys( cond ).every( function ( k ) {
			const v = cond[ k ];
			// state[k] is always a string DOM value; v comes from JSON.parse
			// so it may be a number/boolean. Coerce BOTH sides to String so
			// a schema condition value of 1/true matches the "1"/"true" DOM
			// value.
			const sv = String( state[ k ] == null ? '' : state[ k ] );
			return Array.isArray( v )
				? v.map( String ).indexOf( sv ) > -1
				: sv === String( v );
		} );
	}

	/**
	 * Show or hide a keyed field's row. A hidden field is disabled so it is not
	 * posted; a shown one keeps the lock of a created shipment or a prepaid payer.
	 *
	 * @param {Element} el   Keyed form control.
	 * @param {boolean} show Whether the field applies.
	 * @return {void}
	 */
	function applyShown( el, show ) {
		const wrap = el.closest( '.form-field' ) || el.parentNode;
		if ( wrap ) {
			wrap.style.display = show ? '' : 'none';
		}
		// Never re-enable a field locked by the create-state (a shipment
		// already exists): hide => disable, show => keep the lock.
		const locked = el.getAttribute( 'data-shipbg-locked' ) === '1';
		const prepaidLocked = el.getAttribute( 'data-shipbg-prepaid-locked' ) === '1';
		el.disabled = ! show || locked || prepaidLocked;
	}

	const ShipBGMetaBox = {
		/**
		 * Initialize the meta box controller.
		 *
		 * @return {void}
		 */
		init() {
			this.$wrapper = $( '#shipbg-metabox-wrapper' );

			if ( ! this.$wrapper.length ) {
				return;
			}

			this.orderId = this.$wrapper.data( 'order-id' );
			this.state = this.$wrapper.data( 'state' );
			this.shipmentId = this.$wrapper.data( 'shipment-id' );
			this.trackingCode = this.$wrapper.data( 'tracking-code' );
			this.carrierName = this.$wrapper.data( 'carrier-name' ) || '';
			this.paymentMethod = this.$wrapper.data( 'payment-method' ) || '';
			this.$notices = this.$wrapper.find( '.shipbg-metabox-notices' );

			this.selectedPickupPoint = null;
			this.leftPickupPoint = null;
			this.bindEvents();
			this.defaultToShippingTab();
			this.toggleCarrierSection( $( '#shipbg-carrier' ).val() );
			this.onServiceTypeChange();

			const $visibilityRoot = document.getElementById( 'shipbg-shipping' );
			if ( $visibilityRoot ) {
				this.applyVisibility( $visibilityRoot );
				$visibilityRoot.addEventListener( 'change', function () {
					ShipBGMetaBox.applyVisibility( $visibilityRoot );
				} );
			}

			const $pickupSelect = $( '#shipbg-pickup-point-select' );
			if ( $pickupSelect.length && $( '#shipbg-pickup-selector-wrap' ).is( ':visible' ) ) {
				this.initPickupPointSelect2( $pickupSelect );
			}

			this.loadPostOneInsurances();
			this.loadDirexInsurances();
			this.loadDirexCodMethods();
			this.loadSamedayPickupPoints();
			this.loadTrackingOnOpen();
			this.loadCarrierAdjustment();
			this.loadServiceOptions( document.getElementById( 'shipbg-service' ), 0 );
			this.loadCodPreview( 0 );
			$( document ).on( 'change', '#shipbg-metabox-wrapper :input', () => this.loadCodPreview() );
			$( document ).on( 'input', '#shipbg-cod-amount', () => this.loadCodPreview() );
		},

		/**
		 * Format a decimal amount from the backend for display. All number to
		 * string formatting of the carrier adjustment lives here.
		 *
		 * @param {number|string} amount   Decimal amount (e.g. 1.52).
		 * @param {string}        currency ISO currency code.
		 * @param {boolean}       signed   Prefix positive values with "+".
		 * @return {string} Formatted amount.
		 */
		formatAdjustmentAmount( amount, currency, signed ) {
			const value = Number( amount );
			const lang = document.documentElement.lang || undefined;
			let text;
			try {
				text = new Intl.NumberFormat( lang, {
					style: 'currency',
					currency,
				} ).format( value );
			} catch ( err ) {
				text = value.toFixed( 2 ) + ' ' + currency;
			}
			return signed && value > 0 ? '+' + text : text;
		},

		/**
		 * Minimal sprintf for "%s" and "%1$s" placeholders.
		 *
		 * @param {string}    template Template string.
		 * @param {...string} args     Replacement values.
		 * @return {string} Result.
		 */
		sprintfAdj( template, ...args ) {
			let next = 0;
			return String( template ).replace( /%(?:(\d+)\$)?s/g, function ( m, pos ) {
				const index = pos ? Number( pos ) - 1 : next++;
				return typeof args[ index ] === 'undefined' ? '' : args[ index ];
			} );
		},

		/**
		 * Describe a point as "{type} {id} {name}".
		 *
		 * @param {Object} point Point block { id, type, name }.
		 * @return {string} Description.
		 */
		describeAdjustmentPoint( point ) {
			const i18n = shipbgMetabox.i18n;
			const types = {
				apt: i18n.adjTypeApt,
				office: i18n.adjTypeOffice,
				address: i18n.adjTypeAddress,
			};
			return [ types[ point.type ] || '', point.id, point.name ]
				.filter( function ( part ) {
					return part !== null && part !== '' && typeof part !== 'undefined';
				} )
				.join( ' ' );
		},

		/**
		 * Build the modal template data from a carrier_adjustment block.
		 *
		 * @param {Object} adj Backend carrier_adjustment block.
		 * @return {Object} Template data.
		 */
		buildAdjustmentModalData( adj ) {
			const i18n = shipbgMetabox.i18n;
			const carrier = this.carrierName;
			const requested = adj.requested || {};
			const actual = adj.actual || {};
			const currency = adj.currency;
			const hasActual = actual.amount !== null && typeof actual.amount !== 'undefined';
			const hasRequested = requested.amount !== null && typeof requested.amount !== 'undefined';
			const hasDiff = adj.difference_amount !== null && typeof adj.difference_amount !== 'undefined';

			let cost = '';
			let payer = '';
			if ( hasActual && hasRequested && hasDiff && 0 === Number( adj.difference_amount ) ) {
				cost = this.sprintfAdj(
					i18n.adjCostSame,
					this.formatAdjustmentAmount( actual.amount, currency, false )
				);
			} else if ( hasActual && hasRequested && hasDiff ) {
				cost = this.sprintfAdj(
					i18n.adjCostCompare,
					this.formatAdjustmentAmount( actual.amount, currency, false ),
					this.formatAdjustmentAmount( requested.amount, currency, false ),
					this.formatAdjustmentAmount( adj.difference_amount, currency, true )
				);
				if ( Number( adj.difference_amount ) > 0 ) {
					if ( 'recipient' === adj.payer ) {
						payer = i18n.adjPayerRecipient;
					} else if ( 'sender' === adj.payer ) {
						payer = i18n.adjPayerSender;
					}
				}
			} else if ( hasActual ) {
				cost = this.sprintfAdj(
					i18n.adjCostActual,
					this.formatAdjustmentAmount( actual.amount, currency, false )
				);
			}

			let reason = '';
			if ( 'address' !== actual.type ) {
				if ( 'apt' === requested.type ) {
					reason = this.sprintfAdj( i18n.adjReasonApt, carrier );
				} else if ( 'office' === requested.type ) {
					reason = this.sprintfAdj( i18n.adjReasonOffice, carrier );
				}
			}

			return {
				title: this.sprintfAdj( i18n.adjTitle, carrier ),
				intro_before: this.sprintfAdj(
					i18n.adjIntroBefore,
					this.describeAdjustmentPoint( requested ),
					carrier
				),
				intro_actual: this.describeAdjustmentPoint( actual ),
				intro_after: reason ? '. ' + reason : '.',
				cost,
				payer,
				cancellable: true === adj.cancellable,
				cancel_label: i18n.adjCancel,
				keep_label: i18n.adjKeep,
			};
		},

		/**
		 * Open the carrier adjustment modal.
		 *
		 * @param {Object}        adj     Backend carrier_adjustment block.
		 * @param {Function|null} onClose Called once when the modal is dismissed
		 *                                (Keep, X, backdrop or Esc) without a cancel.
		 * @return {void}
		 */
		openCarrierAdjustmentModal( adj, onClose ) {
			const self = this;
			const i18n = shipbgMetabox.i18n;
			let busy = false;
			let closedWhileBusy = false;

			$( document.body ).WCBackboneModal( {
				template: 'shipbg-carrier-adjustment',
				variable: this.buildAdjustmentModalData( adj ),
			} );

			// "Keep" (#btn-ok) closes the modal through the same path as X/backdrop/Esc.
			$( document.body ).off( 'wc_backbone_modal_removed.shipbgAdj' ).on(
				'wc_backbone_modal_removed.shipbgAdj',
				function ( e, target ) {
					if ( target !== 'shipbg-carrier-adjustment' ) {
						return;
					}
					$( document.body ).off( '.shipbgAdj' );
					if ( busy ) {
						closedWhileBusy = true;
						return;
					}
					if ( onClose ) {
						onClose();
					}
				}
			);

			$( document.body ).off( 'click.shipbgAdj' ).on(
				'click.shipbgAdj',
				'#shipbg-adjustment-cancel',
				function ( ev ) {
					ev.preventDefault();
					if ( busy ) {
						return;
					}
					const $cancel = $( this );
					const $error = $( '.shipbg-adjustment-modal .shipbg-adjustment-error' );
					busy = true;
					$error.prop( 'hidden', true ).text( '' );
					$cancel.prop( 'disabled', true ).text( i18n.adjCancelling );

					self.requestCancel().then(
						function () {
							window.location.reload();
						}
					).catch(
						function () {
							busy = false;
							if ( closedWhileBusy ) {
								if ( onClose ) {
									onClose();
								} else {
									window.location.reload();
								}
								return;
							}
							const tracking = self.trackingCodeForAdjustment || self.trackingCode || '';
							const message = tracking
								? self.sprintfAdj( i18n.adjCancelFailedTracking, self.carrierName, tracking )
								: self.sprintfAdj( i18n.adjCancelFailed, self.carrierName );
							$cancel.prop( 'disabled', false ).text( i18n.adjRetry );
							$error.text( message ).prop( 'hidden', false );
						}
					);
				}
			);
		},

		/**
		 * On load of an order that already has a shipment, ask the backend
		 * whether the carrier changed the delivery point and, if so, show a
		 * one-line warning with a link to the details modal. Failures are silent.
		 *
		 * @return {void}
		 */
		loadCarrierAdjustment() {
			if ( ! this.shipmentId ) {
				return;
			}

			const self = this;
			ShipBGRestClient.get( 'orders/' + this.orderId + '/shipment' ).then(
				function ( response ) {
					const adj = response && response.carrier_adjustment;
					if ( ! adj ) {
						return;
					}
					const i18n = shipbgMetabox.i18n;
					const actual = adj.actual || {};
					const requested = adj.requested || {};
					const actualLabel = actual.id ? actual.id : self.describeAdjustmentPoint( actual );
					const hasDiff = adj.difference_amount !== null &&
						typeof adj.difference_amount !== 'undefined' &&
						0 !== Number( adj.difference_amount );
					const diff = hasDiff
						? ' (' + self.formatAdjustmentAmount( adj.difference_amount, adj.currency, true ) + ')'
						: '';
					const $notice = $( '<div>' )
						.addClass( 'shipbg-notice shipbg-notice--warning shipbg-adjustment-banner' )
						.append(
							document.createTextNode(
								self.sprintfAdj( i18n.adjBanner, self.carrierName, requested.id || '', actualLabel, diff ) + ' '
							)
						)
						.append(
							$( '<a>' )
								.attr( 'href', '#' )
								.text( i18n.adjDetails )
								.on( 'click', function ( ev ) {
									ev.preventDefault();
									self.openCarrierAdjustmentModal( adj, null );
								} )
						);
					self.$wrapper.prepend( $notice );
				}
			).catch( function () {} );
		},

		/**
		 * Populate the tracking timeline on page load for an existing
		 * shipment, reading already-stored events (no carrier poll). Without
		 * this the timeline stays empty until the user clicks Refresh, even
		 * though the backend already has events.
		 *
		 * @return {void}
		 */
		loadTrackingOnOpen() {
			if ( ! this.shipmentId ) {
				return;
			}

			$.ajax( {
				url:
					shipbgMetabox.restUrl +
					'tracking/' +
					encodeURIComponent( this.shipmentId ),
				method: 'GET',
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgMetabox.nonce );
				},
			} ).done(
				function ( response ) {
					this.renderTrackingEvents( response );
				}.bind( this )
			);
		},

		/**
		 * For an existing shipment (any non-create state), default to the
		 * "Shipping & Tracking" summary tab. WooCommerce's meta-box JS
		 * force-activates the first tab (General) on init, overriding the
		 * template's `active` class; re-assert the intended tab after it runs.
		 *
		 * @return {void}
		 */
		defaultToShippingTab() {
			if ( ! this.state || 'create' === this.state ) {
				return;
			}
			var $tab = this.$wrapper.find( '.shipping_tracking_tab a' );
			if ( $tab.length ) {
				setTimeout( function () { $tab.trigger( 'click' ); }, 0 );
			}
		},

		loadPostOneInsurances() {
			$( '.shipbg-postone-insurance-select' ).each( function () {
				const $select = $( this );
				const accountId = shipbgMetabox.postoneAccountId || '';
				if ( ! accountId ) {
					return;
				}
				const savedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );

				$.ajax( {
					url: shipbgMetabox.restUrl + 'carriers/' + encodeURIComponent( accountId ) + '/discovery',
					method: 'GET',
					dataType: 'json',
					headers: { 'X-WP-Nonce': shipbgMetabox.nonce },
				} ).done( function ( response ) {
					let payload = response || {};
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					const insurances = Array.isArray( payload.insurances ) ? payload.insurances : [];

					$select.find( 'option:not([value=""])' ).remove();

					$.each( insurances, function ( index, item ) {
						$select.append(
							$( '<option>' )
								.val( String( item.value ) )
								.text( item.name || item.value )
						);
					} );

					if ( savedValue ) {
						$select.val( savedValue );
					}
				} );
			} );
		},

		loadDirexInsurances() {
			$( '.shipbg-direx-insurance-select' ).each( function () {
				const $select = $( this );
				const accountId = shipbgMetabox.direxAccountId || '';
				if ( ! accountId ) {
					return;
				}
				const savedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );

				$.ajax( {
					url: shipbgMetabox.restUrl + 'carriers/' + encodeURIComponent( accountId ) + '/discovery',
					method: 'GET',
					dataType: 'json',
					headers: { 'X-WP-Nonce': shipbgMetabox.nonce },
				} ).done( function ( response ) {
					let payload = response || {};
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					const insurances = Array.isArray( payload.insurances ) ? payload.insurances : [];

					$select.find( 'option:not([value=""])' ).remove();

					$.each( insurances, function ( index, item ) {
						$select.append(
							$( '<option>' )
								.val( String( item.value ) )
								.text( item.name || item.value )
						);
					} );

					if ( savedValue ) {
						$select.val( savedValue );
					}
				} );
			} );
		},
		/**
		 * Enrich the server-rendered Sameday warehouse select with discovery.
		 *
		 * An empty select means "use the account default", so an unconfirmed
		 * saved override is never cleared — that would ship from a different
		 * warehouse than the price was quoted for.
		 *
		 * @return {void}
		 */
		loadSamedayPickupPoints() {
			const self = this;

			$( '.shipbg-sameday-pickup-point-select' ).each( function () {
				const $select = $( this );
				const accountId = shipbgMetabox.samedayAccountId || '';
				const savedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );

				if ( ! accountId ) {
					if ( savedValue ) {
						self.blockUnconfirmedSamedayWarehouse( $select );
					}
					return;
				}

				$.ajax( {
					url: shipbgMetabox.restUrl + 'carriers/' + encodeURIComponent( accountId ) + '/discovery',
					method: 'GET',
					dataType: 'json',
					headers: { 'X-WP-Nonce': shipbgMetabox.nonce },
				} ).done( function ( response ) {
					let payload = response || {};
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					const points = Array.isArray( payload.pickup_points ) ? payload.pickup_points : [];

					let savedIsKnown = false;
					const rendered = [];

					$.each( points, function ( index, item ) {
						const id = String( item.id );
						let label = item.alias || item.name || ( 'Pickup Point ' + id );
						if ( item.address ) {
							label += ' — ' + item.address;
						}
						const cityName = item.city && typeof item.city === 'object' ? item.city.name : item.city;
						if ( cityName ) {
							label += ' (' + cityName + ')';
						}
						if ( id === savedValue ) {
							savedIsKnown = true;
						}
						rendered.push( { id: id, label: label } );
					} );

					// Unknown to this account = the account-mismatch case.
					if ( savedValue && ! savedIsKnown ) {
						self.blockUnconfirmedSamedayWarehouse( $select );
						return;
					}

					$select.find( 'option:not([value=""])' ).remove();
					$.each( rendered, function ( index, option ) {
						$select.append( $( '<option>' ).val( option.id ).text( option.label ) );
					} );

					if ( savedValue ) {
						$select.val( savedValue );
					}

					self.clearUnconfirmedSamedayWarehouse( $select );
				} ).fail( function () {
					if ( savedValue ) {
						self.blockUnconfirmedSamedayWarehouse( $select );
					}
				} );
			} );
		},

		/**
		 * @param {jQuery} $select The warehouse select.
		 * @return {void}
		 */
		blockUnconfirmedSamedayWarehouse( $select ) {
			$select.attr( 'data-shipbg-warehouse-unconfirmed', '1' );
			$( '#shipbg-create-shipment' ).prop( 'disabled', true );
			this.showNotice( 'error', shipbgMetabox.i18n.samedayWarehouseUnverified );
		},

		/**
		 * @param {jQuery} $select The warehouse select.
		 * @return {void}
		 */
		clearUnconfirmedSamedayWarehouse( $select ) {
			$select.removeAttr( 'data-shipbg-warehouse-unconfirmed' );
		},
		loadDirexCodMethods() {
			$( '.shipbg-direx-cod-method-select' ).each( function () {
				const $select = $( this );
				const accountId = shipbgMetabox.direxAccountId || '';
				if ( ! accountId ) {
					return;
				}
				const savedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );

				$.ajax( {
					url: shipbgMetabox.restUrl + 'carriers/' + encodeURIComponent( accountId ) + '/discovery',
					method: 'GET',
					dataType: 'json',
					headers: { 'X-WP-Nonce': shipbgMetabox.nonce },
				} ).done( function ( response ) {
					let payload = response || {};
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					if ( payload.data && typeof payload.data === 'object' ) {
						payload = payload.data;
					}
					const codMethods = Array.isArray( payload.cod_methods ) ? payload.cod_methods : [];

					$select.find( 'option:not([value=""])' ).remove();

					$.each( codMethods, function ( index, item ) {
						$select.append(
							$( '<option>' )
								.val( String( item.value ) )
								.text( item.name || item.value )
						);
					} );

					if ( savedValue ) {
						$select.val( savedValue );
					}
				} );
			} );
		},
		/**
		 * Bind DOM event handlers.
		 *
		 * @return {void}
		 */
		bindEvents() {
			const self = this;

			// Carrier change.
			$( document ).on( 'change', '#shipbg-carrier', function ( e ) {
				self.onCarrierChange( e );
			} );

			// Create shipment.
			$( document ).on(
				'click',
				'#shipbg-create-shipment',
				function ( e ) {
					self.onCreateShipment( e );
				}
			);

			// Generate label.
			$( document ).on(
				'click',
				'#shipbg-generate-label',
				function ( e ) {
					self.onGenerateLabel( e );
				}
			);

			// Copy tracking code.
			$( document ).on( 'click', '#shipbg-copy-tracking', function ( e ) {
				self.onCopyTracking( e );
			} );

			// Refresh tracking.
			$( document ).on(
				'click',
				'#shipbg-refresh-tracking',
				function ( e ) {
					self.onRefreshTracking( e );
				}
			);

			// Toggle tracking events.
			$( document ).on( 'click', '#shipbg-toggle-events', function ( e ) {
				self.onToggleEvents( e );
			} );

			// Cancel shipment.
			$( document ).on(
				'click',
				'#shipbg-cancel-shipment',
				function ( e ) {
					self.onCancelShipment( e );
				}
			);

			// Show return form.
			$( document ).on(
				'click',
				'#shipbg-show-return-form',
				function ( e ) {
					self.onShowReturnForm( e );
				}
			);

			// Submit return.
			$( document ).on( 'click', '#shipbg-submit-return', function ( e ) {
				self.onSubmitReturn( e );
			} );

			// Copy return tracking code.
			$( document ).on(
				'click',
				'#shipbg-copy-return-tracking',
				function ( e ) {
					self.onCopyReturnTracking( e );
				}
			);

			// Create new shipment (from cancelled state).
			$( document ).on(
				'click',
				'#shipbg-create-new-shipment',
				function () {
					window.location.reload();
				}
			);

			// Service select (contract 2026-10-28): it renders with the
			// customer's service only; the list is fetched up front (on ready
			// and whenever carrier, delivery type, office or parcel change).
			// Opening it after a failed answer asks again.
			$( document ).on( 'focus', '#shipbg-service', function () {
				self.loadServiceOptions( this, 0 );
			} );
			// A different office changes which services can be quoted.
			$( document ).on( 'change', '#shipbg-pickup-point-id, #shipbg-pickup-point-name', function () {
				self._serviceOptionsToken = ( self._serviceOptionsToken || 0 ) + 1;
				self._serviceOptionsKey = null;
				self.loadServiceOptions( document.getElementById( 'shipbg-service' ) );
			} );
			$( document ).on( 'change input', '#shipbg-shipping [data-shipbg-scope="parcel"]', function () {
				self.loadServiceOptions( document.getElementById( 'shipbg-service' ) );
			} );
			$( document ).on( 'change', '#shipbg-service', function () {
				$( '#shipbg-service-code' ).val( this.value );
				if ( this.value ) {
					self._serviceChoiceRequired = false;
				}
			} );

			// A value shown only because it is the account's own setting is neither posted nor stored. The merchant
			// changing one of the carrier's such fields makes them all an explicit choice together (a point needs the
			// way it is handed in, and the other way round).
			$( document ).on( 'change', '#shipbg-shipping [data-shipbg-inherited]', function () {
				const carrier = this.getAttribute( 'data-shipbg-carrier' ) || '';
				$( '#shipbg-shipping [data-shipbg-inherited]' ).filter( function () {
					return ( this.getAttribute( 'data-shipbg-carrier' ) || '' ) === carrier;
				} ).removeAttr( 'data-shipbg-inherited' );
			} );

			// Backend-described handover fields lock Create at once: they need no settle delay, since
			// their initialization refreshes Select2 with change.select2 and never a plain change.
			$( document ).on( 'change', '#shipbg-metabox-wrapper [data-shipbg-recalc-immediate]', function () {
				$( '#shipbg-create-shipment' ).prop( 'disabled', true );
				ShipBGMetaBox.showNotice( 'warning', shipbgMetabox.i18n.settingsChanged );
			} );

			// When any form field changes, disable Create Shipment until recalculation.
			// Deferred: Select2 init fires 'change' events during page load.
			// Skip fields tagged [data-shipbg-no-recalc] — pure wire-body shapers that don't affect rate.
			setTimeout( function () {
				$( '#shipbg-metabox-wrapper' ).on( 'change input', '[data-shipbg-scope]', function () {
					if ( $( this ).is( '[data-shipbg-no-recalc]' ) ) {
						return;
					}
					$( '#shipbg-create-shipment' ).prop( 'disabled', true );
					ShipBGMetaBox.showNotice( 'warning', shipbgMetabox.i18n.settingsChanged );
				} );
			}, 1000 );

			// Sync metabox fields when WooCommerce recalculates order totals.
			$( document.body ).on( 'order-totals-recalculate-success', function () {
				self.syncFromOrder();
			} );

			$( document ).on( 'change', '#_payment_method', function () {
				self.syncFromOrder();
			} );

			$( document ).ajaxComplete( function ( event, xhr, settings ) {
				if ( ! settings.data || typeof settings.data !== 'string' ) {
					return;
				}
				var syncActions = [
					'woocommerce_save_order_items',
					'woocommerce_add_order_item',
					'woocommerce_remove_order_item',
					'woocommerce_add_order_fee',
					'woocommerce_add_order_shipping',
				];
				for ( var i = 0; i < syncActions.length; i++ ) {
					if ( settings.data.indexOf( 'action=' + syncActions[ i ] ) !== -1 ) {
						self.syncFromOrder();
						return;
					}
				}
			} );

			// Re-initialize Select2 when Carrier Options tab becomes visible.
			// Select2 calculates width on init; if the tab is hidden, width is 0.
			$( '#shipbg-shipping' ).on( 'click', '.wc-tabs a[href="#shipbg_carrier_options"]', function () {
				setTimeout( function () {
					const carrier = $( '#shipbg-carrier' ).val();
					if ( 'speedy' === carrier ) {
						const $speedyOffice = $( '#shipbg_speedy_sender_office_id' );
						if ( $speedyOffice.data( 'select2' ) ) {
							$speedyOffice.select2( 'destroy' );
						}
						ShipBGMetaBox.initSpeedySenderOfficeSelect2();
					}
					if ( 'econt' === carrier ) {
						const $econtOffice = $( '#shipbg_econt_sender_office_code' );
						if ( $econtOffice.data( 'select2' ) ) {
							$econtOffice.select2( 'destroy' );
						}
						ShipBGMetaBox.initEcontSelect2();
					}
					if ( 'postone' === carrier ) {
						const $postOneHsCode = $( '.shipbg-postone-hs-code-select' );
						$postOneHsCode.each( function () {
							if ( $( this ).data( 'select2' ) ) {
								$( this ).select2( 'destroy' );
							}
						} );
						ShipBGMetaBox.initPostOneHsCodeSelect2();
					}
					if ( 'direx' === carrier ) {
						const $direxHsCode = $( '.shipbg-direx-hs-code-select' );
						$direxHsCode.each( function () {
							if ( $( this ).data( 'select2' ) ) {
								$( this ).select2( 'destroy' );
							}
						} );
						ShipBGMetaBox.initDirexHsCodeSelect2();
					}
					// The legacy initializers above destroy by id; a source-described control is re-attached here.
					$( '#shipbg-shipping select[data-shipbg-source]' ).each( function () {
						if ( $( this ).data( 'select2' ) ) {
							$( this ).select2( 'destroy' );
						}
					} );
					ShipBGMetaBox.initSourceSelects();
				}, 50 );
			} );

			$( document ).on( 'click', '#shipbg-calculate-rates-footer', function ( e ) {
				self.onCalculateRates( e );
			} );

			// Show/hide pickup picker based on service type.
			$( document ).on( 'change', '#shipbg-service-type', function () {
				self.onServiceTypeChange();
				self.loadServiceOptions( document.getElementById( 'shipbg-service' ) );
			} );

			// Update pickup select carrier when carrier changes.
			// Also covers a change inside the first 1000 ms, before the generic [data-shipbg-scope] handler above is bound.
			// A carrier not yet recalculated has no quote: Create stays off until
			// Recalculate succeeds, which reloads the box with the new carrier.
			const $carrierSelect = $( '#shipbg-carrier' );
			const savedCarrier = $carrierSelect.val();
			$( document ).on( 'change', '#shipbg-carrier', function () {
				if ( $( this ).val() !== savedCarrier ) {
					$( '#shipbg-create-shipment' ).prop( 'disabled', true );
					self.showNotice( 'warning', shipbgMetabox.i18n.settingsChanged );
				}
				// The chosen service belongs to the old carrier: the merchant picks
				// one of the new carrier's, listed as soon as the change settles.
				if ( $( '#shipbg-service' ).length ) {
					$( '#shipbg-service' ).empty().append( SERVICE_PLACEHOLDER );
					$( '#shipbg-service-code' ).val( '' );
					self._serviceOptionsKey = null;
					self._serviceOptionsToken = ( self._serviceOptionsToken || 0 ) + 1;
					self._serviceChoiceRequired = true;
					self.loadServiceOptions( document.getElementById( 'shipbg-service' ) );
				}
				const $select = $( '#shipbg-pickup-point-select' );
				$select.data( 'carrier', $( this ).val() );
				$select.attr( 'data-carrier', $( this ).val() );
				// Clear selection and re-init to use new carrier.
				if ( $select.data( 'select2' ) ) {
					$select.val( null ).trigger( 'change' );
				}
			} );

			// Pickup point select2 change (delegated for dynamic rate-calculator selects).
			$( document ).on( 'change', '.shipbg-pickup-point-search', function () {
				self.onPickupPointSelected( $( this ) );
			} );

			$( document ).on( 'click', '#shipbg-speedy-add-parcel', function () {
				self.addSpeedyParcelRow();
			} );
			$( document ).on( 'click', '.shipbg-speedy-parcel-remove', function () {
				$( this ).closest( '.shipbg-speedy-parcel-row' ).remove();
				self.reindexSpeedyParcelRows();
			} );
			$( document ).on( 'click', '#shipbg-econt-add-parcel', function () {
				self.addEcontParcelRow();
			} );
			$( document ).on( 'click', '.shipbg-econt-parcel-remove', function () {
				$( this ).closest( '.shipbg-econt-parcel-row' ).remove();
				self.reindexEcontParcelRows();
			} );

			// Address-fix modal: close on overlay, close button, or cancel button.
			$( document )
				.on( 'click', '#shipbg-addr-modal .shipbg-addr-close, #shipbg-addr-modal .shipbg-addr-overlay, #shipbg-addr-modal .shipbg-addr-cancel', function () {
					self.closeAddressModal();
				} )
				.on( 'input', '#shipbg-addr-modal [data-field]', function () {
					var i18n = ( window.shipbgMetabox && window.shipbgMetabox.i18n ) || {};
					self.setAddrPreview( 'stale', i18n.addrFixStale || '' );
					$( '#shipbg-addr-modal .shipbg-addr-save' ).prop( 'disabled', true );
				} );

			// Address-fix modal: check address button.
			$( document ).on( 'click', '#shipbg-addr-modal .shipbg-addr-check', function () {
				self.checkAddress();
			} );

			// Address-fix modal: save address and re-run create.
			$( document ).on( 'click', '#shipbg-addr-modal .shipbg-addr-save', function () {
				self.saveAddressAndCreate();
			} );

			// Address-fix modal: mode toggle (free text / advanced).
			$( document ).on( 'change', '#shipbg-addr-modal input[name="shipbg-addr-mode"]', function () {
				var advanced = $( this ).val() === 'advanced';
				$( '#shipbg-addr-modal .shipbg-addr-fields' ).toggle( ! advanced );
				$( '#shipbg-addr-modal .shipbg-addr-advanced' ).toggle( advanced );
				if ( advanced ) { self.initAdvancedAddress(); }
			} );

			// Address-fix modal: address-type toggle (street / quarter).
			$( document ).on( 'change', '#shipbg-addr-modal input[name="shipbg-addr-adv-type"]', function () {
				var street = $( this ).val() === 'street';
				$( '#shipbg-addr-modal [data-adv-block="street"]' ).toggle( street );
				$( '#shipbg-addr-modal [data-adv-block="quarter"]' ).toggle( ! street );
				self.setAddrPreview( 'stale', ( window.shipbgMetabox && window.shipbgMetabox.i18n.addrFixStale ) || '' );
				$( '#shipbg-addr-modal .shipbg-addr-save' ).prop( 'disabled', true );
			} );
		},

		addSpeedyParcelRow() {
			const $list = $( '#shipbg-speedy-parcels' );
			const idx = $list.children( '.shipbg-speedy-parcel-row' ).length;
			const row =
				'<div class="shipbg-speedy-parcel-row" data-parcel-index="' + idx + '">' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="kg" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.weight"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="W cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.width"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="D cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.depth"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="H cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.height"> ' +
				'<button type="button" class="button-link-delete shipbg-speedy-parcel-remove">&times;</button>' +
				'</div>';
			$list.append( row );
		},

		reindexSpeedyParcelRows() {
			$( '#shipbg-speedy-parcels .shipbg-speedy-parcel-row' ).each( function ( index ) {
				$( this ).attr( 'data-parcel-index', index );
				$( this ).find( '[data-shipbg-key]' ).each( function () {
					const key = String( $( this ).attr( 'data-shipbg-key' ) || '' )
						.replace( /^parcels\.\d+\./, 'parcels.' + index + '.' );
					$( this ).attr( 'data-shipbg-key', key ).data( 'shipbg-key', key );
				} );
			} );
		},

		addEcontParcelRow() {
			const $list = $( '#shipbg-econt-parcels' );
			const idx = $list.children( '.shipbg-econt-parcel-row' ).length;
			const row =
				'<div class="shipbg-econt-parcel-row" data-parcel-index="' + idx + '">' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="kg" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.' + idx + '.weight"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="W cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.' + idx + '.width"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="L cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.' + idx + '.length"> ' +
				'<input type="text" inputmode="decimal" autocomplete="off" placeholder="H cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.' + idx + '.height"> ' +
				'<button type="button" class="button-link-delete shipbg-econt-parcel-remove">&times;</button>' +
				'</div>';
			$list.append( row );
		},

		reindexEcontParcelRows() {
			$( '#shipbg-econt-parcels .shipbg-econt-parcel-row' ).each( function ( index ) {
				$( this ).attr( 'data-parcel-index', index );
				$( this ).find( '[data-shipbg-key]' ).each( function () {
					const key = String( $( this ).attr( 'data-shipbg-key' ) || '' )
						.replace( /^parcels\.\d+\./, 'parcels.' + index + '.' );
					$( this ).attr( 'data-shipbg-key', key ).data( 'shipbg-key', key );
				} );
			} );
		},

		/**
		 * Handle Carrier selection change.
		 *
		 * Toggles visibility of carrier-specific fields.
		 *
		 * @param {Event} e Change event.
		 * @return {void}
		 */
		onCarrierChange( e ) {
			this.toggleCarrierSection( $( e.currentTarget ).val() );
		},

		/**
		 * Show the section for the selected carrier; hide all others.
		 *
		 * Carrier-specific init callbacks are registered in ShipBGCarrierHooks.
		 *
		 * @param {string} carrier Selected carrier slug.
		 * @return {void}
		 */
		toggleCarrierSection( carrier ) {
			const root = document.getElementById( 'shipbg-shipping' );
			$( '.shipbg-carrier-section' ).hide();
			$( '[data-carrier-sidecar]' ).hide();
			const $sec = $( '.shipbg-carrier-section[data-carrier="' + carrier + '"]' );
			$sec.show();
			$( '[data-carrier-sidecar="' + carrier + '"]' ).show();
			ShipBGCarrierHooks.run( carrier, 'onReveal', $sec.get( 0 ) );
			this.initSourceSelects();
			if ( root ) {
				this.applyVisibility( root );
			}
		},

		/**
		 * Attach the lookup search to every field the backend describes with a `source`.
		 *
		 * One generic initializer: the field key, the carrier and the shortest query come
		 * from the control's data attributes (the descriptor), the account from the order's
		 * carrier account. Controls without a source are left to their own initializers.
		 *
		 * @return {void}
		 */
		initSourceSelects() {
			if ( ! $.fn.select2 ) {
				return;
			}
			$( '#shipbg-shipping select[data-shipbg-source]' ).each( function () {
				const select = this;
				const $select = $( select );
				// One initialization per control: a second call (tab switch, section reveal) while the
				// label is still resolving joins the one in flight instead of starting another request.
				if ( $select.data( 'select2' ) || select.shipbgSourceInit ) {
					return;
				}
				const attach = function () {
					select.shipbgSourceInit = null;
					ShipBGMetaBox.attachSourceSelect2( $select );
				};
				select.shipbgSourceInit = ShipBGMetaBox.resolveSourceLabel( select ).then( attach, attach );
			} );
		},

		/**
		 * Show (or clear) the backend's reason for refusing a lookup next to a source-described control.
		 *
		 * @param {Element} select  Source-described select.
		 * @param {string}  message Backend message ('' clears it).
		 * @return {void}
		 */
		showSourceError( select, message ) {
			const holder = select.closest( '.form-field' );
			if ( ! holder ) {
				return;
			}
			let note = holder.querySelector( '.shipbg-source-error' );
			if ( ! message ) {
				if ( note ) {
					note.remove();
				}
				return;
			}
			if ( ! note ) {
				note = document.createElement( 'span' );
				note.className = 'description shipbg-source-error';
				note.setAttribute( 'role', 'alert' );
				holder.appendChild( note );
			}
			note.textContent = message;
		},

		/**
		 * The `language` option of a source-described Select2: WooCommerce's translated "Loading failed" for the
		 * library's own load-error message, or nothing (the library's default) when the page does not carry it.
		 *
		 * @return {Object}
		 */
		sourceSelectLanguage() {
			const params = window.wc_enhanced_select_params;
			if ( ! params || ! params.i18n_ajax_error ) {
				return {};
			}
			return {
				errorLoading() {
					return params.i18n_ajax_error;
				},
			};
		},

		/**
		 * The account searches run in: the carrier's first active account.
		 *
		 * @param {Element} select Source-described select.
		 * @return {string}
		 */
		lookupAccountId( select ) {
			const carrier = select.getAttribute( 'data-shipbg-carrier' ) || '';
			return ( shipbgMetabox.carrierAccountIds && shipbgMetabox.carrierAccountIds[ carrier ] ) || '';
		},

		/**
		 * URL of the account-scoped lookup behind a source-described control.
		 *
		 * @param {Element} select    Source-described select.
		 * @param {string}  accountId Account the lookup runs in.
		 * @return {string} URL without query ('' when there is no account).
		 */
		sourceUrl( select, accountId ) {
			const fieldKey = select.getAttribute( 'data-shipbg-field-key' ) || '';
			if ( ! accountId || ! fieldKey ) {
				return '';
			}
			return shipbgMetabox.restUrl + 'carrier-accounts/' + encodeURIComponent( accountId )
				+ '/shipment-fields/' + encodeURIComponent( fieldKey ) + '/options';
		},

		/**
		 * Show the backend's label for the saved value of a source-described control.
		 *
		 * The saved value stays selected throughout: a failed, empty or mismatched answer leaves
		 * the seeded option exactly as it is.
		 *
		 * @param {Element} select Source-described select.
		 * @return {Promise<void>}
		 */
		resolveSourceLabel( select ) {
			const saved = select.value;
			const url = ShipBGMetaBox.sourceUrl( select, select.getAttribute( 'data-shipbg-account' ) || '' );
			if ( ! saved || ! url || select.getAttribute( 'data-shipbg-label-resolved' ) === '1' ) {
				return Promise.resolve();
			}
			return fetch( url + '?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ) + '&value=' + encodeURIComponent( saved ), { credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( json ) {
					// The saved point belongs to an account that no longer prices this carrier (409 mismatch, or
					// 404 account not found): it is dropped and a recalculation must repin the order before Create.
					const problemType = ( json && json.type ) || '';
					if ( /shipment_field_account_(mismatch|not_found)$/.test( problemType ) ) {
						ShipBGMetaBox.dropRefusedPoint( select, json.message || json.detail || json.title || '' );
						return;
					}
					// A refused lookup (a second active account, no sender country) is a problem body, not an
					// options list: it says why on the field, and the saved selection stays exactly as it is.
					if ( json && ! ( json.data && Array.isArray( json.data.options ) ) && ( json.message || json.detail ) ) {
						ShipBGMetaBox.showSourceError( select, json.message || json.detail );
						return;
					}
					ShipBGMetaBox.showSourceError( select, '' );
					const options = ( json && json.data && json.data.options ) || [];
					// An exact resolution names one point; its label belongs to the saved selection even
					// when the backend answers with its canonical value (a legacy Econt ID resolves to
					// its office code). The selected value itself stays as saved: the backend normalizes
					// it on submit.
					if ( 1 !== options.length || ! options[ 0 ].label ) {
						return;
					}
					const opt = select.querySelector( 'option[value="' + CSS.escape( saved ) + '"]' );
					if ( opt && select.value === saved ) {
						opt.textContent = pointText( options[ 0 ].label, ( options[ 0 ].details || [] ).join( ', ' ) );
						select.setAttribute( 'data-shipbg-label-resolved', '1' );
						if ( $( select ).data( 'select2' ) ) {
							$( select ).trigger( 'change.select2' );
						}
					}
				} )
				.catch( function () {} );
		},

		/**
		 * Clear a saved point the backend refuses to look up, say why, and keep Create locked until a recalculation.
		 *
		 * @param {Element} select  Source-described select.
		 * @param {string}  message Backend message.
		 * @return {void}
		 */
		dropRefusedPoint( select, message ) {
			$( select ).find( 'option[value!=""]' ).remove();
			select.value = '';
			select.setAttribute( 'data-shipbg-account', ShipBGMetaBox.lookupAccountId( select ) );
			select.removeAttribute( 'data-shipbg-label-resolved' );
			if ( $( select ).data( 'select2' ) ) {
				$( select ).trigger( 'change.select2' );
			}
			ShipBGMetaBox.showSourceError( select, message );
			// Only a point the merchant saved on this order waits for a recalculation; an account default is
			// applied by the backend and is no choice that could cross catalogues.
			if ( select.hasAttribute( 'data-shipbg-point-saved' ) ) {
				$( '#shipbg-create-shipment' ).prop( 'disabled', true );
			}
			select.removeAttribute( 'data-shipbg-point-saved' );
		},

		/**
		 * Select2 over the account-scoped lookup, for one source-described control.
		 *
		 * Sends `q` (and the page's offset); shows each returned `label` with its `details`
		 * the way Pickup Location shows a point (name — address).
		 * An empty or failed answer only reports itself in the list: it never touches the selection.
		 *
		 * @param {jQuery} $select Source-described select.
		 * @return {void}
		 */
		attachSourceSelect2( $select ) {
			if ( $select.data( 'select2' ) ) {
				return;
			}
			const select = $select.get( 0 );
			const pageSize = 50;
			// A point picked from a search was chosen in the lookup account's catalogue.
			$select.on( 'select2:select', function () {
				select.setAttribute( 'data-shipbg-account', ShipBGMetaBox.lookupAccountId( select ) );
			} );
			$select.select2( {
				placeholder: $select.find( 'option[value=""]' ).first().text(),
				allowClear: true,
				minimumInputLength: parseInt( select.getAttribute( 'data-shipbg-min-query' ), 10 ) || 0,
				// The library words a failed load itself (its failure path); the translation WooCommerce
				// ships for it is used when the page has one. The backend's reason sits beside the field.
				language: ShipBGMetaBox.sourceSelectLanguage(),
				width: SELECT_WIDTH,
				ajax: {
					delay: 300,
					transport( params, success, failure ) {
						const url = ShipBGMetaBox.sourceUrl( select, ShipBGMetaBox.lookupAccountId( select ) );
						if ( ! url ) {
							setTimeout( failure, 0 );
							return {};
						}
						const request = $.ajax( {
							url: url,
							type: 'GET',
							dataType: 'json',
							data: Object.assign( params.data, { _wpnonce: shipbgMetabox.nonce } ),
						} );
						ShipBGMetaBox.showSourceError( select, '' );
						request.done( success ).fail( function ( xhr ) {
							// The backend words why it will not search (a second active account, no sender
							// country); that text, not a generic one, is what the merchant sees in the list.
							const body = xhr && xhr.responseJSON;
							ShipBGMetaBox.showSourceError( select, ( body && ( body.message || body.detail || body.title ) ) || '' );
							failure();
						} );
						return request;
					},
					data( params ) {
						return {
							q: params.term || '',
							limit: pageSize,
							offset: ( ( params.page || 1 ) - 1 ) * pageSize,
						};
					},
					processResults( response ) {
						const options = ( response && response.data && response.data.options ) || [];
						return {
							results: options.map( function ( o ) {
								return { id: String( o.value ), text: pointText( o.label, ( o.details || [] ).join( ', ' ) ) };
							} ),
							pagination: { more: !! ( response && response.data && response.data.has_more ) },
						};
					},
				},
			} );
		},

		/**
		 * Initialize Select2 AJAX search on the Speedy sender-office field.
		 *
		 * The field is rendered from the carrier manifest (office_search type,
		 * id #shipbg_speedy_sender_office_id). Mirrors the Econt flow: resolve
		 * the seeded option's display label first, then attach Select2 so the
		 * initial render shows the office name instead of the bare id.
		 *
		 * @return {void}
		 */
		initSpeedySenderOfficeSelect2() {
			const attach = function () {
				ShipBGMetaBox.attachSpeedyOfficeSelect2();
			};
			const $section = $( '#shipbg-speedy-section' );
			const pending = [];
			if ( $section.length ) {
				$section.get( 0 ).querySelectorAll( '.shipbg-office-search' ).forEach( ( sel ) => {
					pending.push( ShipBGMetaBox.resolveOfficeLabel( sel ) );
				} );
			}
			Promise.all( pending ).then( attach, attach );
		},

		/**
		 * Attach the Select2 AJAX office search to the Speedy sender-office field.
		 *
		 * @return {void}
		 */
		attachSpeedyOfficeSelect2() {
			const $speedyOffice = $( '#shipbg_speedy_sender_office_id' );

			if ( ! $.fn.select2 || ! $speedyOffice.length || $speedyOffice.data( 'select2' ) || $speedyOffice.is( '[data-shipbg-source]' ) ) {
				return;
			}

			function officeLabel( office ) {
				return office.name + ( office.address ? ' — ' + office.address : '' ) + ' (' + office.id + ')';
			}

			$speedyOffice.select2( {
				placeholder: shipbgMetabox.i18n.speedyOfficePlaceholder || '— Use default sender office —',
				allowClear: true,
				minimumInputLength: 2,
				width: SELECT_WIDTH,
				ajax: {
					url: shipbgMetabox.restUrl + 'pickup-points?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data( params ) {
						return {
							carrier: 'speedy',
							account_id: shipbgMetabox.speedyAccountId || '',
							type: 'office',
							query: params.term || '',
						};
					},
					processResults( response ) {
						const items = ( response && response.success && response.data && response.data.items ) || [];
						return {
							results: items.map( function ( item ) {
								// Carrier-native code first (Econt validates by code, not id).
								const id = String( item.code || item.carrier_point_id || item.id || '' );
								const addr = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
								return { id: id, text: officeLabel( { name: item.name, address: addr, id: id } ) };
							} ),
						};
					},
					cache: true,
				},
			} );
		},

		/**
		 * Initialize Select2 AJAX search on PostOne HS tariff code field.
		 *
		 * @return {void}
		 */
		initPostOneHsCodeSelect2() {
			const $hsCode = $( '.shipbg-postone-hs-code-select' );

			if ( ! $.fn.select2 || ! $hsCode.length ) {
				return;
			}

			$hsCode.each( function () {
				const $field = $( this );
				if ( $field.data( 'select2' ) ) {
					return;
				}

				$field.select2( {
					placeholder: shipbgMetabox.i18n.hsCodePlaceholder || '— Search HS tariff code… —',
					allowClear: true,
					tags: true,
					minimumInputLength: 2,
					width: SELECT_WIDTH,
					ajax: {
						url: shipbgMetabox.restUrl + 'carriers/lookup/hs-codes?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
						type: 'GET',
						dataType: 'json',
						delay: 300,
						data( params ) {
							const query = {
								query: params.term || '',
								limit: 20,
							};
							if ( shipbgMetabox.hsJurisdiction ) {
								query.jurisdiction = shipbgMetabox.hsJurisdiction;
							}
							return query;
						},
						processResults( response ) {
							if ( ! response.success ) {
								return { results: [] };
							}
							const items = Array.isArray( response.data?.results )
								? response.data.results
								: Array.isArray( response.data?.items )
								? response.data.items
								: [];
							return { results: items };
						},
						cache: true,
					},
				} );
			} );
		},

		/**
		 * Initialize Select2 AJAX search on Direx HS tariff code field.
		 *
		 * @return {void}
		 */
		initDirexHsCodeSelect2() {
			const $hsCode = $( '.shipbg-direx-hs-code-select' );

			if ( ! $.fn.select2 || ! $hsCode.length ) {
				return;
			}

			$hsCode.each( function () {
				const $field = $( this );
				if ( $field.data( 'select2' ) ) {
					return;
				}

				$field.select2( {
					placeholder: shipbgMetabox.i18n.hsCodePlaceholder || '— Search HS tariff code… —',
					allowClear: true,
					tags: true,
					minimumInputLength: 2,
					width: SELECT_WIDTH,
					ajax: {
						url: shipbgMetabox.restUrl + 'carriers/lookup/hs-codes?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
						type: 'GET',
						dataType: 'json',
						delay: 300,
						data( params ) {
							const query = {
								query: params.term || '',
								limit: 20,
							};
							if ( shipbgMetabox.hsJurisdiction ) {
								query.jurisdiction = shipbgMetabox.hsJurisdiction;
							}
							return query;
						},
						processResults( response ) {
							if ( ! response.success ) {
								return { results: [] };
							}
							const items = Array.isArray( response.data?.results )
								? response.data.results
								: Array.isArray( response.data?.items )
								? response.data.items
								: [];
							return { results: items };
						},
						cache: true,
					},
				} );
			} );
		},

		/**
		 * Resolve the display label for a single office-search <select> by fetching
		 * the pickup-points endpoint with an exact carrier_point_id lookup.
		 *
		 * Generic — reads carrier from data-shipbg-carrier; works for any carrier
		 * that exposes type=office through the pickup-points REST endpoint.
		 *
		 * Resolves immediately (no-op) when:
		 *   - the select has no value, or
		 *   - the seeded option already has a label that differs from the bare code.
		 *
		 * After fetching, updates the option text AND triggers a Select2 'change'
		 * event so that an already-initialized Select2 re-renders the new label.
		 *
		 * @param {HTMLSelectElement} select The office-search <select> element.
		 * @return {Promise<void>}
		 */
		resolveOfficeLabel( select ) {
			const code = select.value;
			if ( ! code || select.hasAttribute( 'data-shipbg-source' ) ) {
				return Promise.resolve();
			}
			const opt = select.querySelector( 'option[value="' + CSS.escape( code ) + '"]' );
			if ( opt && opt.textContent.trim() !== code ) {
				// Already labelled (e.g. by a previous resolve or server-side render).
				return Promise.resolve();
			}
			const carrier    = select.getAttribute( 'data-shipbg-carrier' ) || '';
			const accountKey = carrier + 'AccountId';
			const accountId  = ( shipbgMetabox[ accountKey ] || shipbgMetabox.econtAccountId || '' );
			const url = shipbgMetabox.restUrl + 'pickup-points'
				+ '?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce )
				+ '&carrier=' + encodeURIComponent( carrier )
				+ '&account_id=' + encodeURIComponent( accountId )
				+ '&carrier_point_id=' + encodeURIComponent( code );
			return fetch( url )
				.then( function ( r ) { return r.json(); } )
				.then( function ( j ) {
					const it = j && j.data && j.data.items && j.data.items[ 0 ];
					if ( it && opt ) {
						const addr = ( it.city ? it.city + ', ' : '' ) + ( it.address || '' );
						opt.textContent = it.name + ' [' + addr.trim() + ']';
						// If Select2 is already attached, re-render so it picks up the new label.
						if ( window.jQuery && $( select ).data( 'select2' ) ) {
							$( select ).trigger( 'change' );
						}
					}
				} )
				.catch( function () {} );
		},

		/**
		 * Initialize Select2 AJAX search on Econt office field.
		 *
		 * Resolves the display label for every .shipbg-office-search select in the
		 * Econt section first, then initialises Select2 so the labelled option is
		 * what Select2 renders initially (avoids the bare-code flash).
		 *
		 * @return {void}
		 */
		initEcontSelect2() {
			const initSelect2 = function () {
				if ( ! $.fn.select2 || $( '#shipbg_econt_sender_office_code' ).data( 'select2' ) || $( '#shipbg_econt_sender_office_code' ).is( '[data-shipbg-source]' ) ) {
					return;
				}
				ShipBGMetaBox.attachEcontOfficeSelect2();
			};

			// Resolve labels for all office-search selects in the Econt section
			// BEFORE attaching Select2 so the initial render shows the real name
			// (Select2 caches the selected option's text at attach time).
			const $section = $( '#shipbg-econt-section' );
			const pending  = [];
			if ( $section.length ) {
				$section.get( 0 ).querySelectorAll( '.shipbg-office-search' ).forEach( ( sel ) => {
					pending.push( ShipBGMetaBox.resolveOfficeLabel( sel ) );
				} );
			}
			Promise.all( pending ).then( initSelect2, initSelect2 );
		},

		/**
		 * Attach the Select2 AJAX office search to the Econt sender-office field.
		 *
		 * @return {void}
		 */
		attachEcontOfficeSelect2() {
			if ( $.fn.select2 && ! $( '#shipbg_econt_sender_office_code' ).data( 'select2' ) && ! $( '#shipbg_econt_sender_office_code' ).is( '[data-shipbg-source]' ) ) {
				$( '#shipbg_econt_sender_office_code' ).select2( {
					minimumInputLength: 2,
					placeholder: 'Search Econt office...',
					allowClear: true,
					width: SELECT_WIDTH,
					ajax: {
						url: shipbgMetabox.restUrl + 'pickup-points?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
						type: 'GET',
						dataType: 'json',
						delay: 300,
						data( params ) {
							return {
								carrier: 'econt',
								account_id: shipbgMetabox.econtAccountId || '',
								type: 'office',
								query: params.term,
							};
						},
						processResults( response ) {
							const items = ( response && response.success && response.data && response.data.items ) || [];
							return {
								results: items.map( function ( item ) {
									// Carrier-native code first (Econt validates by code, not id).
									const id = String( item.code || item.carrier_point_id || item.id || '' );
									const addr = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
									return {
										id: id,
										text: item.name + ' [' + addr + ']',
									};
								} ),
							};
						},
					},
				} );
			}
		},

		/**
		 * Load Econt COD agreements into dropdown.
		 *
		 * @return {void}
		 */
		loadEcontAgreements() {
			if ( $( '#shipbg_econt_cod_agreement_num' ).data( 'loaded' ) ) {
				return;
			}

			// num alone is undecidable when a profile has several agreements, and
			// Econt requires the sender name to match the holder — show
			// num + holder + payout method, with full payout detail below.
			const agreementLabel = function ( agreement ) {
				const parts = [ agreement.num ];
				if ( agreement.name ) {
					parts.push( agreement.name );
				}
				if ( agreement.method ) {
					parts.push( agreement.method );
				}
				return parts.join( ' — ' );
			};
			const renderDetail = function ( $detail, agreement ) {
				$detail.empty();
				if ( ! agreement ) {
					return;
				}
				if ( agreement.name ) {
					$detail.append( $( '<div>' ).append( $( '<strong>' ).text( agreement.name ) ) );
				}
				let payout = '';
				if ( 'bank' === agreement.method && agreement.iban ) {
					payout = 'bank: ' + agreement.iban + ( agreement.currency ? ' (' + agreement.currency + ')' : '' );
				} else if ( 'office' === agreement.method && agreement.office_code ) {
					payout = 'office: #' + agreement.office_code;
				} else if ( agreement.method ) {
					payout = agreement.method;
				}
				if ( payout ) {
					$detail.append( $( '<div>' ).text( payout ) );
				}
			};

			ShipBGRestClient.get(
				'carriers/lookup/econt-agreements',
				{ account_id: shipbgMetabox.econtAccountId || '' }
			).then( function ( response ) {
				const data = response.data || {};
				const $select = $( '#shipbg_econt_cod_agreement_num' );
				const byNum = {};

				let $detail = $select.siblings( '.shipbg-econt-agreement-detail' );
				if ( ! $detail.length ) {
					$detail = $( '<div>' ).addClass( 'shipbg-econt-agreement-detail' ).css( { marginTop: '6px', fontSize: '12px', color: '#646970', lineHeight: '1.5' } );
					$select.after( $detail );
				}

				if ( data.agreements ) {
					data.agreements.forEach( function ( agreement ) {
						byNum[ agreement.num ] = agreement;
						$select.append( $( '<option>' ).val( agreement.num ).text( agreementLabel( agreement ) ) );
					} );

					const selectedValue = $select.data( 'selected-value' );
					const defaultAgreement = ( shipbgMetabox.econtDefaults || {} ).cod_agreement_num || '';
					if ( typeof selectedValue !== 'undefined' ) {
						$select.val( selectedValue );
					} else if ( defaultAgreement ) {
						$select.val( defaultAgreement );
					}
				}

				renderDetail( $detail, byNum[ $select.val() || '' ] );
				$select.on( 'change', function () {
					renderDetail( $detail, byNum[ $( this ).val() || '' ] );
				} );

				$select.data( 'loaded', true );
			} ).catch( function () {
				$( '#shipbg_econt_cod_agreement_num' ).data( 'loaded', true );
			} );
		},

		/**
		 * Handle Create Shipment button click.
		 *
		 * Validates required fields, builds request payload,
		 * and sends AJAX POST to the shipments REST endpoint.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCreateShipment( e ) {
			if ( e && e.preventDefault ) {
				e.preventDefault();
			}

			const $btn = ( e && e.currentTarget ) ? $( e.currentTarget ) : $( '#shipbg-create-shipment' );
			const $spinner = $btn.find( '.shipbg-spinner' );

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			const formData = this.collectFormData();

			ShipBGRestClient.post(
				'orders/' + this.orderId + '/shipments',
				{ form_data: formData }
			).then(
				function ( response ) {
					const labelUrl = ( response && response.label_url ) || '';
					const finish = function () {
						// Open label PDF in a new tab if available.
						if ( labelUrl ) {
							window.open( labelUrl, '_blank' );
						}
						window.location.reload();
					};

					if ( response.carrier_adjustment ) {
						const selected = $( '#shipbg-carrier' ).find( 'option:selected' ).text();
						this.carrierName = ( selected || '' ).trim() || this.carrierName;
						this.trackingCodeForAdjustment = response.tracking_code || '';
						this.openCarrierAdjustmentModal( response.carrier_adjustment, finish );
						return;
					}
					finish();
				}.bind( this )
			).catch(
				function ( error ) {
					if ( error.type && error.type.indexOf( 'econt_address_unresolved' ) !== -1 ) {
						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
						this.openAddressModal( error.message );
						return;
					}
					if ( error.retry_after ) {
						this.showRateLimitNotice( error.retry_after );
					} else {
						this.showNotice( 'error', error.message || shipbgMetabox.i18n.error );
					}
					$btn.prop( 'disabled', false );
					$spinner.removeClass( 'is-active' );
				}.bind( this )
			);
		},

		/**
		 * Handle Generate Label button click.
		 *
		 * Calls the label generation REST endpoint and reloads
		 * the page on success to display the label_generated state.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onGenerateLabel( e ) {
			e.preventDefault();

			if ( ! this.shipmentId ) {
				this.showNotice( 'error', shipbgMetabox.i18n.labelError );
				return;
			}

			const $btn = $( e.currentTarget );
			const $spinner = $btn.find( '.shipbg-spinner' );
			const self = this;

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			// The order's "Label size" lives in Carrier Options like every other
			// carrier field; the backend manifest tells us which key holds it
			// for this carrier, so nothing carrier-specific is hardcoded here.
			// Carriers that bake the size into the shipment body declare none.
			const labelSize = shipbgMetabox.labelSize || {};
			const labelFormat = labelSize.key
				? $(
						'[data-shipbg-scope="carrier:' +
							labelSize.carrier +
							'"][data-shipbg-key="' +
							labelSize.key +
							'"]'
				  ).val() || ''
				: '';

			$.ajax( {
				url:
					shipbgMetabox.restUrl +
					'shipments/' +
					this.shipmentId +
					'/generate-label',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify(
					labelFormat ? { label_format: labelFormat } : {}
				),
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgMetabox.nonce );
				},
			} )
				.done(
					function () {
						self.showNotice(
							'success',
							shipbgMetabox.i18n.generated
						);

						// Open the label PDF directly for printing.
						window.open(
							shipbgMetabox.restUrl +
								'shipments/' +
								self.shipmentId +
								'/label?download=1&inline=1&_wpnonce=' +
								encodeURIComponent(
									shipbgMetabox.nonce
								),
							'_blank'
						);

						// Reload to show the label_generated state.
						setTimeout( function () {
							window.location.reload();
						}, 1000 );
					}
				)
			.fail(
				function ( xhr ) {
					let message = shipbgMetabox.i18n.labelError;

					if ( xhr.responseJSON ) {
						if ( xhr.responseJSON.message ) {
							message = xhr.responseJSON.message;
						}

						var errors = xhr.responseJSON.data && xhr.responseJSON.data.errors
							? xhr.responseJSON.data.errors
							: xhr.responseJSON.errors;

						if ( errors && typeof errors === 'object' ) {
							var details = [];
							$.each( errors, function ( field, msgs ) {
								if ( $.isArray( msgs ) ) {
									details.push( msgs.join( ', ' ) );
								} else if ( typeof msgs === 'string' ) {
									details.push( msgs );
								}
							} );
							if ( details.length ) {
								message = details.join( '; ' );
							}
						}
					}

					self.showNotice( 'error', message );
					$btn.prop( 'disabled', false );
					$spinner.removeClass( 'is-active' );
				}
			);
	},

		/**
		 * Handle Copy Tracking Code click.
		 *
		 * Copies the tracking code to the clipboard and shows
		 * a brief confirmation notice.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCopyTracking( e ) {
			e.preventDefault();

			const code = $( '#shipbg-tracking-value' ).text().trim();

			if ( ! code ) {
				return;
			}

			const $btn = $( e.currentTarget );
			const original = $btn.html();

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( code ).then( function () {
					$btn.text( shipbgMetabox.i18n.copied );
					setTimeout( function () {
						$btn.html( original );
					}, 2000 );
				} );
			} else {
				// Fallback for older browsers.
				const $temp = $( '<textarea>' )
					.val( code )
					.appendTo( 'body' )
					.select();
				document.execCommand( 'copy' );
				$temp.remove();
				$btn.text( shipbgMetabox.i18n.copied );
				setTimeout( function () {
					$btn.html( original );
				}, 2000 );
			}
		},

		/**
		 * Handle Refresh Tracking click.
		 *
		 * Calls the tracking REST endpoint, updates the events
		 * list and status badge inline without page reload.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onRefreshTracking( e ) {
			e.preventDefault();

			if ( ! this.shipmentId ) {
				this.showNotice( 'error', shipbgMetabox.i18n.trackingError );
				return;
			}

			const $btn = $( e.currentTarget );
			const $spinner = $btn.find( '.shipbg-spinner' );

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			$.ajax( {
				// The tracking/{code} endpoint is keyed by the ShipBG shipment id
				// (UUID), not the carrier tracking number — the backend route is
				// whereUuid-constrained. Send shipmentId, not trackingCode.
				// ?refresh=1 triggers a live carrier poll (vs the cheap DB read
				// used on page load).
				url:
					shipbgMetabox.restUrl +
					'tracking/' +
					encodeURIComponent( this.shipmentId ) +
					'?refresh=1',
				method: 'GET',
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgMetabox.nonce );
				},
			} )
				.done(
					function ( response ) {
						this.showNotice(
							'success',
							shipbgMetabox.i18n.refreshed
						);
						this.renderTrackingEvents( response );
						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
					}.bind( this )
				)
				.fail(
					function ( xhr ) {
						let message = shipbgMetabox.i18n.trackingError;

						if ( xhr.responseJSON && xhr.responseJSON.message ) {
							message = xhr.responseJSON.message;
						}

						this.showNotice( 'error', message );
						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
					}.bind( this )
				);
		},

		/**
		 * Render tracking events from API response.
		 *
		 * Updates the events list and status badge with fresh data.
		 *
		 * @param {Object} response API response with events array.
		 * @return {void}
		 */
		renderTrackingEvents( response ) {
			let events = [];

			if ( response && response.data && response.data.events ) {
				events = response.data.events;
			} else if ( response && response.events ) {
				events = response.events;
			}

			const statusLabels = shipbgMetabox.trackingStatusLabels || {};

			// Render events list (newest first).
			const $list = $( '#shipbg-tracking-events' );
			$list.empty();

			// Native WP Dashicons, keyed by tracking status (mirrors the
			// PHP template's $shipbg_track_icon map).
			const iconMap = {
				delivered: 'yes-alt',
				out_for_delivery: 'car',
				in_transit: 'arrow-right-alt2',
				picked_up: 'archive',
				registered: 'marker',
				accepted: 'marker',
				failed_delivery: 'warning',
				returned: 'undo',
				cancelled: 'dismiss',
			};
			const dashicon = function ( status ) {
				return iconMap[ status ] || 'marker';
			};

			if ( events.length === 0 ) {
				$list.append(
					'<li class="shipbg-tracking-event shipbg-tracking-event--empty">' +
						'<span class="dashicons dashicons-clock shipbg-tracking-icon" aria-hidden="true"></span>' +
						'<div class="shipbg-tracking-detail">' +
						'<div class="shipbg-tracking-desc">' +
						shipbgMetabox.i18n.noTrackingEvents +
						'</div>' +
						'</div></li>'
				);
				$( '#shipbg-toggle-events' ).hide();
				return;
			}

			const total = events.length;
			$list.removeClass( 'is-expanded' );

			for ( let i = 0; i < total; i++ ) {
				const ev = events[ i ];
				const evStatus = ev.status || '';
				const icon = dashicon( evStatus );
				const desc = ev.description || '';
				const statusLabel = statusLabels[ evStatus ] || '';
				const metaParts = [];
				const hideClass = i >= 3 ? ' shipbg-tracking-hidden' : '';

				if ( ev.location ) {
					metaParts.push( ev.location );
				}
				if ( ev.occurred_at ) {
					const timeOptions = shipbgMetabox.timeZone
						? { timeZone: shipbgMetabox.timeZone }
						: {};
					metaParts.push(
						new Date( ev.occurred_at ).toLocaleString(
							undefined,
							timeOptions
						)
					);
				}
				const statusHtml = statusLabel
					? '<div class="shipbg-tracking-status">' +
					  $( '<span>' ).text( statusLabel ).html() +
					  '</div>'
					: '';
				const meta = $( '<span>' )
					.text( metaParts.join( ' · ' ) )
					.html();

				$list.append(
					'<li class="shipbg-tracking-event' +
						hideClass +
						'">' +
						'<span class="dashicons dashicons-' +
						icon +
						' shipbg-tracking-icon shipbg-tracking-icon--' +
						evStatus +
						'" aria-hidden="true"></span>' +
						'<div class="shipbg-tracking-detail">' +
						statusHtml +
						'<div class="shipbg-tracking-desc">' +
						$( '<span>' ).text( desc ).html() +
						'</div>' +
						'<div class="shipbg-tracking-meta">' +
						meta +
						'</div>' +
						'</div></li>'
				);
			}

			// Update toggle button.
			let $toggle = $( '#shipbg-toggle-events' );
			if ( total > 3 ) {
				if ( ! $toggle.length ) {
					$list.after(
						'<button type="button" class="shipbg-tracking-toggle" id="shipbg-toggle-events"></button>'
					);
					$toggle = $( '#shipbg-toggle-events' );
				}
				$toggle
					.text(
						shipbgMetabox.i18n.showAllEvents +
							' (' +
							( total - 3 ) +
							')'
					)
					.show()
					.data( 'expanded', false );
			} else {
				$toggle.hide();
			}
		},

		/**
		 * Handle Toggle Events click.
		 *
		 * Shows/hides tracking events beyond the first 3.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onToggleEvents( e ) {
			e.preventDefault();

			const $btn = $( e.currentTarget );
			const expanded = $btn.data( 'expanded' );
			const $list = $( '#shipbg-tracking-events' );
			const hiddenCount = $list.find( '.shipbg-tracking-hidden' ).length;

			if ( expanded ) {
				$list.removeClass( 'is-expanded' );
				$btn.text(
					shipbgMetabox.i18n.showAllEvents + ' (' + hiddenCount + ')'
				);
				$btn.data( 'expanded', false );
			} else {
				$list.addClass( 'is-expanded' );
				$btn.text( shipbgMetabox.i18n.hideEvents );
				$btn.data( 'expanded', true );
			}
		},

		/**
		 * Send the order-scoped cancel request (shared by the Cancel button
		 * and the carrier adjustment modal).
		 *
		 * @return {Promise} Resolves on success, rejects with the REST error.
		 */
		requestCancel() {
			return ShipBGRestClient.post(
				'orders/' + this.orderId + '/shipments/cancel',
				{}
			);
		},

		/**
		 * Handle Cancel Shipment click.
		 *
		 * Shows a confirmation dialog, then calls the cancel
		 * REST endpoint. On success reloads the page.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCancelShipment( e ) {
			e.preventDefault();

			// eslint-disable-next-line no-alert
			if ( ! window.confirm( shipbgMetabox.i18n.confirmCancel ) ) {
				return;
			}

			const $btn = $( e.currentTarget );
			const $spinner = $btn.find( '.shipbg-spinner' );

			$btn.prop( 'disabled', true );
			if ( $spinner.length ) {
				$spinner.addClass( 'is-active' );
			}
			this.clearNotices();

			this.requestCancel().then(
				function () {
					window.location.reload();
				}.bind( this )
			).catch(
				function ( error ) {
					if ( error.retry_after ) {
						this.showRateLimitNotice( error.retry_after );
					} else {
						this.showNotice( 'error', error.message || shipbgMetabox.i18n.cancelError );
					}
					$btn.prop( 'disabled', false );
					if ( $spinner.length ) {
						$spinner.removeClass( 'is-active' );
					}
				}.bind( this )
			);
		},

		/**
		 * Handle Show Return Form click.
		 *
		 * Toggles the return form visibility.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onShowReturnForm( e ) {
			e.preventDefault();

			$( '#shipbg-return-form' ).toggleClass( 'is-visible' );
		},

		/**
		 * Handle Submit Return click.
		 *
		 * Validates the return reason, calls the return creation
		 * REST endpoint, and shows the return tracking code
		 * and label download link on success.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onSubmitReturn( e ) {
			e.preventDefault();

			const reason = $( '#shipbg-return-reason' ).val().trim();

			if ( ! reason ) {
				this.showNotice( 'error', shipbgMetabox.i18n.returnReasonReq );
				return;
			}

			if ( ! this.shipmentId ) {
				this.showNotice( 'error', shipbgMetabox.i18n.returnError );
				return;
			}

			const $btn = $( e.currentTarget );
			const $spinner = $btn.find( '.shipbg-spinner' );

			const data = {
				reason,
			};

			const notes = $( '#shipbg-return-notes' ).val().trim();
			if ( notes ) {
				data.notes = notes;
			}

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			$.ajax( {
				url:
					shipbgMetabox.restUrl +
					'shipments/' +
					this.shipmentId +
					'/return',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify( data ),
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgMetabox.nonce );
				},
			} )
				.done(
					function ( response ) {
						this.showNotice(
							'success',
							shipbgMetabox.i18n.returnCreated
						);

						// Show return info.
						const returnData =
							response && response.data
								? response.data
								: response;
						const returnTrackingCode =
							returnData.tracking_code || '';
						const returnId = returnData.id || '';

						$( '#shipbg-return-tracking' ).text(
							returnTrackingCode
						);

						// The label is served through the proxy route only. A
						// carrier-hosted URL is never a download target (issue
						// #276) — without a return id there is nothing to offer.
						if ( returnId ) {
							$( '#shipbg-return-label-download' ).attr(
								'href',
								shipbgMetabox.restUrl +
									'returns/' +
									returnId +
									'/label'
							);
						} else {
							$( '#shipbg-return-label-download' ).hide();
						}

						$( '#shipbg-return-form' ).removeClass( 'is-visible' );
						$( '#shipbg-show-return-form' ).hide();
						$( '#shipbg-return-info' ).addClass( 'is-visible' );

						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
					}.bind( this )
				)
				.fail(
					function ( xhr ) {
						let message = shipbgMetabox.i18n.returnError;

						if ( xhr.responseJSON && xhr.responseJSON.message ) {
							message = xhr.responseJSON.message;
						}

						this.showNotice( 'error', message );
						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
					}.bind( this )
				);
		},

		/**
		 * Handle Copy Return Tracking Code click.
		 *
		 * Copies the return tracking code to the clipboard.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCopyReturnTracking( e ) {
			e.preventDefault();

			const $btn = $( e.currentTarget );
			const $code = $btn.closest( '.shipbg-copy-wrap' ).find( 'code' );
			const code = $code.text().trim();

			if ( ! code ) {
				return;
			}

			const original = $btn.html();

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( code ).then( function () {
					$btn.text( shipbgMetabox.i18n.copied );
					setTimeout( function () {
						$btn.html( original );
					}, 2000 );
				} );
			} else {
				const $temp = $( '<textarea>' )
					.val( code )
					.appendTo( 'body' )
					.select();
				document.execCommand( 'copy' );
				$temp.remove();
				$btn.text( shipbgMetabox.i18n.copied );
				setTimeout( function () {
					$btn.html( original );
				}, 2000 );
			}
		},

		onServiceTypeChange() {
			this._serviceOptionsToken = ( this._serviceOptionsToken || 0 ) + 1;
			this._serviceOptionsKey = null;
			const serviceType = $( '#shipbg-service-type' ).val() || '';
			const isRecipientOffice = serviceType === 'door_to_office' || serviceType === 'office_to_office';
			const isSenderOffice = serviceType === 'office_to_door' || serviceType === 'office_to_office';
			const carrier = $( '#shipbg-carrier' ).val() || '';
			const $select = $( '#shipbg-pickup-point-select' );

			if ( isRecipientOffice ) {
				$select.data( 'carrier', carrier ).attr( 'data-carrier', carrier );
				$( '#shipbg-pickup-selector-wrap' ).show();
				this.initPickupPointSelect2( $select );
				this.restoreLeftPickupPoint( $select, carrier );
			} else {
				$( '#shipbg-pickup-selector-wrap' ).hide();
				// Keep the point the merchant is leaving so coming back to an
				// office service in this page view shows it again.
				const leftId = String( $( '#shipbg-pickup-point-id' ).val() || '' );
				if ( leftId ) {
					this.leftPickupPoint = {
						id: leftId,
						name: String( $( '#shipbg-pickup-point-name' ).val() || '' ),
						carrier: String( $select.data( 'carrier' ) || '' ),
					};
				}
				$( '#shipbg-pickup-point-id' ).val( '' );
				$( '#shipbg-pickup-point-name' ).val( '' );
				if ( $select.data( 'select2' ) ) {
					$select.val( null ).trigger( 'change' );
				}
				this.selectedPickupPoint = null;
			}

			// Show/hide sender office pickers based on service type.
			if ( isSenderOffice ) {
				$( '.shipbg-sender-office-wrap' ).show();
			} else {
				$( '.shipbg-sender-office-wrap' ).hide();
			}
		},

		syncFromOrder() {
			const orderId = this.$wrapper.data( 'order-id' );
			if ( ! orderId ) {
				return;
			}

			const self = this;
			ShipBGRestClient.get( 'orders/' + orderId + '/shipment-context' ).then( function ( response ) {
				const d = response.data || {};
				if ( ! d ) {
					return;
				}

				$( '#shipbg-weight' ).val( d.weight );
				$( '#shipbg-declared-value' ).val( d.declared_value );

				$( '#shipbg-create-shipment' ).prop( 'disabled', true );
				self.showNotice( 'warning', shipbgMetabox.i18n.settingsChanged );
			} );
		},

		onCalculateRates( e ) {
			e.preventDefault();

			// Recalculation never touches an existing shipment: the backend
			// refuses while one is attached, and cancelling is an explicit,
			// separate merchant action.
			const $btn = $( '#shipbg-calculate-rates, #shipbg-calculate-rates-footer' );
			const $spinner = $( '#shipbg-rates-spinner, #shipbg-rates-spinner-footer' );

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			if ( this._serviceChoiceRequired && ! $( '#shipbg-service-code' ).val() ) {
				this.showNotice(
					'error',
					shipbgMetabox.i18n.serviceRequired.replace( '%s', $( '#shipbg-carrier option:selected' ).text().trim() )
				);
				$btn.prop( 'disabled', false );
				$spinner.removeClass( 'is-active' );
				return;
			}

			const formData = this.collectFormData();
			this._serviceOptionsKey = null;

			ShipBGRestClient.post(
				'orders/' + this.orderId + '/shipments/recalculate',
				{ form_data: formData }
			).then(
				function ( response ) {
					const data = response && typeof response === 'object'
						? ( typeof response.needs_confirmation !== 'undefined' || typeof response.success !== 'undefined'
							? response
							: ( response.data || {} ) )
						: {};
					if ( data.needs_confirmation ) {
						$btn.prop( 'disabled', false );
						$spinner.removeClass( 'is-active' );
						this.showPriceComparisonModal( data );
					} else {
						this.showNotice( 'success', data.message || 'Shipping rate updated.' );
						setTimeout( function () {
							window.location.reload();
						}, 1500 );
					}
				}.bind( this )
			).catch(
				function ( error ) {
					if ( error.retry_after ) {
						this.showRateLimitNotice( error.retry_after );
					} else {
						this.showNotice( 'error', error.message || 'Failed to recalculate shipping' );
					}
					$btn.prop( 'disabled', false );
					$spinner.removeClass( 'is-active' );
				}.bind( this )
			);
		},

		showPriceComparisonModal( data ) {
			const currencySymbol = data.currency === 'EUR' ? '€' : data.currency;
			const oldPrice = window.ShipBGMoney.format( data.old_price );
			const newPrice = window.ShipBGMoney.format( data.new_price );
			const deltaAbs = window.ShipBGMoney.format( Math.abs( data.delta ) );
			const compensationAbs = window.ShipBGMoney.format( data.compensation );
			const deltaSign = data.delta > 0 ? '+' : '-';
			const isPaid = ! [ 'pending', 'on-hold', 'checkout-draft' ].includes( data.order_status ) &&
				! data.is_cod &&
				data.payment_method !== '';

			const templateData = {
				old_price_display: currencySymbol + oldPrice,
				new_price_display: currencySymbol + newPrice,
				delta_display: deltaSign + currencySymbol + deltaAbs,
				delta: data.delta,
				compensation: data.compensation,
				show_actions: isPaid,
				simple_message: data.is_cod
					? shipbgMetabox.i18n.codPriceChange || 'COD order — the courier will collect the updated amount.'
					: shipbgMetabox.i18n.unpaidPriceChange || 'The order total will be updated.',
				refund_label: ( shipbgMetabox.i18n.refundTo || 'Refund %s to customer' ).replace( '%s', currencySymbol + compensationAbs ),
				credit_label: ( shipbgMetabox.i18n.issueCredit || 'Issue %s store credit' ).replace( '%s', currencySymbol + compensationAbs ),
			};

			$( document.body ).WCBackboneModal( {
				template: 'shipbg-price-comparison',
				variable: templateData,
			} );

			const self = this;
			$( document.body ).one( 'wc_backbone_modal_response', function ( e, target, posted_data ) {
				if ( target !== 'shipbg-price-comparison' ) {
					return;
				}

				const financialAction = posted_data.financial_action || 'update_total';

				self.clearNotices();
				const $footer = $( '.wc-backbone-modal-content footer .inner' );
				$footer.find( '#btn-ok' ).prop( 'disabled', true ).text( shipbgMetabox.i18n.applying || 'Applying...' );

				ShipBGRestClient.post(
					'orders/' + self.orderId + '/shipments/apply-rate',
					{ financial_action: financialAction }
				).then( function () {
					window.location.reload();
				} ).catch( function ( error ) {
					self.showNotice( 'error', error.message || 'Failed to apply rate' );
				} );
			} );
		},

			collectFormData() {
				const root = {};
				const options = {};
				const parcel = {};
				const carrierOptions = {};
				const raw = {};
				let pointAccountId = '';
				const activeCarrier = String( $( '#shipbg-carrier, [name="shipbg_carrier"]' ).first().val() || '' );

				$( '#shipbg-shipping [data-shipbg-scope]' ).each( function () {
					const $el = $( this );
					if ( ! isSubmittable( this ) ) {
					return;
				}

				// Shown only because it is the account's own setting: the backend applies that itself.
				if ( this.hasAttribute( 'data-shipbg-inherited' ) ) {
					return;
				}

				const scope = $el.data( 'shipbg-scope' );
				const key = $el.data( 'shipbg-key' );
				if ( ! key ) {
					return;
				}

				let val;
				if ( $el.is( ':checkbox' ) ) {
					const isChecked = $el.is( ':checked' );
					val = key === 'delivery_to_floor' ? ( isChecked ? 1 : 0 ) : isChecked;
				} else {
					val = $el.val();
				}

				if ( key === 'fixed_time_delivery' && typeof val === 'string' && val.indexOf( ':' ) > -1 ) {
					const intVal = parseInt( val.replace( ':', '' ), 10 );
					val = isNaN( intVal ) || intVal <= 0 ? null : intVal;
				}

					if ( val && $el.is( '[data-shipbg-source][data-shipbg-account]' ) && scope === 'carrier:' + activeCarrier ) {
						pointAccountId = $el.attr( 'data-shipbg-account' );
					}

					if ( 'root' === scope ) {
						root[ key ] = val;
						raw[ key ] = val;
					} else if ( 'options' === scope ) {
						options[ key ] = val;
						raw[ key ] = val;
					} else if ( 'parcel' === scope ) {
						parcel[ key ] = val;
						raw[ key ] = val;
					} else if ( scope && scope.indexOf( 'carrier:' ) === 0 ) {
						const slug = scope.split( ':' )[ 1 ];
						if ( activeCarrier && slug !== activeCarrier ) {
							return;
						}

						if ( ! carrierOptions[ slug ] ) {
							carrierOptions[ slug ] = {};
						}
					if ( key.indexOf( '.' ) > -1 ) {
						const segments = key.split( '.' );
						let cursor = carrierOptions[ slug ];
						for ( let i = 0; i < segments.length - 1; i++ ) {
							const seg = segments[ i ];
							const nextSeg = segments[ i + 1 ];
							const nextIsIndex = /^\d+$/.test( nextSeg );
							const needsArray = nextIsIndex;
							if ( ! cursor[ seg ] || typeof cursor[ seg ] !== 'object' ) {
								cursor[ seg ] = needsArray ? [] : {};
							}
							cursor = cursor[ seg ];
						}
						const last = segments[ segments.length - 1 ];
						if ( /^\d+$/.test( last ) && Array.isArray( cursor ) ) {
							cursor[ Number( last ) ] = val;
						} else {
							cursor[ last ] = val;
						}
						} else {
							carrierOptions[ slug ][ key ] = val;
						}
						raw[ key ] = val;
					}
				} );

			const formData = {
				root: root,
				options: options,
				parcel: parcel,
				carrier_options: carrierOptions,
				raw: raw,
			};
			// The account the handover point was chosen in; the quote refuses a point without it.
			if ( pointAccountId ) {
				formData.point_account_id = pointAccountId;
			}
			return formData;
		},

		initPickupPointSelect2( $select ) {
			if ( ! $.fn.select2 || ! $select.length ) {
				return;
			}

			if ( $select.data( 'select2' ) ) {
				$select.select2( 'destroy' );
			}

			const carrier = $select.data( 'carrier' ) || '';

			$select.select2( {
				placeholder: $select.data( 'placeholder' ) || 'Search pickup points…',
				allowClear: true,
				minimumInputLength: 2,
				width: SELECT_WIDTH,
				ajax: {
					url: shipbgMetabox.restUrl + 'pickup-points?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data( params ) {
						const query = {
							query: params.term || '',
							carrier: $select.data( 'carrier' ) || carrier,
						};
						// The order recipient's country: the backend then leaves
						// out points in another country, as checkout does.
						if ( shipbgMetabox.recipientCountry ) {
							query.recipient_country_code = shipbgMetabox.recipientCountry;
						}
						return query;
					},
					processResults( response ) {
						const items = ( response && response.success && response.data && response.data.items ) || [];
						return {
							results: items.map( function ( item ) {
								const id = String( item.id || item.carrier_point_id || '' );
								const addr = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
								return {
									id: id,
									text: pointText( item.name, addr ),
									name: item.name,
									address: addr,
									carrier: item.carrier || '',
								};
							} ),
						};
					},
					cache: true,
				},
			} );
		},

		/**
		 * Put back the point the merchant left when switching away from an
		 * office service, if the picker is empty and the carrier is the same.
		 *
		 * @param {jQuery} $select Pickup point select.
		 * @param {string} carrier Selected carrier slug.
		 * @return {void}
		 */
		restoreLeftPickupPoint( $select, carrier ) {
			const left = this.leftPickupPoint;
			if ( ! left || left.carrier !== carrier || $( '#shipbg-pickup-point-id' ).val() ) {
				return;
			}

			this.leftPickupPoint = null;
			$select.find( 'option' ).filter( function () {
				return this.value === left.id;
			} ).remove();
			$select.append( new Option( left.name, left.id, true, true ) );
			$( '#shipbg-pickup-point-id' ).val( left.id );
			$( '#shipbg-pickup-point-name' ).val( left.name ).trigger( 'change' );
			$select.trigger( 'change' );
		},

		onPickupPointSelected( $select ) {
			const val = $select.val();
			const data = $select.select2( 'data' );
			const selected = data && data.length ? data[ 0 ] : null;

			if ( ! val || ! selected ) {
				this.selectedPickupPoint = null;

				if ( $select.attr( 'id' ) === 'shipbg-pickup-point-select' ) {
					$( '#shipbg-pickup-point-id' ).val( '' ).trigger( 'change' );
					$( '#shipbg-pickup-point-name' ).val( '' );
				}

				return;
			}

			this.selectedPickupPoint = {
				id: selected.id,
				name: selected.name || selected.text || '',
				address: selected.address || '',
				carrier: selected.carrier || $select.data( 'carrier' ) || '',
			};

			if ( $select.attr( 'id' ) === 'shipbg-pickup-point-select' ) {
				$( '#shipbg-pickup-point-id' ).val( selected.id );
				$( '#shipbg-pickup-point-name' ).val( selected.name || selected.text || '' ).trigger( 'change' );
			}
		},

		/**
		 * Show a notice in the meta box.
		 *
		 * @param {string} type    Notice type: success, error, info.
		 * @param {string} message Notice message text.
		 * @return {void}
		 */
		showNotice( type, message ) {
			this.clearNotices();

			const $notice = $( '<div>' )
				.addClass( 'shipbg-notice shipbg-notice--' + type )
				.text( message );

			this.$notices.append( $notice );
		},

		/**
		 * Show a rate-limit error with a live countdown.
		 *
		 * Keeps the action buttons disabled until the countdown expires,
		 * then updates the notice to indicate the user can retry.
		 *
		 * @param {number} retryAfter Seconds until the user can retry.
		 * @return {void}
		 */
		showRateLimitNotice( retryAfter ) {
			if ( this._rateLimitTimer ) {
				clearInterval( this._rateLimitTimer );
			}

			var remaining = Math.max( 1, retryAfter );
			var self = this;
			var baseMsg = shipbgMetabox.i18n.rateLimited || 'Too many requests. Please try again in %d seconds.';

			this.showNotice( 'error', baseMsg.replace( '%d', remaining ) );

			this._rateLimitTimer = setInterval( function () {
				remaining--;
				if ( remaining <= 0 ) {
					clearInterval( self._rateLimitTimer );
					self._rateLimitTimer = null;
					self.showNotice( 'info', shipbgMetabox.i18n.rateLimitExpired || 'You can retry now.' );
					return;
				}
				self.showNotice( 'error', baseMsg.replace( '%d', remaining ) );
			}, 1000 );
		},

		/**
		 * Show in "Courier collects" the COD amount ShipBG would send if the
		 * shipment were created from the form now (cod_amount_preview). Asked
		 * again 400 ms after the last change, only when the form changed; an
		 * answer that arrives after a newer request started is dropped.
		 *
		 * @param {number} [delay] Milliseconds to wait, 400 by default.
		 * @return {void}
		 */
		loadCodPreview( delay ) {
			const output = document.getElementById( 'shipbg-cod-preview' );
			if ( ! output ) {
				return;
			}
			const i18n = shipbgMetabox.i18n;

			clearTimeout( this._codPreviewTimer );
			this._codPreviewTimer = setTimeout( () => {
				const formData = this.collectFormData();
				const key = JSON.stringify( formData );
				if ( this._codPreviewKey === key ) {
					return;
				}
				this._codPreviewKey = key;
				this._codPreviewToken = ( this._codPreviewToken || 0 ) + 1;
				const token = this._codPreviewToken;
				output.textContent = i18n.codPreviewLoading;

				ShipBGRestClient.post(
					'orders/' + this.orderId + '/shipments/cod-amount',
					{ form_data: formData }
				).then( ( response ) => {
					if ( token !== this._codPreviewToken ) {
						return;
					}
					const data = response && typeof response.success !== 'undefined' ? response : ( response && response.data ) || {};
					output.textContent = data.cod_display || i18n.codPreviewNone;
				} ).catch( ( error ) => {
					if ( token !== this._codPreviewToken ) {
						return;
					}
					this._codPreviewKey = null;
					output.textContent = i18n.codPreviewFailed.replace( '%s', ( error && error.message ) || '' );
				} );
			}, undefined === delay ? 400 : delay );
		},

		/**
		 * Fill the Service select with every service of the order's carrier:
		 * one admin-ajax quote of the order's parcel, requested up front (box
		 * ready) and again, 250 ms after the last change, when carrier, delivery
		 * type, office or parcel changed. While it runs the select is disabled,
		 * reads "Loading services…" and the box's spinner turns; the saved
		 * service keeps its value, so a failed lookup leaves it as it was, shows
		 * the error and is tried again when the field is focused. A delivery to
		 * an office with no office chosen is not quoted. A response that arrives
		 * after a newer request started, or after the carrier, delivery type or
		 * office changed, is dropped.
		 *
		 * @param {HTMLSelectElement} select The Service select.
		 * @param {number}            [delay] Milliseconds to wait, 250 by default.
		 * @return {void}
		 */
		loadServiceOptions( select, delay ) {
			if ( ! select ) {
				return;
			}
			const $select = $( select );
			const i18n = shipbgMetabox.i18n;
			const locked = $select.is( '[data-shipbg-locked]' );
			let $spinner = $select.siblings( '.shipbg-spinner' );
			if ( ! $spinner.length ) {
				$spinner = $( '<span class="spinner shipbg-spinner"></span>' ).insertAfter( $select );
			}
			const chosen = () => $select.find( 'option:selected' );
			const busy = ( loading ) => {
				$select.prop( 'disabled', loading || locked );
				$spinner.toggleClass( 'is-active', loading );
			};

			if ( locked ) {
				chosen().filter( function () {
					return $( this ).text() === i18n.servicesLoading;
				} ).text( '' );
				busy( false );
				return;
			}

			clearTimeout( this._serviceTimer );
			this._serviceTimer = setTimeout( () => {
				// The list is quoted for the carrier, service type and parcel the
				// metabox would ship (the form data Recalculate posts); it is
				// fetched again only when one of them changed since the last
				// fetch, or after a Recalculate.
				const formData = this.collectFormData();
				const root = formData.root || {};
				const optionsKey = JSON.stringify( [ root.courier, root.service_type, root.pickup_point_id, formData.parcel || {} ] );
				if ( this._serviceOptionsKey === optionsKey ) {
					return;
				}
				this._serviceOptionsKey = optionsKey;
				this._serviceOptionsToken = ( this._serviceOptionsToken || 0 ) + 1;
				const token = this._serviceOptionsToken;
				const isStale = () => token !== this._serviceOptionsToken;

				const fill = ( options, message ) => {
					const selected = select.value;
					$select.empty().append( $( SERVICE_PLACEHOLDER ).text( message ) );
					options.forEach( function ( option ) {
						const $option = $( '<option>', {
							value: option.value,
							text: option.label,
						} ).prop( 'disabled', option.disabled );
						if ( option.reason ) {
							$option.attr( 'title', option.reason );
						}
						$select.append( $option );
					} );
					$select.val( selected );
					if ( select.selectedIndex < 0 ) {
						select.selectedIndex = 0;
					}
					busy( false );
					// The only service on offer is picked as if the merchant had chosen it.
					const offered = options.filter( ( option ) => ! option.disabled );
					if ( ! select.value && offered.length === 1 ) {
						$select.val( offered[ 0 ].value ).trigger( 'change' );
					}
				};

				// No carrier chosen yet (e.g. an order placed on a fallback rate):
				// there is nothing to quote services for.
				if ( ! root.courier ) {
					fill( [], '' );
					return;
				}

				if ( ( root.service_type === 'door_to_office' || root.service_type === 'office_to_office' ) && ! root.pickup_point_id ) {
					fill( [], i18n.serviceOfficeFirst );
					return;
				}

				const notifyFailure = ( data ) => {
					this._serviceOptionsKey = null;
					const $chosen = chosen();
					const label = $chosen.data( 'label' );
					$chosen.text( label && label !== i18n.servicesLoading ? label : i18n.servicesFailed ).removeData( 'label' );
					busy( false );
					this.showNotice(
						'error',
						( data && data.message ) || i18n.error
					);
				};
				const $loading = chosen();
				if ( $loading.data( 'label' ) === undefined ) {
					$loading.data( 'label', $loading.text() );
				}
				$loading.text( i18n.servicesLoading );
				busy( true );
				$.post( shipbgMetabox.ajaxUrl, {
					action: 'shipbg_order_service_options',
					_wpnonce: shipbgMetabox.serviceOptionsNonce,
					order_id: String( this.orderId ),
					form_data: formData,
				} )
					.done( ( response ) => {
						if ( isStale() ) {
							return;
						}
						if ( ! response || ! response.success || ! response.data || ! Array.isArray( response.data.options ) ) {
							notifyFailure( response && response.data );
							return;
						}
						fill( response.data.options, response.data.options.length ? '' : i18n.servicesNone );
					} )
					.fail( ( xhr ) => {
						if ( isStale() ) {
							return;
						}
						notifyFailure( xhr.responseJSON && xhr.responseJSON.data );
					} );
			}, typeof delay === 'number' ? delay : 250 );
		},

		/**
		 * Clear all notices from the meta box.
		 *
		 * @return {void}
		 */
		clearNotices() {
			if ( this._rateLimitTimer ) {
				clearInterval( this._rateLimitTimer );
				this._rateLimitTimer = null;
			}
			this.$notices.empty();
		},

		/**
		 * Open the Econt address-fix modal and populate it from localized data.
		 *
		 * @param {string} econtMessage The carrier error message to display.
		 * @return {void}
		 */
		openAddressModal( econtMessage ) {
			var data = ( window.shipbgMetabox && window.shipbgMetabox.addressFix ) || {};
			var i18n = ( window.shipbgMetabox && window.shipbgMetabox.i18n ) || {};
			var $m = $( '#shipbg-addr-modal' );

			$m.find( '#shipbg-addr-modal-title' ).text( i18n.addrFixTitle || '' );
			$m.find( '.shipbg-addr-intro' ).text( i18n.addrFixIntro || '' );
			$m.find( '[data-role="econt-message"]' ).text( econtMessage || '' );

			var r = data.recipient || {};
			$m.find( '[data-role="recipient-legend"]' ).text( i18n.addrFixRecipient || '' );
			$m.find( '[data-role="recipient-name"]' ).text( r.name || '' );
			$m.find( '[data-role="recipient-phone"]' ).text( r.phone ? '☎ ' + r.phone : '' );
			$m.find( '[data-role="recipient-email"]' ).text( r.email ? '✉ ' + r.email : '' );
			$m.find( '[data-role="recipient-typed"]' ).text( r.original ? ( i18n.addrFixTyped || '' ) + ': ' + r.original : '' );

			var d = data.delivery || {};
			$m.find( '[data-field="address_1"]' ).val( d.address_1 || '' );
			$m.find( '[data-field="address_2"]' ).val( d.address_2 || '' );
			$m.find( '[data-field="city"]' ).val( d.city || '' );
			$m.find( '[data-field="postcode"]' ).val( d.postcode || '' );

			$m.find( '[data-role="label-line1"]' ).text( i18n.addrFixLine1 || '' );
			$m.find( '[data-role="label-line2"]' ).text( i18n.addrFixLine2 || '' );
			$m.find( '[data-role="label-city"]' ).text( i18n.addrFixCity || '' );
			$m.find( '[data-role="label-postcode"]' ).text( i18n.addrFixPostcode || '' );
			$m.find( '.shipbg-addr-check' ).text( i18n.addrFixCheck || '' );
			$m.find( '.shipbg-addr-save' ).text( i18n.addrFixSaveCreate || '' ).prop( 'disabled', true );
			$m.find( '.shipbg-addr-cancel' ).text( i18n.addrFixClose || '' );
			this.setAddrPreview( 'empty', '' );

			$m.find( '[data-role="mode-free"]' ).text( i18n.addrModeFreeText || 'Free text' );
			$m.find( '[data-role="mode-advanced"]' ).text( i18n.addrModeAdvanced || 'Advanced' );
			$m.find( '[data-role="adv-city-label"]' ).text( i18n.addrAdvCity || 'City' );
			$m.find( '[data-role="adv-type-street"]' ).text( i18n.addrAdvTypeStreet || 'Street + No.' );
			$m.find( '[data-role="adv-type-quarter"]' ).text( i18n.addrAdvTypeQuarter || 'Quarter + details' );
			$m.find( '[data-role="adv-street-label"]' ).text( i18n.addrAdvStreet || 'Street' );
			$m.find( '[data-role="adv-no-label"]' ).text( i18n.addrAdvNo || 'No.' );
			$m.find( '[data-role="adv-other-label"]' ).text( i18n.addrAdvOther || 'Other' );
			$m.find( '[data-role="adv-quarter-label"]' ).text( i18n.addrAdvQuarter || 'Quarter' );
			$m.find( '[data-role="adv-other-quarter-label"]' ).text( i18n.addrAdvOtherQuarter || 'Other' );
			$m.find( 'input[name="shipbg-addr-mode"][value="free"]' ).prop( 'checked', true );
			$m.find( '.shipbg-addr-fields' ).show();
			$m.find( '.shipbg-addr-advanced' ).hide();

			$m.show();
		},

		/**
		 * Close the Econt address-fix modal.
		 *
		 * @return {void}
		 */
		closeAddressModal() {
			$( '#shipbg-addr-modal' ).hide();
		},

		/**
		 * Initialize the advanced address block: city/street/quarter select2 pickers,
		 * dependent (re-)loading when city changes, and stale-preview wiring on inputs.
		 *
		 * @return {void}
		 */
		initAdvancedAddress: function () {
			var self = this;
			var i18n = ( window.shipbgMetabox && window.shipbgMetabox.i18n ) || {};
			var delivery = ( ( window.shipbgMetabox && window.shipbgMetabox.addressFix ) || {} ).delivery || {};
			var $m = $( '#shipbg-addr-modal' );
			if ( $m.data( 'adv-init' ) ) { return; }
			$m.data( 'adv-init', true );

			var nomenUrl = shipbgMetabox.restUrl + 'orders/' + this.orderId + '/econt-nomenclature?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce );
			var mapItems = function ( response ) {
				var items = ( response && response.data && response.data.items ) || [];
				return { results: items.map( function ( it ) { return { id: String( it.id ), text: it.name, name: it.name, postCode: it.postCode || '' }; } ) };
			};

			var $city = $m.find( '[data-adv="city"]' );
			$city.select2( {
				placeholder: i18n.addrAdvCityPlaceholder || 'Search cities…',
				minimumInputLength: 2,
				ajax: {
					url: nomenUrl, type: 'GET', dataType: 'json', delay: 300,
					data: function ( params ) { return { type: 'cities', q: params.term || '' }; },
					processResults: mapItems, cache: true,
				},
			} );

			var initStreetQuarter = function () {
				var cityId = $city.val();
				[ 'street', 'quarter' ].forEach( function ( kind ) {
					var $sel = $m.find( '[data-adv="' + kind + '"]' );
					if ( $sel.data( 'select2' ) ) { $sel.select2( 'destroy' ); $sel.empty(); }
					$sel.prop( 'disabled', ! cityId ).select2( {
						placeholder: kind === 'street' ? ( i18n.addrAdvStreetPlaceholder || '' ) : ( i18n.addrAdvQuarterPlaceholder || '' ),
						minimumInputLength: kind === 'street' ? 2 : 0,
						ajax: {
							url: nomenUrl, type: 'GET', dataType: 'json', delay: 300,
							data: function ( params ) { return { type: kind + 's', city_id: $city.val(), q: params.term || '' }; },
							processResults: mapItems, cache: true,
						},
					} );
				} );
			};
			initStreetQuarter();
			$city.on( 'select2:select', function () {
				self.setAddrPreview( 'stale', i18n.addrFixStale || '' );
				$m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
				initStreetQuarter();
			} );

			if ( delivery.postcode ) {
				$.get( nomenUrl, { type: 'cities', q: delivery.postcode } ).done( function ( response ) {
					var items = ( response && response.data && response.data.items ) || [];
					if ( items.length ) {
						var c = items[ 0 ];
						$city.append( new Option( c.name, String( c.id ), true, true ) ).trigger( 'change' );
						initStreetQuarter();
					}
				} );
			}

			$m.find( '[data-adv="num"],[data-adv="other-street"],[data-adv="other-quarter"]' ).off( 'input.adv' ).on( 'input.adv', function () {
				self.setAddrPreview( 'stale', i18n.addrFixStale || '' );
				$m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
			} );
			$m.find( '[data-adv="street"],[data-adv="quarter"]' ).off( 'select2:select.adv' ).on( 'select2:select.adv', function () {
				self.setAddrPreview( 'stale', i18n.addrFixStale || '' );
				$m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
			} );
		},

		/**
		 * Compose a structured address object from the advanced-mode pickers.
		 *
		 * @return {Object|null} Address fields or null when the selection is incomplete.
		 */
		composeAdvancedAddress: function () {
			var $m = $( '#shipbg-addr-modal' );
			var $city = $m.find( '[data-adv="city"]' );
			var cityData = $city.select2( 'data' )[ 0 ];
			if ( ! cityData ) { return null; }
			var out = { city: cityData.name || cityData.text, postcode: cityData.postCode || '' };
			var type = $m.find( 'input[name="shipbg-addr-adv-type"]:checked' ).val();
			if ( type === 'street' ) {
				var streetData = $m.find( '[data-adv="street"]' ).select2( 'data' )[ 0 ];
				var num = $m.find( '[data-adv="num"]' ).val();
				if ( ! streetData || ! num ) { return null; }
				out.address_1 = ( streetData.name || streetData.text ) + ' ' + num;
				out.address_2 = $m.find( '[data-adv="other-street"]' ).val() || '';
			} else {
				var quarterData = $m.find( '[data-adv="quarter"]' ).select2( 'data' )[ 0 ];
				if ( ! quarterData ) { return null; }
				var qOther = $m.find( '[data-adv="other-quarter"]' ).val() || '';
				out.address_1 = ( ( quarterData.name || quarterData.text ) + ' ' + qOther ).trim();
				out.address_2 = '';
			}
			return out;
		},

		/**
		 * Call the validate-address endpoint and render the parse preview.
		 *
		 * Enables the Save button only when the status returned is 'normal'.
		 *
		 * @return {void}
		 */
		checkAddress() {
			var i18n = ( window.shipbgMetabox && window.shipbgMetabox.i18n ) || {};
			var $m = $( '#shipbg-addr-modal' );
			var advanced = $( '#shipbg-addr-modal input[name="shipbg-addr-mode"]:checked' ).val() === 'advanced';
			var payload;
			if ( advanced ) {
				var composed = this.composeAdvancedAddress();
				if ( ! composed ) {
					this.setAddrPreview( 'invalid', ( i18n.addrAdvPickCityFirst || 'Incomplete selection' ) );
					return;
				}
				payload = { address_1: composed.address_1, address_2: composed.address_2, city: composed.city, postcode: composed.postcode };
			} else {
				payload = {
					address_1: $m.find( '[data-field="address_1"]' ).val(),
					address_2: $m.find( '[data-field="address_2"]' ).val(),
					city: $m.find( '[data-field="city"]' ).val(),
					postcode: $m.find( '[data-field="postcode"]' ).val(),
				};
			}
			var self = this;

			this.setAddrPreview( 'loading', '...' );

			ShipBGRestClient.post(
				'orders/' + this.orderId + '/validate-address',
				payload
			).then(
				function ( res ) {
					if ( res && res.status === 'normal' ) {
						var p = res.parsed || {};
						var lines = [];
						if ( p.street ) {
							lines.push(
								'Street: ' + $( '<span>' ).text( p.street ).html() +
								'   No: ' + $( '<span>' ).text( p.num || '' ).html()
							);
						}
						if ( p.quarter ) {
							lines.push(
								'Quarter: ' + $( '<span>' ).text( p.quarter ).html() +
								'   Other: ' + $( '<span>' ).text( p.other || '' ).html()
							);
						}
						self.setAddrPreview(
							'valid',
							( i18n.addrFixValid || '' ) + '<br>' + lines.join( '<br>' )
						);
						$m.find( '.shipbg-addr-save' ).prop( 'disabled', false );
					} else {
						self.setAddrPreview(
							'invalid',
							( i18n.addrFixInvalid || '' ) + '<br>' + ( res && res.message ? $( '<span>' ).text( res.message ).html() : '' )
						);
						$m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
					}
				}
			).catch(
				function ( err ) {
					self.setAddrPreview(
						'invalid',
						( err && err.message ) ? $( '<span>' ).text( err.message ).html() : 'Error'
					);
					$m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
				}
			);
		},

		/**
		 * Save the corrected address to the order, then re-run shipment creation.
		 *
		 * Called when the user clicks Save & Create in the address-fix modal.
		 * Writes the native order address via the REST endpoint and, on success,
		 * closes the modal and invokes onCreateShipment programmatically so the
		 * backend address gate now passes.
		 *
		 * @return {void}
		 */
		saveAddressAndCreate() {
			var $m = $( '#shipbg-addr-modal' );
			var $save = $m.find( '.shipbg-addr-save' ).prop( 'disabled', true );
			var advanced = $( '#shipbg-addr-modal input[name="shipbg-addr-mode"]:checked' ).val() === 'advanced';
			var payload;
			if ( advanced ) {
				var composed = this.composeAdvancedAddress();
				if ( !composed ) { $save.prop( 'disabled', false ); return; }
				payload = { address_1: composed.address_1, address_2: composed.address_2, city: composed.city, postcode: composed.postcode };
			} else {
				payload = {
					address_1: $m.find( '[data-field="address_1"]' ).val(),
					address_2: $m.find( '[data-field="address_2"]' ).val(),
					city: $m.find( '[data-field="city"]' ).val(),
					postcode: $m.find( '[data-field="postcode"]' ).val(),
				};
			}
			var self = this;

			ShipBGRestClient.post( 'orders/' + this.orderId + '/address', payload )
				.then( function () {
					self.closeAddressModal();
					self.onCreateShipment(); // re-run create; backend gate now passes
				} )
				.catch( function ( err ) {
					$save.prop( 'disabled', false );
					self.setAddrPreview(
						'invalid',
						( err && err.message ) ? $( '<span>' ).text( err.message ).html() : 'Error'
					);
				} );
		},

		/**
		 * Set the state and content of the address preview panel.
		 *
		 * @param {string} state State identifier: empty | stale | valid | invalid.
		 * @param {string} html  HTML content for the preview panel.
		 * @return {void}
		 */
		setAddrPreview( state, html ) {
			$( '#shipbg-addr-modal .shipbg-addr-preview' ).attr( 'data-state', state ).html( html );
		},

		/**
		 * Read the current values of all submittable keyed fields inside root
		 * (non-disabled, plus a prepaid-locked payer that applies-when has not hidden).
		 *
		 * @param {Element} root Container element (e.g. #shipbg-shipping).
		 * @return {Object} Map of data-shipbg-key → current value.
		 */
		readState( root ) {
			const state = {};
			root.querySelectorAll( '[data-shipbg-key]' ).forEach( function ( el ) {
				if ( ! isSubmittable( el ) ) {
					return;
				}
				state[ el.getAttribute( 'data-shipbg-key' ) ] = ( el.type === 'checkbox' ) ? el.checked : el.value;
			} );
			return state;
		},

		/**
		 * Show or hide every field that carries data-shipbg-applies-when based on
		 * the current carrier selection and sibling field values, then every field
		 * that carries data-shipbg-applies-by-carrier (a rule per carrier: true,
		 * false, or a condition on the fields; a carrier the map does not name
		 * shows the field).
		 *
		 * Reads conditions from data- attributes the server emits — no field or
		 * carrier names are hard-coded here.
		 *
		 * @param {Element} root Container element (e.g. #shipbg-shipping).
		 * @return {void}
		 */
		applyVisibility( root ) {
			const carrierEl = root.querySelector( '[name="shipbg_carrier"], #shipbg-carrier' );
			const carrier = carrierEl ? carrierEl.value : '';
			const state = this.readState( root );
			root.querySelectorAll( '[data-shipbg-applies-when]' ).forEach( function ( el ) {
				const fieldCarrier = el.getAttribute( 'data-shipbg-carrier' ) || '';
				const carrierOk = ! fieldCarrier || ! carrier || fieldCarrier === carrier;
				applyShown( el, carrierOk && conditionMet( jsonAttribute( el, 'data-shipbg-applies-when' ), state ) );
			} );
			// Read again: the pass above has just enabled the selected carrier's own fields.
			const settled = this.readState( root );
			root.querySelectorAll( '[data-shipbg-applies-by-carrier]' ).forEach( function ( el ) {
				const byCarrier = jsonAttribute( el, 'data-shipbg-applies-by-carrier' );
				const rule = Object.prototype.hasOwnProperty.call( byCarrier, carrier ) ? byCarrier[ carrier ] : true;
				applyShown( el, rule !== null && typeof rule === 'object' ? conditionMet( rule, settled ) : rule === true );
			} );
		},
	};

	/**
	 * Carrier-section hook registry.
	 *
	 * Register per-carrier bespoke init callbacks so that toggleCarrierSection()
	 * remains carrier-agnostic. Adding a new carrier section never requires editing
	 * the toggle logic — only a register() call (or nothing, if no init is needed).
	 */
	const ShipBGCarrierHooks = {
		_hooks: {},
		register( slug, obj ) {
			this._hooks[ slug ] = obj;
		},
		run( slug, fn, ...args ) {
			const h = this._hooks[ slug ];
			if ( h && typeof h[ fn ] === 'function' ) {
				h[ fn ].apply( h, args );
			}
		},
	};

	ShipBGCarrierHooks.register( 'econt', {
		onReveal() {
			ShipBGMetaBox.initEcontSelect2();
			ShipBGMetaBox.loadEcontAgreements();
		},
	} );
	ShipBGCarrierHooks.register( 'speedy', {
		onReveal() {
			ShipBGMetaBox.initSpeedySenderOfficeSelect2();
		},
	} );
	ShipBGCarrierHooks.register( 'postone', {
		onReveal() {
			ShipBGMetaBox.initPostOneHsCodeSelect2();
		},
	} );
	ShipBGCarrierHooks.register( 'direx', {
		onReveal() {
			ShipBGMetaBox.initDirexHsCodeSelect2();
		},
	} );
	// sameday, pigeon: no bespoke init — no registration needed.

	// An order shipped with another method has no ShipBG box, only "Use ShipBG":
	// it makes the shipping line a ShipBG line, and the reloaded page shows the box.
	$( document ).on( 'click', '#shipbg-use-shipbg', function () {
		const $button = $( this );
		const $error = $( '#shipbg-use-shipbg-error' );
		$button.prop( 'disabled', true );
		$error.hide();
		ShipBGRestClient.post( 'orders/' + $button.data( 'order-id' ) + '/shipping-method' )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( error ) {
				$error.find( 'p' ).text( error.message );
				$error.show();
				$button.prop( 'disabled', false );
			} );
	} );

	// Initialize when DOM is ready.
	$( document ).ready( function () {
		ShipBGMetaBox.init();
	} );
} )( jQuery );
