/* eslint-disable camelcase, no-alert */
jQuery( function ( $ ) {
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
					$( '.shipbg-tracking-timeline' ).replaceWith(
						response.data.html
					);
				} else {
					window.alert(
						response.data.message || 'Error refreshing tracking.'
					);
					$btn.removeClass( 'loading' );
					$btn.text( $btn.data( 'original-text' ) );
				}
			} )
			.catch( function ( response ) {
				window.alert(
					response.message || 'Error refreshing tracking.'
				);
				$btn.removeClass( 'loading' );
				$btn.text( $btn.data( 'original-text' ) );
			} );
	} );
} );
