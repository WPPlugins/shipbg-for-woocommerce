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
}( jQuery ) );
