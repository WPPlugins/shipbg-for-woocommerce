/**
 * Shipment ids read from an admin URL.
 *
 * The orders list receives the shipments of a bulk action through its own
 * address (`shipbg_bulk_print`, `shipbg_bulk_cancel`). Anyone can craft that
 * address, so only values shaped like a backend shipment id (a lowercase UUID)
 * are kept; anything else is dropped, never repaired.
 */
( function ( root, factory ) {
	'use strict';
	const api = factory();
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	if ( root ) {
		root.ShipBGShipmentIds = root.ShipBGShipmentIds || api;
	}
}( typeof window !== 'undefined' ? window : null, function () {
	'use strict';

	const SHIPMENT_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

	/**
	 * The shipment ids in a comma-separated list, in order.
	 *
	 * @param {string} value Comma-separated list from the URL.
	 * @return {string[]} Only the values that are shipment ids.
	 */
	function parse( value ) {
		return String( value ).split( ',' ).filter( function ( id ) {
			return SHIPMENT_ID.test( id );
		} );
	}

	return { parse };
} ) );
