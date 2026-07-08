<?php
/**
 * ShippingZoneSetup file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Handles the one-click shipping zone setup after API connection.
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
	 * Enable the shipping-zone setup prompt after a successful API connection.
	 *
	 * @param array<string, mixed> $result Connection result.
	 * @return void
	 */
	public function on_connected( array $result ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( 'yes' === get_option( self::OPTION_SETUP_DONE ) ) {
			return;
		}

		if ( $this->shipbg_exists_in_any_zone() ) {
			update_option( self::OPTION_SETUP_DONE, 'yes' );
			return;
		}

		update_option( self::OPTION_SHOW_PROMPT, 'yes' );
	}

	/**
	 * Render the shipping-zone setup admin notice if needed.
	 *
	 * @return void
	 */
	public function maybe_show_notice(): void {
		if ( 'yes' !== get_option( self::OPTION_SHOW_PROMPT ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( DismissibleNotices::is_dismissed( self::NOTICE_ID ) ) {
			return;
		}

		$zone_info = $this->analyze_zones();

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

		wp_register_script( 'shipbg-shipping-zone-setup', false, array( 'shipbg-rest-client' ), defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0', true );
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
				<strong><?php esc_html_e( 'ShipBG is connected!', 'shipbg-for-woocommerce' ); ?></strong>
				<?php if ( ! empty( $zone_info['bg_zones'] ) ) : ?>
					<?php
					printf(
						/* translators: %s: comma-separated list of zone names */
						esc_html__( 'We detected shipping zones covering Bulgaria: %s. Click below to add ShipBG to these zones automatically.', 'shipbg-for-woocommerce' ),
						'<strong>' . esc_html( implode( ', ', $zone_info['bg_zone_names'] ) ) . '</strong>'
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'Click below to enable ShipBG shipping. It will be added to your "Rest of the World" zone.', 'shipbg-for-woocommerce' ); ?>
				<?php endif; ?>
			</p>
			<p class="description" style="margin-top: 4px;">
				<?php esc_html_e( 'If you ship internationally (e.g. with PostOne or A1 Post), you may need to add ShipBG to additional shipping zones manually via WooCommerce → Settings → Shipping.', 'shipbg-for-woocommerce' ); ?>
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
	 * Add ShipBG to relevant shipping zones.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|\WP_Error Success data or error.
	 */
	public static function setup_zone() {
		$instance = new self();

		if ( $instance->shipbg_exists_in_any_zone() ) {
			delete_option( self::OPTION_SHOW_PROMPT );
			update_option( self::OPTION_SETUP_DONE, 'yes' );
			return array( 'message' => __( 'ShipBG shipping is already configured.', 'shipbg-for-woocommerce' ) );
		}

		$zone_info = $instance->analyze_zones();
		$added_to  = array();

		foreach ( $zone_info['bg_zones'] as $zone_id ) {
			$zone = new \WC_Shipping_Zone( $zone_id );
			if ( ! $instance->zone_has_shipbg( $zone ) ) {
				$zone->add_shipping_method( 'shipbg' );
				$added_to[] = $zone->get_zone_name();
			}
		}

		$zone_zero = new \WC_Shipping_Zone( 0 );
		if ( ! $instance->zone_has_shipbg( $zone_zero ) ) {
			$zone_zero->add_shipping_method( 'shipbg' );
			/* translators: WooCommerce default zone name for unmatched locations */
			$added_to[] = __( 'Rest of the World', 'shipbg-for-woocommerce' );
		}

		delete_option( self::OPTION_SHOW_PROMPT );
		update_option( self::OPTION_SETUP_DONE, 'yes' );

		if ( empty( $added_to ) ) {
			return array( 'message' => __( 'ShipBG shipping is already configured in all relevant zones.', 'shipbg-for-woocommerce' ) );
		}

		return array(
			'message' => sprintf(
				/* translators: %s: comma-separated list of zone names */
				__( 'ShipBG added to: %s. For international shipping (PostOne, A1 Post), add ShipBG to additional zones via WooCommerce → Settings → Shipping.', 'shipbg-for-woocommerce' ),
				implode( ', ', $added_to )
			),
		);
	}

	/**
	 * Mark the automatic shipping-zone setup prompt as intentionally skipped.
	 *
	 * @return array<string, string> Success data.
	 */
	public static function skip_automatic_setup(): array {
		delete_option( self::OPTION_SHOW_PROMPT );
		update_option( self::OPTION_SETUP_DONE, 'yes' );

		return array( 'message' => __( 'Automatic shipping-zone setup skipped.', 'shipbg-for-woocommerce' ) );
	}

	/**
	 * Analyze existing shipping zones for Bulgaria.
	 *
	 * @return array{bg_zones: int[], bg_zone_names: string[]}
	 */
	private function analyze_zones(): array {
		$bg_zones      = array();
		$bg_zone_names = array();

		foreach ( \WC_Shipping_Zones::get_zones() as $zone_data ) {
			$zone = new \WC_Shipping_Zone( $zone_data['id'] );

			foreach ( $zone->get_zone_locations() as $location ) {
				if ( 'country' === $location->type && 'BG' === $location->code ) {
					$bg_zones[]      = (int) $zone_data['id'];
					$bg_zone_names[] = $zone_data['zone_name'];
					break;
				}

				if ( 'continent' === $location->type && 'EU' === $location->code ) {
					$bg_zones[]      = (int) $zone_data['id'];
					$bg_zone_names[] = $zone_data['zone_name'];
					break;
				}
			}
		}

		return array(
			'bg_zones'      => $bg_zones,
			'bg_zone_names' => $bg_zone_names,
		);
	}

	/**
	 * Check whether a given zone already contains the ShipBG method.
	 *
	 * @param \WC_Shipping_Zone $zone WooCommerce shipping zone.
	 * @return bool True if ShipBG is already added.
	 */
	private function zone_has_shipbg( \WC_Shipping_Zone $zone ): bool {
		foreach ( $zone->get_shipping_methods() as $method ) {
			if ( 'shipbg' === $method->id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check whether ShipBG exists in at least one shipping zone.
	 *
	 * @return bool True if already configured somewhere.
	 */
	private function shipbg_exists_in_any_zone(): bool {
		$zone_zero = new \WC_Shipping_Zone( 0 );
		if ( $this->zone_has_shipbg( $zone_zero ) ) {
			return true;
		}

		foreach ( \WC_Shipping_Zones::get_zones() as $zone_data ) {
			foreach ( $zone_data['shipping_methods'] as $method ) {
				if ( 'shipbg' === $method->id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a ShipBG shipping method is present in at least one WooCommerce
	 * shipping zone right now.
	 *
	 * This is the source of truth for the wizard preflight "zones" check — it
	 * inspects live zone configuration rather than trusting the
	 * `shipbg_shipping_zone_setup_done` flag, so a green checkmark always means
	 * ShipBG is genuinely offered at checkout.
	 *
	 * @since  1.7.2
	 * @return bool True when ShipBG is configured in a zone.
	 */
	public static function is_configured(): bool {
		if ( ! class_exists( '\WC_Shipping_Zone' ) || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return false;
		}

		return ( new self() )->shipbg_exists_in_any_zone();
	}
}
