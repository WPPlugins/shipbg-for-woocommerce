<?php
/**
 * SenderSettings file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

defined( 'ABSPATH' ) || exit;

/**
 * Legacy sender settings shim.
 *
 * Physical sender addresses are stored per carrier account in the backend
 * (`courier_accounts.settings.sender`). The class remains only for older
 * constructor signatures that still accept a SenderSettings dependency.
 *
 * @since 1.0.0
 */
class SenderSettings {

	/**
	 * Return no global sender address.
	 *
	 * Checkout and label creation resolve sender details from the selected
	 * backend carrier account, not from WordPress options.
	 *
	 * @return array<string, mixed>
	 */
	public function get_sender_address(): array {
		return array();
	}
}
