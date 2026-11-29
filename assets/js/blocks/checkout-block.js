import { ExperimentalOrderShippingPackages } from '@woocommerce/blocks-checkout';
import { RadioControl, Spinner } from '@woocommerce/blocks-components';
import shipbgCartUpdate from './utils/shipbg-cart-update';
import {
	RESERVED_HEIGHT_PROPERTY,
	trackReservedHeight,
} from './utils/shipbg-reserved-height';
import {
	carrierOfRate,
	carrierRateIn,
	deliveryTypeOfRate,
	isShipbgRateId,
	normalizeDeliveryType,
	pickerReselectTarget,
	rateIdentity,
	stripRateInstance,
} from './utils/shipbg-rate';
import { loadMapAssets } from './utils/shipbg-map-assets';
import { createRequestCache } from './utils/shipbg-request-cache';
import { carrierSlots, groupMarkers, pillWidth } from './utils/shipbg-marker-groups';
import { destinationKey, pickupPointClearReason } from './utils/shipbg-pickup-point';
import PickupSearch from './components/pickup-search';
import { pickupSearchUrl } from './utils/shipbg-pickup-search';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select as dataSelect, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import '../utils/extensibility';

const extend = window.ShipBGExtend;
const SURFACE = 'blocks';

const emit = ( name, detail ) =>
	extend.emit( name, { surface: SURFACE, ...detail } );

const defaultLabels = () => ( {
	to_address: __( 'To address', 'shipbg-for-woocommerce' ),
	to_pickup_point: __( 'To pickup point', 'shipbg-for-woocommerce' ),
	loading_rates: __( 'Loading rates…', 'shipbg-for-woocommerce' ),
	fallback_office_label: __( 'Preferred pickup office', 'shipbg-for-woocommerce' ),
	fallback_office_placeholder: __( 'e.g. Sofia, Econt Express office ul. Ivan Vazov 5', 'shipbg-for-woocommerce' ),
	fallback_office_status: __( 'Our system is temporarily offline. Type the carrier office where you want to collect your parcel.', 'shipbg-for-woocommerce' ),
	search_placeholder: __( 'Search by city or office name…', 'shipbg-for-woocommerce' ),
	search_label: __( 'Pickup point search', 'shipbg-for-woocommerce' ),
	search_hint: __( 'Enter at least 2 characters.', 'shipbg-for-woocommerce' ),
	search_local: __( 'In %s', 'shipbg-for-woocommerce' ),
	search_elsewhere: __( 'Other towns and cities', 'shipbg-for-woocommerce' ),
	search_no_local: __( 'No pickup points found in %s. See matches in other towns and cities.', 'shipbg-for-woocommerce' ),
	search_empty: __( 'No pickup points found. Check the spelling or search by office name.', 'shipbg-for-woocommerce' ),
	search_retry: __( 'Retry search', 'shipbg-for-woocommerce' ),
	search_close: __( 'Close search', 'shipbg-for-woocommerce' ),
	search_count: __( 'Pickup points found: %d. Use the Up and Down arrow keys to browse and Enter to choose.', 'shipbg-for-woocommerce' ),
	search_selected: __( 'Selected pickup point: %s.', 'shipbg-for-woocommerce' ),
	browse_map: __( 'Choose on the map', 'shipbg-for-woocommerce' ),
	searching: __( 'Searching…', 'shipbg-for-woocommerce' ),
	no_results: __( 'No pickup points found.', 'shipbg-for-woocommerce' ),
	error: __( 'Could not load pickup points. Please try again.', 'shipbg-for-woocommerce' ),
	select_point: __( 'Select a delivery point', 'shipbg-for-woocommerce' ),
	close: __( 'Close', 'shipbg-for-woocommerce' ),
	search_or_address: __( 'City, postcode or address…', 'shipbg-for-woocommerce' ),
	search: __( 'Search', 'shipbg-for-woocommerce' ),
	list: __( 'List', 'shipbg-for-woocommerce' ),
	map: __( 'Map', 'shipbg-for-woocommerce' ),
	no_options: __( 'No pickup points found. Search another city or address.', 'shipbg-for-woocommerce' ),
	selected: __( 'Selected', 'shipbg-for-woocommerce' ),
	select: __( 'Choose', 'shipbg-for-woocommerce' ),
	my_location: __( 'Locate me', 'shipbg-for-woocommerce' ),
	select_this_point: __( 'Select this pickup point', 'shipbg-for-woocommerce' ),
	nearby_point: _n( '%s pickup point nearby', '%s pickup points nearby', 1, 'shipbg-for-woocommerce' ),
	nearby_points: _n( '%s pickup point nearby', '%s pickup points nearby', 2, 'shipbg-for-woocommerce' ),
	locker: __( 'Locker', 'shipbg-for-woocommerce' ),
	office: __( 'Office', 'shipbg-for-woocommerce' ),
	km: __( 'km', 'shipbg-for-woocommerce' ),
	finding_points: __( 'Finding pickup points…', 'shipbg-for-woocommerce' ),
	pickup_point_cleared: __( 'Your pickup point is not available for the new address. Please choose another.', 'shipbg-for-woocommerce' ),
	load_error: __( 'We couldn\'t load the pickup points. Please try again.', 'shipbg-for-woocommerce' ),
	locate_error: __( 'We couldn\'t find your location. Search for a city or address.', 'shipbg-for-woocommerce' ),
} );

let labelCache = null;

// Singular and plural are separate labels so both stay overridable through the
// labels hook; unless one is overridden, the real count picks the plural form.
const nearbyText = ( count ) => {
	const defaults = defaultLabels();
	const overridden =
		t( 'nearby_point' ) !== defaults.nearby_point ||
		t( 'nearby_points' ) !== defaults.nearby_points;
	const template = overridden
		? t( 1 === count ? 'nearby_point' : 'nearby_points' )
		: _n( '%s pickup point nearby', '%s pickup points nearby', count, 'shipbg-for-woocommerce' );
	return sprintf( template, count );
};
const t = ( key ) => {
	if ( ! labelCache ) {
		const overrides = shipbgSettings.label_overrides || {};
		const defaults = defaultLabels();
		Object.keys( overrides ).forEach( ( name ) => {
			if ( name in defaults && typeof overrides[ name ] === 'string' ) {
				defaults[ name ] = overrides[ name ];
			}
		} );
		labelCache = extend.labels( defaults );
	}
	return labelCache[ key ];
};

// ---------------------------------------------------------------------------
// Settings helpers
// ---------------------------------------------------------------------------

const getSetting = ( key, fallback = {} ) => {
	if ( typeof window?.wc?.wcSettings?.getSetting === 'function' ) {
		return window.wc.wcSettings.getSetting( key, fallback );
	}
	return fallback;
};

const shipbgSettings = getSetting( 'shipbg_data', {} );

const restBase = () => String( shipbgSettings?.rest_url || '' ).replace( /\/?$/, '/' );

// Carrier slug → display name from CarrierService (e.g. "Econt Express"); an
// unknown slug is shown as it is.
const carrierLabel = ( c ) => ( shipbgSettings?.carrier_names || {} )[ c ] || c || '';

// Leaflet renders a string popup or tooltip as HTML; catalog and geocoder text
// goes in as a text node.
const leafletText = ( text ) => document.createTextNode( String( text ) );

// Carrier slug → icon URL, exposed by ShipBGBlocksIntegration (same source the
// classic checkout uses), so the block map modal renders the same logos.
const carrierIcon = ( c ) => {
	const icons = shipbgSettings?.carrier_icons || {};
	return icons[ c ] || '';
};

// Native WC rate labels are plain text, so the carrier logo can't live in the
// label string. Instead prepend it via CSS ::before on each rate row, keyed off
// the rate id (`shipbg_<carrier>_<type>` → the option's `for` attribute). Only
// carriers with a real icon get a rule, so unknown carriers show no blank box.
const carrierIconCss = () => {
	const icons = shipbgSettings?.carrier_icons || {};
	return Object.keys( icons )
		.filter( ( c ) => icons[ c ] )
		.map(
			( c ) =>
				`.wc-block-components-shipping-rates-control .wc-block-components-radio-control__option[for*="shipbg_${ c }_"] .wc-block-components-radio-control__label::before{` +
				'content:"";display:inline-block;width:18px;height:18px;margin-right:8px;' +
				`vertical-align:middle;background:url("${ icons[ c ] }") center/contain no-repeat;}`
		)
		.join( '' );
};

// ---------------------------------------------------------------------------
// Normalise a raw pickup-point object from the REST response
// ---------------------------------------------------------------------------

const KNOWN_POINT_FIELDS = [
	'id',
	'carrier_point_id',
	'name',
	'address',
	'city',
	'type',
	'carrier',
	'lat',
	'lng',
	'in_bias_city',
	'strong_match',
];

const normalizePoint = ( item ) => {
	const city = String( item?.city ?? '' );
	const address = String( item?.address ?? '' );
	const fullAddress = ( city ? city + ', ' : '' ) + address;
	const lat = item?.lat ?? null;
	const lng = item?.lng ?? null;
	const extra = {};
	Object.keys( item || {} ).forEach( ( key ) => {
		if ( ! KNOWN_POINT_FIELDS.includes( key ) ) {
			extra[ key ] = item[ key ];
		}
	} );
	return {
		id: String( item?.id ?? '' ),
		carrier_point_id: String( item?.carrier_point_id ?? '' ),
		name: String( item?.name ?? '' ),
		address: fullAddress.trim().replace( /^,\s*/, '' ),
		street: address,
		city,
		type: String( item?.type ?? '' ),
		carrier: String( item?.carrier ?? '' ),
		lat: lat === null ? null : Number( lat ),
		lng: lng === null ? null : Number( lng ),
		in_bias_city: typeof item?.in_bias_city === 'boolean' ? item.in_bias_city : null,
		strong_match: typeof item?.strong_match === 'boolean' ? item.strong_match : null,
		extra,
	};
};

const pointSnapshot = ( point ) =>
	extend.pickupPointSnapshot( {
		id: point.carrier_point_id || point.id,
		name: point.name,
		address: point.street ?? point.address,
		city: point.city,
		type: point.type,
	} );

const pointDetailsText = ( point, view ) =>
	extend.rowsText(
		extend.pickupPointDetails(
			[ { label: '', value: point.address } ],
			{ ...pointSnapshot( point ), extra: point.extra },
			{ surface: SURFACE, view }
		),
		' · '
	);

const displayPoints = ( points, view ) =>
	extend.pickupPoints( points, { surface: SURFACE, view } );

const rateSnapshot = ( rate ) => {
	const amount = Number( rate?.price );
	return extend.optionSnapshot( {
		id: String( rate?.rate_id || '' ),
		...rateIdentity( rate ),
		label: rate?.name,
		amount: Number.isFinite( amount ) ? amount : null,
		currency: rate?.currency_code,
	} );
};

const shipbgRatesFrom = ( cartData ) =>
	( cartData?.shippingRates || [] )
		.flatMap( ( pkg ) => pkg?.shipping_rates || [] )
		.filter( ( rate ) => isShipbgRateId( rate?.rate_id ) );

const normalizeAddressFeature = ( feature, index ) => {
	const coords = feature?.geometry?.coordinates || [];
	const lng = coords[ 0 ];
	const lat = coords[ 1 ];

	if ( typeof lat !== 'number' || typeof lng !== 'number' ) {
		return null;
	}

	const props = feature?.properties || {};
	const street = [ props.street, props.housenumber ]
		.filter( Boolean )
		.join( ' ' )
		.trim();
	const city = props.city || props.town || props.village || props.county || '';
	const name = String( street || props.name || city || '' ).trim();

	if ( '' === name ) {
		return null;
	}

	const detail = [ props.postcode || '', city, props.country || '' ]
		.filter( Boolean )
		.join( ' · ' );

	return {
		id: `address:${ lat }:${ lng }:${ index }`,
		kind: 'address',
		name,
		address: detail,
		carrier: '',
		lat,
		lng,
	};
};

const resolvePoints = ( response ) =>
	Array.isArray( response?.data?.items ) ? response.data.items : [];

