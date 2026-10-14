import { ExperimentalOrderShippingPackages } from '@woocommerce/blocks-checkout';
import { RadioControl, Spinner } from '@woocommerce/blocks-components';
import shipbgCartUpdate from './utils/shipbg-cart-update';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select as dataSelect, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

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

const carrierLabel = ( c ) =>
	c ? c.charAt( 0 ).toUpperCase() + c.slice( 1 ) : '';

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

const normalizePoint = ( item ) => {
	const city = String( item?.city ?? '' );
	const address = String( item?.address ?? '' );
	const fullAddress = ( city ? city + ', ' : '' ) + address;
	const lat = item?.lat ?? null;
	const lng = item?.lng ?? null;
	return {
		id: String( item?.id ?? '' ),
		carrier_point_id: String( item?.carrier_point_id ?? '' ),
		name: String( item?.name ?? '' ),
		address: fullAddress.trim().replace( /^,\s*/, '' ),
		carrier: String( item?.carrier ?? '' ),
		lat: lat === null ? null : Number( lat ),
		lng: lng === null ? null : Number( lng ),
	};
};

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

const normalizeDeliveryType = ( value ) =>
	[ 'pickup', 'pickup_point', 'office', 'locker', 'postbox' ].includes(
		String( value || '' )
	)
		? 'pickup_point'
		: 'address';

const stripRateInstance = ( rateId ) =>
	String( rateId || '' ).replace( /:\d+$/, '' );

const deliveryTypeFromRateId = ( rateId ) => {
	const base = stripRateInstance( rateId );

	if ( ! base.startsWith( 'shipbg_' ) ) {
		return '';
	}

	if (
		base.endsWith( '_office' ) ||
		base.endsWith( '_locker' ) ||
		base.endsWith( '_postbox' ) ||
		base.endsWith( '_pickup_point' )
	) {
		return 'pickup_point';
	}

	return 'address';
};

const selectedShipbgRateDeliveryType = ( cartData ) => {
	const packages = cartData?.shippingRates || [];
	for ( const pkg of packages ) {
		const rates = pkg?.shipping_rates || [];
		const selected = rates.find(
			( rate ) =>
				rate?.selected &&
				String( rate?.rate_id || '' ).startsWith( 'shipbg_' )
		);
		const type = deliveryTypeFromRateId( selected?.rate_id || '' );
		if ( type ) {
			return type;
		}
	}

	return '';
};

