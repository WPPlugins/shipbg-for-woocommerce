/* global jQuery, shipbgBulkActions */
( function ( $ ) {
	'use strict';

	function getUrlParam( name ) {
		const params = new URLSearchParams( window.location.search );
		return params.get( name ) || '';
	}

	function showProgress( message ) {
		const $bar = $( '#shipbg-bulk-progress' );
		if ( $bar.length ) {
			$bar.find( '.shipbg-bulk-progress__text' ).text( message );
			$bar.show();
			return;
		}

		$( '<div id="shipbg-bulk-progress" style="position:fixed;top:32px;left:50%;transform:translateX(-50%);z-index:100001;background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 24px;box-shadow:0 2px 8px rgba(0,0,0,.15);display:flex;align-items:center;gap:10px;">' +
			'<span class="spinner is-active" style="float:none;margin:0;"></span>' +
			'<span class="shipbg-bulk-progress__text">' + message + '</span>' +
			'</div>' ).appendTo( 'body' );
	}

	function hideProgress() {
		$( '#shipbg-bulk-progress' ).remove();
	}

	function bulkCreate( orderIds ) {
		const ids = orderIds.split( ',' ).map( Number ).filter( Boolean );
		if ( ! ids.length ) {
			return;
		}

		let completed = 0;
		const total = ids.length;
		showProgress( shipbgBulkActions.i18n.creating );

		function next( index ) {
			if ( index >= ids.length ) {
				$( '.shipbg-bulk-progress__text' ).text( shipbgBulkActions.i18n.createDone );
				setTimeout( function () {
					const url = new URL( window.location.href );
					url.searchParams.delete( 'shipbg_bulk_create' );
					window.location.href = url.toString();
				}, 800 );
				return;
			}

			$.ajax( {
				url: shipbgBulkActions.restUrl + 'bulk/create-shipment',
				method: 'POST',
				beforeSend: function ( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulkActions.nonce );
				},
				data: JSON.stringify( { order_id: ids[ index ] } ),
				contentType: 'application/json',
			} )
				.always( function () {
					completed++;
					const msg = shipbgBulkActions.i18n.progress
						.replace( '%1$d', completed )
						.replace( '%2$d', total );
					$( '.shipbg-bulk-progress__text' ).text( msg );
					next( index + 1 );
				} );
		}

		next( 0 );
	}

	function bulkCancel( shipmentIds ) {
		const ids = shipmentIds.split( ',' ).filter( Boolean );
		if ( ! ids.length ) {
			return;
		}

		if ( ! window.confirm( shipbgBulkActions.i18n.cancelConfirm ) ) {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'shipbg_bulk_cancel' );
			window.location.href = url.toString();
			return;
		}

		showProgress( shipbgBulkActions.i18n.cancelling );

		$.ajax( {
			url: shipbgBulkActions.restUrl + 'bulk/cancel',
			method: 'POST',
			beforeSend: function ( xhr ) {
				xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulkActions.nonce );
			},
			data: JSON.stringify( { shipment_ids: ids } ),
			contentType: 'application/json',
		} )
			.always( function () {
				$( '.shipbg-bulk-progress__text' ).text( shipbgBulkActions.i18n.cancelDone );
				setTimeout( function () {
					const url = new URL( window.location.href );
					url.searchParams.delete( 'shipbg_bulk_cancel' );
					window.location.href = url.toString();
				}, 800 );
			} );
	}

	function bulkPrint( shipmentIds ) {
		const ids = shipmentIds.split( ',' ).filter( Boolean );
		if ( ! ids.length ) {
			return;
		}

		ids.forEach( function ( sid ) {
			window.open(
				shipbgBulkActions.restUrl +
					'shipments/' + sid +
					'/label?download=1&inline=1&_wpnonce=' +
					encodeURIComponent( shipbgBulkActions.nonce ),
				'_blank'
			);
		} );

		const url = new URL( window.location.href );
		url.searchParams.delete( 'shipbg_bulk_print' );
		window.history.replaceState( {}, '', url.toString() );
	}

	$( function () {
		const createIds = getUrlParam( 'shipbg_bulk_create' );
		if ( createIds ) {
			bulkCreate( createIds );
		}

		const cancelIds = getUrlParam( 'shipbg_bulk_cancel' );
		if ( cancelIds ) {
			bulkCancel( cancelIds );
		}

		const printIds = getUrlParam( 'shipbg_bulk_print' );
		if ( printIds ) {
			bulkPrint( printIds );
		}

		$( '#shipbg-request-pickup' ).on( 'click', function () {
			if ( ! window.confirm( shipbgBulkActions.i18n.pickupConfirm ) ) {
				return;
			}

			const $btn = $( this );
			$btn.prop( 'disabled', true );
			showProgress( shipbgBulkActions.i18n.creating.replace( 'shipments', 'pickup' ) );

			$.ajax( {
				url: shipbgBulkActions.restUrl + 'courier-pickup',
				method: 'POST',
				beforeSend: function ( xhr ) {
					xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulkActions.nonce );
				},
				contentType: 'application/json',
			} )
				.done( function () {
					hideProgress();
					alert( shipbgBulkActions.i18n.pickupRequested );
					$btn.prop( 'disabled', false );
				} )
				.fail( function () {
					hideProgress();
					alert( shipbgBulkActions.i18n.pickupFailed );
					$btn.prop( 'disabled', false );
				} );
		} );
	} );

	// API\Client escapes a message when it builds the exception, so a reason
	// can arrive already HTML-encoded while a WP_Error one arrives raw. The
	// modal template escapes on output, so an encoded reason would be escaped
	// twice and the merchant would read `&quot;econt&quot;`. Decoding through a
	// detached textarea normalises both shapes to plain text; it parses
	// character data only, so nothing in the string can execute.
	function decodeEntities( text ) {
		const holder = document.createElement( 'textarea' );
		holder.innerHTML = text;

		return holder.value;
	}

	// The endpoint answers in two shapes: the service result
	// ({ success: false, error }) and WP_Error ({ code, message }). Both are
	// this plugin's own, so both are read directly. A response with neither
	// still surfaces its HTTP status rather than an invented explanation.
	function rowFailureReason( xhr ) {
		const body = xhr && xhr.responseJSON ? xhr.responseJSON : null;

		if ( body ) {
			if ( typeof body.error === 'string' && body.error ) {
				return decodeEntities( body.error );
			}
			if ( typeof body.message === 'string' && body.message ) {
				return decodeEntities( body.message );
			}
		}

		return shipbgBulkActions.i18n.error + ' (HTTP ' + ( xhr ? xhr.status : 0 ) + ')';
	}

	// The same modal reports a refused create and a refused cancel. Saying
	// "was not created" after a failed cancel would be false — the shipment is
	// still there — so the title and hint follow the action.
	function showRowFailure( action, orderId, orderUrl, reason ) {
		if ( ! $( document.body ).WCBackboneModal ) {
			window.alert( reason );
			return;
		}

		const cancelling = 'cancel' === action;

		$( document.body ).WCBackboneModal( {
			template: 'shipbg-row-error-modal',
			variable: {
				title: cancelling
					? shipbgBulkActions.i18n.rowCancelFailedTitle
					: shipbgBulkActions.i18n.rowFailedTitle,
				order_label: shipbgBulkActions.i18n.rowFailedOrder.replace( '%d', orderId ),
				reason: reason,
				hint: cancelling
					? shipbgBulkActions.i18n.rowCancelFailedHint
					: shipbgBulkActions.i18n.rowFailedHint,
				order_url: orderUrl,
				open_label: shipbgBulkActions.i18n.rowFailedOpen.replace( '%d', orderId ),
			},
		} );
	}

	function rowRequest( path ) {
		return $.ajax( {
			url: shipbgBulkActions.restUrl + path,
			method: 'POST',
			beforeSend: function ( xhr ) {
				xhr.setRequestHeader( 'X-WP-Nonce', shipbgBulkActions.nonce );
			},
			contentType: 'application/json',
			// Names the surface so the shipment records where it came from
			// instead of claiming the metabox created it.
			data: JSON.stringify( { source: 'order_list' } ),
		} );
	}

	$( function () {
		// Delegated so it survives the list table redrawing itself.
		$( document ).on( 'click', '.shipbg-row-action', function ( event ) {
			event.preventDefault();

			const $btn = $( this );

			// Disabling before anything async runs is what stops a second
			// click: Idempotency-Key is minted per call, so two clicks would
			// be two distinct attempts and two real waybills.
			if ( $btn.prop( 'disabled' ) ) {
				return;
			}

			const action   = $btn.data( 'shipbg-action' );
			const orderId  = parseInt( $btn.data( 'order-id' ), 10 );
			const orderUrl = $btn.data( 'order-url' ) || '';

			if ( ! orderId ) {
				return;
			}

			if ( 'cancel' === action && ! window.confirm( shipbgBulkActions.i18n.rowCancelConfirm ) ) {
				return;
			}

			$btn.prop( 'disabled', true );

			const path = 'cancel' === action
				? 'orders/' + orderId + '/shipments/cancel'
				: 'orders/' + orderId + '/shipments';

			rowRequest( path )
				.done( function () {
					// The column is rendered server-side; reloading is how the
					// existing bulk actions refresh it too.
					window.location.reload();
				} )
				.fail( function ( xhr ) {
					$btn.prop( 'disabled', false );
					showRowFailure( action, orderId, orderUrl, rowFailureReason( xhr ) );
				} );
		} );
	} );
}( jQuery ) );
