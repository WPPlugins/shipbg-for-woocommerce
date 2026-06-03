import { extensionCartUpdate } from '@woocommerce/blocks-checkout';

/**
 * Send ShipBG extension data to the server and receive an updated cart.
 *
 * Delegates to WC Blocks' `extensionCartUpdate` with
 * `overwriteDirtyCustomerData: true` so the full cart response
 * (including recalculated shipping rates) is always dispatched to
 * the store — even when the customer is mid-edit on the address form.
 *
 * @param {Object} args  Same shape as extensionCartUpdate({ namespace, data }).
 * @return {Promise}     Resolves with the cart response.
 */
const shipbgCartUpdate = ( args ) =>
	extensionCartUpdate( { ...args, overwriteDirtyCustomerData: true } );

export default shipbgCartUpdate;
