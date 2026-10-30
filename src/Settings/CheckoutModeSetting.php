<?php
/**
 * CheckoutModeSetting file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checkout mode toggle.
 *
 * Backs the `shipbg_checkout_mode` WP option which selects between the
 * existing overlay-picker checkout (classic, default) and the native-rate-
 * restyle checkout introduced in Phase 2 of the optimized-checkout plan
 * (optimized, opt-in).
 *
 * @since 1.0.0
 */
class CheckoutModeSetting {

	public const OPTION_KEY     = 'shipbg_checkout_mode';
	public const MODE_CLASSIC   = 'classic';
	public const MODE_OPTIMIZED = 'optimized';

	/**
	 * Get the currently selected mode.
	 *
	 * Defaults to classic. Anything other than the optimized sentinel is
	 * treated as classic so legacy values never accidentally engage the
	 * optimized rendering path.
	 *
	 * @return string
	 */
	public static function get_mode(): string {
		$mode = (string) \get_option( self::OPTION_KEY, self::MODE_CLASSIC );

		/**
	 * Filters the active checkout mode. Lets a site/theme engage the
	 * enhanced engine without changing the saved merchant setting.
		 *
		 * @param string $mode Either 'classic' or 'optimized'.
		 */
		$mode = (string) \apply_filters( 'shipbg_checkout_mode', $mode );

		return self::MODE_OPTIMIZED === $mode ? self::MODE_OPTIMIZED : self::MODE_CLASSIC;
	}

	/**
	 * Convenience: is the optimized mode currently engaged?
	 *
	 * @return bool
	 */
	public static function is_optimized(): bool {
		return self::MODE_OPTIMIZED === self::get_mode();
	}
}