const selectedShipbgRateDeliveryType = ( cartData ) => {
	const packages = cartData?.shippingRates || [];
	for ( const pkg of packages ) {
		const rates = pkg?.shipping_rates || [];
		const selected = rates.find(
			( rate ) => rate?.selected && isShipbgRateId( rate?.rate_id )
		);
		const type = selected ? deliveryTypeOfRate( selected ) : '';
		if ( type ) {
			return type;
		}
	}

	return '';
};

// Carrier and pickup type of the selected ShipBG rate, joined as `carrier|type`.
const selectedShipbgRateCarrier = ( cartData ) => {
	const packages = cartData?.shippingRates || [];
	for ( const pkg of packages ) {
		const rates = pkg?.shipping_rates || [];
		const selected = rates.find(
			( rate ) => rate?.selected && isShipbgRateId( rate?.rate_id )
		);
		const carrier = selected ? carrierOfRate( selected ) : '';
		if ( carrier ) {
			return carrier + '|' + rateIdentity( selected ).delivery_type;
		}
	}

	return '';
};

/**
 * The carrier's reason when the selected ShipBG rate was refused for the
 * current address (server-owned: `extensions.shipbg.unavailable_rates`).
 *
 * @param {Object} cartData         Cart store data.
 * @param {Object} unavailableRates `rate_id => notice` map from the extension payload.
 * @return {string} Empty when the selected rate is orderable.
 */
const selectedRateUnavailableNotice = ( cartData, unavailableRates ) => {
	const map =
		unavailableRates && typeof unavailableRates === 'object'
			? unavailableRates
			: {};
	const packages = cartData?.shippingRates || [];
	for ( const pkg of packages ) {
		const rates = pkg?.shipping_rates || [];
		const selected = rates.find( ( rate ) => rate?.selected );
		const notice = map[ stripRateInstance( selected?.rate_id ) ];
		if ( typeof notice === 'string' && notice ) {
			return notice;
		}
	}

	return '';
};

const currentCustomerAddress = () => {
	const customer = dataSelect( 'wc/store/cart' )?.getCustomerData?.() || {};
	return customer.shippingAddress || customer.billingAddress || {};
};

// Leaves out pickup points abroad (Speedy's partner lockers) for the country
// the order ships to.
const recipientCountryParam = ( address = currentCustomerAddress() ) => {
	const country = String( address?.country || '' ).trim();

	return country
		? `&recipient_country_code=${ encodeURIComponent( country ) }`
		: '';
};

const geocodeUrl = ( query, address = currentCustomerAddress() ) => {
	const city = String( address?.city || '' ).trim();
	const postcode = String( address?.postcode || '' ).trim();
	const country = String( address?.country || '' ).trim();

	return (
		`${ restBase() }geocode?q=${ encodeURIComponent( query ) }` +
		`&city=${ encodeURIComponent( city ) }` +
		`&postcode=${ encodeURIComponent( postcode ) }` +
		`&country=${ encodeURIComponent( country ) }`
	);
};

const mapRequestCache = createRequestCache();
// An empty pickup-points answer may be a lookup that failed upstream, so it is
// asked again next time instead of being remembered.
const hasAnswer = ( response ) =>
	( response?.data?.features || response?.features || response?.data?.items || [] )
		.length > 0;
// A geocode answer that arrived (apiFetch rejects on any non-2xx status, and an
// aborted request is never stored by the cache) with a features list that is
// empty is remembered too: it only routes the finder to the real city search,
// so reusing it cannot show a wrong point, and the city fallback opens instantly.
const isGeocodeUrl = ( url ) => url.startsWith( `${ restBase() }geocode?` );
const hasGeocodeAnswer = ( response ) =>
	Array.isArray( response?.data?.features ) || Array.isArray( response?.features );
const cachedMapFetch = ( url, signal ) =>
	mapRequestCache.get(
		url,
		( s ) => apiFetch( { url, signal: s } ),
		signal,
		( response ) =>
			hasAnswer( response ) ||
			( isGeocodeUrl( url ) && hasGeocodeAnswer( response ) )
	);

const isAbort = ( err ) => err?.name === 'AbortError';

const nearPointsUrl = ( lat, lng, address = currentCustomerAddress() ) =>
	`${ restBase() }pickup-points?lat=${ lat }&lng=${ lng }&radius_km=20${ recipientCountryParam( address ) }`;

const cityPointsUrl = ( city, address ) =>
	`${ restBase() }pickup-points?query=${ encodeURIComponent( city ) }${ recipientCountryParam( address ) }`;

const geocodeCoords = ( geo ) => {
	const feat = ( geo?.data?.features || geo?.features || [] )[ 0 ];
	const coords = feat?.geometry?.coordinates || [];
	return typeof coords[ 1 ] === 'number' && typeof coords[ 0 ] === 'number'
		? { lat: coords[ 1 ], lng: coords[ 0 ] }
		: null;
};

const finderAddressKey = ( address ) =>
	[ 'country', 'city', 'postcode', 'address_1' ]
		.map( ( field ) => String( address?.[ field ] || '' ).trim() )
		.join( '\u0001' );

const VIEWPORT_MAX_RADIUS_KM = 100;
const VIEWPORT_MIN_RADIUS_KM = 0.5;
const VIEWPORT_DEBOUNCE_MS = 500;
const VIEWPORT_PER_PAGE = 100;

const toMapPoints = ( response, view ) =>
	displayPoints(
		resolvePoints( response )
			.map( normalizePoint )
			.filter( ( p ) => p.id && p.lat !== null && p.lng !== null ),
		view
	);

const mergePoints = ( base, extra ) => {
	if ( ! extra.length ) {
		return base;
	}
	const seen = new Set( base.map( ( p ) => p.id ) );
	return [ ...base, ...extra.filter( ( p ) => ! seen.has( p.id ) ) ];
};

// Moves the code makes (fit, resize) are not the customer's: the flag lives on
// the persistent map state so every later fit is covered, not only the first.
const runSilently = ( state, move ) => {
	state.silent = true;
	try {
		move();
	} finally {
		state.silent = false;
	}
};

const geolocationAvailable = () =>
	typeof navigator !== 'undefined' && Boolean( navigator.geolocation );

const CLEAR_NOTICE_ID = 'shipbg-pickup-point-cleared';
const CLEAR_NOTICE_CONTEXT = 'wc/checkout/shipping-methods';

// With an address the map opens on it, at the zoom that shows the most of its
// nearest points as single badges.
const FIT_NEAREST_POINTS = 8;
const FIT_ZOOM_MIN = 13;
const FIT_ZOOM_MAX = 17;

const isCoord = ( p ) =>
	Boolean( p ) &&
	p.lat !== null &&
	p.lng !== null &&
	Number.isFinite( Number( p.lat ) ) &&
	Number.isFinite( Number( p.lng ) );

const metresBetween = ( a, b ) => {
	const radians = Math.PI / 180;
	const dLat = ( b.lat - a.lat ) * radians;
	const dLng = ( b.lng - a.lng ) * radians;
	const h = Math.sin( dLat / 2 ) ** 2 + Math.cos( a.lat * radians ) * Math.cos( b.lat * radians ) * Math.sin( dLng / 2 ) ** 2;
	return 6371000 * 2 * Math.asin( Math.sqrt( Math.min( 1, h ) ) );
};

// The zoom (within the clamp) at which most of the nearest points are single
// badges inside a view centred on the address; the lowest zoom wins a tie.
const pickFitZoom = ( map, focus, points ) => {
	const size = map.getSize();
	const nearest = points
		.map( ( p ) => ( { id: p.id, metres: metresBetween( focus, p ) } ) )
		.sort( ( a, b ) => a.metres - b.metres )
		.slice( 0, FIT_NEAREST_POINTS )
		.map( ( p ) => p.id );
	let best = { zoom: FIT_ZOOM_MIN, score: -1 };
	for ( let zoom = FIT_ZOOM_MIN; zoom <= FIT_ZOOM_MAX; zoom++ ) {
		const c = map.project( focus, zoom );
		const score = groupMarkers( points, ( p ) => map.project( p, zoom ), carrierIcon ).filter(
			( g ) =>
				g.members.length === 1 &&
				nearest.includes( g.members[ 0 ].id ) &&
				Math.abs( g.x - c.x ) <= size.x / 2 - 20 &&
				Math.abs( g.y - c.y ) <= size.y / 2 - 20
		).length;
		if ( score > best.score ) {
			best = { zoom, score };
		}
	}
	return best.zoom;
};

const fitMapView = ( map, fit ) => {
	if ( fit.focus ) {
		map.setView( fit.focus, fit.zoom, { animate: false } );
		return;
	}
	map.fitBounds( fit.bounds, { ...fit.options, animate: false } );
};

const buildCustomerIcon = ( L ) =>
	L.divIcon( {
		className: 'shipbg-customer-marker',
		html: '<div class="shipbg-pulse-ring"></div><div class="shipbg-pulse-dot"></div>',
		iconSize: [ 24, 24 ],
		iconAnchor: [ 12, 12 ],
	} );

const groupKey = ( members ) =>
	members.length === 1 ? members[ 0 ].id : `g:${ members.map( ( m ) => m.id ).sort().join( '|' ) }`;

const pinIcons = new Map();
const clusterTemplates = new Map();
const clusterLogos = new Map();

const buildClusterIcon = ( L, members ) => {
	const count = String( members.length );
	const carriers = [ ...new Set( members.map( member => member.carrier ) ) ].filter( carrierIcon ).sort();
	const key = JSON.stringify( [ count.length, carriers ] );
	let template = clusterTemplates.get( key );
	if ( ! template ) {
		const shown = carriers.length > 3 ? carriers.slice( 0, 2 ) : carriers;
		const remaining = carriers.length - shown.length;
		const logos = shown.map( carrier => {
			if ( ! clusterLogos.has( carrier ) ) {
				const image = document.createElement( 'img' );
				image.src = carrierIcon( carrier );
				image.alt = '';
				image.decoding = 'async';
				image.width = 16;
				image.height = 16;
				clusterLogos.set( carrier, image.outerHTML );
			}
			return clusterLogos.get( carrier );
		} ).join( '' );
		const extra = remaining > 0 ? `<span class="shipbg-cluster-more">+${ remaining }</span>` : '';
		const slots = carrierSlots( carriers.length );
		const badges = slots ? `<span class="shipbg-cluster-carriers">${ logos }${ extra }</span>` : '';
		template = {
			html: `<span class="shipbg-cluster-pill"><span class="shipbg-cluster-number">{count}</span>${ badges }</span>`,
			width: pillWidth( count, carriers.length ),
		};
		clusterTemplates.set( key, template );
	}
	return L.divIcon( {
		html: template.html.replace( '{count}', count ),
		className: 'shipbg-finder-cluster',
		iconSize: [ template.width, 44 ],
		iconAnchor: [ template.width / 2, 22 ],
	} );
};

const buildPinIcon = ( L, carrier, selected = false ) => {
	const key = `${ carrier }:${ selected }`;
	if ( pinIcons.has( key ) ) {
		return pinIcons.get( key );
	}
	const badge = document.createElement( 'span' );
	const logo = carrierIcon( carrier );
	if ( logo ) {
		const image = document.createElement( 'img' );
		image.src = logo;
		image.alt = '';
		image.decoding = 'async';
		image.width = selected ? 22 : 18;
		image.height = selected ? 22 : 18;
		badge.appendChild( image );
	} else {
		badge.className = 'shipbg-finder-pin-dot';
	}
	const size = selected ? 36 : 30;
	const icon = L.divIcon( {
		className:
			'shipbg-finder-pin' + ( selected ? ' is-selected' : '' ),
		html: badge.outerHTML,
		iconSize: [ size, size ],
		iconAnchor: [ size / 2, size / 2 ],
		popupAnchor: [ 0, -size / 2 ],
	} );
	pinIcons.set( key, icon );
	return icon;
};

