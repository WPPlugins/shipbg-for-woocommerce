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
	 * Configure every WooCommerce shipping zone after the first connection.
	 *
	 * @param array<string, mixed> $result Connection result.
	 * @return void
	 */
	public function on_connected( array $result ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( 'yes' === get_option( self::OPTION_SETUP_DONE ) ) {
			return;
		}

		// Automatic first-connect setup only adds ShipBG where it is absent; an instance the merchant disabled stays disabled.
		$setup_result = self::setup_zone( false );
		if ( is_wp_error( $setup_result ) ) {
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
		if ( $coverage['complete'] ) {
			delete_option( self::OPTION_SHOW_PROMPT );
			update_option( self::OPTION_SETUP_DONE, 'yes' );
			return;
		}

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
			\ShipBG\WooCommerce\API\Client::rest_script_data()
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
			. '$btn.prop("disabled",false).text(' . wp_json_encode( __( 'Enable ShipBG in all zones', 'shipbg-for-woocommerce' ) ) . ');'
			. '}).catch(function(problem){'
			. 'window.ShipBGProblem.render($status[0],problem);'
			. '$btn.prop("disabled",false).text(' . wp_json_encode( __( 'Enable ShipBG in all zones', 'shipbg-for-woocommerce' ) ) . ');'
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
				<strong><?php esc_html_e( 'ShipBG shipping-zone setup needs attention.', 'shipbg-for-woocommerce' ); ?></strong>
				<?php if ( $coverage['target_zone_count'] > 0 ) : ?>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: missing zone count, 2: total zone count. */
							__( 'Automatic setup did not finish. ShipBG is missing from %1$d of %2$d WooCommerce shipping zones.', 'shipbg-for-woocommerce' ),
							count( $coverage['missing_zone_ids'] ),
							$coverage['target_zone_count']
						)
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'WooCommerce shipping zones are unavailable.', 'shipbg-for-woocommerce' ); ?>
				<?php endif; ?>
			</p>
			<p style="margin-top: 10px;">
				<button type="button" class="button button-primary" id="shipbg-setup-zone-btn">
					<?php esc_html_e( 'Enable ShipBG in all zones', 'shipbg-for-woocommerce' ); ?>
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
	 * Add or enable ShipBG in every configured zone and Locations not covered.
	 *
	 * @since 1.0.0
	 * @param bool $enable_disabled Whether an existing disabled ShipBG instance is enabled. True for explicit merchant clicks; false for automatic setup, which only adds ShipBG where it is absent.
	 * @return array<string, mixed>|\WP_Error Success data or error.
	 */
	public static function setup_zone( bool $enable_disabled = true ) {
		$coverage = self::coverage();
		if ( 0 === $coverage['target_zone_count'] ) {
			return new \WP_Error(
				'shipping_zones_unavailable',
				__( 'WooCommerce shipping zones are unavailable.', 'shipbg-for-woocommerce' )
			);
		}

		$instance = new self();
		$changed  = 0;

		foreach ( $coverage['missing_zone_ids'] as $zone_id ) {
			$zone = new \WC_Shipping_Zone( $zone_id );
			if ( $instance->enable_shipbg_in_zone( $zone, $enable_disabled ) ) {
				++$changed;
			}
		}

		$verified = self::coverage();
		$missing  = $enable_disabled ? $verified['missing_zone_ids'] : array_values(
			array_filter(
				$verified['missing_zone_ids'],
				static function ( int $zone_id ) use ( $instance ): bool {
					return ! $instance->zone_has_shipbg( new \WC_Shipping_Zone( $zone_id ) );
				}
			)
		);
		if ( array() !== $missing ) {
			return new \WP_Error(
				'shipping_zone_setup_failed',
				__( 'ShipBG could not be enabled in every WooCommerce shipping zone.', 'shipbg-for-woocommerce' ),
				array( 'missing_zone_ids' => $missing )
			);
		}

		delete_option( self::OPTION_SHOW_PROMPT );
		update_option( self::OPTION_SETUP_DONE, 'yes' );

		if ( 0 === $changed ) {
			return array( 'message' => __( 'ShipBG shipping is already enabled in all WooCommerce shipping zones.', 'shipbg-for-woocommerce' ) );
		}

		return array(
			'message' => sprintf(
				/* translators: %d: number of WooCommerce shipping zones changed. */
				_n( 'ShipBG enabled in %d WooCommerce shipping zone.', 'ShipBG enabled in %d WooCommerce shipping zones.', $changed, 'shipbg-for-woocommerce' ),
				$changed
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
	 * Inspect every configured WooCommerce zone and Locations not covered.
	 *
	 * @return array{
	 *   configured: bool,
	 *   complete: bool,
	 *   target_zone_count: int,
	 *   enabled_zone_count: int,
	 *   missing_zone_ids: int[],
	 *   missing_zone_names: string[]
	 * }
	 */
	public static function coverage(): array {
		$result = array(
			'configured'         => false,
			'complete'           => false,
			'target_zone_count'  => 0,
			'enabled_zone_count' => 0,
			'missing_zone_ids'   => array(),
			'missing_zone_names' => array(),
		);

		if ( ! class_exists( '\WC_Shipping_Zone' ) || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return $result;
		}

		$instance = new self();
		$zones    = self::target_zones();

		$result['target_zone_count'] = count( $zones );

		foreach ( $zones as $zone ) {
			if ( $instance->zone_has_enabled_shipbg( $zone ) ) {
				++$result['enabled_zone_count'];
				continue;
			}

			$result['missing_zone_ids'][]   = (int) $zone->get_id();
			$result['missing_zone_names'][] = (string) $zone->get_zone_name();
		}

		$result['configured'] = $result['enabled_zone_count'] > 0;
		$result['complete']   = $result['target_zone_count'] > 0 && empty( $result['missing_zone_ids'] );

		return $result;
	}

	/**
	 * Other enabled shipping methods in the zones where ShipBG is enabled.
	 *
	 * WooCommerce lists every enabled method of the matching zone, so these
	 * show at checkout as extra options next to the ShipBG delivery cards.
	 *
	 * @since 1.10.0
	 * @return array<int, array{zone_id:int, zone_name:string, methods:array<int, string>}>
	 */
	public static function other_methods_beside_shipbg(): array {
		if ( ! class_exists( '\WC_Shipping_Zone' ) || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return array();
		}

		$instance = new self();
		$zones    = array();

		foreach ( self::target_zones() as $zone ) {
			if ( ! $instance->zone_has_enabled_shipbg( $zone ) ) {
				continue;
			}

			$methods = array();
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( 'shipbg' !== $method->id ) {
					$methods[] = (string) $method->get_title();
				}
			}

			if ( array() !== $methods ) {
				$zones[] = array(
					'zone_id'   => (int) $zone->get_id(),
					'zone_name' => (string) $zone->get_zone_name(),
					'methods'   => $methods,
				);
			}
		}

		return $zones;
	}

	/**
	 * Whether ShipBG is enabled in at least one WooCommerce shipping zone.
	 *
	 * @since 1.7.2
	 * @return bool True when ShipBG is enabled in at least one zone.
	 */
	public static function is_configured(): bool {
		return self::coverage()['configured'];
	}

	/**
	 * Return all configured zones plus WooCommerce's Locations not covered zone.
	 *
	 * @return \WC_Shipping_Zone[] Shipping zones.
	 */
	private static function target_zones(): array {
		$zones = array();

		foreach ( \WC_Shipping_Zones::get_zones() as $zone_data ) {
			if ( ! isset( $zone_data['id'] ) ) {
				continue;
			}

			$zone_id           = (int) $zone_data['id'];
			$zones[ $zone_id ] = new \WC_Shipping_Zone( $zone_id );
		}

		$zones[0] = new \WC_Shipping_Zone( 0 );

		return array_values( $zones );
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
	 * Check for a ShipBG method in a zone, whether enabled or not.
	 *
	 * @param \WC_Shipping_Zone $zone WooCommerce shipping zone.
	 * @return bool
	 */
	private function zone_has_shipbg( \WC_Shipping_Zone $zone ): bool {
		foreach ( $zone->get_shipping_methods( false ) as $method ) {
			if ( 'shipbg' === $method->id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Add ShipBG to a zone, or enable its existing instance.
	 *
	 * @param \WC_Shipping_Zone $zone           WooCommerce shipping zone.
	 * @param bool              $enable_disabled Whether an existing disabled instance may be enabled.
	 * @return bool True when the zone was changed.
	 */
	private function enable_shipbg_in_zone( \WC_Shipping_Zone $zone, bool $enable_disabled ): bool {
		if ( $this->zone_has_enabled_shipbg( $zone ) ) {
			return false;
		}

		if ( ! $enable_disabled && $this->zone_has_shipbg( $zone ) ) {
			return false;
		}

		foreach ( $zone->get_shipping_methods( false ) as $method ) {
			if ( 'shipbg' === $method->id ) {
				global $wpdb;

				// WooCommerce stores this flag on the zone method, not in its instance options.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches WooCommerce's shipping-zone method update; caches are invalidated below.
				$updated = $wpdb->update(
					$wpdb->prefix . 'woocommerce_shipping_zone_methods',
					array( 'is_enabled' => 1 ),
					array( 'instance_id' => $method->instance_id ),
					array( '%d' ),
					array( '%d' )
				);
				if ( ! $updated ) {
					return false;
				}
				do_action( 'woocommerce_shipping_zone_method_status_toggled', $method->instance_id, $method->id, $zone->get_id(), true );
				\WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
				\WC_Cache_Helper::get_transient_version( 'shipping', true );
				return true;
			}
		}

		$zone->add_shipping_method( 'shipbg' );

		return true;
	}
}
