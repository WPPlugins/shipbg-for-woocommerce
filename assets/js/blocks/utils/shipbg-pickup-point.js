/**
 * Decides whether a selected pickup point still applies to the current order.
 *
 * Plain module without WordPress imports so tests/js can load it directly.
 */
import { pickupRateKeys } from './shipbg-rate.js';

/**
 * Why the selected point no longer applies, or '' when it still does.
 *
 * A point is dropped only for a fact the shop can show: the order now ships to
 * another country, the carrier no longer offers the point's rate, or the quote
 * for the rate was made to another point. A city or street change alone keeps
 * it: a customer may pick a point in another city.
 *
 * @param {Object} args
 * @param {Object} args.point        Selected point ({ carrier, type, carrier_point_id, id }).
 * @param {string} args.pointCountry Country the order shipped to when the point was selected.
 * @param {string} args.country      Country the order ships to now.
 * @param {boolean} args.ratesLoaded Whether the server has calculated shipping for the address; before that the rate checks are skipped. A calculated quote with no ShipBG rate is `rate_unavailable`.
 * @param {Object} args.cartData     Store API cart (current rates).
 * @param {Object} args.pickupRates  `extensions.shipbg.pickup_rates`: point each rate was quoted to.
 * @return {string} `country_changed`, `rate_unavailable`, `point_not_quoted`, or ''.
 */
export const pickupPointClearReason = ( {
	point,
	pointCountry,
	country,
	ratesLoaded,
	cartData,
	pickupRates,
} ) => {
	if ( pointCountry && country && pointCountry !== country ) {
		return 'country_changed';
	}

	if ( ! ratesLoaded ) {
		return '';
	}

	const keys = pickupRateKeys(
		cartData,
		String( point?.carrier || '' ),
		String( point?.type || '' )
	);
	if ( 0 === keys.length ) {
		return 'rate_unavailable';
	}

	// Every package the point applies to must have quoted it: another
	// package quoting the saved office does not make up for one that did not.
	const pointId = String( point?.carrier_point_id || point?.id || '' );
	const mismatch = keys.some( ( key ) => {
		const quoted = String( pickupRates?.[ key ]?.carrier_point_id ?? '' );
		return pointId && quoted && quoted !== pointId;
	} );
	if ( mismatch ) {
		return 'point_not_quoted';
	}

	return '';
};

/**
 * The shipping destination the server calculated the rates for, as one key
 * (country, city, postcode, address_1). Empty before shipping is calculated.
 *
 * @param {Object} cartData Store API cart.
 * @return {string} Destination key.
 */
export const destinationKey = ( cartData ) => {
	const destination = ( cartData?.shippingRates || [] )[ 0 ]?.destination;
	if ( ! destination ) {
		return '';
	}

	return [
		destination.country,
		destination.city,
		destination.postcode,
		destination.address_1,
	]
		.map( ( value ) => String( value ?? '' ).trim().toLowerCase() )
		.join( '|' );
};
