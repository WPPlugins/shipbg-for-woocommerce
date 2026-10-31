/**
 * Reads a ShipBG shipping rate from the Store API cart.
 *
 * Plain module without WordPress imports so tests/js can load it directly.
 */

export const rateMeta = ( rate, key ) =>
	( rate?.meta_data || [] ).find( ( entry ) => entry?.key === key )?.value;

export const stripRateInstance = ( rateId ) =>
	String( rateId || '' ).replace( /:\d+$/, '' );

export const normalizeDeliveryType = ( value ) =>
	[ 'pickup', 'pickup_point', 'office', 'locker', 'postbox' ].includes(
		String( value || '' )
	)
		? 'pickup_point'
		: 'address';

// Rate ids ShipBGShippingMethod emits:
// - binary emitter: `shipbg_to_address` / `shipbg_pickup_point`, no carrier in
//   the id (standard checkout; Block Checkout on WooCommerce before 9.0);
// - build_granular_rate_id(): `shipbg_<carrier>_<delivery_type>`, optionally
//   followed by a `_<12 hex>` option/service token (always from contract
//   2026-10-28 on). Carrier slugs hold no `_`.
const LEGACY_RATE_TYPES = new Map( [
	[ 'shipbg_to_address', 'address' ],
	[ 'shipbg_pickup_point', 'pickup_point' ],
] );
const GRANULAR_RATE_ID = /^shipbg_([^_]+)_(.+?)(?:_[0-9a-f]{12})?$/;

const identityFromId = ( base ) => {
	if ( LEGACY_RATE_TYPES.has( base ) ) {
		return { carrier: '', delivery_type: LEGACY_RATE_TYPES.get( base ) };
	}

	const match = base.match( GRANULAR_RATE_ID );

	return {
		carrier: match?.[ 1 ] || '',
		delivery_type: match?.[ 2 ] || '',
	};
};

/**
 * Carrier and delivery type of a ShipBG rate: its `_shipbg_*` meta when the
 * Store API sends it (WooCommerce 11+ drops `_` meta), otherwise read from the id.
 *
 * @param {Object} rate Store API shipping rate.
 * @return {{carrier: string, delivery_type: string}} Empty strings when unknown.
 */
export const rateIdentity = ( rate ) => {
	const fromId = identityFromId( stripRateInstance( rate?.rate_id ) );

	return {
		carrier: String(
			rateMeta( rate, '_shipbg_carrier' ) || fromId.carrier
		),
		delivery_type: String(
			rateMeta( rate, '_shipbg_delivery_type' ) || fromId.delivery_type
		),
	};
};

/**
 * Whether the rate delivers to a pickup point or to the address.
 *
 * @param {Object} rate Store API shipping rate.
 * @return {string} `pickup_point`, `address`, or '' for a rate that is not ShipBG's or names no type.
 */
export const deliveryTypeOfRate = ( rate ) => {
	if ( ! stripRateInstance( rate?.rate_id ).startsWith( 'shipbg_' ) ) {
		return '';
	}

	const type = rateIdentity( rate ).delivery_type;

	return type ? normalizeDeliveryType( type ) : '';
};

export const carrierOfRate = ( rate ) => rateIdentity( rate ).carrier;
