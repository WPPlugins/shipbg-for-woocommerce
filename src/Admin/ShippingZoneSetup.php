<?php
/**
 * ShippingZoneSetup file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Handles shipping-zone coverage checks and one-click setup.
 *
 * @since 1.0.0
 */
class ShippingZoneSetup {

	const OPTION_SHOW_PROMPT = 'shipbg_show_shipping_zone_prompt';
	const OPTION_SETUP_DONE  = 'shipbg_shipping_zone_setup_done';
	const NOTICE_ID          = 'shipping_zone_setup';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'shipbg_connected', array( $this, 'on_connected' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );
	}

	/**
	 * Enable the setup prompt when any configured shipping country is uncovered.
	 *
	 * @param array<string, mixed> $result Connection result.
	 * @return void
	 */
	public function on_connected( array $result ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( self::is_configured() ) {
			update_option( self::OPTION_SETUP_DONE, 'yes' );
			return;
		}

		if ( 'yes' !== get_option( self::OPTION_SETUP_DONE ) ) {
			update_option( self::OPTION_SHOW_PROMPT, 'yes' );
		}
	}

	/**
	 * Render the setup notice if needed.
	 *
	 * @return void
	 */
	public function maybe_show_notice(): void {
		if ( 'yes' !== get_option( self::OPTION_SHOW_PROMPT ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) || DismissibleNotices::is_dismissed( self::NOTICE_ID ) ) {
			return;
		}

		$coverage = self::coverage();

		wp_enqueue_script(
			'shipbg-rest-client',
			plugins_url( 'assets/js/utils/rest-client.js', SHIPBG_PLUGIN_FILE ),
			array( 'jquery' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			array(
				'base_url'   => rest_url( 'shipbg/v1/' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		wp_register_script( 'shipbg-shipping-zone-setup', false, array( 'shipbg-rest-client' ), SHIPBG_VERSION, true );
		wp_enqueue_script( 'shipbg-shipping-zone-setup' );
		DismissibleNotices::enqueue_assets();

		$script = '(function($){'
			. '$("#shipbg-setup-zone-btn").on("click",function(){'
			. 'var $btn=$(this);'
			. 'var $status=$("#shipbg-zone-setup-status");'
			. '$btn.prop("disabled",true).text(' . wp_json_encode( __( 'Setting up...', 'shipbg-for-woocommerce' ) ) . ');'
			. 'window.ShipBGRestClient.post("shipping-zone",{}).then(function(response){'
			. 'if(response.success){'
			. '$status.html("<span style=\"color: #00a32a; font-weight: 600;\">"+response.data.message+"</span>");'
			. '$("#shipbg-shipping-zone-notice").delay(3000).fadeOut(400);'
			. 'return;'
			. '}'
			. '$status.html("<span style=\"color: #d63638;\">"+response.data.message+"</span>");'
			. '$btn.prop("disabled",false).text(' . wp_json_encode( __( 'Enable ShipBG Shipping', 'shipbg-for-woocommerce' ) ) . ');'
			. '}).catch(function(response){'
			. '$status.html("<span style=\"color: #d63638;\">"+(response.message||"' . esc_js( __( 'Request failed. Please try again.', 'shipbg-for-woocommerce' ) ) . '")+"</span>");'
			. '$btn.prop("disabled",false).text(' . wp_json_encode( __( 'Enable ShipBG Shipping', 'shipbg-for-woocommerce' ) ) . ');'
			. '});'
			. '});'
			. '$("#shipbg-skip-zone-setup-btn").on("click",function(){'
			. 'window.ShipBGRestClient.post("shipping-zone/skip",{});'
			. '$("#shipbg-shipping-zone-notice").fadeOut(200);'
			. '});'
			. '})(jQuery);';

		wp_add_inline_script( 'shipbg-shipping-zone-setup', $script );
		?>
		<div class="notice notice-info is-dismissible" id="shipbg-shipping-zone-notice" <?php echo wp_kses_post( DismissibleNotices::container_attrs( self::NOTICE_ID ) ); ?>>
			<p>
				<strong><?php esc_html_e( 'ShipBG shipping-zone coverage is incomplete.', 'shipbg-for-woocommerce' ); ?></strong>
				<?php if ( ! empty( $coverage['uncovered_country_names'] ) ) : ?>
					<?php
					printf(
						/* translators: %s: comma-separated country names. */
						esc_html__( 'ShipBG is not active in the WooCommerce zones matched for: %s.', 'shipbg-for-woocommerce' ),
						'<strong>' . esc_html( implode( ', ', $coverage['uncovered_country_names'] ) ) . '</strong>'
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'WooCommerce has no shipping countries configured.', 'shipbg-for-woocommerce' ); ?>
				<?php endif; ?>
			</p>
			<p style="margin-top: 10px;">
				<button type="button" class="button button-primary" id="shipbg-setup-zone-btn">
					<?php esc_html_e( 'Enable ShipBG Shipping', 'shipbg-for-woocommerce' ); ?>
				</button>
				<button type="button" class="button button-secondary" id="shipbg-skip-zone-setup-btn" style="margin-left: 8px;">
					<?php esc_html_e( 'I\'ll set it up manually', 'shipbg-for-woocommerce' ); ?>
				</button>
				<span id="shipbg-zone-setup-status" style="margin-left: 12px;"></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Add or enable ShipBG in every zone matched by a configured destination.
	 *
	 * @since 1.0.0
	 * @return array<string, mixed>|\WP_Error Success data or error.
	 */
	public static function setup_zone() {
		$coverage = self::coverage();
		if ( 0 === $coverage['target_country_count'] ) {
			return new \WP_Error(
				'no_shipping_countries',
				__( 'Configure at least one WooCommerce shipping country before enabling ShipBG.', 'shipbg-for-woocommerce' )
			);
		}

		$instance = new self();
		$changed  = array();

		foreach ( $coverage['uncovered_zone_ids'] as $zone_id ) {
			$zone = new \WC_Shipping_Zone( $zone_id );
			if ( $instance->enable_shipbg_in_zone( $zone ) ) {
				$changed[] = $zone->get_zone_name();
			}
		}

		$verified = self::coverage();
		if ( ! $verified['configured'] ) {
			return new \WP_Error(
				'shipping_zone_setup_failed',
				__( 'ShipBG could not be enabled in every configured WooCommerce shipping zone.', 'shipbg-for-woocommerce' ),
				array( 'uncovered_countries' => $verified['uncovered_country_codes'] )
			);
		}

		delete_option( self::OPTION_SHOW_PROMPT );
		update_option( self::OPTION_SETUP_DONE, 'yes' );

		if ( empty( $changed ) ) {
			return array( 'message' => __( 'ShipBG shipping is already configured for every shipping country.', 'shipbg-for-woocommerce' ) );
		}

		return array(
			'message' => sprintf(
				/* translators: %s: comma-separated list of zone names. */
				__( 'ShipBG enabled in: %s.', 'shipbg-for-woocommerce' ),
				implode( ', ', array_unique( $changed ) )
			),
		);
	}

	/**
	 * Mark the automatic setup prompt as intentionally skipped.
	 *
	 * @return array<string, string> Success data.
	 */
	public static function skip_automatic_setup(): array {
		delete_option( self::OPTION_SHOW_PROMPT );
		update_option( self::OPTION_SETUP_DONE, 'yes' );

		return array( 'message' => __( 'Automatic shipping-zone setup skipped.', 'shipbg-for-woocommerce' ) );
	}

	/**
	 * Inspect the zone WooCommerce would match for every allowed destination.
	 *
	 * @return array{
	 *   configured: bool,
	 *   target_country_count: int,
	 *   uncovered_country_codes: string[],
	 *   uncovered_country_names: string[],
	 *   uncovered_zone_ids: int[]
	 * }
	 */
	public static function coverage(): array {
		$result = array(
			'configured'              => false,
			'target_country_count'    => 0,
			'uncovered_country_codes' => array(),
			'uncovered_country_names' => array(),
			'uncovered_zone_ids'      => array(),
		);

		if ( ! class_exists( '\WC_Shipping_Zone' ) || ! class_exists( '\WC_Shipping_Zones' ) || ! function_exists( 'WC' ) ) {
			return $result;
		}

		$woocommerce = WC();
		if ( ! is_object( $woocommerce ) || ! isset( $woocommerce->countries ) || ! is_callable( array( $woocommerce->countries, 'get_shipping_countries' ) ) ) {
			return $result;
		}

		$countries = $woocommerce->countries->get_shipping_countries();
		if ( ! is_array( $countries ) || empty( $countries ) ) {
			return $result;
		}

		$instance                       = new self();
		$result['target_country_count'] = count( $countries );

		foreach ( $countries as $country_code => $country_name ) {
			$code = strtoupper( trim( (string) $country_code ) );
			if ( '' === $code ) {
				continue;
			}

			$zone = \WC_Shipping_Zones::get_zone_matching_package(
				array(
					'destination' => array(
						'country'  => $code,
						'state'    => '',
						'postcode' => '',
					),
				)
			);

			if ( ! $instance->zone_has_enabled_shipbg( $zone ) ) {
				$result['uncovered_country_codes'][] = $code;
				$result['uncovered_country_names'][] = (string) $country_name;
				$result['uncovered_zone_ids'][]      = (int) $zone->get_id();
			}
		}

		$result['uncovered_country_codes'] = array_values( array_unique( $result['uncovered_country_codes'] ) );
		$result['uncovered_country_names'] = array_values( array_unique( $result['uncovered_country_names'] ) );
		$result['uncovered_zone_ids']      = array_values( array_unique( $result['uncovered_zone_ids'] ) );
		$result['configured']              = empty( $result['uncovered_country_codes'] );

		return $result;
	}

	/**
	 * Whether ShipBG is enabled in the matched zone for every shipping country.
	 *
	 * @since 1.7.2
	 * @return bool True when all configured destinations are covered.
	 */
	public static function is_configured(): bool {
		$coverage = self::coverage();

		return $coverage['target_country_count'] > 0 && $coverage['configured'];
	}

	/**
	 * Check for an enabled ShipBG method in a zone.
	 *
	 * @param \WC_Shipping_Zone $zone WooCommerce shipping zone.
	 * @return bool
	 */
	private function zone_has_enabled_shipbg( \WC_Shipping_Zone $zone ): bool {
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( 'shipbg' === $method->id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enable an existing ShipBG method or add a new one.
	 *
	 * @param \WC_Shipping_Zone $zone WooCommerce shipping zone.
	 * @return bool True when the zone was changed.
	 */
	private function enable_shipbg_in_zone( \WC_Shipping_Zone $zone ): bool {
		if ( $this->zone_has_enabled_shipbg( $zone ) ) {
			return false;
		}

		foreach ( $zone->get_shipping_methods( false ) as $method ) {
			if ( 'shipbg' === $method->id ) {
				$method->update_option( 'enabled', 'yes' );
				return true;
			}
		}

		$zone->add_shipping_method( 'shipbg' );

		return true;
	}
}
