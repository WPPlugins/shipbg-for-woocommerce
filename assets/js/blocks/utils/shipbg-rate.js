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
//   the id (standard checkout only);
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

// JS counterpart of ShipBGMethodId: ShipBG Blocks rates are `shipbg_<carrier>_<type>`.
export const isShipbgRateId = ( rateId ) =>
	String( rateId || '' ).startsWith( 'shipbg_' );

const packageRates = ( pkg ) => pkg?.shipping_rates || [];

// A pickup point belongs to the rate of its own carrier AND pickup type
// (office, locker): a carrier has one rate per type. An empty type matches
// any type of the carrier.
const carrierRates = ( pkg, carrier, type = '' ) =>
	packageRates( pkg ).filter( ( r ) => {
		if ( ! isShipbgRateId( r?.rate_id ) ) {
			return false;
		}
		const identity = rateIdentity( r );

		return (
			identity.carrier === carrier &&
			( ! type || identity.delivery_type === type )
		);
	} );

// The carrier's rate of the type on a package: its selected rate keeps its
// service (from contract 2026-10-28 on a carrier has one rate per service),
// otherwise the first one in backend order.
const carrierTarget = ( pkg, carrier, type = '' ) => {
	const rates = carrierRates( pkg, carrier, type );
	if ( 0 === rates.length ) {
		return null;
	}
	const rate = rates.find( ( r ) => r?.selected ) || rates[ 0 ];

	return { packageId: pkg.package_id, rateId: rate.rate_id };
};

// The packages where the customer has chosen a ShipBG rate.
const shipbgChosenPackages = ( cartData ) =>
	( cartData?.shippingRates || [] ).filter( ( pkg ) =>
		packageRates( pkg ).some(
			( r ) => r?.selected && isShipbgRateId( r?.rate_id )
		)
	);

/**
 * The rate that brings the saved pickup point's carrier back on its package.
 *
 * The package is the one where the customer has chosen a ShipBG rate; another
 * method chosen on any package is kept. With a ShipBG rate chosen on more than
 * one package the pickup point belongs to none of them in particular, so
 * nothing is re-selected.
 *
 * @param {Object} cartData Store API cart.
 * @param {string} carrier  Carrier of the saved pickup point.
 * @param {string} type     Pickup type of the saved point (`office`, `locker`); empty matches any type.
 * @return {{packageId: number, rateId: string}|null} Null when nothing is to be re-selected.
 */
export const pickupRateToReselect = ( cartData, carrier, type = '' ) => {
	// Legacy `shipbg_to_address` / `shipbg_pickup_point` name no carrier;
	// a point without one must not match them.
	if ( ! carrier ) {
		return null;
	}
	const chosen = shipbgChosenPackages( cartData );

	return 1 === chosen.length
		? carrierTarget( chosen[ 0 ], carrier, type )
		: null;
};

/**
 * The carrier's rate and its package for an office the customer picked, so
 * the matching radio is selected there and the total updates.
 *
 * The package is the one where the customer has chosen a ShipBG rate. Before
 * any ShipBG rate is chosen it is the only package that offers the carrier;
 * with several such packages, or a ShipBG rate chosen on several, no package
 * is guessed.
 *
 * @param {Object} cartData Store API cart.
 * @param {string} carrier  Carrier of the pickup point.
 * @param {string} type     Pickup type of the point (`office`, `locker`); empty matches any type.
 * @return {{packageId: number, rateId: string}|null} Null when no single package applies.
 */
export const carrierRateIn = ( cartData, carrier, type = '' ) => {
	if ( ! carrier ) {
		return null;
	}
	const chosen = shipbgChosenPackages( cartData );
	if ( chosen.length > 0 ) {
		return 1 === chosen.length
			? carrierTarget( chosen[ 0 ], carrier, type )
			: null;
	}
	const offering = ( cartData?.shippingRates || [] ).filter(
		( pkg ) => carrierRates( pkg, carrier, type ).length > 0
	);

	return 1 === offering.length
		? carrierTarget( offering[ 0 ], carrier, type )
		: null;
};

/**
 * The rate to select for a point the customer has just picked in the finder.
 *
 * Only while that pick is pending: once the matching rate is selected (or the
 * customer clicks a rate radio themselves) the pick no longer overrides the
 * rate, so a later native choice of another office/locker rate stays.
 *
 * @param {Object}  cartData Store API cart.
 * @param {Object}  point    Picked point ({ carrier, type }).
 * @param {boolean} pending  Whether the pick is still waiting for its rate.
 * @return {{packageId: number, rateId: string}|null} Null when nothing is to be selected.
 */
export const pickerReselectTarget = ( cartData, point, pending ) => {
	const carrier = String( point?.carrier || '' );
	const type = String( point?.type || '' );
	if ( ! pending || ! carrier ) {
		return null;
	}
	const selected = shipbgChosenPackages( cartData )
		.flatMap( packageRates )
		.find( ( r ) => r?.selected && isShipbgRateId( r?.rate_id ) );
	if ( selected ) {
		const identity = rateIdentity( selected );
		if (
			identity.carrier === carrier &&
			( ! type || identity.delivery_type === type )
		) {
			return null;
		}
	}

	return pickupRateToReselect( cartData, carrier, type );
};

/**
 * Keys (`<package id>:<rate id>`, the way `extensions.shipbg.pickup_rates` names
 * a rate) of the rate a pickup point applies to on every package that offers
 * its carrier and type: the package's selected rate of that carrier and type,
 * else its first.
 *
 * @param {Object} cartData Store API cart.
 * @param {string} carrier  Carrier slug.
 * @param {string} type     Pickup type (`office`, `locker`); empty matches any type.
 * @return {string[]} Empty when no package offers that carrier and type.
 */
export const pickupRateKeys = ( cartData, carrier, type = '' ) =>
	carrier
		? ( cartData?.shippingRates || [] )
				.map( ( pkg ) => carrierTarget( pkg, carrier, type ) )
				.filter( Boolean )
				.map( ( target ) => `${ target.packageId }:${ target.rateId }` )
		: [];
