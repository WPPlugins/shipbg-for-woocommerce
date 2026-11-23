/**
 * Keeps the Checkout block's shipping step the same height while Woo reloads rates.
 *
 * WooCommerce swaps the whole shipping rates control for a skeleton of
 * `rows x ~52px` whenever the rates reload (an address edit, a rate selection).
 * ShipBG renders its toggle, office finder and rate list inside that control, so
 * all of it is unmounted for the duration and everything below the shipping step
 * moves twice. The skeleton cannot be resized from React: ShipBG's own UI is gone
 * while it shows. So the height of the control is remembered in a CSS custom
 * property on the root element, and the skeleton is given that height by CSS.
 *
 * Plain module without WordPress imports so tests/js can load it directly.
 */

export const RESERVED_HEIGHT_PROPERTY = '--shipbg-shipping-options-height';

// The element WooCommerce replaces with the skeleton: the child of the shipping
// step's content area that holds the rates control.
export const SWAP_TARGET_SELECTOR =
	'.wc-block-components-checkout-step__content > *';

export const reservedHeightValue = ( height ) =>
	Number.isFinite( height ) && height > 0
		? `${ Math.ceil( height ) }px`
		: null;

export const swapTargetFor = ( element ) =>
	element ? element.closest( SWAP_TARGET_SELECTOR ) : null;

/**
 * Starts remembering the height of the element Woo will swap for its skeleton.
 *
 * The property is left in place when tracking stops: tracking stops because Woo
 * unmounted the control, which is exactly when the skeleton needs the value.
 *
 * @param {Element}              element  Any element rendered inside the rates control.
 * @param {Element}              root     Element that carries the custom property.
 * @param {typeof ResizeObserver} Observer ResizeObserver constructor.
 * @return {Function} Stops observing.
 */
export const trackReservedHeight = ( element, root, Observer ) => {
	const target = swapTargetFor( element );
	if ( ! target ) {
		return () => {};
	}

	const remember = () => {
		const value = reservedHeightValue(
			target.getBoundingClientRect().height
		);
		if ( value ) {
			root.style.setProperty( RESERVED_HEIGHT_PROPERTY, value );
		}
	};

	remember();
	const observer = new Observer( remember );
	observer.observe( target );

	return () => observer.disconnect();
};