let shipbgDeliveryTypeIntent = '';
let shipbgPickupPointIntent = null;
let shipbgMapOpenIntent = Boolean( window.shipbgMapOpenIntent );
let shipbgMapQueryIntent = '';
let shipbgMapViewIntent = 'list';
// What the open map last loaded ({ kind: 'near', lat, lng, label } or
// { kind: 'city', city, address }); a remounted control replays it.
let shipbgMapLoadIntent = null;
// Country the order shipped to when the selected point was chosen.
let shipbgPointCountryIntent = '';
// The point the shopper chose last. A quote is judged only against it: a cart
// response made for an older pick (still in flight when the new one was made)
// never clears the new pick.
let shipbgPointSelectionIntent = '';
// Destination (see destinationKey) the point was chosen or last confirmed
// with: the point is judged again only when the destination differs from it.
let shipbgPointDestinationIntent = '';
let shipbgFinderQueryIntent = '';
let shipbgFinderResultsIntent = [];
let shipbgFinderResultsKey = '';
let lastMapResult = null;
const mapAddressKey = ( address = currentCustomerAddress() ) => finderAddressKey( address );

const rememberMapOpen = ( isOpen ) => {
	shipbgMapOpenIntent = isOpen;
	window.shipbgMapOpenIntent = isOpen;
};

const checkoutMapQuery = () => {
	const address = currentCustomerAddress();
	return [ address?.address_1 || '', address?.city || '' ]
		.map( ( value ) => String( value ).trim() )
		.filter( Boolean )
		.join( ', ' );
};

const checkoutStoreKey = () =>
	window?.wc?.wcBlocksData?.checkoutStore || 'wc/store/checkout';

const disableCheckoutFor = ( promise ) => {
	let checkoutActions = null;

	try {
		checkoutActions = dispatch( checkoutStoreKey() );
	} catch ( e ) {
		return promise;
	}

	if ( typeof checkoutActions?.disableCheckoutFor !== 'function' ) {
		return promise;
	}

	return checkoutActions.disableCheckoutFor( async () => {
		await promise;
	} );
};

// ---------------------------------------------------------------------------
// Layout — Option A. Place our toggle ABOVE the native rate radios and the
// office finder BETWEEN the toggle and the radios; render the two delivery-type
// radios side by side. The native WC rate radios remain the only option list.
// ---------------------------------------------------------------------------

const LAYOUT_CSS =
	'.wc-block-components-shipping-rates-control{display:flex;flex-direction:column;position:relative;}' +
	'.shipbg-toggle{order:-2;margin-bottom:12px;}' +
	'.shipbg-finder{order:-1;margin-bottom:12px;}' +
	'.shipbg-rate-unavailable{order:1;margin-top:12px;}' +
	'.wc-block-components-shipping-rates-control__package{order:0;}' +
	'.shipbg-toggle .wc-block-components-radio-control{display:flex;flex-direction:row;gap:12px;}' +
	'.shipbg-toggle .wc-block-components-radio-control__option{flex:1;margin:0;}' +
	`.wc-block-components-skeleton--checkout-shipping{min-height:var(${ RESERVED_HEIGHT_PROPERTY },0);}`;

// ---------------------------------------------------------------------------
// Main block component
// ---------------------------------------------------------------------------

