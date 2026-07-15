/**
 * ShipBG checkout experience settings.
 *
 * Keeps Classic-only controls out of the way when Enhanced checkout is active.
 *
 * @package ShipBG\WooCommerce
 * @param {Object} $ jQuery instance.
 */

( function ( $ ) {
	'use strict';

	function syncClassicOnlyFields() {
		const isClassic = $( '#shipbg_checkout_mode' ).val() !== 'optimized';
		$( '#shipbg_address_delivery_label, #shipbg_pickup_point_label' )
			.closest( 'tr' )
			.toggle( isClassic );
	}

	$( function () {
		$( '#shipbg_checkout_mode' ).on( 'change', syncClassicOnlyFields );
		syncClassicOnlyFields();
	} );
} )( window.jQuery );
