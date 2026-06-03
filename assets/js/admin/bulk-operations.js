/**
 * ShipBG Bulk Operations
 *
 * Handles order selection, bulk shipment creation, batch label generation
 * with progress polling, merged PDF download, and bulk cancellation.
 * All requests go through plugin REST endpoints with nonce authentication.
 *
 * @package
 * @since   1.0.0
 */

/* global jQuery, shipbgBulk */

( function ( $ ) {
	'use strict';

	/**
	 * ShipBG Bulk Operations controller.
	 *
	 * @type {Object}
	 */
	const ShipBGBulk = {
		/** @type {number} Active poll interval ID. */
		pollTimer: null,

		/** @type {number} Poll attempt counter. */
		pollCount: 0,

		/** @type {string|null} Current batch ID being polled. */
		batchId: null,

		/** @type {string|null} Merged label URL from completed batch. */
		mergedLabelUrl: null,

		/**
		 * Initialize the bulk operations controller.
		 *
		 * @return {void}
		 */
		init() {
			this.$wrapper = $( '#shipbg-bulk-wrapper' );

			if ( ! this.$wrapper.length ) {
				return;
			}

			this.batchLimit =
				parseInt( this.$wrapper.data( 'batch-limit' ), 10 ) || 200;
			this.$notices = $( '#shipbg-bulk-notices' );

			this.bindEvents();
		},

		/**
		 * Bind DOM event handlers.
		 *
		 * @return {void}
		 */
		bindEvents() {
			const self = this;

			// Select All checkbox.
			$( document ).on( 'change', '#shipbg-select-all', function () {
				self.onSelectAll( $( this ).prop( 'checked' ) );
			} );

			// Individual order checkbox.
			$( document ).on( 'change', '.shipbg-order-checkbox', function () {
				self.onCheckboxChange();
			} );

			// Bulk Create Shipments.
			$( document ).on(
				'click',
				'#shipbg-bulk-create-shipments',
				function ( e ) {
					self.onCreateShipments( e );
				}
			);

			// Bulk Generate Labels.
			$( document ).on(
				'click',
				'#shipbg-bulk-generate-labels',
				function ( e ) {
					self.onGenerateLabels( e );
				}
			);

			// Download Merged Labels.
			$( document ).on(
				'click',
				'#shipbg-bulk-download-labels',
				function ( e ) {
					self.onDownloadLabels( e );
				}
			);

			// Bulk Cancel.
			$( document ).on( 'click', '#shipbg-bulk-cancel', function ( e ) {
				self.onCancelShipments( e );
			} );

			// Download Merged PDF from batch complete panel.
			$( document ).on(
				'click',
				'#shipbg-download-merged-pdf',
				function ( e ) {
					self.onDownloadMergedPdf( e );
				}
			);
		},

		/**
		 * Handle Select All checkbox change.
		 *
		 * @param {boolean} checked Whether select-all is checked.
		 * @return {void}
		 */
		onSelectAll( checked ) {
			$( '.shipbg-order-checkbox' ).prop( 'checked', checked );
			this.updateSelectedCount();
			this.updateButtonStates();
		},

		/**
		 * Handle individual checkbox change.
		 *
		 * @return {void}
		 */
		onCheckboxChange() {
			const total = $( '.shipbg-order-checkbox' ).length;
			const checked = $( '.shipbg-order-checkbox:checked' ).length;

			$( '#shipbg-select-all' ).prop(
				'checked',
				total > 0 && checked === total
			);
			this.updateSelectedCount();
			this.updateButtonStates();
		},

		/**
		 * Update the selected order count display.
		 *
		 * @return {void}
		 */
		updateSelectedCount() {
			const count = $( '.shipbg-order-checkbox:checked' ).length;

			$( '#shipbg-selected-count' ).text(
				shipbgBulk.i18n.selected.replace( '%d', count )
			);
		},

		/**
		 * Update button enabled/disabled states based on selection.
		 *
		 * @return {void}
		 */
		updateButtonStates() {
			const checked = $( '.shipbg-order-checkbox:checked' );
			const count = checked.length;

			// Create Shipments: enabled when orders without shipments are selected.
			let hasNoShipment = false;
			let hasShipment = false;

			checked.each( function () {
				const $row = $( this ).closest( 'tr' );
				const sid = $row.data( 'shipment-id' );

				if ( sid ) {
					hasShipment = true;
				} else {
					hasNoShipment = true;
				}
			} );

			$( '#shipbg-bulk-create-shipments' ).prop(
				'disabled',
				count === 0 || ! hasNoShipment
			);
			$( '#shipbg-bulk-generate-labels' ).prop(
				'disabled',
				count === 0 || ! hasShipment
			);
			$( '#shipbg-bulk-download-labels' ).prop(
				'disabled',
				! this.mergedLabelUrl
			);
			$( '#shipbg-bulk-cancel' ).prop(
				'disabled',
				count === 0 || ! hasShipment
			);
		},

		/**
		 * Get selected order IDs.
		 *
		 * @return {Array} Array of order ID integers.
		 */
		getSelectedOrderIds() {
			const ids = [];

			$( '.shipbg-order-checkbox:checked' ).each( function () {
				ids.push( parseInt( $( this ).val(), 10 ) );
			} );

			return ids;
		},

		/**
		 * Get shipment IDs for selected orders that have shipments.
		 *
		 * @return {Array} Array of shipment ID strings.
		 */
		getSelectedShipmentIds() {
			const ids = [];

			$( '.shipbg-order-checkbox:checked' ).each( function () {
				const sid = $( this ).closest( 'tr' ).data( 'shipment-id' );
				if ( sid ) {
					ids.push( String( sid ) );
				}
			} );

			return ids;
		},

		/**
		 * Handle Create Shipments button click.
		 *
		 * Creates draft shipments for selected orders without shipments.
		 * Processes sequentially via plugin REST endpoint.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCreateShipments( e ) {
			e.preventDefault();

			const orderIds = [];

			$( '.shipbg-order-checkbox:checked' ).each( function () {
				const $row = $( this ).closest( 'tr' );
				if ( ! $row.data( 'shipment-id' ) ) {
					orderIds.push( parseInt( $( this ).val(), 10 ) );
				}
			} );

			if ( orderIds.length === 0 ) {
				this.showNotice( 'error', shipbgBulk.i18n.noOrdersSelected );
				return;
			}

			if ( orderIds.length > this.batchLimit ) {
				this.showNotice( 'error', shipbgBulk.i18n.batchLimitExceeded );
				return;
			}

			const $btn = $( '#shipbg-bulk-create-shipments' );
			$btn.prop( 'disabled', true );
			$btn.find( '.shipbg-spinner' ).addClass( 'is-active' );
			this.clearNotices();

			const self = this;
			let completed = 0;
			let failed = 0;
			const total = orderIds.length;

			// Show progress panel for creation.
			this.showProgress( 0, total );

			// Process orders sequentially.
			const processNext = function ( index ) {
				if ( index >= total ) {
					self.showNotice(
						failed > 0 ? 'error' : 'success',
						shipbgBulk.i18n.createComplete
							.replace( '%1$d', completed )
							.replace( '%2$d', failed )
					);
					$btn.prop( 'disabled', false );
					$btn.find( '.shipbg-spinner' ).removeClass( 'is-active' );

					if ( completed > 0 ) {
						setTimeout( function () {
							window.location.reload();
						}, 2000 );
					}
					return;
				}

				$.ajax( {
					url: shipbgBulk.restUrl + 'bulk/create-shipment',
					method: 'POST',
					contentType: 'application/json',
					data: JSON.stringify( { order_id: orderIds[ index ] } ),
					beforeSend( xhr ) {
						xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulk.nonce );
					},
				} )
					.done( function () {
						completed++;
					} )
					.fail( function () {
						failed++;
					} )
					.always( function () {
						self.updateProgress( completed + failed, total );
						processNext( index + 1 );
					} );
			};

			processNext( 0 );
		},

		/**
		 * Handle Generate Labels button click.
		 *
		 * Sends bulk label generation request and starts polling.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onGenerateLabels( e ) {
			e.preventDefault();

			const shipmentIds = this.getSelectedShipmentIds();

			if ( shipmentIds.length === 0 ) {
				this.showNotice( 'error', shipbgBulk.i18n.noShipmentsSelected );
				return;
			}

			if ( shipmentIds.length > this.batchLimit ) {
				this.showNotice( 'error', shipbgBulk.i18n.batchLimitExceeded );
				return;
			}

			const $btn = $( '#shipbg-bulk-generate-labels' );
			$btn.prop( 'disabled', true );
			$btn.find( '.shipbg-spinner' ).addClass( 'is-active' );
			this.clearNotices();

			const self = this;

			$.ajax( {
				url: shipbgBulk.restUrl + 'bulk/generate-labels',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify( { shipment_ids: shipmentIds } ),
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulk.nonce );
				},
			} )
				.done( function ( response ) {
					const data =
						response && response.data ? response.data : response;
					self.batchId = data.id || data.batch_id || null;

					if ( ! self.batchId ) {
						self.showNotice( 'error', shipbgBulk.i18n.batchError );
						$btn.prop( 'disabled', false );
						$btn.find( '.shipbg-spinner' ).removeClass(
							'is-active'
						);
						return;
					}

					// Show progress and start polling.
					self.showProgress( 0, shipmentIds.length );
					self.pollCount = 0;
					self.startPolling();
				} )
				.fail( function ( xhr ) {
					let message = shipbgBulk.i18n.batchError;
					if ( xhr.responseJSON && xhr.responseJSON.message ) {
						message = xhr.responseJSON.message;
					}
					self.showNotice( 'error', message );
					$btn.prop( 'disabled', false );
					$btn.find( '.shipbg-spinner' ).removeClass( 'is-active' );
				} );
		},

		/**
		 * Start polling for batch status.
		 *
		 * Polls every 3 seconds, max 60 polls (3 minutes).
		 *
		 * @return {void}
		 */
		startPolling() {
			const self = this;

			if ( this.pollTimer ) {
				clearInterval( this.pollTimer );
			}

			this.pollTimer = setInterval( function () {
				self.pollCount++;

				if ( self.pollCount > 60 ) {
					clearInterval( self.pollTimer );
					self.pollTimer = null;
					self.showNotice( 'error', shipbgBulk.i18n.pollTimeout );
					$( '#shipbg-bulk-generate-labels' )
						.prop( 'disabled', false )
						.find( '.shipbg-spinner' )
						.removeClass( 'is-active' );
					return;
				}

				self.pollBatchStatus();
			}, 3000 );
		},

		/**
		 * Poll the batch status endpoint.
		 *
		 * @return {void}
		 */
		pollBatchStatus() {
			const self = this;

			$.ajax( {
				url: shipbgBulk.restUrl + 'bulk/' + self.batchId + '/status',
				method: 'GET',
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulk.nonce );
				},
			} )
				.done( function ( response ) {
					const data =
						response && response.data ? response.data : response;

					const completed = data.completed_count || 0;
					const total = data.total_shipments || 0;
					const percent = data.progress_percent || 0;
					const status = data.status || 'pending';

					self.updateProgress( completed, total, percent );

					// Check if batch is finished.
					if (
						status === 'completed' ||
						status === 'partial_failure' ||
						status === 'failed'
					) {
						clearInterval( self.pollTimer );
						self.pollTimer = null;

						self.mergedLabelUrl = data.merged_label_url || null;
						self.renderBatchResults(
							data.results || [],
							data.merged_label_url
						);
						self.updateButtonStates();

						$( '#shipbg-bulk-generate-labels' )
							.prop( 'disabled', false )
							.find( '.shipbg-spinner' )
							.removeClass( 'is-active' );

						if ( status === 'completed' ) {
							self.showNotice(
								'success',
								shipbgBulk.i18n.batchComplete
							);
						} else if ( status === 'partial_failure' ) {
							self.showNotice(
								'error',
								shipbgBulk.i18n.batchPartialFailure
							);
						} else {
							self.showNotice(
								'error',
								shipbgBulk.i18n.batchFailed
							);
						}
					}
				} )
				.fail( function () {
					// On poll failure, continue polling (transient errors).
				} );
		},

		/**
		 * Show the progress panel.
		 *
		 * @param {number} completed Number completed.
		 * @param {number} total     Total count.
		 * @return {void}
		 */
		showProgress( completed, total ) {
			$( '#shipbg-batch-progress' ).show();
			$( '#shipbg-batch-results-table' ).hide();
			$( '#shipbg-batch-complete-actions' ).hide();
			this.updateProgress( completed, total );
		},

		/**
		 * Update the progress bar and info text.
		 *
		 * @param {number} completed Number completed.
		 * @param {number} total     Total count.
		 * @param {number} [percent] Override percentage (optional).
		 * @return {void}
		 */
		updateProgress( completed, total, percent ) {
			if ( typeof percent === 'undefined' ) {
				percent =
					total > 0 ? Math.round( ( completed / total ) * 100 ) : 0;
			}

			$( '#shipbg-progress-bar' ).css( 'width', percent + '%' );
			$( '#shipbg-progress-text' ).text( percent + '%' );
			$( '#shipbg-progress-info' ).text(
				shipbgBulk.i18n.progressInfo
					.replace( '%1$d', completed )
					.replace( '%2$d', total )
			);
		},

		/**
		 * Render batch results table.
		 *
		 * @param {Array}       results        Array of result objects.
		 * @param {string|null} mergedLabelUrl URL for merged PDF download.
		 * @return {void}
		 */
		renderBatchResults( results, mergedLabelUrl ) {
			const $body = $( '#shipbg-batch-results-body' );
			$body.empty();

			const orderMap = {};
			$( '#shipbg-bulk-orders-table tbody tr' ).each( function () {
				const sid = $( this ).data( 'shipment-id' );
				const oid = $( this ).data( 'order-id' );
				if ( sid ) {
					orderMap[ String( sid ) ] = '#' + oid;
				}
			} );

			for ( let i = 0; i < results.length; i++ ) {
				const r = results[ i ];
				const sid = r.shipment_id || '';
				const orderRef = orderMap[ sid ] || sid;
				const tracking = r.tracking_code || '-';
				const status = r.status || 'unknown';
				const error = r.error || r.message || '';
				const cssClass =
					status === 'success'
						? 'shipbg-result-success'
						: 'shipbg-result-failed';

				$body.append(
					'<tr>' +
						'<td>' +
						$( '<span>' ).text( orderRef ).html() +
						'</td>' +
						'<td>' +
						$( '<span>' ).text( sid ).html() +
						'</td>' +
						'<td>' +
						$( '<span>' ).text( tracking ).html() +
						'</td>' +
						'<td><span class="' +
						cssClass +
						'">' +
						$( '<span>' ).text( status ).html() +
						'</span></td>' +
						'<td>' +
						$( '<span>' ).text( error ).html() +
						'</td>' +
						'</tr>'
				);
			}

			$( '#shipbg-batch-results-table' ).show();

			// Show merged PDF button if available.
			if ( mergedLabelUrl ) {
				$( '#shipbg-batch-complete-actions' ).show();
			}
		},

		/**
		 * Handle Download Labels button click.
		 *
		 * Opens the merged label URL in a new tab.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onDownloadLabels( e ) {
			e.preventDefault();

			if ( this.mergedLabelUrl ) {
				window.open( this.mergedLabelUrl, '_blank' );
			}
		},

		/**
		 * Handle Download Merged PDF button click from batch panel.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onDownloadMergedPdf( e ) {
			e.preventDefault();

			if ( ! this.batchId ) {
				return;
			}

			// Proxy through plugin REST endpoint.
			const url = shipbgBulk.restUrl + 'bulk/' + this.batchId + '/labels';
			window.open(
				url + '?_wpnonce=' + encodeURIComponent( shipbgBulk.nonce ),
				'_blank'
			);
		},

		/**
		 * Handle Cancel Shipments button click.
		 *
		 * @param {Event} e Click event.
		 * @return {void}
		 */
		onCancelShipments( e ) {
			e.preventDefault();

			// eslint-disable-next-line no-alert
			if ( ! window.confirm( shipbgBulk.i18n.confirmCancel ) ) {
				return;
			}

			const shipmentIds = this.getSelectedShipmentIds();

			if ( shipmentIds.length === 0 ) {
				this.showNotice( 'error', shipbgBulk.i18n.noShipmentsSelected );
				return;
			}

			const $btn = $( '#shipbg-bulk-cancel' );
			$btn.prop( 'disabled', true );
			$btn.find( '.shipbg-spinner' ).addClass( 'is-active' );
			this.clearNotices();

			const self = this;

			$.ajax( {
				url: shipbgBulk.restUrl + 'bulk/cancel',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify( { shipment_ids: shipmentIds } ),
				beforeSend( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulk.nonce );
				},
			} )
				.done( function () {
					self.showNotice(
						'success',
						shipbgBulk.i18n.cancelComplete
					);
					setTimeout( function () {
						window.location.reload();
					}, 2000 );
				} )
				.fail( function ( xhr ) {
					let message = shipbgBulk.i18n.cancelError;
					if ( xhr.responseJSON && xhr.responseJSON.message ) {
						message = xhr.responseJSON.message;
					}
					self.showNotice( 'error', message );
					$btn.prop( 'disabled', false );
					$btn.find( '.shipbg-spinner' ).removeClass( 'is-active' );
				} );
		},

		/**
		 * Show a notice.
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
		 * Clear all notices.
		 *
		 * @return {void}
		 */
		clearNotices() {
			this.$notices.empty();
		},
	};

	// Initialize when DOM is ready.
	$( document ).ready( function () {
		ShipBGBulk.init();
	} );
} )( jQuery );