const ShipBGCheckoutBlock = () => {
	// ── payment method watcher ──────────────────────────────────────────────
	const activePaymentMethod = useSelect( ( select ) => {
		const paymentStore = select( 'wc/store/payment' );
		return paymentStore?.getActivePaymentMethod?.() || '';
	}, [] );

	const prevPaymentMethodRef = useRef( null );

	useEffect( () => {
		if ( ! activePaymentMethod ) {
			return;
		}

		if ( activePaymentMethod === prevPaymentMethodRef.current ) {
			return;
		}

		const isInitialMount = prevPaymentMethodRef.current === null;
		prevPaymentMethodRef.current = activePaymentMethod;

		if ( isInitialMount ) {
			return;
		}

		// Changing the payment method re-quotes shipping server-side (COD
		// surcharge / per-method carrier whitelist), so show the same rates
		// loader the toggle / office-pick use while the round-trip is in flight.
		track( apiFetch( {
			path: '/wc/store/v1/cart/extensions',
			method: 'POST',
			data: {
				namespace: 'shipbg',
				data: { payment_method: activePaymentMethod },
			},
		} ).then( ( cart ) => {
			const { shipping_address, billing_address, ...rest } = cart;
			dispatch( 'wc/store/cart' ).receiveCart( rest );
		} ).catch( () => {} ) );
	}, [ activePaymentMethod ] );

	// ── extension data (server-owned delivery state) ─────────────────────────
	const shipbgExtension = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const cartData = cartStore?.getCartData?.() || {};
		return cartData.extensions?.shipbg || {};
	}, [] );

	const selectedRateDeliveryType = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const cartData = cartStore?.getCartData?.() || {};
		return selectedShipbgRateDeliveryType( cartData );
	}, [] );
	const selectedRateCarrier = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const cartData = cartStore?.getCartData?.() || {};
		return selectedShipbgRateCarrier( cartData );
	}, [] );

	const shipbgRates = useSelect( ( select ) => {
		const cartData = select( 'wc/store/cart' )?.getCartData?.() || {};
		return shipbgRatesFrom( cartData );
	}, [] );
	const selectedShipbgRate =
		shipbgRates.find( ( rate ) => rate?.selected ) || null;

	// The country the shipping rates were calculated for (the server's answer,
	// not the form's): judging a typed country before the server has it would
	// send an update that takes the shopper's unsaved address back.
	const checkoutCountry = useSelect( ( select ) => {
		const cart = select( 'wc/store/cart' )?.getCartData?.() || {};
		const destination = ( cart.shippingRates || [] )[ 0 ]?.destination;
		return String( destination?.country || '' ).trim();
	}, [] );
	const mapDestinationKey = useSelect( ( select ) => {
		const customer = select( 'wc/store/cart' )?.getCustomerData?.() || {};
		return mapAddressKey( customer.shippingAddress || customer.billingAddress || {} );
	}, [] );

	const serverDeliveryType = normalizeDeliveryType( shipbgExtension.delivery_type );
	const savedPoint = shipbgExtension.selected_pickup_point || null;
	const isFallback = Boolean( shipbgExtension.is_fallback );
	const unavailableRates = shipbgExtension.unavailable_rates || {};
	const unavailableNotice = useSelect(
		( select ) => {
			const cartStore = select( 'wc/store/cart' );
			const cartData = cartStore?.getCartData?.() || {};
			return selectedRateUnavailableNotice( cartData, unavailableRates );
		},
		[ unavailableRates ]
	);

	// ── native shipping-rate "busy" flag ────────────────────────────────────
	const rateSelecting = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		return Boolean(
			cartStore?.isShippingRateBeingSelected?.() ||
			cartStore?.isAddressFieldsForShippingRatesUpdating?.() ||
			cartStore?.isCustomerDataUpdating?.() ||
			cartStore?.isCartDataStale?.() ||
			cartStore?.hasResolvingSelectors?.()
		);
	}, [] );

	// ── local state ─────────────────────────────────────────────────────────
	const [ busy, setBusy ] = useState( false );
	const [ intendedDeliveryType, setIntendedDeliveryType ] = useState(
		shipbgDeliveryTypeIntent
	);
	const [ intendedPickupPoint, setIntendedPickupPoint ] = useState(
		shipbgPickupPointIntent
	);
	const intentReapplyCount = useRef( 0 );
	const pickupPointReapplyCount = useRef( 0 );
	const rateCarrierReapplyCount = useRef( 0 );
	const pickerPickPending = useRef( false );
	const deliveryType = intendedDeliveryType || serverDeliveryType;
	const deliveryIntentPending =
		Boolean( intendedDeliveryType ) &&
		serverDeliveryType !== intendedDeliveryType &&
		intentReapplyCount.current < 2;
	const pickupPointIntentPending =
		Boolean( intendedPickupPoint ) &&
		'pickup_point' === deliveryType &&
		savedPoint?.id !== intendedPickupPoint.id &&
		pickupPointReapplyCount.current < 2;
	const updateInFlight = busy || rateSelecting;
	const isUpdating =
		updateInFlight || deliveryIntentPending || pickupPointIntentPending;
	const [ query, setQuery ] = useState( shipbgFinderQueryIntent );
	const [ results, setResults ] = useState( shipbgFinderResultsIntent );
	const [ resultsKey, setResultsKey ] = useState( shipbgFinderResultsKey );
	const searchEndpoint = pickupSearchUrl( restBase(), query, currentCustomerAddress() );
	const searchResults = useMemo( () => resultsKey === searchEndpoint ? results : [], [ resultsKey, searchEndpoint, results ] );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ selectedPoint, setSelectedPoint ] = useState( shipbgPickupPointIntent );
	const [ mapOpen, setMapOpen ] = useState( shipbgMapOpenIntent );
	const cachedResult = lastMapResult?.key === mapAddressKey() ? lastMapResult : null;
	const [ mapPoints, setMapPoints ] = useState( cachedResult?.points || [] );
	const [ mapFocus, setMapFocus ] = useState( cachedResult?.focus || null );
	const [ previewPoint, setPreviewPoint ] = useState( null );
	const [ mapView, setMapView ] = useState( shipbgMapViewIntent );
	const [ mapExtraPoints, setMapExtraPoints ] = useState( [] );
	const [ mapError, setMapError ] = useState( '' );
	const [ geoError, setGeoError ] = useState( '' );
	const [ mapQuery, setMapQuery ] = useState( shipbgMapQueryIntent );
	const [ mapSearchResults, setMapSearchResults ] = useState( [] );
	const [ mapSettled, setMapSettled ] = useState( false );
	const [ mapAssetsReady, setMapAssetsReady ] = useState( false );
	const mapNode = useRef( null );
	const mapState = useRef( null );
	const mapLoadToken = useRef( 0 );
	const mapSearchAbort = useRef( null );
	const mapHandlers = useRef( {} );
	const mapSearchDebounce = useRef( null );
	const geoLocateToken = useRef( 0 );
	const prefetchKey = useRef( '' );
	const viewportAbort = useRef( null );
	const viewportTimer = useRef( null );
	const lastClearKey = useRef( '' );
	const officePickGuard = useRef( { id: '', time: 0 } );
	const announcedOptionsKey = useRef( null );
	const announcedFallbackKey = useRef( '' );
	const confirmedKey = useRef( '' );
	const latestRates = useRef( [] );
	latestRates.current = shipbgRates;
	const shownPoints = useMemo(
		() => mergePoints( mapPoints, mapExtraPoints ),
		[ mapPoints, mapExtraPoints ]
	);
	useEffect( () => {
		if ( previewPoint && mapOpen ) {
			const list = document.querySelector( '.shipbg-finder-modal .shipbg-map-points-list' );
			const item = Array.from( list?.querySelectorAll( '[data-id]' ) || [] ).find( node => node.dataset.id === previewPoint.id );
			if ( list && item ) {
				const itemRect = item.getBoundingClientRect();
				const listRect = list.getBoundingClientRect();
				if ( itemRect.bottom > listRect.bottom ) list.scrollTop += itemRect.bottom - listRect.bottom;
				if ( itemRect.top < listRect.top ) list.scrollTop -= listRect.top - itemRect.top;
			}
		}
	}, [ previewPoint, mapOpen ] );

	useEffect( () => {
		const key = shipbgRates
			.map( ( rate ) => rate.rate_id )
			.sort()
			.join( '|' );
		if ( key === announcedOptionsKey.current ) {
			return;
		}
		const hadOptions = announcedOptionsKey.current;
		announcedOptionsKey.current = key;
		if ( ! shipbgRates.length && ! hadOptions ) {
			return;
		}
		const options = shipbgRates.map( rateSnapshot );
		emit( 'options-loaded', { options, count: options.length } );
		if ( isFallback && options.length && key !== announcedFallbackKey.current ) {
			announcedFallbackKey.current = key;
			emit( 'fallback-shown', {
				option_ids: options.map( ( option ) => option.id ),
			} );
		}
	}, [ shipbgRates, isFallback ] );

	useEffect( () => {
		if ( ! selectedShipbgRate || isUpdating ) {
			return;
		}
		const snapshot = rateSnapshot( selectedShipbgRate );
		const pointId =
			'pickup_point' === deliveryType && savedPoint
				? String( savedPoint.carrier_point_id || savedPoint.id || '' )
				: '';
		const key = snapshot.id + '|' + pointId;
		if ( key === confirmedKey.current ) {
			return;
		}
		confirmedKey.current = key;
		emit( 'selection-confirmed', {
			option_id: snapshot.id,
			carrier: snapshot.carrier,
			delivery_type: snapshot.delivery_type,
			pickup_point_id: pointId || null,
		} );
	}, [ selectedShipbgRate, isUpdating, deliveryType, savedPoint ] );

	useEffect( () => {
		const onRateChange = ( event ) => {
			const target = event.target;
			if (
				target?.type !== 'radio' ||
				! target.closest?.( '.wc-block-components-shipping-rates-control' ) ||
				! isShipbgRateId( target.value )
			) {
				return;
			}
			pickerPickPending.current = false;
			const rate = latestRates.current.find(
				( candidate ) => candidate.rate_id === target.value
			);
			const snapshot = rateSnapshot( rate || { rate_id: target.value } );
			emit( 'option-selected', {
				option_id: snapshot.id,
				carrier: snapshot.carrier,
				delivery_type: snapshot.delivery_type,
			} );
		};
		document.addEventListener( 'change', onRateChange );
		return () => document.removeEventListener( 'change', onRateChange );
	}, [] );

	// Sync selectedPoint from saved extension data on mount / after cart update.
	useEffect( () => {
		if ( savedPoint?.id && savedPoint.id !== selectedPoint?.id ) {
			setSelectedPoint( savedPoint );
		}
	}, [ savedPoint ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Inject the Option A layout CSS once.
	useEffect( () => {
		if ( document.getElementById( 'shipbg-blocks-layout' ) ) {
			return;
		}
		const style = document.createElement( 'style' );
		style.id = 'shipbg-blocks-layout';
		style.textContent = LAYOUT_CSS + carrierIconCss();
		document.head.appendChild( style );
	}, [] );

	// Woo replaces this whole subtree with a skeleton while rates reload; keep
	// the skeleton as tall as the control so the page below does not jump.
	const toggleNode = useRef( null );
	useEffect(
		() =>
			trackReservedHeight(
				toggleNode.current,
				document.documentElement,
				window.ResizeObserver
			),
		[]
	);

	// Loader: extensionCartUpdate has no native "busy" selector, so we track the
	// promise locally and OR it with the native rate-select flag.
	const track = ( promise ) => {
		setBusy( true );
		const tracked = Promise.resolve( promise ).finally( () => setBusy( false ) );

		return disableCheckoutFor( tracked );
	};

	const syncDeliveryType = ( type ) =>
		track(
			shipbgCartUpdate( {
				namespace: 'shipbg',
				data: { delivery_type: type },
			} )
		);

	const rememberPickupPoint = ( point ) => {
		shipbgPickupPointIntent = point;
		pickupPointReapplyCount.current = 0;
		setIntendedPickupPoint( point );
		setSelectedPoint( point );
	};

	const updatePickupPoint = ( point ) => {
		// The point is picked for the rate that is selected with it: that rate
		// id names the carrier, delivery type and service the point belongs to.
		const target = carrierRateFor(
			String( point.carrier || '' ),
			String( point.type || '' )
		);

		return shipbgCartUpdate( {
			namespace: 'shipbg',
			data: {
				delivery_type: 'pickup_point',
				selected_pickup_point: {
					id: String( point.id ),
					carrier_point_id: String( point.carrier_point_id || point.id ),
					name: String( point.name ),
					carrier: String( point.carrier || '' ),
					type: String( point.type || '' ),
					rate_id: target?.rateId,
				},
			},
		} ).then( () => {
			const store = dispatch( 'wc/store/cart' );
			return store?.selectShippingRate && target
				? store.selectShippingRate( target.rateId, target.packageId )
				: undefined;
		} );
	};

	// Points and the customer marker are applied together, so the map moves to
	// the final bounds once instead of once per piece.
	// `centre` is the id of the selected point the load is centred on ('' for
	// the address), so a cached result is only reused for the same centre.
	const applyMapPoints = ( points, focus = null, centre = '' ) => {
		lastMapResult = { key: mapAddressKey(), centre, points, focus };
		setMapFocus( focus );
		setMapPoints( points );
		setMapExtraPoints( [] );
		setMapError( '' );
		setMapSettled( true );
	};

	const failMapLoad = () => {
		setMapError( t( 'load_error' ) );
		setMapSettled( true );
	};

	const changeMapView = ( view ) => {
		shipbgMapViewIntent = view;
		setMapView( view );
	};

	// opts.centre: id of the selected point the map is centred on (no customer
	// marker); opts.first: text matches listed before the points by distance.
	const loadMapPointsNear = ( lat, lng, label = '', opts = {} ) => {
		const token = ( mapLoadToken.current += 1 );
		shipbgMapLoadIntent = { kind: 'near', lat, lng, label, opts };

		return cachedMapFetch( nearPointsUrl( lat, lng ) )
			.then( ( response ) => {
				if ( token !== mapLoadToken.current ) {
					return [];
				}
				const first = opts.first || [];
				const taken = new Set( first.map( ( p ) => p.id ) );
				const points = [
					...first,
					...toMapPoints( response, 'map' ).filter( ( p ) => ! taken.has( p.id ) ),
				];
				applyMapPoints(
					points,
					{ lat, lng, label, ...( opts.centre || first.length > 0 ? { centre: true } : {} ) },
					opts.centre || ''
				);
				setMapSearchResults( [] );
				return points;
			} )
			.catch( ( err ) => {
				if ( token === mapLoadToken.current && ! isAbort( err ) ) {
					failMapLoad();
				}
				return [];
			} );
	};

	// Same text search the finder runs for a typed city; the map fits the
	// points it returns (no focus marker: there are no coordinates to trust).
	const loadMapPointsByCity = ( city, addr ) => {
		if ( '' === city ) {
			applyMapPoints( [] );
			return Promise.resolve( [] );
		}

		const token = ( mapLoadToken.current += 1 );
		shipbgMapLoadIntent = { kind: 'city', city, address: addr };

		return cachedMapFetch( cityPointsUrl( city, addr ) )
			.then( ( response ) => {
				if ( token !== mapLoadToken.current ) {
					return [];
				}
				const points = toMapPoints( response, 'map' );
				applyMapPoints( points );
				return points;
			} )
			.catch( ( err ) => {
				if ( token === mapLoadToken.current && ! isAbort( err ) ) {
					failMapLoad();
				}
				return [];
			} );
	};

	const closeMap = () => {
		if ( shipbgMapOpenIntent ) {
			emit( 'map-closed', { carrier: null } );
		}
		rememberMapOpen( false );
		shipbgMapLoadIntent = null;
		shipbgMapViewIntent = 'list';
		clearTimeout( mapSearchDebounce.current );
		clearTimeout( viewportTimer.current );
		mapSearchAbort.current?.abort();
		viewportAbort.current?.abort();
		mapLoadToken.current += 1;
		geoLocateToken.current += 1;
		setPreviewPoint( null );
		setMapOpen( false );
	};

	const clearPickupPoint = ( reason ) => {
		emit( 'selection-cleared', { reason } );
		confirmedKey.current = '';
		shipbgPickupPointIntent = null;
		shipbgPointCountryIntent = '';
		shipbgPointSelectionIntent = '';
		shipbgPointDestinationIntent = '';
		pickupPointReapplyCount.current = 0;
		setIntendedPickupPoint( null );
		setSelectedPoint( null );
		dispatch( 'core/notices' )?.createNotice(
			'warning',
			t( 'pickup_point_cleared' ),
			{
				id: CLEAR_NOTICE_ID,
				context: CLEAR_NOTICE_CONTEXT,
				isDismissible: true,
			}
		);

		return shipbgCartUpdate( {
			namespace: 'shipbg',
			data: {
				delivery_type: 'pickup_point',
				selected_pickup_point: null,
			},
		} );
	};

	// A selected point stays through address changes and is dropped only when
	// it no longer applies (see pickupPointClearReason). Judged on every change
	// of the quote, not only of the address: the new rates may arrive after it.
	useEffect( () => {
		if (
			'pickup_point' !== deliveryType ||
			! savedPoint ||
			! checkoutCountry ||
			isFallback ||
			updateInFlight ||
			deliveryIntentPending ||
			pickupPointIntentPending
		) {
			return;
		}

		if ( ! shipbgPointCountryIntent ) {
			shipbgPointCountryIntent = checkoutCountry;
		}
		const cartData = dataSelect( 'wc/store/cart' )?.getCartData?.() || {};
		// With no pick of this page waiting to be applied, the point the server
		// holds IS the current selection (saved session, fallback text, a point
		// the server replaced): the intent follows it, so it never goes stale.
		if ( ! intendedPickupPoint || ! shipbgPointSelectionIntent ) {
			shipbgPointSelectionIntent = String( savedPoint.id );
		}
		// A quote made for an older pick is not a verdict on the new one. The
		// country is a fact about the order, not about the quote: always judged.
		const staleQuote =
			String( savedPoint.id ) !== shipbgPointSelectionIntent;

		// Only a changed destination puts the point to the test: a re-quote of
		// the same destination (cart change, outage) never clears it.
		const destination = destinationKey( cartData );
		if ( ! shipbgPointDestinationIntent ) {
			shipbgPointDestinationIntent = destination;
		}
		const addressChanged = destination !== shipbgPointDestinationIntent;

		const reason = pickupPointClearReason( {
			point: savedPoint,
			pointCountry: shipbgPointCountryIntent,
			country: checkoutCountry,
			ratesLoaded:
				! staleQuote &&
				addressChanged &&
				Boolean( cartData.hasCalculatedShipping ),
			cartData,
			pickupRates: shipbgExtension.pickup_rates,
		} );
		if ( ! reason ) {
			lastClearKey.current = '';
			// Kept: this destination is now the one the point is confirmed for.
			if ( ! staleQuote && cartData.hasCalculatedShipping ) {
				shipbgPointDestinationIntent = destination;
			}
			return;
		}

		const key = reason + '|' + String( savedPoint.id );
		if ( key === lastClearKey.current ) {
			return;
		}
		lastClearKey.current = key;
		track( clearPickupPoint( reason ) );
	}, [
		deliveryType,
		savedPoint,
		checkoutCountry,
		isFallback,
		shipbgRates,
		shipbgExtension,
		intendedPickupPoint,
		updateInFlight,
		deliveryIntentPending,
		pickupPointIntentPending,
	] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if (
			! intendedDeliveryType ||
			updateInFlight ||
			serverDeliveryType !== intendedDeliveryType
		) {
			return;
		}

		shipbgDeliveryTypeIntent = '';
		intentReapplyCount.current = 0;
		setIntendedDeliveryType( '' );
	}, [ intendedDeliveryType, serverDeliveryType, updateInFlight ] );

	useEffect( () => {
		if (
			! intendedDeliveryType ||
			serverDeliveryType === intendedDeliveryType ||
			updateInFlight ||
			intentReapplyCount.current >= 2
		) {
			return;
		}

		intentReapplyCount.current += 1;
		syncDeliveryType( intendedDeliveryType );
	}, [ intendedDeliveryType, serverDeliveryType, updateInFlight ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if (
			! selectedRateDeliveryType ||
			selectedRateDeliveryType === serverDeliveryType ||
			intendedDeliveryType ||
			updateInFlight
		) {
			return;
		}

		syncDeliveryType( selectedRateDeliveryType );
	}, [ selectedRateDeliveryType, serverDeliveryType, intendedDeliveryType, updateInFlight ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// A point picked in the finder selects the rate of its own carrier and type
	// once; after that, the customer's own radio choice is never taken back.
	useEffect( () => {
		const point = intendedPickupPoint || savedPoint;

		if (
			'pickup_point' !== deliveryType ||
			! point?.carrier ||
			updateInFlight
		) {
			return;
		}

		if ( ! pickerPickPending.current ) {
			return;
		}

		if ( rateCarrierReapplyCount.current >= 2 ) {
			pickerPickPending.current = false;
			return;
		}

		// Only on the package where a ShipBG rate is chosen: another method the
		// customer chose on any package (flat rate, local pickup, another
		// carrier's plugin) is not taken back by the picked point.
		const target = pickerReselectTarget(
			dataSelect( 'wc/store/cart' )?.getCartData?.() || {},
			point,
			true
		);
		if ( ! target ) {
			pickerPickPending.current = false;
			rateCarrierReapplyCount.current = 0;
			return;
		}

		rateCarrierReapplyCount.current += 1;
		dispatch( 'wc/store/cart' )?.selectShippingRate?.(
			target.rateId,
			target.packageId
		);
	}, [
		deliveryType,
		savedPoint,
		intendedPickupPoint,
		selectedRateCarrier,
		updateInFlight,
	] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if (
			! intendedPickupPoint ||
			updateInFlight ||
			savedPoint?.id !== intendedPickupPoint.id
		) {
			return;
		}

		shipbgPickupPointIntent = null;
		pickupPointReapplyCount.current = 0;
		setIntendedPickupPoint( null );
	}, [ intendedPickupPoint, savedPoint, updateInFlight ] );

	useEffect( () => {
		if (
			! intendedPickupPoint ||
			'pickup_point' !== deliveryType ||
			savedPoint?.id === intendedPickupPoint.id ||
			updateInFlight ||
			pickupPointReapplyCount.current >= 2
		) {
			return;
		}

		pickupPointReapplyCount.current += 1;
		track( updatePickupPoint( intendedPickupPoint ) );
	}, [ intendedPickupPoint, deliveryType, savedPoint, updateInFlight ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// The native rate (shipbg_<carrier>_<delivery_type>[_<token>]) of a carrier
	// and pickup type and its package among the rates the server emitted.
	const carrierRateFor = ( carrier, type ) =>
		carrierRateIn(
			dataSelect( 'wc/store/cart' )?.getCartData?.() || {},
			carrier,
			type
		);

	// ── delivery-type toggle ──────────────────────────────────────────────────
	const pushDeliveryType = ( type ) => {
		shipbgDeliveryTypeIntent = type;
		intentReapplyCount.current = 0;
		setIntendedDeliveryType( type );
		if ( 'address' === type ) {
			if ( selectedPoint || intendedPickupPoint ) {
				emit( 'selection-cleared', { reason: 'delivery_type_changed' } );
				confirmedKey.current = '';
			}
			shipbgPickupPointIntent = null;
			shipbgPointCountryIntent = '';
			shipbgPointSelectionIntent = '';
			shipbgPointDestinationIntent = '';
			pickupPointReapplyCount.current = 0;
			setIntendedPickupPoint( null );
			setSelectedPoint( null );
			shipbgFinderQueryIntent = '';
			shipbgFinderResultsIntent = [];
			shipbgFinderResultsKey = '';
			setResultsKey( '' );
			setQuery( '' );
			setResults( [] );
		}
		syncDeliveryType( type );
	};

	// ── select a pickup point ───────────────────────────────────────────────
	const selectOffice = ( point ) => {
		const optionId = carrierRateFor( point.carrier, point.type )?.rateId;
		if ( optionId ) {
			const snapshot = rateSnapshot(
				latestRates.current.find( ( rate ) => rate.rate_id === optionId ) || {
					rate_id: optionId,
				}
			);
			emit( 'option-selected', {
				option_id: snapshot.id,
				carrier: snapshot.carrier,
				delivery_type: snapshot.delivery_type,
			} );
		}
		emit( 'pickup-point-selected', {
			carrier: point.carrier,
			pickup_point: pointSnapshot( point ),
		} );
		shipbgDeliveryTypeIntent = 'pickup_point';
		shipbgPointCountryIntent = checkoutCountry;
		shipbgPointSelectionIntent = String( point.id );
		shipbgPointDestinationIntent = destinationKey(
			dataSelect( 'wc/store/cart' )?.getCartData?.() || {}
		);
		dispatch( 'core/notices' )?.removeNotice(
			CLEAR_NOTICE_ID,
			CLEAR_NOTICE_CONTEXT
		);
		intentReapplyCount.current = 0;
		rateCarrierReapplyCount.current = 0;
		pickerPickPending.current = true;
		setIntendedDeliveryType( 'pickup_point' );
		rememberPickupPoint( point );
		shipbgFinderQueryIntent = '';
		shipbgFinderResultsIntent = [];
		shipbgFinderResultsKey = '';
		setResultsKey( '' );
		setQuery( '' );
		setResults( [] );

		track( updatePickupPoint( point ) );
	};

	const pickOfficeFromResult = ( event, point ) => {
		event.preventDefault();
		event.stopPropagation();

		const now = Date.now();
		if (
			officePickGuard.current.id === point.id &&
			now - officePickGuard.current.time < 500
		) {
			return;
		}

		officePickGuard.current = { id: point.id, time: now };
		selectOffice( point );
	};

	// ── fallback free-text submit (backend offline) ──────────────────────────
	const handleFallbackOffice = ( value ) => {
		shipbgPointSelectionIntent = '';
		shipbgPointDestinationIntent = '';
		track(
			shipbgCartUpdate( {
				namespace: 'shipbg',
				data: {
					delivery_type: 'pickup_point',
					selected_pickup_point: {
						id: '',
						carrier_point_id: '',
						name: String( value ),
						carrier: '',
					},
				},
			} )
		);
	};

	// ── debounced text search ─────────────────────────────────────────────────
	const debounceRef = useRef( null );
	const abortRef = useRef( null );

	const search = useCallback( ( searchQuery ) => {
		if ( abortRef.current ) {
			abortRef.current.abort();
		}

		const trimmed = searchQuery.trim();

		if ( trimmed.length < 2 ) {
			shipbgFinderResultsIntent = [];
			shipbgFinderResultsKey = '';
			setResultsKey( '' );
			setResults( [] );
			setError( '' );
			setLoading( false );
			return;
		}

		const endpoint = pickupSearchUrl( restBase(), trimmed, currentCustomerAddress() );
		const controller = new AbortController();
		abortRef.current = controller;

		setLoading( true );
		setError( '' );

		mapRequestCache.get(
			endpoint,
			signal => apiFetch( { url: endpoint, signal } ),
			controller.signal,
			hasAnswer
		)
			.then( ( response ) => {
				const points = displayPoints(
					resolvePoints( response )
						.map( normalizePoint )
						.filter( ( p ) => p.id ),
					'search'
				);
				if ( controller.signal.aborted || endpoint !== pickupSearchUrl( restBase(), shipbgFinderQueryIntent, currentCustomerAddress() ) ) {
					return;
				}
				emit( 'pickup-search-completed', {
					carrier: null,
					count: points.length,
				} );
				shipbgFinderResultsIntent = points;
				shipbgFinderResultsKey = endpoint;
				setResults( points );
				setResultsKey( endpoint );
				setLoading( false );
			} )
			.catch( ( err ) => {
				if ( err?.name === 'AbortError' || controller.signal.aborted ) {
					return;
				}
				if ( endpoint !== pickupSearchUrl( restBase(), shipbgFinderQueryIntent, currentCustomerAddress() ) ) {
					return;
				}
				emit( 'pickup-search-failed', { carrier: null } );
				shipbgFinderResultsIntent = [];
				shipbgFinderResultsKey = '';
				setResults( [] );
				setResultsKey( '' );
				setLoading( false );
				setError(
					t( 'error' )
				);
			} );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const handleInputChange = ( val ) => {
		shipbgFinderQueryIntent = val;
		setQuery( val );
		clearTimeout( debounceRef.current );
		abortRef.current?.abort();
		if ( val.trim().length < 2 ) {
			shipbgFinderResultsIntent = [];
			shipbgFinderResultsKey = '';
			setResultsKey( '' );
			setResults( [] );
			setLoading( false );
			setError( '' );
			return;
		}
		setLoading( true );
		setError( '' );
		debounceRef.current = setTimeout( () => search( val ), 400 );
	};

	useEffect( () => {
		if ( shipbgFinderQueryIntent.trim().length < 2 || shipbgFinderResultsKey === searchEndpoint ) {
			return;
		}
		clearTimeout( debounceRef.current );
		abortRef.current?.abort();
		shipbgFinderResultsIntent = [];
		shipbgFinderResultsKey = '';
		setResults( [] );
		setResultsKey( '' );
		setLoading( false );
		setError( '' );
		search( shipbgFinderQueryIntent );
	}, [ mapDestinationKey ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// ── map: seed offices near the customer's shipping address ────────────────
	const loadMapPoints = useCallback( () => {
		// A selected point with coordinates centres the map; the inline search
		// results never seed it.
		if ( isCoord( selectedPoint ) ) {
			return loadMapPointsNear(
				selectedPoint.lat,
				selectedPoint.lng,
				'',
				{ centre: String( selectedPoint.id ) }
			).catch( failMapLoad );
		}

		const addr = currentCustomerAddress();
		const q = String( addr.address_1 || '' ).trim();
		const city = String( addr.city || '' ).trim();

		if ( '' === q && '' === city ) {
			mapLoadToken.current += 1;
			applyMapPoints( [] );
			return;
		}

		const token = ( mapLoadToken.current += 1 );
		return cachedMapFetch( geocodeUrl( q || city, addr ) )
			.then( ( geo ) => {
				if ( token !== mapLoadToken.current ) {
					return undefined;
				}
				const near = geocodeCoords( geo );
				if ( ! near ) {
					// The address does not geocode: list the points the text
					// search finds for the checkout city, as typing it would.
					return loadMapPointsByCity( city, addr );
				}
				const { lat, lng } = near;
				return loadMapPointsNear( lat, lng, q || city );
			} )
			.catch( ( err ) => {
				if ( token === mapLoadToken.current && ! isAbort( err ) ) {
					failMapLoad();
				}
			} );
	}, [ selectedPoint ] );

	const prefetchMap = () => {
		loadMapAssets( shipbgSettings.map_assets )
			.then( () => setMapAssetsReady( true ) )
			.catch( () => {} );
		const key = mapAddressKey();
		if ( ! mapOpen && prefetchKey.current !== key ) {
			prefetchKey.current = key;
			Promise.resolve( loadMapPoints() ).catch( () => {} );
		}
	};

	const seenDestinationKey = useRef( mapDestinationKey );
	useEffect( () => {
		const destinationChanged = seenDestinationKey.current !== mapDestinationKey;
		seenDestinationKey.current = mapDestinationKey;
		if ( lastMapResult && lastMapResult.key !== mapDestinationKey ) {
			lastMapResult = null;
			mapLoadToken.current += 1;
			setMapPoints( [] );
			setMapExtraPoints( [] );
			setMapFocus( null );
			setPreviewPoint( null );
			setMapSettled( false );
		}
		if ( deliveryType === 'pickup_point' && ! isFallback ) {
			if ( mapOpen ) {
				// On mount the remount replay below reloads; only a changed
				// address needs a load here.
				if ( destinationChanged ) {
					Promise.resolve( loadMapPoints() ).catch( failMapLoad );
				}
			} else {
				prefetchMap();
			}
		}
	}, [ deliveryType, mapDestinationKey ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const openMap = () => {
		const initialQuery = shipbgMapQueryIntent || checkoutMapQuery();

		rememberMapOpen( true );
		emit( 'map-opened', { carrier: null } );
		changeMapView( 'list' );
		shipbgMapQueryIntent = initialQuery;
		shipbgMapLoadIntent = null;
		setMapQuery( initialQuery );
		setMapSearchResults( [] );
		setMapExtraPoints( [] );
		setMapError( '' );
		setGeoError( '' );
		setMapOpen( true );
		setMapSettled( mapPoints.length > 0 );
		const centre = isCoord( selectedPoint ) ? String( selectedPoint.id ) : '';
		if (
			lastMapResult?.key !== mapAddressKey() ||
			( lastMapResult?.centre || '' ) !== centre ||
			mapPoints.length === 0
		) {
			Promise.resolve().then( loadMapPoints ).catch( failMapLoad );
		}
		navigator.permissions?.query( { name: 'geolocation' } )
			.then( ( permission ) => {
				if ( permission.state === 'granted' && shipbgMapOpenIntent ) {
					locateMe();
				}
			} ).catch( () => {} );
	};

	useEffect( () => {
		if ( ! mapOpen ) {
			return undefined;
		}
		const previous = document.activeElement;
		const dialog = document.getElementById( 'shipbg-map-modal' );
		const overflow = document.body.style.overflow;
		document.body.style.overflow = 'hidden';
		dialog?.querySelector( '.shipbg-map-close' )?.focus();
		const keydown = ( event ) => {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				closeMap();
			}
			if ( event.key === 'Tab' ) {
				const controls = Array.from( ( dialog || document ).querySelectorAll( 'button:not(:disabled),input,a[href],[tabindex="0"]' ) ).filter( ( el ) => el.getClientRects().length );
				const first = controls[ 0 ];
				const last = controls[ controls.length - 1 ];
				if ( event.shiftKey && document.activeElement === first ) {
					event.preventDefault();
					last?.focus();
				} else if ( ! event.shiftKey && document.activeElement === last ) {
					event.preventDefault();
					first?.focus();
				}
			}
		};
		document.addEventListener( 'keydown', keydown );
		return () => {
			document.body.style.overflow = overflow;
			document.removeEventListener( 'keydown', keydown );
			previous?.focus();
		};
	}, [ mapOpen ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Woo replaces the shipping subtree while the customer's address is saved:
	// this control is then mounted again with the map still open (the intent
	// lives at module scope) but without its points, and the load that was in
	// flight belonged to the unmounted copy. Load again what the map last showed.
	useEffect( () => {
		if ( ! shipbgMapOpenIntent ) {
			return;
		}
		const replay = shipbgMapLoadIntent;
		let load;
		if ( 'near' === replay?.kind ) {
			load = loadMapPointsNear( replay.lat, replay.lng, replay.label, replay.opts );
		} else if (
			'city' === replay?.kind &&
			String( replay.address?.country || '' ) ===
				String( currentCustomerAddress()?.country || '' )
		) {
			load = loadMapPointsByCity( replay.city, replay.address );
		} else {
			load = Promise.resolve().then( loadMapPoints );
		}
		load.catch( failMapLoad );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Work this copy started must not land in the next one (or after close).
	useEffect(
		() => () => {
			clearTimeout( mapSearchDebounce.current );
			clearTimeout( viewportTimer.current );
			clearTimeout( debounceRef.current );
			mapSearchAbort.current?.abort();
			viewportAbort.current?.abort();
			abortRef.current?.abort();
			mapLoadToken.current += 1;
			geoLocateToken.current += 1;
		},
		[]
	);

	// "My location": centre the map on the customer and list the points near.
	const locateMe = () => {
		setGeoError( '' );
		if ( document.activeElement?.matches( '.shipbg-finder-modal input' ) ) {
			document.activeElement.blur();
		}
		const geoToken = ( geoLocateToken.current += 1 );
		navigator.geolocation.getCurrentPosition(
			( position ) => {
				if ( geoToken !== geoLocateToken.current ) {
					return;
				}
				const { latitude, longitude } = position.coords;
				if ( mapState.current ) {
					mapState.current.fitKey = null;
					mapState.current.map.closePopup();
				}
				clearTimeout( mapSearchDebounce.current );
				mapSearchAbort.current?.abort();
				setMapSearchResults( [] );
				loadMapPointsNear( latitude, longitude ).then( ( points ) => {
					if ( geoToken !== geoLocateToken.current ) {
						return;
					}
					const nearest = points.filter( isCoord ).sort( ( a, b ) =>
						metresBetween( { lat: latitude, lng: longitude }, a ) -
						metresBetween( { lat: latitude, lng: longitude }, b )
					)[ 0 ];
					const city = nearest?.city;
					if ( city ) {
						shipbgMapQueryIntent = city;
						setMapQuery( city );
					}
				} );
			},
			() => {
				if ( geoToken === geoLocateToken.current ) {
					setGeoError( t( 'locate_error' ) );
				}
			},
			{ timeout: 15000, maximumAge: 60000 }
		);
	};

	// The map was moved by the customer: load the points of the area it shows
	// (the way the classic checkout's map does) and add them to the list.
	const loadViewportPoints = () => {
		const state = mapState.current;
		if ( ! state ) {
			return;
		}
		const bounds = state.map.getBounds();
		const center = bounds.getCenter();
		const radiusKm = Math.min(
			center.distanceTo( bounds.getNorthEast() ) / 1000,
			VIEWPORT_MAX_RADIUS_KM
		);
		const hash = `${ center.lat.toFixed( 3 ) },${ center.lng.toFixed( 3 ) },${ radiusKm.toFixed( 1 ) }`;
		if ( hash === state.viewportHash || radiusKm < VIEWPORT_MIN_RADIUS_KM ) {
			return;
		}
		state.viewportHash = hash;

		viewportAbort.current?.abort();
		const controller = new AbortController();
		viewportAbort.current = controller;

		cachedMapFetch(
			`${ restBase() }pickup-points?lat=${ center.lat }&lng=${ center.lng }&radius_km=${ radiusKm.toFixed( 1 ) }${ recipientCountryParam() }&per_page=${ VIEWPORT_PER_PAGE }`,
			controller.signal
		)
			.then( ( response ) => {
				if ( controller.signal.aborted ) {
					return;
				}
				setMapError( '' );
				const found = toMapPoints( response, 'map' );
				if ( found.length ) {
					setMapExtraPoints( ( current ) =>
						mergePoints( current, found )
					);
				}
			} )
			.catch( ( err ) => {
				if ( isAbort( err ) ) {
					return;
				}
				// Asked again when the map moves to this area once more.
				state.viewportHash = '';
				setMapError( t( 'load_error' ) );
			} );
	};

	const handleOpenMap = ( event ) => {
		event.preventDefault();
		event.stopPropagation();
		event.currentTarget.focus();
		openMap();
	};

	// Modal smart-search: as the customer types, search offices by name/city
	// (debounced REST) and show them as a results dropdown — same behaviour as
	// the classic modal's smart search.
	const onMapSearch = ( value ) => {
		shipbgMapQueryIntent = value;
		setMapQuery( value );
		clearTimeout( mapSearchDebounce.current );
		mapSearchAbort.current?.abort();
		const trimmed = value.trim();
		if ( trimmed.length < 2 ) {
			setMapSearchResults( [] );
			return;
		}
		mapSearchDebounce.current = setTimeout( () => {
			const controller = new AbortController();
			mapSearchAbort.current = controller;
			const { signal } = controller;

			const geocodeRequest = cachedMapFetch( geocodeUrl( trimmed ), signal )
				.then( ( geo ) =>
					( geo?.data?.features || geo?.features || [] )
						.map( normalizeAddressFeature )
						.filter( Boolean )
				)
				.catch( ( err ) => {
					if ( isAbort( err ) ) {
						throw err;
					}
					return [];
				} );

			const pickupRequest = cachedMapFetch(
				`${ restBase() }pickup-points?query=${ encodeURIComponent( trimmed ) }${ recipientCountryParam() }`,
				signal
			)
				.then( ( response ) => {
					const found = displayPoints(
						resolvePoints( response )
							.map( normalizePoint )
							.filter( ( p ) => p.id ),
						'map-search'
					);
					if ( ! signal.aborted ) {
						emit( 'pickup-search-completed', {
							carrier: null,
							count: found.length,
						} );
					}
					return found;
				} )
				.catch( ( err ) => {
					if ( isAbort( err ) ) {
						throw err;
					}
					emit( 'pickup-search-failed', {
						carrier: null,
					} );
					return [];
				} );

			Promise.all( [ geocodeRequest, pickupRequest ] )
				.then( ( [ addresses, points ] ) => {
					if (
						signal.aborted ||
						shipbgMapQueryIntent.trim() !== trimmed
					) {
						return;
					}
					setMapSearchResults( [ ...addresses, ...points ] );
				} )
				.catch( ( err ) => {
					if ( ! isAbort( err ) ) {
						setMapSearchResults( [] );
					}
				} );
		}, 350 );
	};

	// Enter / search button: geocode the typed address and load the offices
	// nearest to it onto the map + list (the classic modal's geocode path).
	const geocodeMapAddress = ( value ) => {
		const q = value.trim();
		if ( q === '' ) {
			return;
		}
		const token = ( mapLoadToken.current += 1 );
		cachedMapFetch( geocodeUrl( q ) )
			.then( ( geo ) => {
				if ( token !== mapLoadToken.current ) {
					return undefined;
				}
				const feat = ( geo?.data?.features || geo?.features || [] )[ 0 ];
				const coords = feat?.geometry?.coordinates || [];
				const lng = coords[ 0 ];
				const lat = coords[ 1 ];
				if ( typeof lat !== 'number' || typeof lng !== 'number' ) {
					return cachedMapFetch( cityPointsUrl( q, currentCustomerAddress() ) )
						.then( ( response ) => {
							if ( token !== mapLoadToken.current ) {
								return undefined;
							}
							const matches = toMapPoints( response, 'map' ).filter( isCoord );
							if ( matches.length === 0 ) {
								return loadMapPointsByCity( q, currentCustomerAddress() );
							}
							return loadMapPointsNear( matches[ 0 ].lat, matches[ 0 ].lng, q, { first: matches } );
						} );
				}
				const label = normalizeAddressFeature( feat, 0 )?.name || q;
				shipbgMapQueryIntent = label;
				setMapQuery( label );
				return loadMapPointsNear( lat, lng, label );
			} )
			.catch( failMapLoad );
	};

	const pickFromMap = ( point ) => {
		selectOffice( point );
		closeMap();
	};

	const pointDistance = ( point ) => {
		const metres = mapFocus
			? metresBetween( mapFocus, point )
			: Number( point.extra?.distance_meters );
		return Number.isFinite( metres ) && metres > 0 ? `${ ( metres / 1000 ).toFixed( 1 ) } ${ t( 'km' ) }` : '';
	};

	const popupContent = ( point ) => {
		const card = document.createElement( 'div' );
		card.className = 'shipbg-finder-popup';
		[
			[ 'small', `${ carrierLabel( point.carrier ) } · ${ t( point.type === 'locker' ? 'locker' : 'office' ) }` ],
			[ 'strong', point.name ],
			[ 'p', pointDetailsText( point, 'popup' ) ],
			[ 'small', pointDistance( point ) ],
			[ 'small', typeof point.extra?.working_hours === 'string' ? point.extra.working_hours : '' ],
		].forEach( ( [ tag, text ] ) => {
			if ( text ) {
				const element = document.createElement( tag );
				element.textContent = text;
				card.appendChild( element );
			}
		} );
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.textContent = t( 'select' );
		button.onclick = () => mapHandlers.current.pickFromMap( point );
		card.appendChild( button );
		return card;
	};

	const pinFor = ( marker, point ) => {
		const selected = point.id === mapState.current?.selectedId;
		marker.setIcon( buildPinIcon( window.L, point.carrier, selected ) );
		marker.setZIndexOffset( selected ? 900 : 0 );
		return marker;
	};

	const closeSpread = () => {
		const state = mapState.current;
		if ( ! state?.spread ) {
			return;
		}
		state.map.removeLayer( state.spread.layer );
		state.spread.members.forEach( ( m ) => state.markers.get( m.id )?.setLatLng( [ m.lat, m.lng ] ) );
		state.spread = null;
		renderGroups();
	};

	// Members that still touch at the maximum zoom are fanned out on a circle.
	const spreadMembers = ( members ) => {
		const L = window.L;
		closeSpread();
		const state = mapState.current;
		const { map } = state;
		const centreLatLng = L.latLngBounds( members.map( ( m ) => [ m.lat, m.lng ] ) ).getCenter();
		const centre = map.latLngToLayerPoint( centreLatLng );
		const radius = Math.max( 44, 34 / ( 2 * Math.sin( Math.PI / members.length ) ) );
		const layer = L.layerGroup().addTo( map );
		members.forEach( ( m, index ) => {
			const angle = ( 2 * Math.PI * index ) / members.length;
			const latLng = map.layerPointToLatLng( centre.add( L.point( radius * Math.cos( angle ), radius * Math.sin( angle ) ) ) );
			layer.addLayer( L.polyline( [ centreLatLng, latLng ], { weight: 1, color: '#52525b', interactive: false } ) );
			layer.addLayer( pinFor( state.markers.get( m.id ), m ).setLatLng( latLng ) );
		} );
		state.spread = { key: groupKey( members ), members, layer };
		renderGroups();
	};

	// A group zooms in on its members; at the maximum zoom it fans out.
	const openGroup = ( members ) => {
		const { map } = mapState.current;
		if ( map.getZoom() >= map.getMaxZoom() ) {
			spreadMembers( members );
			return;
		}
		const bounds = window.L.latLngBounds( members.map( ( m ) => [ m.lat, m.lng ] ) );
		const zoom = Math.max( map.getBoundsZoom( bounds, false, window.L.point( 20, 20 ) ), map.getZoom() + 1 );
		map.setView( bounds.getCenter(), Math.min( zoom, map.getMaxZoom() ), { animate: false } );
	};

	// Draws what the current zoom needs: single badges and group pills that
	// never touch, only for the part of the map in view.
	const renderGroups = () => {
		const state = mapState.current;
		const L = window.L;
		if ( ! state || ! L ) {
			return;
		}
		const { map } = state;
		const zoom = map.getZoom();
		const view = map.getPixelBounds().pad( 0.2 );
		const next = new Map();
		groupMarkers( state.points, ( p ) => map.project( p, zoom ), carrierIcon ).forEach( ( g ) => {
			const key = groupKey( g.members );
			if ( key === state.spread?.key || ! view.contains( L.point( g.x, g.y ) ) ) {
				return;
			}
			let layer = state.groupLayers.get( key );
			if ( g.members.length === 1 ) {
				layer = pinFor( state.markers.get( g.members[ 0 ].id ), g.members[ 0 ] );
			} else if ( ! layer ) {
				layer = L.marker( map.unproject( L.point( g.x, g.y ), zoom ), {
					icon: buildClusterIcon( L, g.members ),
				} ).on( 'click', () => mapHandlers.current.openGroup( g.members ) );
			}
			next.set( key, layer );
		} );
		state.groupLayers.forEach( ( layer, key ) => ! next.has( key ) && state.layer.removeLayer( layer ) );
		next.forEach( ( layer, key ) => ! state.groupLayers.has( key ) && state.layer.addLayer( layer ) );
		state.groupLayers = next;
	};

	// The list row zooms until the point is a single badge, then opens it.
	const inspectPoint = ( point ) => {
		setPreviewPoint( point );
		const state = mapState.current;
		const marker = state?.markers.get( point.id );
		if ( ! marker ) {
			return;
		}
		const { map } = state;
		const groupsAt = ( zoom ) => groupMarkers( state.points, ( p ) => map.project( p, zoom ), carrierIcon );
		const isSingle = ( zoom ) => groupsAt( zoom ).some( ( g ) => g.members.length === 1 && g.members[ 0 ].id === point.id );
		let zoom = map.getZoom();
		while ( zoom < map.getMaxZoom() && ! isSingle( zoom ) ) {
			zoom++;
		}
		if ( zoom !== map.getZoom() || ! map.getBounds().contains( [ point.lat, point.lng ] ) ) {
			map.setView( [ point.lat, point.lng ], zoom, { animate: false } );
		}
		if ( isSingle( zoom ) ) {
			renderGroups();
		} else {
			spreadMembers( groupsAt( zoom ).find( ( g ) => g.members.some( ( m ) => m.id === point.id ) ).members );
		}
		marker.openPopup();
	};

	const activateMapSearchResult = ( result ) => {
		if ( 'address' === result.kind ) {
			shipbgMapQueryIntent = result.name;
			setMapQuery( result.name );
			setMapSearchResults( [] );
			loadMapPointsNear( result.lat, result.lng, result.name );
			return;
		}

		setMapSearchResults( [] );
		setMapExtraPoints( ( current ) => mergePoints( current, [ result ] ) );
		setPreviewPoint( result );
	};

	const handleMapSearchResult = ( event, result ) => {
		event.preventDefault();
		event.stopPropagation();
		activateMapSearchResult( result );
	};

	// ── map: load the libraries the first time the modal is open ─────────────
	useEffect( () => {
		if ( ! mapOpen || mapAssetsReady ) {
			return undefined;
		}
		let alive = true;
		loadMapAssets( shipbgSettings.map_assets )
			.then( () => alive && setMapAssetsReady( true ) )
			.catch( () => alive && setMapError( t( 'load_error' ) ) );
		return () => {
			alive = false;
		};
	}, [ mapOpen, mapAssetsReady ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// One Leaflet instance lives as long as the modal is open.
	useEffect( () => {
		if ( ! mapOpen ) {
			return undefined;
		}
		return () => {
			clearTimeout( viewportTimer.current );
			viewportAbort.current?.abort();
			const state = mapState.current;
			if ( state ) {
				state.observer?.disconnect();
				// Leaflet's zoom animation ends on a 250ms timer that remove()
				// does not cancel; it would run _move() on the deleted map pane.
				// Clearing the flag makes that timer return at its first line.
				state.map._animatingZoom = false;
				state.map.remove();
				mapState.current = null;
			}
		};
	}, [ mapOpen ] );

	mapHandlers.current = { selectOffice, closeMap, loadViewportPoints, pickFromMap, popupContent, renderGroups, openGroup, closeSpread };

	// Create the map once, then update markers incrementally and move the view
	// straight to the final bounds (no intermediate zoom levels, no animation,
	// tiles are only requested once the view is final).
	useEffect( () => {
		const L = window.L;
		const node = mapNode.current;
		if ( ! mapOpen || ! mapAssetsReady || ! L || ! node ) {
			return;
		}
		// Hidden canvas (list tab on phones): build the map when it is shown.
		if ( ! node.clientWidth || ! node.clientHeight ) {
			return;
		}
		// Wait for the first points instead of drawing the whole country first.
		if ( ! mapSettled && mapPoints.length === 0 ) {
			return;
		}

		const mapOptions = extend.mapOptions(
			{
				map: {},
				center: [ 42.73, 25.48 ],
				zoom: 7,
				fitBounds: {
					padding: [ 40, 40 ],
					maxZoom: 13,
				},
				tile: {
					url: 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
					options: { attribution: '© OpenStreetMap' },
				},
			},
			{ surface: SURFACE, view: 'map', point_count: mapPoints.length }
		);

		// The map may only zoom as far as its tiles go: past the tile layer's
		// maxZoom Leaflet draws no tiles and the map turns blank. OSM serves z19.
		const tileOptions = { maxZoom: 19, ...mapOptions.tile.options };

		let state = mapState.current;
		if ( ! state ) {
			const map = L.map( node, { maxZoom: tileOptions.maxZoom, ...mapOptions.map } );
			map.zoomControl?.setPosition( window.matchMedia( '(min-width: 769px)' ).matches ? 'topright' : 'topleft' );
			map.createPane( 'shipbgCustomer' ).style.zIndex = 550;
			map.setView( mapOptions.center, mapOptions.zoom, { animate: false } );
			state = {
				map,
				tiles: null,
				layer: L.layerGroup().addTo( map ),
				markers: new Map(),
				groupLayers: new Map(),
				points: [],
				spread: null,
				focus: null,
				fitKey: null,
				fit: null,
				size: `${ node.clientWidth }x${ node.clientHeight }`,
				interacted: false,
				observer: null,
				silent: false,
				viewportHash: '',
				viewportStarted: false,
			};
			const markInteraction = () => {
				state.interacted = true;
			};
			map.on( 'moveend', () => mapHandlers.current.renderGroups() );
			map.on( 'zoomstart click', () => mapHandlers.current.closeSpread() );
			// Moves the code makes (fit, resize) are not the customer's: only
			// the customer's moves load the points of the new area.
			map.on( 'moveend', () => {
				if ( state.silent ) {
					return;
				}
				clearTimeout( viewportTimer.current );
				viewportTimer.current = setTimeout(
					() => mapHandlers.current.loadViewportPoints(),
					VIEWPORT_DEBOUNCE_MS
				);
			} );
			[ 'mousedown', 'touchstart', 'wheel' ].forEach( ( name ) =>
				node.addEventListener( name, markInteraction, { passive: true } )
			);
			if ( typeof ResizeObserver === 'function' ) {
				state.observer = new ResizeObserver( () => {
					if ( ! node.clientWidth || ! node.clientHeight ) {
						return;
					}
					const size = `${ node.clientWidth }x${ node.clientHeight }`;
					if ( size === state.size ) {
						return;
					}
					state.size = size;
					runSilently( state, () => {
						map.invalidateSize( { animate: false } );
						map.zoomControl?.setPosition( window.matchMedia( '(min-width: 769px)' ).matches ? 'topright' : 'topleft' );
						map.closePopup();
						if ( ! state.interacted && state.fit ) {
							fitMapView( map, state.fit );
						}
					} );
				} );
				state.observer.observe( node );
			}
			mapState.current = state;
		}

		const { map } = state;
		const selectedId = isCoord( selectedPoint ) ? selectedPoint.id : '';

		// Pins: every point, grouped by what is drawn (shipbg-marker-groups).
		const wanted = new Map();
		shownPoints.forEach( ( p ) => isCoord( p ) && wanted.set( p.id, p ) );
		if ( selectedId && ! wanted.has( selectedId ) ) {
			wanted.set( selectedId, selectedPoint );
		}
		state.markers.forEach( ( marker, id ) => ! wanted.has( id ) && state.markers.delete( id ) );
		wanted.forEach( ( p, id ) => {
			if ( ! state.markers.has( id ) ) {
				const marker = L.marker( [ p.lat, p.lng ], {
					icon: buildPinIcon( L, p.carrier ),
					title: p.name,
				} ).bindPopup( () => mapHandlers.current.popupContent( p ), { maxWidth: 260, minWidth: 210 } );
				marker.on( 'click', () => setPreviewPoint( p ) );
				state.markers.set( id, marker );
			}
		} );
		state.points = [ ...wanted.values() ];
		state.selectedId = selectedId;
		mapHandlers.current.renderGroups();

		// Customer marker.
		const focusKey = mapFocus
			? `${ mapFocus.lat },${ mapFocus.lng },${ mapFocus.label || '' }`
			: '';
		if ( state.focus && state.focus.key !== focusKey ) {
			state.focus.marker.remove();
			state.focus = null;
		}
		if ( mapFocus && ! mapFocus.centre && ! state.focus ) {
			const marker = L.marker( [ mapFocus.lat, mapFocus.lng ], {
				icon: buildCustomerIcon( L ),
				pane: 'shipbgCustomer',
				// The address marker has no action; it must not take the click
				// of a group or a pin drawn under it.
				interactive: false,
			} ).addTo( map );
			if ( mapFocus.label ) {
				marker.bindTooltip( leafletText( mapFocus.label ), {
					permanent: true,
					direction: 'top',
					offset: [ 0, -12 ],
					className: 'shipbg-customer-tooltip',
					pane: 'shipbgCustomer',
				} );
			}
			state.focus = { key: focusKey, marker };
		}

		// Move the view on the first open and when the address changes; the
		// viewport loads that follow a pan or zoom never come back here.
		const fitKey = JSON.stringify( [
			mapFocus ? [ mapFocus.lat, mapFocus.lng ] : null,
			mapFocus ? mapPoints.length > 0 : mapPoints.map( ( p ) => p.id ),
		] );
		if ( state.fitKey !== fitKey ) {
			state.fitKey = fitKey;
			state.interacted = false;
			const located = mapPoints.filter( isCoord );
			runSilently( state, () => {
				map.invalidateSize( { animate: false } );
				let fit = null;
				if ( mapFocus && located.length > 0 ) {
					let zoom = pickFitZoom( map, mapFocus, located );
					if ( mapFocus.centre && selectedId ) {
						const isSingle = ( z ) =>
							groupMarkers( state.points, ( p ) => map.project( p, z ), carrierIcon ).some(
								( g ) => g.members.length === 1 && g.members[ 0 ].id === selectedId
							);
						while ( zoom < map.getMaxZoom() && ! isSingle( zoom ) ) {
							zoom++;
						}
					}
					fit = {
						focus: [ mapFocus.lat, mapFocus.lng ],
						zoom,
					};
				} else if ( located.length > 0 && mapOptions.fitBounds ) {
					fit = {
						bounds: located.map( ( p ) => [ p.lat, p.lng ] ),
						options: mapOptions.fitBounds,
					};
				}
				if ( fit ) {
					state.fit = fit;
					fitMapView( map, fit );
				}
			} );
		}

		if ( ! state.tiles ) {
			state.tiles = L.tileLayer( mapOptions.tile.url, {
				updateWhenZooming: false,
				...tileOptions,
			} ).addTo( map );
		}

		// Nothing to fit: the customer sees the whole country, so list the
		// points of that area instead of leaving the map empty.
		if ( ! state.viewportStarted && mapPoints.length === 0 ) {
			state.viewportStarted = true;
			mapHandlers.current.loadViewportPoints();
		}
	}, [ mapOpen, mapAssetsReady, mapView, mapSettled, mapPoints, shownPoints, mapFocus, selectedPoint ] ); // eslint-disable-line react-hooks/exhaustive-deps


	// ── render ──────────────────────────────────────────────────────────────
	return (
		<>
			{ isUpdating && (
				<div
					data-testid="shipbg-rates-spinner"
					className="shipbg-rates-spinner"
					role="status"
					aria-live="polite"
				>
					<Spinner />
					<span className="screen-reader-text">
						{ t( 'loading_rates' ) }
					</span>
				</div>
			) }

			{ /* Delivery-type toggle — native RadioControl, side by side. */ }
			<div
				className="shipbg-toggle"
				data-testid="shipbg-delivery-toggle"
				ref={ toggleNode }
			>
				<RadioControl
					selected={ deliveryType }
					disabled={ isUpdating }
					onChange={ pushDeliveryType }
					options={ [
						{ value: 'address', label: t( 'to_address' ) },
						{ value: 'pickup_point', label: t( 'to_pickup_point' ) },
					] }
				/>
			</div>

			{ /* The selected rate was refused by the carrier for this address: keep it
			     selected (server keeps the rate id), explain why, block "Place order". */ }
			{ unavailableNotice && (
				<div
					className="shipbg-rate-unavailable wc-block-components-notice-banner is-error"
					data-testid="shipbg-rate-unavailable"
					role="alert"
				>
					<div className="wc-block-components-notice-banner__content">
						{ unavailableNotice }
					</div>
				</div>
			) }

			{ /* Office finder — only while "to pickup point" is active. */ }
			{ 'pickup_point' === deliveryType && (
				<div className="shipbg-finder" data-testid="shipbg-office-finder">
					{ isFallback ? (
						<div className="shipbg-pickup-selector shipbg-pickup-selector--fallback" data-testid="shipbg-fallback-office">
							<label className="shipbg-pickup-selector__label" htmlFor="shipbg-fallback-office-input">
								{ t( 'fallback_office_label' ) } *
							</label>
							<input
								id="shipbg-fallback-office-input"
								type="text"
								className="shipbg-pickup-selector__input wc-block-components-text-input"
								placeholder={ t( 'fallback_office_placeholder' ) }
								defaultValue={ savedPoint?.name || '' }
								onChange={ ( e ) => {
									const v = e.target.value;
									clearTimeout( debounceRef.current );
									debounceRef.current = setTimeout( () => handleFallbackOffice( v ), 400 );
								} }
								autoComplete="off"
							/>
							<p className="shipbg-pickup-selector__status">
								{ t( 'fallback_office_status' ) }
							</p>
						</div>
					) : (
						<>
							<div className="shipbg-finder__row">
								<PickupSearch
									query={ query }
									points={ searchResults }
									loading={ loading }
									error={ error }
									busy={ isUpdating }
									city={ String( currentCustomerAddress().city || '' ).trim() }
									onQueryChange={ handleInputChange }
									onRetry={ () => search( query ) }
									onSelect={ pickOfficeFromResult }
									t={ t }
									carrierIcon={ carrierIcon }
									carrierLabel={ carrierLabel }
									pointDetailsText={ pointDetailsText }
								/>
								<button
									type="button"
									className="shipbg-finder__map-button"
									data-testid="shipbg-map-btn"
									onClick={ handleOpenMap }
									onMouseEnter={ prefetchMap }
									onFocus={ prefetchMap }
									onMouseDown={ ( event ) => {
										event.preventDefault();
										event.stopPropagation();
									} }
									disabled={ isUpdating }
									aria-label={ t( 'browse_map' ) }
									title={ t( 'browse_map' ) }
								>
									{ /* Gutenberg's mapMarker pin (Google-style), inlined to avoid a
									     frontend wp-icons enqueue dependency. */ }
									<svg
										width="20"
										height="20"
										viewBox="0 0 24 24"
										fill="currentColor"
										aria-hidden="true"
										focusable="false"
									>
										<path d="M12 2c-3.87 0-7 3.13-7 7 0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5z" />
									</svg>
								</button>
							</div>

							{ mapOpen && (
								<div
									id="shipbg-map-modal"
									className="shipbg-map-modal shipbg-finder-modal"
									role="dialog"
									aria-modal="true"
									aria-labelledby="shipbg-map-modal-title"
									data-testid="shipbg-map-modal"
								>
									<div
										className="shipbg-map-overlay"
										onClick={ closeMap }
										aria-hidden="true"
									/>
									<div className="shipbg-map-container">
										<div className="shipbg-map-header">
											<div className="shipbg-map-header-top">
												<div className="shipbg-finder-heading"><h3 id="shipbg-map-modal-title">
													{ t( 'select_point' ) }
												</h3>
												<p aria-live="polite">{ ! mapSettled && shownPoints.length === 0 ? t( 'finding_points' ) : nearbyText( shownPoints.length ) }</p></div>
												<button
													type="button"
													className="shipbg-map-close"
													aria-label={ t( 'close' ) }
													onClick={ closeMap }
												>
													×
												</button>
											</div>
											<div className="shipbg-finder-toolbar"><div className="shipbg-map-smart-search">
												<input
													type="text"
													className="shipbg-smart-search-input"
													placeholder={ t( 'search_or_address' ) }
													aria-label={ t( 'search_or_address' ) }
													value={ mapQuery }
													onChange={ ( e ) => onMapSearch( e.target.value ) }
													onKeyDown={ ( e ) => {
														if ( e.key === 'Enter' ) {
															e.preventDefault();
															geocodeMapAddress( mapQuery );
														}
													} }
													autoComplete="off"
												/>
												<button
													type="button"
													className="shipbg-map-search-btn button"
													onClick={ () => geocodeMapAddress( mapQuery ) }
													aria-label={ t( 'search' ) }
												>
													<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6" fill="none" stroke="currentColor" strokeWidth="2"/><path d="m15 15 5 5" stroke="currentColor" strokeWidth="2"/></svg><span>{ t( 'search' ) }</span>
												</button>
												{ geolocationAvailable() && <button type="button" className="shipbg-map-locate-btn" data-testid="shipbg-map-locate" aria-label={ t( 'my_location' ) } onClick={ locateMe }><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true"><path d="m21 3-7 18-4-7-7-4Z"/></svg><span>{ t( 'my_location' ) }</span></button> }
												{ mapSearchResults.length > 0 && (
													<div className="shipbg-smart-search-results open">
														{ mapSearchResults.map( ( p ) => (
															<button
																type="button"
																key={ p.id }
																className="shipbg-search-result-item"
																data-testid="shipbg-map-search-result"
																data-carrier={ p.carrier }
																onMouseDown={ ( e ) => handleMapSearchResult( e, p ) }
																onClick={ ( e ) => handleMapSearchResult( e, p ) }
															>
																{ 'address' === p.kind ? (
																	<span
																		className="shipbg-search-result-icon"
																		aria-hidden="true"
																	>
																		📍
																	</span>
																) : carrierIcon( p.carrier ) ? (
																	<img
																		className="shipbg-search-result-icon"
																		src={ carrierIcon( p.carrier ) }
																		width="16"
																		height="16"
																		alt=""
																	/>
																) : null }
																<span className="shipbg-search-result-body">
																	<span className="shipbg-search-result-name">{ p.name }</span>
																	<span className="shipbg-search-result-detail">
																		{ 'address' === p.kind
																			? p.address
																			: pointDetailsText( p, 'search-result' ) }
																	</span>
																</span>
															</button>
														) ) }
													</div>
												) }
											</div>
											{ geoError && (
												<p className="shipbg-pickup-selector__error" role="alert">
													{ geoError }
												</p>
											) }
											</div>
										</div>
										<div className="shipbg-map-toggle">
											<button
												type="button"
												className={ `shipbg-toggle-list${ mapView === 'list' ? ' active' : '' }` }
												data-view="list"
												onClick={ () => changeMapView( 'list' ) }
											>
												📋 { t( 'list' ) }
											</button>
											<button
												type="button"
												className={ `shipbg-toggle-map${ mapView === 'map' ? ' active' : '' }` }
												data-view="map"
												onClick={ () => changeMapView( 'map' ) }
											>
												🗺️ { t( 'map' ) }
											</button>
										</div>
										<div className="shipbg-map-body" data-view={ mapView }>
											<div className="shipbg-map-sidebar">
												<div className="shipbg-map-points-list">
													{ mapError && (
														<p className="shipbg-pickup-selector__error" role="alert">
															{ mapError }
														</p>
													) }
													{ ! mapSettled && shownPoints.length === 0 ? (
														<div className="shipbg-finder-loading" role="status"><p>{ t( 'finding_points' ) }</p>{ [ 0, 1, 2 ].map( ( n ) => <div className="shipbg-finder-skeleton" key={ n }><i/><i/></div> ) }</div>
													) : shownPoints.length === 0 ? (
														<p className="shipbg-map-empty">
															{ t( 'no_options' ) }
														</p>
													) : (
														shownPoints.map( ( p ) => {
															const isSel = ( previewPoint || selectedPoint )?.id === p.id;
															return (
																<div
																	key={ p.id }
																	className={ `shipbg-point-item${ isSel ? ' selected' : '' }` }
																	data-id={ p.id }
																	data-testid="shipbg-point-item"
																>
																	<button type="button" className="shipbg-point-inspect" aria-pressed={ isSel } onClick={ () => inspectPoint( p ) }>
																		<span className="shipbg-point-logo">{ carrierIcon( p.carrier ) && <img src={ carrierIcon( p.carrier ) } alt={ carrierLabel( p.carrier ) }/> }</span>
																		<span className="shipbg-point-copy"><span className="point-name">{ p.name }</span><span className="point-address">{ pointDetailsText( p, 'sidebar' ) }</span><span className="point-meta">{ t( p.type === 'locker' ? 'locker' : 'office' ) }{ pointDistance( p ) && ` · ${ pointDistance( p ) }` }</span></span>
																	</button>
																	{ isSel && (
																		<button
																			type="button"
																			className="shipbg-point-select-btn"
																			data-testid="shipbg-map-office"
																			data-carrier={ p.carrier }
																			onClick={ () => pickFromMap( p ) }
																		>
																			{ t( 'select_this_point' ) }
																		</button>
																	) }
																</div>
															);
														} )
													) }
												</div>
											</div>
											<div className="shipbg-map-canvas" ref={ mapNode }>{ ( ! mapAssetsReady || ( ! mapSettled && shownPoints.length === 0 ) ) && <div className="shipbg-finder-map-loading" role="status">{ t( 'finding_points' ) }</div> }</div>
										</div>
									</div>
								</div>
							) }
						</>
					) }
				</div>
			) }
		</>
	);
};

// ---------------------------------------------------------------------------
// Plugin registration
// ---------------------------------------------------------------------------

registerPlugin( 'shipbg-checkout-block', {
	render: () => (
		<ExperimentalOrderShippingPackages>
			<ShipBGCheckoutBlock />
		</ExperimentalOrderShippingPackages>
	),
	scope: 'woocommerce-checkout',
} );