const selectedShipbgRateCarrier = ( cartData ) => {
	const packages = cartData?.shippingRates || [];
	for ( const pkg of packages ) {
		const rates = pkg?.shipping_rates || [];
		const selected = rates.find(
			( rate ) =>
				rate?.selected &&
				String( rate?.rate_id || '' ).startsWith( 'shipbg_' )
		);
		const match = String( selected?.rate_id || '' ).match( /^shipbg_([^_]+)_/ );
		if ( match?.[ 1 ] ) {
			return match[ 1 ];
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

const customerAddressKey = ( address ) =>
	[
		address?.country || '',
		address?.postcode || '',
		address?.city || '',
		address?.address_1 || '',
	]
		.map( ( value ) => String( value ).trim().toLowerCase() )
		.join( '|' );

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

let shipbgDeliveryTypeIntent = '';
let shipbgPickupPointIntent = null;
let shipbgMapOpenIntent = Boolean( window.shipbgMapOpenIntent );
let shipbgMapQueryIntent = '';
let shipbgFinderQueryIntent = '';
let shipbgFinderResultsIntent = [];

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
	'.shipbg-toggle .wc-block-components-radio-control__option{flex:1;margin:0;}';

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

	const checkoutAddressKey = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const customer = cartStore?.getCustomerData?.() || {};
		return customerAddressKey(
			customer.shippingAddress || customer.billingAddress || {}
		);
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
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ selectedPoint, setSelectedPoint ] = useState( shipbgPickupPointIntent );
	const [ mapOpen, setMapOpen ] = useState( shipbgMapOpenIntent );
	const [ mapPoints, setMapPoints ] = useState( [] );
	const [ mapFocus, setMapFocus ] = useState( null );
	const [ mapView, setMapView ] = useState( 'list' );
	const [ mapQuery, setMapQuery ] = useState( shipbgMapQueryIntent );
	const [ mapSearchResults, setMapSearchResults ] = useState( [] );
	const mapNode = useRef( null );
	const mapSearchDebounce = useRef( null );
	const previousAddressKey = useRef( '' );
	const officePickGuard = useRef( { id: '', time: 0 } );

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

	const updatePickupPoint = ( point ) =>
		shipbgCartUpdate( {
			namespace: 'shipbg',
			data: {
				delivery_type: 'pickup_point',
				selected_pickup_point: {
					id: String( point.id ),
					carrier_point_id: String( point.carrier_point_id || point.id ),
					name: String( point.name ),
					carrier: String( point.carrier || '' ),
				},
			},
		} ).then( () => {
			const store = dispatch( 'wc/store/cart' );
			const rateId = rateIdForCarrier( String( point.carrier || '' ) );
			return store?.selectShippingRate && rateId
				? store.selectShippingRate( rateId )
			: undefined;
		} );

	const loadMapPointsNear = ( lat, lng, label = '' ) => {
		setMapFocus( { lat, lng, label } );

		return apiFetch( {
			url: `${ restBase() }pickup-points?lat=${ lat }&lng=${ lng }&radius_km=20${ recipientCountryParam() }`,
		} ).then( ( response ) => {
			const points = resolvePoints( response )
				.map( normalizePoint )
				.filter( ( p ) => p.id && p.lat !== null && p.lng !== null );
			setMapPoints( points );
			setMapSearchResults( [] );
			return points;
		} );
	};

	const closeMap = () => {
		rememberMapOpen( false );
		setMapOpen( false );
	};

	const clearPickupPoint = () => {
		shipbgPickupPointIntent = null;
		pickupPointReapplyCount.current = 0;
		setIntendedPickupPoint( null );
		setSelectedPoint( null );

		return shipbgCartUpdate( {
			namespace: 'shipbg',
			data: {
				delivery_type: 'pickup_point',
				selected_pickup_point: null,
			},
		} );
	};

	useEffect( () => {
		if ( checkoutAddressKey === '|||' ) {
			return;
		}

		if ( '' === previousAddressKey.current ) {
			previousAddressKey.current = checkoutAddressKey;
			return;
		}

		if ( previousAddressKey.current === checkoutAddressKey ) {
			return;
		}

		if ( updateInFlight ) {
			return;
		}

		previousAddressKey.current = checkoutAddressKey;

		if (
			'pickup_point' !== deliveryType ||
			( ! savedPoint && ! intendedPickupPoint )
		) {
			return;
		}

		track( clearPickupPoint() );
	}, [ checkoutAddressKey, deliveryType, savedPoint, intendedPickupPoint, updateInFlight ] ); // eslint-disable-line react-hooks/exhaustive-deps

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

	useEffect( () => {
		const point = intendedPickupPoint || savedPoint;
		const carrier = String( point?.carrier || '' );

		if ( 'pickup_point' !== deliveryType || ! carrier || updateInFlight ) {
			return;
		}

		if ( selectedRateCarrier === carrier ) {
			rateCarrierReapplyCount.current = 0;
			return;
		}

		if ( rateCarrierReapplyCount.current >= 2 ) {
			return;
		}

		const rateId = rateIdForCarrier( carrier );
		if ( ! rateId ) {
			return;
		}

		rateCarrierReapplyCount.current += 1;
		dispatch( 'wc/store/cart' )?.selectShippingRate?.( rateId );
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

	// Find the native per-carrier rate id (shipbg_<carrier>_<delivery_type>) for
	// a carrier among the rates the server emitted, so picking an office selects
	// the matching radio and the total updates.
	const rateIdForCarrier = ( carrier ) => {
		const cartData = dataSelect( 'wc/store/cart' )?.getCartData?.() || {};
		const packages = cartData?.shippingRates || [];
		const rates = packages[ 0 ]?.shipping_rates || [];
		const match = rates.find(
			( r ) => r?.rate_id?.indexOf( `shipbg_${ carrier }_` ) === 0
		);
		return match?.rate_id || '';
	};

	// ── delivery-type toggle ──────────────────────────────────────────────────
	const pushDeliveryType = ( type ) => {
		shipbgDeliveryTypeIntent = type;
		intentReapplyCount.current = 0;
		setIntendedDeliveryType( type );
		if ( 'address' === type ) {
			shipbgPickupPointIntent = null;
			pickupPointReapplyCount.current = 0;
			setIntendedPickupPoint( null );
			setSelectedPoint( null );
			shipbgFinderQueryIntent = '';
			shipbgFinderResultsIntent = [];
			setQuery( '' );
			setResults( [] );
		}
		syncDeliveryType( type );
	};

	// ── select a pickup point ───────────────────────────────────────────────
	const selectOffice = ( point ) => {
		shipbgDeliveryTypeIntent = 'pickup_point';
		intentReapplyCount.current = 0;
		rateCarrierReapplyCount.current = 0;
		setIntendedDeliveryType( 'pickup_point' );
		rememberPickupPoint( point );
		shipbgFinderQueryIntent = '';
		shipbgFinderResultsIntent = [];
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
			setResults( [] );
			setError( '' );
			setLoading( false );
			return;
		}

		const endpoint = `${ restBase() }pickup-points?query=${ encodeURIComponent( trimmed ) }${ recipientCountryParam() }`;
		const controller = new AbortController();
		abortRef.current = controller;

		setLoading( true );
		setError( '' );

		apiFetch( { url: endpoint, signal: controller.signal } )
			.then( ( response ) => {
				const points = resolvePoints( response )
					.map( normalizePoint )
					.filter( ( p ) => p.id );
				if ( shipbgFinderQueryIntent.trim() !== trimmed ) {
					return;
				}
				shipbgFinderResultsIntent = points;
				setResults( points );
				setLoading( false );
			} )
			.catch( ( err ) => {
				if ( err?.name === 'AbortError' ) {
					return;
				}
				if ( shipbgFinderQueryIntent.trim() !== trimmed ) {
					return;
				}
				shipbgFinderResultsIntent = [];
				setResults( [] );
				setLoading( false );
				setError(
					__( 'Could not load pickup points. Please try again.', 'shipbg-for-woocommerce' )
				);
			} );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const handleInputChange = ( e ) => {
		const val = e.target.value;
		shipbgFinderQueryIntent = val;
		setQuery( val );
		clearTimeout( debounceRef.current );
		if ( val.trim().length < 2 ) {
			shipbgFinderResultsIntent = [];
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
		if (
			shipbgFinderQueryIntent.trim().length >= 2 &&
			shipbgFinderResultsIntent.length === 0
		) {
			search( shipbgFinderQueryIntent );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// ── map: seed offices near the customer's shipping address ────────────────
	const loadMapPoints = useCallback( () => {
		// Prefer whatever the customer already searched (real points w/ coords).
		const fromSearch = results.filter( ( p ) => p.lat !== null && p.lng !== null );
		if ( fromSearch.length > 0 ) {
			setMapFocus( null );
			setMapPoints( fromSearch );
			return;
		}

		const addr = currentCustomerAddress();
		const q = String( addr.address_1 || '' ).trim();
		const city = String( addr.city || '' ).trim();

		if ( '' === q && '' === city ) {
			setMapPoints( [] );
			return;
		}

		apiFetch( { url: geocodeUrl( q || city, addr ) } )
			.then( ( geo ) => {
				const feat = ( geo?.data?.features || geo?.features || [] )[ 0 ];
				const coords = feat?.geometry?.coordinates || [];
				const lng = coords[ 0 ];
				const lat = coords[ 1 ];
				if ( typeof lat !== 'number' || typeof lng !== 'number' ) {
					setMapPoints( [] );
					return;
				}
				return loadMapPointsNear( lat, lng, q || city );
			} )
			.catch( () => setMapPoints( [] ) );
	}, [ results ] );

	const openMap = () => {
		const initialQuery = shipbgMapQueryIntent || checkoutMapQuery();

		rememberMapOpen( true );
		setMapView( 'list' );
		shipbgMapQueryIntent = initialQuery;
		setMapQuery( initialQuery );
		setMapSearchResults( [] );
		setMapOpen( true );
		Promise.resolve()
			.then( loadMapPoints )
			.catch( () => setMapPoints( [] ) );
	};

	const handleOpenMap = ( event ) => {
		event.preventDefault();
		event.stopPropagation();
		openMap();
	};

	// Modal smart-search: as the customer types, search offices by name/city
	// (debounced REST) and show them as a results dropdown — same behaviour as
	// the classic modal's smart search.
	const onMapSearch = ( value ) => {
		shipbgMapQueryIntent = value;
		setMapQuery( value );
		clearTimeout( mapSearchDebounce.current );
		const trimmed = value.trim();
		if ( trimmed.length < 2 ) {
			setMapSearchResults( [] );
			return;
		}
		mapSearchDebounce.current = setTimeout( () => {
			const geocodeRequest = apiFetch( { url: geocodeUrl( trimmed ) } )
				.then( ( geo ) =>
					( geo?.data?.features || geo?.features || [] )
						.map( normalizeAddressFeature )
						.filter( Boolean )
				)
				.catch( () => [] );

			const pickupRequest = apiFetch( {
				url: `${ restBase() }pickup-points?query=${ encodeURIComponent( trimmed ) }${ recipientCountryParam() }`,
			} )
				.then( ( response ) =>
					resolvePoints( response )
						.map( normalizePoint )
						.filter( ( p ) => p.id )
				)
				.catch( () => [] );

			Promise.all( [ geocodeRequest, pickupRequest ] ).then(
				( [ addresses, points ] ) => {
					setMapSearchResults( [ ...addresses, ...points ] );
				}
			);
		}, 350 );
	};

	// Enter / search button: geocode the typed address and load the offices
	// nearest to it onto the map + list (the classic modal's geocode path).
	const geocodeMapAddress = ( value ) => {
		const q = value.trim();
		if ( q === '' ) {
			return;
		}
		apiFetch( { url: geocodeUrl( q ) } )
			.then( ( geo ) => {
				const feat = ( geo?.data?.features || geo?.features || [] )[ 0 ];
				const coords = feat?.geometry?.coordinates || [];
				const lng = coords[ 0 ];
				const lat = coords[ 1 ];
				if ( typeof lat !== 'number' || typeof lng !== 'number' ) {
					return undefined;
				}
				const label = normalizeAddressFeature( feat, 0 )?.name || q;
				shipbgMapQueryIntent = label;
				setMapQuery( label );
				return loadMapPointsNear( lat, lng, label );
			} )
			.catch( () => undefined );
	};

	const pickFromMap = ( point ) => {
		selectOffice( point );
		closeMap();
	};

	const activateMapSearchResult = ( result ) => {
		if ( 'address' === result.kind ) {
			shipbgMapQueryIntent = result.name;
			setMapQuery( result.name );
			setMapSearchResults( [] );
			loadMapPointsNear( result.lat, result.lng, result.name );
			return;
		}

		pickFromMap( result );
	};

	const handleMapSearchResult = ( event, result ) => {
		event.preventDefault();
		event.stopPropagation();
		activateMapSearchResult( result );
	};

	// Render the Leaflet map (plugin's bundled global L) when the modal opens.
	useEffect( () => {
		const L = window.L;
		if ( ! mapOpen || ! L || ! mapNode.current ) {
			return undefined;
		}
		const map = L.map( mapNode.current ).setView( [ 42.73, 25.48 ], 7 );
		L.tileLayer( 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
			attribution: '© OpenStreetMap',
		} ).addTo( map );

		const bounds = [];
		// Carrier-icon pins, 1:1 with classic checkout's MapModal.buildPinIcon:
		// a divIcon wrapping the carrier logo (the bundled Leaflet ships no
		// marker PNGs, so the icon image carries the pin).
		const buildCustomerIcon = () =>
			L.divIcon( {
				className: 'shipbg-customer-marker',
				html: '<div class="shipbg-pulse-ring"></div><div class="shipbg-pulse-dot"></div>',
				iconSize: [ 24, 24 ],
				iconAnchor: [ 12, 12 ],
			} );

		const buildPinIcon = ( iconSrc ) => {
			if ( ! iconSrc ) {
				return new L.Icon.Default();
			}
			return L.divIcon( {
				className: 'shipbg-carrier-pin',
				html:
					'<div class="shipbg-pin-body"><img src="' +
					iconSrc +
					'" alt=""></div><div class="shipbg-pin-tip"></div>',
				iconSize: [ 36, 44 ],
				iconAnchor: [ 18, 44 ],
				popupAnchor: [ 0, -44 ],
			} );
		};

		if ( mapFocus ) {
			const marker = L.marker( [ mapFocus.lat, mapFocus.lng ], {
				icon: buildCustomerIcon(),
				zIndexOffset: 1000,
			} ).addTo( map );

			if ( mapFocus.label ) {
				marker.bindTooltip( mapFocus.label, {
					permanent: true,
					direction: 'top',
					offset: [ 0, -12 ],
					className: 'shipbg-customer-tooltip',
				} );
			}

			bounds.push( [ mapFocus.lat, mapFocus.lng ] );
		}

		mapPoints.forEach( ( p ) => {
			const m = L.marker( [ p.lat, p.lng ], {
				icon: buildPinIcon( carrierIcon( p.carrier ) ),
			} )
				.addTo( map )
				.bindPopup( `${ carrierLabel( p.carrier ) } · ${ p.name }` );
			m.on( 'click', () => {
				selectOffice( p );
				closeMap();
			} );
			bounds.push( [ p.lat, p.lng ] );
		} );

		if ( bounds.length > 0 ) {
			map.fitBounds( bounds, { padding: [ 40, 40 ], maxZoom: mapFocus ? 15 : 13 } );
		}
		// Recalc size once laid out — and again whenever the modal switches to
		// the map tab (the canvas is display:none under the list tab on mobile,
		// so Leaflet must re-measure when it becomes visible).
		setTimeout( () => map.invalidateSize(), 50 );
		return () => map.remove();
	}, [ mapOpen, mapPoints, mapFocus, mapView ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// ── render ──────────────────────────────────────────────────────────────
	return (
		<>
			{ isUpdating && (
				<div
					data-testid="shipbg-rates-spinner"
					className="shipbg-rates-spinner"
					role="status"
					aria-live="polite"
					style={ {
						position: 'absolute',
						inset: 0,
						zIndex: 5,
						background: 'rgba(255,255,255,0.6)',
						display: 'flex',
						alignItems: 'center',
						justifyContent: 'center',
					} }
				>
					<Spinner />
					<span className="screen-reader-text">
						{ __( 'Loading rates…', 'shipbg-for-woocommerce' ) }
					</span>
				</div>
			) }

			{ /* Delivery-type toggle — native RadioControl, side by side. */ }
			<div className="shipbg-toggle" data-testid="shipbg-delivery-toggle">
				<RadioControl
					selected={ deliveryType }
					disabled={ isUpdating }
					onChange={ pushDeliveryType }
					options={ [
						{ value: 'address', label: __( 'To address', 'shipbg-for-woocommerce' ) },
						{ value: 'pickup_point', label: __( 'To pickup point', 'shipbg-for-woocommerce' ) },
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
								{ __( 'Preferred pickup office', 'shipbg-for-woocommerce' ) } *
							</label>
							<input
								id="shipbg-fallback-office-input"
								type="text"
								className="shipbg-pickup-selector__input wc-block-components-text-input"
								placeholder={ __( 'e.g. Sofia, Econt office ul. Ivan Vazov 5', 'shipbg-for-woocommerce' ) }
								defaultValue={ savedPoint?.name || '' }
								onChange={ ( e ) => {
									const v = e.target.value;
									clearTimeout( debounceRef.current );
									debounceRef.current = setTimeout( () => handleFallbackOffice( v ), 400 );
								} }
								autoComplete="off"
							/>
							<p className="shipbg-pickup-selector__status">
								{ __( 'Our system is temporarily offline. Type the carrier office where you want to collect your parcel.', 'shipbg-for-woocommerce' ) }
							</p>
						</div>
					) : (
						<>
							<div style={ { display: 'flex', gap: '6px', alignItems: 'stretch' } }>
								<input
									type="text"
									className="shipbg-pickup-selector__input wc-block-components-text-input"
									placeholder={ __( 'Search by city or office name…', 'shipbg-for-woocommerce' ) }
									value={ query }
									onChange={ handleInputChange }
									autoComplete="off"
									style={ { flex: 1, padding: '10px 12px', border: '1px solid #c3c4c7', borderRadius: '4px' } }
								/>
								<button
									type="button"
									data-testid="shipbg-map-btn"
									onClick={ handleOpenMap }
									onMouseDown={ ( event ) => {
										event.preventDefault();
										event.stopPropagation();
									} }
									disabled={ isUpdating }
									aria-label={ __( 'Browse offices on map', 'shipbg-for-woocommerce' ) }
									title={ __( 'Browse offices on map', 'shipbg-for-woocommerce' ) }
									style={ {
										flex: '0 0 auto',
										display: 'flex',
										alignItems: 'center',
										justifyContent: 'center',
										padding: '0 12px',
										border: '1px solid #c3c4c7',
										borderRadius: '4px',
										background: '#fff',
										color: '#1e1e1e',
										cursor: isUpdating ? 'not-allowed' : 'pointer',
										opacity: isUpdating ? 0.6 : 1,
									} }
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

							{ loading && (
								<p className="shipbg-pickup-selector__status">
									{ __( 'Searching…', 'shipbg-for-woocommerce' ) }
								</p>
							) }

							{ error && (
								<p className="shipbg-pickup-selector__error">{ error }</p>
							) }

							{ ! loading && ! error && results.length === 0 && query.trim().length >= 2 && (
								<p className="shipbg-pickup-selector__status">
									{ __( 'No pickup points found.', 'shipbg-for-woocommerce' ) }
								</p>
							) }

							{ results.length > 0 && (
								<div
									data-testid="shipbg-office-results"
									className="shipbg-office-results"
								>
									{ results.map( ( point ) => (
										<button
											key={ point.id }
											type="button"
											className="shipbg-search-result-item"
											data-testid="shipbg-pickup-result"
											onMouseDown={ ( event ) =>
												pickOfficeFromResult( event, point )
											}
											onClick={ ( event ) =>
												pickOfficeFromResult( event, point )
											}
											onKeyDown={ ( event ) => {
												if (
													'Enter' === event.key ||
													' ' === event.key
												) {
													pickOfficeFromResult( event, point );
												}
											} }
										>
											<span className="shipbg-search-result-icon">
												{ carrierIcon( point.carrier ) ? (
													<img
														src={ carrierIcon( point.carrier ) }
														alt=""
													/>
												) : (
													<span aria-hidden="true">[]</span>
												) }
											</span>
											<span className="shipbg-search-result-body">
												<span className="shipbg-search-result-name">
													{ `${ carrierLabel( point.carrier ) } · ${ point.name }` }
												</span>
												<span className="shipbg-search-result-detail">
													{ point.address }
												</span>
											</span>
										</button>
									) ) }
								</div>
							) }

							{ mapOpen && (
								<div
									id="shipbg-map-modal"
									className="shipbg-map-modal"
									role="dialog"
									aria-modal="true"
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
												<h3 id="shipbg-map-modal-title">
													{ __( 'Select a pickup point', 'shipbg-for-woocommerce' ) }
												</h3>
												<button
													type="button"
													className="shipbg-map-close"
													aria-label={ __( 'Close', 'shipbg-for-woocommerce' ) }
													onClick={ closeMap }
												>
													×
												</button>
											</div>
											<div className="shipbg-map-smart-search">
												<span className="shipbg-smart-search-icon" aria-hidden="true">🔍</span>
												<input
													type="text"
													className="shipbg-smart-search-input"
													placeholder={ __( 'Search office or type an address…', 'shipbg-for-woocommerce' ) }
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
												>
													{ __( 'Search', 'shipbg-for-woocommerce' ) }
												</button>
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
																	<span className="shipbg-search-result-detail">{ p.address }</span>
																</span>
															</button>
														) ) }
													</div>
												) }
											</div>
										</div>
										<div className="shipbg-map-toggle">
											<button
												type="button"
												className={ `shipbg-toggle-list${ mapView === 'list' ? ' active' : '' }` }
												data-view="list"
												onClick={ () => setMapView( 'list' ) }
											>
												📋 { __( 'List', 'shipbg-for-woocommerce' ) }
											</button>
											<button
												type="button"
												className={ `shipbg-toggle-map${ mapView === 'map' ? ' active' : '' }` }
												data-view="map"
												onClick={ () => setMapView( 'map' ) }
											>
												🗺️ { __( 'Map', 'shipbg-for-woocommerce' ) }
											</button>
										</div>
										<div className="shipbg-map-body" data-view={ mapView }>
											<div className="shipbg-map-sidebar">
												<div className="shipbg-map-points-list">
													{ mapPoints.length === 0 ? (
														<p className="shipbg-map-empty">
															{ __( 'Search an office or type your address to see nearby pickup points.', 'shipbg-for-woocommerce' ) }
														</p>
													) : (
														mapPoints.map( ( p ) => {
															const isSel = selectedPoint?.id === p.id;
															return (
																<div
																	key={ p.id }
																	className={ `shipbg-point-item${ isSel ? ' selected' : '' }` }
																	data-id={ p.id }
																	data-testid="shipbg-point-item"
																>
																	<div className="point-name">{ p.name }</div>
																	<div className="point-address">{ p.address }</div>
																	<div className="point-type">
																		{ carrierIcon( p.carrier ) ? (
																			<img
																				className="shipbg-point-item__icon"
																				src={ carrierIcon( p.carrier ) }
																				width="16"
																				height="16"
																				alt=""
																			/>
																		) : null }
																		{ carrierLabel( p.carrier ) }
																	</div>
																	{ isSel ? (
																		<div className="shipbg-point-selected-btn">✓ { __( 'Selected', 'shipbg-for-woocommerce' ) }</div>
																	) : (
																		<button
																			type="button"
																			className="shipbg-point-select-btn"
																			data-testid="shipbg-map-office"
																			data-carrier={ p.carrier }
																			onClick={ () => pickFromMap( p ) }
																		>
																			{ __( 'Select', 'shipbg-for-woocommerce' ) }
																		</button>
																	) }
																</div>
															);
														} )
													) }
												</div>
											</div>
											<div className="shipbg-map-canvas" ref={ mapNode } />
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
