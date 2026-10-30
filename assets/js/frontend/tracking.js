/* eslint-disable camelcase, no-alert */
jQuery( function ( $ ) {
	function emit( name, detail ) {
		document.dispatchEvent(
			new window.CustomEvent( 'shipbg:' + name, {
				detail: Object.freeze( detail ),
			} )
		);
	}

	$( document ).on( 'click', '.shipbg-refresh-button', function ( e ) {
		e.preventDefault();

		const $btn = $( this );
		if ( $btn.hasClass( 'loading' ) ) {
			return;
		}

		const orderId = $btn.data( 'order-id' );

		$btn.addClass( 'loading' );
		$btn.text( shipbg_tracking_params.loading_text );

		window.ShipBGRestClient
			.post( 'tracking/refresh', {
				order_id: orderId,
				order_key: $btn.data( 'order-key' ),
			} )
			.then( function ( response ) {
				if ( response.success ) {
					const $timeline = $( '<div>' )
						.html( response.data.html )
						.children();
					$( '.shipbg-tracking-timeline' ).replaceWith( $timeline );
					emit( 'tracking-refreshed', {
						order_id: orderId,
						count: $timeline.find( '.shipbg-timeline-content' )
							.length,
					} );
				} else {
					emit( 'tracking-refresh-failed', { order_id: orderId } );
					window.alert(
						response.data.message || 'Error refreshing tracking.'
					);
					$btn.removeClass( 'loading' );
					$btn.text( $btn.data( 'original-text' ) );
				}
			} )
			.catch( function ( response ) {
				emit( 'tracking-refresh-failed', { order_id: orderId } );
				window.alert(
					response.message || 'Error refreshing tracking.'
				);
				$btn.removeClass( 'loading' );
				$btn.text( $btn.data( 'original-text' ) );
			} );
	} );
} );
