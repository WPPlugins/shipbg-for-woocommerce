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
	 * ShipBG Meta Box controller.
	 *
	 * @type {Object}
	 */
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
			this.paymentMethod = this.$wrapper.data( 'payment-method' ) || '';
			this.$notices = this.$wrapper.find( '.shipbg-metabox-notices' );

			this.selectedPickupPoint = null;
			this.bindEvents();
			this.toggleCustomsSection( $( '#shipbg-carrier' ).val() );
			this.toggleEcontSection( $( '#shipbg-carrier' ).val() );
			this.onServiceTypeChange();

			const $pickupSelect = $( '#shipbg-pickup-point-select' );
			if ( $pickupSelect.length && $( '#shipbg-pickup-selector-wrap' ).is( ':visible' ) ) {
				this.initPickupPointSelect2( $pickupSelect );
			}

			this.loadPostOneInsurances();
		},

		loadPostOneInsurances() {
			const $select = $( '#shipbg-postone-insurance' );
			if ( ! $select.length ) {
				return;
			}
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

			// When any form field changes, disable Create Shipment until recalculation.
			// Deferred: Select2 init fires 'change' events during page load.
			// Skip fields tagged [data-shipbg-no-recalc] — pure wire-body shapers (e.g. PostOne customs) that don't affect rate.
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
						const $speedyOffice = $( '#shipbg-speedy-sender-office-override' );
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
						const $hsCode = $( '#shipbg-hs-code' );
						if ( $hsCode.data( 'select2' ) ) {
							$hsCode.select2( 'destroy' );
						}
						ShipBGMetaBox.initHsCodeSelect2();
					}
				}, 50 );
			} );

			$( document ).on( 'click', '#shipbg-calculate-rates-footer', function ( e ) {
				self.onCalculateRates( e );
			} );

			// Show/hide pickup picker based on service type.
			$( document ).on( 'change', '#shipbg-service-type', function () {
				self.onServiceTypeChange();
			} );

			// Update pickup select carrier when carrier changes.
			$( document ).on( 'change', '#shipbg-carrier', function () {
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
			} );
		},

		addSpeedyParcelRow() {
			const $list = $( '#shipbg-speedy-parcels' );
			const idx = $list.children( '.shipbg-speedy-parcel-row' ).length;
			const row =
				'<div class="shipbg-speedy-parcel-row" data-parcel-index="' + idx + '">' +
				'<input type="number" step="0.01" placeholder="kg" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.weight"> ' +
				'<input type="number" step="0.1" placeholder="W cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.width"> ' +
				'<input type="number" step="0.1" placeholder="D cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.depth"> ' +
				'<input type="number" step="0.1" placeholder="H cm" class="short shipbg-parcel-field" ' +
				'data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.' + idx + '.height"> ' +
				'<button type="button" class="button-link-delete shipbg-speedy-parcel-remove">&times;</button>' +
				'</div>';
			$list.append( row );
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
			const carrier = $( e.currentTarget ).val();
			this.toggleCustomsSection( carrier );
			this.toggleEcontSection( carrier );
		},

		/**
		 * Toggle Customs & Shipping Details section.
		 *
		 * @param {string} carrier Selected carrier slug.
		 * @return {void}
		 */
		toggleCustomsSection( carrier ) {
			if ( 'postone' === carrier ) {
				$( '#shipbg-customs-section' ).show();
				$( '#shipbg-recipient-postone-section' ).show();
				this.initHsCodeSelect2();
			} else {
				$( '#shipbg-customs-section' ).hide();
				$( '#shipbg-recipient-postone-section' ).hide();
			}
			if ( 'speedy' === carrier ) {
				$( '#shipbg-speedy-section' ).show();
				this.initSpeedySenderOfficeSelect2();
			} else {
				$( '#shipbg-speedy-section' ).hide();
			}
			if ( 'sameday' === carrier ) {
				$( '#shipbg-sameday-section' ).show();
			} else {
				$( '#shipbg-sameday-section' ).hide();
			}
		},

		initSpeedySenderOfficeSelect2() {
			const $speedyOffice = $( '#shipbg-speedy-sender-office-override' );

			if ( ! $.fn.select2 || ! $speedyOffice.length || $speedyOffice.data( 'select2' ) ) {
				return;
			}

			function officeLabel( office ) {
				return office.name + ( office.address ? ' — ' + office.address : '' ) + ' (' + office.id + ')';
			}

			$speedyOffice.select2( {
				placeholder: shipbgMetabox.i18n.speedyOfficePlaceholder || '— Use default sender office —',
				allowClear: true,
				minimumInputLength: 2,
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
								const id = String( item.carrier_point_id || item.id || '' );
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
		 * Initialize Select2 AJAX search on HS tariff code field.
		 *
		 * @return {void}
		 */
		initHsCodeSelect2() {
			const $hsCode = $( '#shipbg-hs-code' );

			if ( ! $.fn.select2 || ! $hsCode.length || $hsCode.data( 'select2' ) ) {
				return;
			}

			$hsCode.select2( {
				placeholder: shipbgMetabox.i18n.hsCodePlaceholder || '— Search HS tariff code… —',
				allowClear: true,
				minimumInputLength: 2,
				ajax: {
					url: shipbgMetabox.restUrl + 'carriers/lookup/hs-codes?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data( params ) {
						return {
							query: params.term || '',
							limit: 20,
						};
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
		},

		/**
		 * Toggle Econt Options section.
		 *
		 * @param {string} carrier Selected carrier slug.
		 * @return {void}
		 */
		toggleEcontSection( carrier ) {
			if ( 'econt' === carrier ) {
				$( '#shipbg-econt-section' ).show();
				this.prefillEcontDefaults();
				this.initEcontSelect2();
				this.loadEcontAgreements();
			} else {
				$( '#shipbg-econt-section' ).hide();
			}
		},



		/**
		 * Initialize Select2 AJAX search on Econt office field.
		 *
		 * @return {void}
		 */
		initEcontSelect2() {
			if ( $.fn.select2 && ! $( '#shipbg_econt_sender_office_code' ).data( 'select2' ) ) {
				$( '#shipbg_econt_sender_office_code' ).select2( {
					minimumInputLength: 2,
					placeholder: 'Search Econt office...',
					allowClear: true,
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
									const id = String( item.carrier_point_id || item.id || '' );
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

			ShipBGRestClient.get(
				'carriers/lookup/econt-agreements',
				{ account_id: shipbgMetabox.econtAccountId || '' }
			).then( function ( response ) {
				const data = response.data || {};
				if ( data.agreements ) {
					const $select = $( '#shipbg_econt_cod_agreement_num' );
					data.agreements.forEach( function ( agreement ) {
						$select.append(
							'<option value="' + agreement.num + '">' + agreement.num + ' (' + agreement.method + ')</option>'
						);
					} );

					const selectedValue = $select.data( 'selected-value' );
					const defaultAgreement = ( shipbgMetabox.econtDefaults || {} ).cod_agreement_num || '';
					if ( typeof selectedValue !== 'undefined' ) {
						$select.val( selectedValue );
					} else if ( defaultAgreement ) {
						$select.val( defaultAgreement );
					}
				}

				$( '#shipbg_econt_cod_agreement_num' ).data( 'loaded', true );
			} ).catch( function () {
				$( '#shipbg_econt_cod_agreement_num' ).data( 'loaded', true );
			} );
		},

		/**
		 * Prefill Econt metabox fields from defaults.
		 *
		 * @return {void}
		 */
		prefillEcontDefaults() {
			const defaults = shipbgMetabox.econtDefaults || {};

			if ( defaults.sender_office_code && ! $( '#shipbg_econt_sender_office_code' ).data( 'prefilled' ) ) {
				const $officeSelect = $( '#shipbg_econt_sender_office_code' );
				if ( $officeSelect.data( 'select2' ) ) {
					const option = new Option( defaults.sender_office_code, defaults.sender_office_code, true, true );
					$officeSelect.append( option ).trigger( 'change' );
				} else {
					$officeSelect.val( defaults.sender_office_code );
				}

				$officeSelect.data( 'prefilled', true );
			}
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
			e.preventDefault();

			const $btn = $( e.currentTarget );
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
					const data = response.data || {};
					// Open label PDF in a new tab if available.
					if ( data.label_url ) {
						window.open( data.label_url, '_blank' );
					}
					window.location.reload();
				}.bind( this )
			).catch(
				function ( error ) {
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

			$.ajax( {
				url:
					shipbgMetabox.restUrl +
					'shipments/' +
					this.shipmentId +
					'/generate-label',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify( {} ),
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

			if ( ! this.trackingCode ) {
				this.showNotice( 'error', shipbgMetabox.i18n.trackingError );
				return;
			}

			const $btn = $( e.currentTarget );
			const $spinner = $btn.find( '.shipbg-spinner' );

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			$.ajax( {
				url:
					shipbgMetabox.restUrl +
					'tracking/' +
					encodeURIComponent( this.trackingCode ),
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

			// Update status badge if shipment data is available.
			let shipmentStatus = '';
			if (
				response &&
				response.data &&
				response.data.shipment &&
				response.data.shipment.status
			) {
				shipmentStatus = response.data.shipment.status;
			}

			if ( shipmentStatus ) {
				const colorMap = {
					delivered: 'green',
					completed: 'green',
					in_transit: 'blue',
					out_for_delivery: 'blue',
					picked_up: 'blue',
					pending: 'yellow',
					draft: 'yellow',
					rated: 'yellow',
					label_generated: 'yellow',
					failed: 'red',
					cancelled: 'red',
					returned: 'red',
					failed_delivery: 'red',
				};
				const color = colorMap[ shipmentStatus ] || 'yellow';
				const label = shipmentStatus
					.replace( /_/g, ' ' )
					.replace( /\b\w/g, function ( c ) {
						return c.toUpperCase();
					} );

				$( '#shipbg-status-badge' )
					.attr( 'class', 'shipbg-status shipbg-status--' + color )
					.text( label );
			}

			// Render events list (newest first).
			const $list = $( '#shipbg-tracking-events' );
			$list.empty();

			const iconMap = {
				delivered: '&#9989;',
				in_transit: '&#128666;',
				out_for_delivery: '&#128230;',
				picked_up: '&#128229;',
				pending: '&#9203;',
				failed: '&#10060;',
				failed_delivery: '&#10060;',
				returned: '&#128260;',
				cancelled: '&#128683;',
			};

			if ( events.length === 0 ) {
				$list.append(
					'<li class="shipbg-tracking-event">' +
						'<span class="shipbg-tracking-icon">&#9203;</span>' +
						'<div class="shipbg-tracking-detail">' +
						'<div class="shipbg-tracking-desc">No tracking events yet.</div>' +
						'</div></li>'
				);
				$( '#shipbg-toggle-events' ).hide();
				return;
			}

			// Reverse to show newest first.
			const reversed = events.slice().reverse();
			const total = reversed.length;

			for ( let i = 0; i < total; i++ ) {
				const ev = reversed[ i ];
				const evStatus = ev.status || '';
				const icon = iconMap[ evStatus ] || '&#128204;';
				const desc =
					ev.description ||
					evStatus
						.replace( /_/g, ' ' )
						.replace( /\b\w/g, function ( c ) {
							return c.toUpperCase();
						} );
				let meta = '';
				const hideClass = i >= 3 ? ' shipbg-tracking-hidden' : '';

				if ( ev.location ) {
					meta += ev.location + ' &middot; ';
				}
				if ( ev.occurred_at ) {
					meta += new Date( ev.occurred_at ).toLocaleString();
				}

				$list.append(
					'<li class="shipbg-tracking-event' +
						hideClass +
						'">' +
						'<span class="shipbg-tracking-icon">' +
						icon +
						'</span>' +
						'<div class="shipbg-tracking-detail">' +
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
						shipbgMetabox.i18n.showAllEvents + ' (' + total + ')'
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
			const $hidden = $(
				'#shipbg-tracking-events .shipbg-tracking-hidden'
			);
			const total = $(
				'#shipbg-tracking-events .shipbg-tracking-event'
			).length;

			if ( expanded ) {
				$hidden.hide();
				$btn.text(
					shipbgMetabox.i18n.showAllEvents + ' (' + total + ')'
				);
				$btn.data( 'expanded', false );
			} else {
				$hidden.show();
				$btn.text( shipbgMetabox.i18n.hideEvents );
				$btn.data( 'expanded', true );
			}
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

			ShipBGRestClient.post(
				'shipments/' + this.shipmentId + '/cancel',
				{ order_id: this.orderId }
			).then(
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
						const returnLabelUrl = returnData.label_url || '';
						const returnId = returnData.id || '';

						$( '#shipbg-return-tracking' ).text(
							returnTrackingCode
						);

						if ( returnId ) {
							$( '#shipbg-return-label-download' ).attr(
								'href',
								shipbgMetabox.restUrl +
									'returns/' +
									returnId +
									'/label'
							);
						} else if ( returnLabelUrl ) {
							$( '#shipbg-return-label-download' ).attr(
								'href',
								returnLabelUrl
							);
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
			const serviceType = $( '#shipbg-service-type' ).val() || '';
			const isRecipientOffice = serviceType === 'door_to_office' || serviceType === 'office_to_office';
			const isSenderOffice = serviceType === 'office_to_door' || serviceType === 'office_to_office';
			const carrier = $( '#shipbg-carrier' ).val() || '';
			const $select = $( '#shipbg-pickup-point-select' );

			if ( isRecipientOffice ) {
				$select.data( 'carrier', carrier ).attr( 'data-carrier', carrier );
				$( '#shipbg-pickup-selector-wrap' ).show();
				this.initPickupPointSelect2( $select );
			} else {
				$( '#shipbg-pickup-selector-wrap' ).hide();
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

				var codAmount = d.is_cod ? d.cod_amount : 0;
				if ( codAmount > 0 && ! $( '#shipbg_econt_include_shipping_in_cod' ).is( ':checked' ) ) {
					codAmount = Math.max( 0, codAmount - ( d.shipping_total || 0 ) );
				}
				$( '#shipbg-cod-amount' ).val( codAmount > 0 ? codAmount : '' );

				$( '#shipbg-create-shipment' ).prop( 'disabled', true );
				self.showNotice( 'warning', shipbgMetabox.i18n.settingsChanged );
			} );
		},

		onCalculateRates( e ) {
			e.preventDefault();

			const state = this.$wrapper.data( 'state' );
			const shipmentId = this.$wrapper.data( 'shipment-id' );
			if ( shipmentId && ( 'draft' === state || 'rated' === state ) ) {
				if ( ! window.confirm( 'Recalculating will cancel the current shipment. Continue?' ) ) {
					return;
				}
			}

			const $btn = $( '#shipbg-calculate-rates, #shipbg-calculate-rates-footer' );
			const $spinner = $( '#shipbg-rates-spinner, #shipbg-rates-spinner-footer' );

			$btn.prop( 'disabled', true );
			$spinner.addClass( 'is-active' );
			this.clearNotices();

			const formData = this.collectFormData();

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
			const oldPrice = ( data.old_price / 100 ).toFixed( 2 );
			const newPrice = ( data.new_price / 100 ).toFixed( 2 );
			const deltaAbs = ( Math.abs( data.delta ) / 100 ).toFixed( 2 );
			const deltaSign = data.delta > 0 ? '+' : '-';
			const isPaid = ! [ 'pending', 'on-hold', 'checkout-draft' ].includes( data.order_status ) &&
				data.payment_method !== 'cod' &&
				data.payment_method !== '';

			const templateData = {
				old_price_display: currencySymbol + oldPrice,
				new_price_display: currencySymbol + newPrice,
				delta_display: deltaSign + currencySymbol + deltaAbs,
				delta: data.delta,
				show_actions: isPaid,
				simple_message: data.payment_method === 'cod'
					? shipbgMetabox.i18n.codPriceChange || 'COD order — the courier will collect the updated amount.'
					: shipbgMetabox.i18n.unpaidPriceChange || 'The order total will be updated.',
				refund_label: ( shipbgMetabox.i18n.refundTo || 'Refund %s to customer' ).replace( '%s', currencySymbol + deltaAbs ),
				credit_label: ( shipbgMetabox.i18n.issueCredit || 'Issue %s store credit' ).replace( '%s', currencySymbol + deltaAbs ),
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

			$( '#shipbg-shipping [data-shipbg-scope]' ).each( function () {
				const $el = $( this );
				if ( $el.is( ':disabled' ) ) {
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

				raw[ key ] = val;

				if ( 'root' === scope ) {
					root[ key ] = val;
				} else if ( 'options' === scope ) {
					options[ key ] = val;
				} else if ( 'parcel' === scope ) {
					parcel[ key ] = val;
				} else if ( scope && scope.indexOf( 'carrier:' ) === 0 ) {
					const slug = scope.split( ':' )[ 1 ];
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
				}
			} );

			return {
				root: root,
				options: options,
				parcel: parcel,
				carrier_options: carrierOptions,
				raw: raw,
			};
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
				ajax: {
					url: shipbgMetabox.restUrl + 'pickup-points?_wpnonce=' + encodeURIComponent( shipbgMetabox.nonce ),
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data( params ) {
						return {
							query: params.term || '',
							carrier: $select.data( 'carrier' ) || carrier,
						};
					},
					processResults( response ) {
						const items = ( response && response.success && response.data && response.data.items ) || [];
						return {
							results: items.map( function ( item ) {
								const id = String( item.id || item.carrier_point_id || '' );
								const addr = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
								return {
									id: id,
									text: item.name + ( addr ? ' — ' + addr : '' ),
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
	};

	// Initialize when DOM is ready.
	$( document ).ready( function () {
		ShipBGMetaBox.init();
	} );
} )( jQuery );
