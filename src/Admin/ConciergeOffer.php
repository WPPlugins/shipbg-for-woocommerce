<?php
/**
 * ConciergeOffer file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.7.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared admin concierge onboarding offer.
 */
class ConciergeOffer {

	/**
	 * Render the contact dialog the wizard opens from a carrier problem.
	 *
	 * @return void
	 */
	public static function render_dialog(): void {
		$state      = array(
			'email' => self::prefill_email(),
			'phone' => self::prefill_phone(),
		);
		$plugin_dir = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		require $plugin_dir . 'templates/admin/partials/concierge-offer.php';
	}

	/**
	 * Get a real admin/user email for prefilling the request form.
	 */
	private static function prefill_email(): string {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( $user instanceof \WP_User && is_email( $user->user_email ) ) {
			return $user->user_email;
		}

		$email = get_option( 'admin_email', '' );

		return is_string( $email ) && is_email( $email ) ? $email : '';
	}

	/**
	 * Get a real WooCommerce/WordPress user phone for prefilling the request form.
	 */
	private static function prefill_phone(): string {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( ! $user instanceof \WP_User || 0 === (int) $user->ID ) {
			return '';
		}

		$phone = get_user_meta( (int) $user->ID, 'billing_phone', true );

		return is_string( $phone ) ? $phone : '';
	}
}
