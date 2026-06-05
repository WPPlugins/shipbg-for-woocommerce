import {
	ExperimentalOrderShippingPackages,
} from '@woocommerce/blocks-checkout';
import shipbgCartUpdate from './utils/shipbg-cart-update';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, useSelect } from '@wordpress/data';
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

// ---------------------------------------------------------------------------
// Normalise a raw pickup-point object from the REST response
// ---------------------------------------------------------------------------

const normalizePoint = ( item ) => {
	const city = String( item?.city ?? '' );
	const address = String( item?.address ?? '' );
	const fullAddress = ( city ? city + ', ' : '' ) + address;
	return {
		id: String( item?.id ?? '' ),
		carrier_point_id: String( item?.carrier_point_id ?? '' ),
		name: String( item?.name ?? '' ),
		address: fullAddress.trim().replace( /^,\s*/, '' ),
		carrier: String( item?.carrier ?? '' ),
	};
};

const resolvePoints = ( response ) =>
	Array.isArray( response?.data?.items ) ? response.data.items : [];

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

		apiFetch( {
			path: '/wc/store/v1/cart/extensions',
			method: 'POST',
			data: {
				namespace: 'shipbg',
				data: { payment_method: activePaymentMethod },
			},
		} ).then( ( cart ) => {
			const { shipping_address, billing_address, ...rest } = cart;
			dispatch( 'wc/store/cart' ).receiveCart( rest );
		} ).catch( () => {} );
	}, [ activePaymentMethod ] );

	// ── shipping rate gate ──────────────────────────────────────────────────
	const selectedShippingRate = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const cartData = cartStore?.getCartData?.() || {};
		const packages = cartData?.shippingRates || [];
		const rates = packages[ 0 ]?.shipping_rates || [];
		return rates.find( ( r ) => r?.selected ) || null;
	}, [] );

	const isPickupPointMethod =
		selectedShippingRate?.rate_id?.includes( 'shipbg_pickup_point' ) ??
		false;

	// ── extension data (currently-saved pickup point) ──────────────────────
	const shipbgExtension = useSelect( ( select ) => {
		const cartStore = select( 'wc/store/cart' );
		const cartData = cartStore?.getCartData?.() || {};
		return cartData.extensions?.shipbg || {};
	}, [] );

	const savedPoint = shipbgExtension.selected_pickup_point || null;

	const isFallback = Boolean( shipbgExtension.is_fallback );

	// ── local state ─────────────────────────────────────────────────────────
	const [ query, setQuery ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ selectedPoint, setSelectedPoint ] = useState( null );

	// Sync selectedPoint from saved extension data on mount / after cart update
	useEffect( () => {
		if ( savedPoint?.id && ! selectedPoint ) {
			setSelectedPoint( savedPoint );
		}
	}, [ savedPoint ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// ── debounced search ────────────────────────────────────────────────────
	const debounceRef = useRef( null );
	const abortRef = useRef( null );

	const search = useCallback( ( searchQuery ) => {
		// Cancel previous pending fetch
		if ( abortRef.current ) {
			abortRef.current.abort();
		}

		const trimmed = searchQuery.trim();

		if ( trimmed.length < 2 ) {
			setResults( [] );
			setError( '' );
			setLoading( false );
			return;
		}

		const restBase = String( shipbgSettings?.rest_url || '' ).replace(
			/\/?$/,
			'/'
		);
		const endpoint = `${ restBase }pickup-points?query=${ encodeURIComponent( trimmed ) }`;

		const controller = new AbortController();
		abortRef.current = controller;

		setLoading( true );
		setError( '' );

		apiFetch( { url: endpoint, signal: controller.signal } )
			.then( ( response ) => {
				const points = resolvePoints( response )
					.map( normalizePoint )
					.filter( ( p ) => p.id );
				setResults( points );
				setLoading( false );
			} )
			.catch( ( err ) => {
				if ( err?.name === 'AbortError' ) return;
				setResults( [] );
				setLoading( false );
				setError(
					__(
						'Could not load pickup points. Please try again.',
						'shipbg-for-woocommerce'
					)
				);
			} );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const handleInputChange = ( e ) => {
		const val = e.target.value;
		setQuery( val );

		clearTimeout( debounceRef.current );
		debounceRef.current = setTimeout( () => search( val ), 400 );
	};

	// ── fallback free-text submit ───────────────────────────────────────────
	const handleFallbackOffice = ( value ) => {
		shipbgCartUpdate( {
			namespace: 'shipbg',
			data: {
				delivery_type: 'pickup_point',
				selected_pickup_point: {
					id: '',
					carrier_point_id: '',
					name: String( value ),
					carrier: String( selectedShippingRate?.rate_id || '' )
						.replace( /^shipbg_/, '' )
						.replace( /_office$/, '' ),
				},
			},
		} );
	};

	// ── select a pickup point ───────────────────────────────────────────────
	const handleSelect = ( point ) => {
		setSelectedPoint( point );
		setResults( [] );
		setQuery( '' );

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
		} );
	};

	// ── render ──────────────────────────────────────────────────────────────
	if ( ! isPickupPointMethod ) {
		return null;
	}

	if ( isFallback ) {
		return (
			<div className="shipbg-pickup-selector shipbg-pickup-selector--fallback" data-testid="shipbg-fallback-office">
				<label className="shipbg-pickup-selector__label" htmlFor="shipbg-fallback-office-input">
					{ __( 'Preferred pickup office', 'shipbg-for-woocommerce' ) } *
				</label>
				<input
					id="shipbg-fallback-office-input"
					type="text"
					className="shipbg-pickup-selector__input"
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
		);
	}

	return (
		<div className="shipbg-pickup-selector">
			<p className="shipbg-pickup-selector__label">
				{ __( 'Search for a pickup point', 'shipbg-for-woocommerce' ) }
			</p>

			{ /* Selected point badge */ }
			{ selectedPoint?.name && (
				<div className="shipbg-pickup-selector__selected">
					<span className="shipbg-pickup-selector__selected-icon">
						✓
					</span>
				<span className="shipbg-pickup-selector__selected-name">
					{ selectedPoint.name }{ selectedPoint.carrier ? ` (${ selectedPoint.carrier.charAt( 0 ).toUpperCase() + selectedPoint.carrier.slice( 1 ) })` : '' }
				</span>
				{ selectedPoint.address && (
					<span className="shipbg-pickup-selector__selected-address">
						{ selectedPoint.address }
					</span>
				) }
					<button
						type="button"
						className="shipbg-pickup-selector__change"
						onClick={ () => setSelectedPoint( null ) }
					>
						{ __( 'Change', 'shipbg-for-woocommerce' ) }
					</button>
				</div>
			) }

			{ /* Search input */ }
			{ ! selectedPoint && (
				<>
					<input
						type="text"
						className="shipbg-pickup-selector__input"
						placeholder={ __(
							'Type city or address…',
							'shipbg-for-woocommerce'
						) }
						value={ query }
						onChange={ handleInputChange }
						autoComplete="off"
					/>

					{ loading && (
						<p className="shipbg-pickup-selector__status">
							{ __( 'Searching…', 'shipbg-for-woocommerce' ) }
						</p>
					) }

					{ error && (
						<p className="shipbg-pickup-selector__error">
							{ error }
						</p>
					) }

					{ ! loading && ! error && results.length === 0 && query.trim().length >= 2 && (
						<p className="shipbg-pickup-selector__status">
							{ __(
								'No pickup points found.',
								'shipbg-for-woocommerce'
							) }
						</p>
					) }

					{ results.length > 0 && (
						<ul className="shipbg-pickup-selector__results" role="listbox">
							{ results.map( ( point ) => (
								<li key={ point.id } role="option">
									<button
										type="button"
										className="shipbg-pickup-selector__result-item"
										onClick={ () => handleSelect( point ) }
									>
								<span className="shipbg-pickup-selector__result-name">
									{ point.name }{ point.carrier ? ` (${ point.carrier.charAt( 0 ).toUpperCase() + point.carrier.slice( 1 ) })` : '' }
								</span>
								{ point.address && (
									<span className="shipbg-pickup-selector__result-address">
										{ point.address }
									</span>
								) }
									</button>
								</li>
							) ) }
						</ul>
					) }
				</>
			) }
		</div>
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
