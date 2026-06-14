import { extensionCartUpdate } from '@woocommerce/blocks-checkout';

/**
 * Send ShipBG extension data to the server and receive an updated cart.
 *
 * Delegates to WC Blocks' `extensionCartUpdate` with
 * `overwriteDirtyCustomerData: false` (the WC default): the recalculated
 * shipping rates / totals / extensions in the response ARE applied, but the
 * response's customer address does NOT overwrite the address the customer is
 * still entering. Overwriting it (the previous `true`) wiped the in-progress
 * shipping address whenever the delivery-type toggle or office picker fired
 * before the address had been pushed to the server — the customer then saw
 * "Please enter a valid address" at Place Order. This mirrors the payment-
 * method watcher in checkout-block.js, which strips shipping/billing address
 * from the cart response before dispatch for the same reason.
 *
 * @param {Object} args  Same shape as extensionCartUpdate({ namespace, data }).
 * @return {Promise}     Resolves with the cart response.
 */
const shipbgCartUpdate = ( args ) =>
	extensionCartUpdate( { ...args, overwriteDirtyCustomerData: false } );

export default shipbgCartUpdate;
