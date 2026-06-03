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
 * Injects the field into the existing General section of the ShipBG
 * settings page via the `shipbg_general_settings` filter, just before the
 * section terminator so it sits at the end of the General settings list.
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

	/**
	 * Register the settings injection on the General section.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_filter( 'shipbg_general_settings', array( $this, 'inject_into_general' ) );
	}

	/**
	 * Insert the checkout-mode field into the General section, immediately
	 * before its sectionend terminator. When the terminator isn't present
	 * (custom override etc.) we append at the end.
	 *
	 * @param  array<int, array<string, mixed>> $settings  Current General settings.
	 * @return array<int, array<string, mixed>>
	 */
	public function inject_into_general( $settings ): array {
		$settings = is_array( $settings ) ? $settings : array();
		$field    = $this->build_field();

		foreach ( $settings as $index => $entry ) {
			if ( is_array( $entry ) && isset( $entry['type'] ) && 'sectionend' === $entry['type'] ) {
				return array_merge(
					array_slice( $settings, 0, $index ),
					array( $field ),
					array_slice( $settings, $index )
				);
			}
		}

		$settings[] = $field;

		return $settings;
	}

	/**
	 * Build the checkout-mode select field definition.
	 *
	 * @return array<string, mixed>
	 */
	private function build_field(): array {
		return array(
			'id'                => self::OPTION_KEY,
			'title'             => \__( 'Checkout experience', 'shipbg-for-woocommerce' ),
			'desc'              => \__( 'Classic keeps today\'s overlay picker. Optimized mode is coming soon and is temporarily unavailable in this plugin version.', 'shipbg-for-woocommerce' ),
			'type'              => 'select',
			'default'           => self::MODE_CLASSIC,
			'desc_tip'          => false,
			'custom_attributes' => array(
				'disabled' => 'disabled',
			),
			'options'           => array(
				self::MODE_CLASSIC   => \__( 'Classic — overlay picker (recommended)', 'shipbg-for-woocommerce' ),
				self::MODE_OPTIMIZED => \__( 'Optimized — coming soon', 'shipbg-for-woocommerce' ),
			),
		);
	}
}
