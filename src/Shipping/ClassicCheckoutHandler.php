<?php
/**
 * ClassicCheckoutHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\Money;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classic Checkout Handler.
 *
 * Owns all ShipBG integration with the classic (non-blocks) WooCommerce checkout:
 *
 * - Enqueues frontend assets (Leaflet, Select2, classic-checkout.js, checkout.css).
 * - Renders the pickup-point selector inside the WooCommerce review order fragment.
 * - Syncs selection state from the posted form into the WC session on every
 *   update_order_review AJAX call and on form submission, so the rate calculation
 *   and downstream hooks always see a fresh session without any custom REST round-trip.
 * - Validates the selection via the native woocommerce_after_checkout_validation
 *   hook using WP_Error (never throwing exceptions).
 * - Writes order/item meta from a single callback using update_meta_data (no duplicates).
 * - Adjusts the displayed WC shipping-rate cost to match the user-selected option.
 *
 * The corresponding JS side (`assets/js/checkout/classic-checkout.js`) treats
 * the hidden form inputs in this selector as the single source of truth and
 * drives UI changes through WooCommerce's own update_checkout fragment cycle —
 * it never writes to WC()->session directly.
 *
 * @since 1.0.0
 */
class ClassicCheckoutHandler {

	/**
	 * Selection sync service (handles update_order_review + checkout_process hooks).
	 *
	 * @var SelectionSyncService
	 */
	private $selection_sync_service;

	/**
	 * Order meta writer (handles checkout_create_order_shipping_item hook).
	 *
	 * @var OrderMetaWriter
	 */
	private $order_meta_writer;

	/**
	 * Constructor.
	 */
	public function __construct() {

		$this->selection_sync_service = new SelectionSyncService();
		$this->order_meta_writer      = new OrderMetaWriter();
		$this->init_hooks();
	}
	/**
	 * Register WooCommerce hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_map_modal' ), 5 );

		// The selector lives inside the WC review-order fragment, so it re-renders
		// server-side on every update_checkout AJAX response without any JS innerHTML.
		add_action( 'woocommerce_review_order_after_shipping', array( $this, 'render_pickup_point_selector' ) );

		// Pull the hidden inputs from the posted form into the WC session so that
		// calculate_shipping() and downstream filters see fresh values. This replaces
		// the deprecated /wp-json/shipbg/v1/checkout/session REST round-trip.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'sync_session_from_review' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'sync_session_from_post' ), 1 );

		// Native WC validation pipeline — surfaces errors through wc_print_notices.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout' ), 10, 2 );

		// Priority 20 so it runs after ShipBGShippingMethod's cheapest-rate meta writer
		// (if ever re-registered) and authoritatively overwrites with update_meta_data.
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( $this, 'save_order_shipping_item_meta' ), 20, 4 );
		// Fires once the order's final shipping lines exist.
		add_action( 'woocommerce_checkout_create_order', array( OrderMetaWriter::class, 'forget_on_foreign_order' ) );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'save_customer_preferences' ) );

		add_filter( 'woocommerce_shipping_packages', array( $this, 'adjust_rate_for_selected_option' ) );
		add_filter( 'woocommerce_shipping_chosen_method', array( $this, 'handle_woocommerce_shipping_chosen_method' ), 100, 3 );
	}

	/**
	 * Enqueue assets on the classic checkout page only.
	 *
	 * In Classic mode, Leaflet is intentionally loaded before a pickup rate is
	 * selected because the customer can switch into a pickup method after the page
	 * is interactive. Enhanced mode has no map or geocoding and skips this bundle.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			return;
		}
		// The block checkout bundles its own map loader and styles; the classic
		// bundle, Leaflet and OMS would only add weight to that page.
		if ( self::checkout_uses_blocks() ) {
			return;
		}

		$plugin_dir = plugin_dir_path( SHIPBG_PLUGIN_FILE );
		$plugin_url = plugin_dir_url( SHIPBG_PLUGIN_FILE );
		$css_file   = $plugin_dir . 'assets/css/frontend/checkout.css';
		$js_file    = $plugin_dir . 'assets/js/checkout/classic-checkout.js';
		$css_ver    = file_exists( $css_file ) ? (string) filemtime( $css_file ) : SHIPBG_VERSION;
		$js_ver     = file_exists( $js_file ) ? (string) filemtime( $js_file ) : SHIPBG_VERSION;

		wp_enqueue_style( 'leaflet', $plugin_url . 'assets/vendor/leaflet/leaflet.css', array(), '1.9.4' );
		wp_enqueue_script( 'leaflet', $plugin_url . 'assets/vendor/leaflet/leaflet.js', array(), '1.9.4', true );

		wp_enqueue_script(
			'leaflet-oms',
			$plugin_url . 'assets/vendor/oms/oms.js',
			array( 'leaflet' ),
			'0.2.7',
			true
		);

		wp_enqueue_style( 'shipbg-checkout', $plugin_url . 'assets/css/frontend/checkout.css', array(), $css_ver );

		self::register_extend_script();

		wp_enqueue_script(
			'shipbg-classic-checkout',
			$plugin_url . 'assets/js/checkout/classic-checkout.js',
			array( 'jquery', 'wc-checkout', 'leaflet', 'leaflet-oms', 'shipbg-extend', 'shipbg-pickup-locality' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'shipbg-classic-checkout',
			'shipbg_checkout_params',
			array(
				'pickup_points_url' => get_rest_url( null, 'shipbg/v1/pickup-points' ),
				'geocode_url'       => get_rest_url( null, 'shipbg/v1/geocode' ),
				'autocomplete_url'  => get_rest_url( null, 'shipbg/v1/geocode/autocomplete' ),
				'rest_nonce'        => wp_create_nonce( 'wp_rest' ),
				'preferences'       => $this->get_customer_preferences(),
				'currency'          => array(
					'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'position' => get_option( 'woocommerce_currency_pos', 'left' ),
					'decimals' => (int) get_option( 'woocommerce_price_num_decimals', 2 ),
					'decimal'  => get_option( 'woocommerce_price_decimal_sep', '.' ),
					'thousand' => get_option( 'woocommerce_price_thousand_sep', ',' ),
				),
				'carrier_icons'     => $this->get_carrier_icons(),
				'carrier_names'     => CarrierService::CARRIERS,
				'labels'            => $this->get_js_labels(),
			)
		);
	}

	/**
	 * Register the shared checkout helpers used by every JS checkout surface:
	 * the extensibility surface (DOM events and `shipbg.checkout.*` wp.hooks
	 * filters) and the pickup-locality tracker.
	 *
	 * @return void
	 */
	public static function register_extend_script(): void {
		$file = plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'assets/js/utils/extensibility.js';
		wp_register_script(
			'shipbg-extend',
			plugin_dir_url( SHIPBG_PLUGIN_FILE ) . 'assets/js/utils/extensibility.js',
			array( 'wp-hooks' ),
			file_exists( $file ) ? (string) filemtime( $file ) : SHIPBG_VERSION,
			true
		);

		$locality_file = plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'assets/js/utils/pickup-locality.js';
		wp_register_script(
			'shipbg-pickup-locality',
			plugin_dir_url( SHIPBG_PLUGIN_FILE ) . 'assets/js/utils/pickup-locality.js',
			array( 'jquery' ),
			file_exists( $locality_file ) ? (string) filemtime( $locality_file ) : SHIPBG_VERSION,
			true
		);
	}

	/**
	 * Render the pickup-point selector inside the review order fragment.
	 *
	 * Called from `woocommerce_review_order_after_shipping`, which is *inside* the
	 * fragment WC re-renders on every update_checkout. That means this template's
	 * output automatically reflects server-state-of-truth after every update —
	 * the JS side never needs to regenerate the markup, only re-bind event listeners.
	 *
	 * @return void
	 */
	public function render_pickup_point_selector() {
		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			return;
		}

		$delivery_options = $this->get_delivery_options();
		$delivery_type    = $this->get_effective_delivery_type( $delivery_options );

		$chosen           = $this->get_selected_shipping_method();
		$is_shipbg_chosen = '' !== $chosen && false !== strpos( $chosen, 'shipbg' );

		$selected_option_id = (string) $this->get_session_value( 'shipbg_selected_option_id', '' );

		// Discard a stale selection that no longer exists in the fresh delivery
		// options. Before discarding, try to resolve by carrier+pickup_point_id —
		// the JS writes a synthetic composite (empty service_code segment) when
		// the carrier hadn't quoted yet, so the literal id won't match the real
		// one the backend just produced; rewrite the session id to the real one
		// rather than throwing the selection away.
		if ( '' !== $selected_option_id && null === $this->find_option_by_id( $delivery_options, $selected_option_id ) ) {
			$resolved = $this->resolve_option_by_pickup_point_id( $delivery_options, $selected_option_id );
			if ( null !== $resolved && isset( $resolved['id'] ) ) {
				$selected_option_id = (string) $resolved['id'];
				$this->set_session_value( 'shipbg_selected_option_id', $selected_option_id );
			} else {
				$selected_option_id = '';
				$this->set_session_value( 'shipbg_selected_option_id', '' );
			}
		}

		// Discard a selection that belongs to the *other* delivery type (e.g. a
		// pickup option carried over from a previous order while the new
		// checkout has fallen back to address mode). Without this, the template
		// would never highlight a card on the new mode and the session would
		// keep an invalid selection until the customer manually re-picked.
		if ( '' !== $selected_option_id ) {
			$pool_key = 'pickup' === $delivery_type ? 'pickup_options' : 'home_options';
			$in_pool  = false;
			if ( isset( $delivery_options[ $pool_key ] ) && is_array( $delivery_options[ $pool_key ] ) ) {
				foreach ( $delivery_options[ $pool_key ] as $option ) {
					if ( is_array( $option ) && isset( $option['id'] ) && (string) $option['id'] === $selected_option_id ) {
						$in_pool = true;
						break;
					}
				}
			}
			if ( ! $in_pool ) {
				$selected_option_id = '';
				$this->set_session_value( 'shipbg_selected_option_id', '' );
				$this->set_session_value( 'shipbg_pickup_point_id', '' );
				$this->set_session_value( 'shipbg_carrier_point_id', '' );
				$this->set_session_value( 'shipbg_pickup_point_name', '' );
			}
		}

		$has_home   = ! empty( $delivery_options['home_options'] );
		$has_pickup = ! empty( $delivery_options['pickup_options'] );
		if ( ! $has_home && ! $has_pickup ) {
			return;
		}

		$this->hydrate_recipient_coordinates( $delivery_options );

		$shipping_taxable = $this->are_shipbg_rates_taxable();
		if ( null === $shipping_taxable ) {
			return;
		}

		$recommendations    = $this->with_display_prices( $this->build_recommendations( $delivery_options, $delivery_type, $selected_option_id ), $shipping_taxable );
		$selected_option_id = $this->default_selection_from_recommendations( $recommendations, $delivery_type, $selected_option_id );

		// The served contract stays in session for the gating; the page gets it
		// only from 2026-10-28 on, where classic-checkout.js reads it.
		$rendered_options = $delivery_options;
		if ( ! ServiceSelectionContract::lists_every_service( $delivery_options ) ) {
			unset( $rendered_options[ ServiceSelectionContract::VERSION_KEY ] );
		}

		wc_get_template(
			'checkout/pickup-point-selector.php',
			array(
				'delivery_type'      => $delivery_type,
				'delivery_options'   => $rendered_options,
				'selected_option_id' => $selected_option_id,
				'is_shipbg_chosen'   => $is_shipbg_chosen,
				'has_home'           => $has_home,
				'has_pickup'         => $has_pickup,
				'recommendations'    => $recommendations,
				'labels'             => $this->get_js_labels(),
				'carrier_icons'      => $this->get_carrier_icons(),
				'currency'           => array(
					'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'position' => get_option( 'woocommerce_currency_pos', 'left' ),
					'decimals' => (int) get_option( 'woocommerce_price_num_decimals', 2 ),
					'decimal'  => get_option( 'woocommerce_price_decimal_sep', '.' ),
					'thousand' => get_option( 'woocommerce_price_thousand_sep', ',' ),
				),
				'is_fallback'        => ! empty( $delivery_options['is_fallback'] ),
				'session'            => array(
					'shipbg_pickup_point_id'   => (string) $this->get_session_value( 'shipbg_pickup_point_id', '' ),
					'shipbg_carrier_point_id'  => (string) $this->get_session_value( 'shipbg_carrier_point_id', '' ),
					'shipbg_pickup_point_name' => (string) $this->get_session_value( 'shipbg_pickup_point_name', '' ),
					'shipbg_recipient_lat'     => (string) $this->get_session_value( 'shipbg_recipient_lat', '' ),
					'shipbg_recipient_lng'     => (string) $this->get_session_value( 'shipbg_recipient_lng', '' ),
				),
			),
			'shipbg-for-woocommerce/',
			plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'templates/'
		);
	}

	/**
	 * Whether the shop's checkout page holds the WooCommerce Checkout block.
	 *
	 * @return bool
	 */
	private static function checkout_uses_blocks() {
		return class_exists( '\\WC_Blocks_Utils' )
			&& \WC_Blocks_Utils::has_block_in_page( wc_get_page_id( 'checkout' ), 'woocommerce/checkout' );
	}

	/**
	 * Render the map modal once in the page footer.
	 *
	 * Kept outside the review-order fragment so Leaflet state (tiles, markers)
	 * is not destroyed on every update_checkout.
	 *
	 * @return void
	 */
	public function render_map_modal() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			return;
		}
		// The block checkout renders its own finder modal; this one would only
		// duplicate its ids with markup nothing opens.
		if ( self::checkout_uses_blocks() ) {
			return;
		}

		wc_get_template(
			'checkout/map-modal.php',
			array( 'labels' => $this->get_js_labels() ),
			'shipbg-for-woocommerce/',
			plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'templates/'
		);
	}

	/**
	 * Sync session from the update_order_review AJAX post_data string.
	 *
	 * Thin delegation wrapper kept as the registered hook callback; logic
	 * lives in SelectionSyncService so future optimized-mode rendering can
	 * share the same single-source-of-truth.
	 *
	 * @param  string $post_data  Serialized form data.
	 * @return void
	 */
	public function sync_session_from_review( $post_data ) {
		$this->selection_sync_service->sync_from_review( $post_data );
	}

	/**
	 * Sync session from $_POST on form submission.
	 *
	 * Thin delegation wrapper kept as the registered hook callback; the
	 * nonce check + sanitization live inside SelectionSyncService.
	 *
	 * @return void
	 */
	public function sync_session_from_post() {
		$this->selection_sync_service->sync_from_post();
	}

	/**
	 * Validate the checkout selection.
	 *
	 * @param  array<string, mixed> $_data   Posted WooCommerce fields (unused — our fields are read from session/post directly).
	 * @param  \WP_Error            $errors  Checkout error accumulator.
	 * @return void
	 */
	public function validate_checkout( $_data, $errors ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		$chosen = $this->get_selected_shipping_method();
		if ( '' === $chosen || false === strpos( $chosen, 'shipbg' ) ) {
			// A checkout with another method ends any dropped ShipBG selection.
			$this->set_session_value( ShipBGShippingMethod::SELECTION_DROPPED_SESSION_KEY, false );
			return;
		}

		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			$this->validate_optimized_checkout( $chosen, $errors );
			return;
		}

		$selected_option_id = (string) $this->get_session_value( 'shipbg_selected_option_id', '' );
		if ( '' === $selected_option_id ) {
			// The rate calculation dropped a selection that left the quote: that is
			// the unavailable-option case (redraw), not a selection never made.
			if ( true === $this->get_session_value( ShipBGShippingMethod::SELECTION_DROPPED_SESSION_KEY, false ) ) {
				$this->set_session_value( ShipBGShippingMethod::SELECTION_DROPPED_SESSION_KEY, false );
				$this->set_session_value( 'refresh_totals', true );
				$errors->add( 'shipbg_option_unavailable', __( 'The selected shipping option is no longer available. Please choose a shipping option again.', 'shipbg-for-woocommerce' ) );
				return;
			}
			$errors->add( 'shipbg_option_required', __( 'Please select a shipping option.', 'shipbg-for-woocommerce' ) );
			return;
		}
		$this->set_session_value( ShipBGShippingMethod::SELECTION_DROPPED_SESSION_KEY, false );

		// The rate is priced from the selected offer and the order takes its
		// carrier and service from it, so the selection must be an offer of
		// this session for the chosen delivery type (#732). An id the session
		// does not know (forged, or left over from an earlier quote) is refused,
		// never matched to another offer. The selection is dropped and the
		// checkout refreshed, so the cards are drawn again from the session's
		// offers and the customer picks one. The id must be an offer exactly:
		// the carrier + pickup point match that turns the JS synthetic id into
		// a real one belongs to the redraw (render_pickup_point_selector), which
		// runs before placement, never to this check.
		$session_options = $this->get_session_value( 'shipbg_delivery_options', null );
		$selected_option = is_array( $session_options ) ? $this->find_option_by_id( $session_options, $selected_option_id ) : null;
		$selected_pickup = is_array( $selected_option ) && isset( $selected_option['delivery_type'] ) && $this->is_pickup_delivery_option_type( (string) $selected_option['delivery_type'] );
		if ( null === $selected_option || ( 'shipbg_pickup_point' === $chosen ) !== $selected_pickup ) {
			$this->set_session_value( 'shipbg_selected_option_id', '' );
			$this->set_session_value( 'refresh_totals', true );
			$errors->add( 'shipbg_option_unavailable', __( 'The selected shipping option is no longer available. Please choose a shipping option again.', 'shipbg-for-woocommerce' ) );
			return;
		}

		if ( 'shipbg_pickup_point' !== $chosen ) {
			return;
		}

		$delivery_options = $this->get_delivery_options();
		$is_fallback      = ! empty( $delivery_options['is_fallback'] );

		if ( $is_fallback ) {
			$pickup_name = (string) $this->get_session_value( 'shipbg_pickup_point_name', '' );
			if ( '' === trim( $pickup_name ) ) {
				$errors->add( 'shipbg_pickup_point_required', __( 'Please enter your preferred pickup office to continue.', 'shipbg-for-woocommerce' ) );
			}
			return; // Fallback has no office id — skip the real-office id-format checks below.
		}

		$pickup_id   = (string) $this->get_session_value( 'shipbg_pickup_point_id', '' );
		$pickup_name = (string) $this->get_session_value( 'shipbg_pickup_point_name', '' );

		if ( '' === $pickup_id || false === strpos( $pickup_id, ':' ) ) {
			$errors->add( 'shipbg_pickup_point_required', __( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ) );
			return;
		}

		if ( ! $this->pickup_id_fits_option( $pickup_id, (string) $this->get_session_value( 'shipbg_carrier_point_id', '' ), $selected_option ) ) {
			$this->set_session_value( 'shipbg_pickup_point_id', '' );
			$this->set_session_value( 'shipbg_carrier_point_id', '' );
			$this->set_session_value( 'shipbg_pickup_point_name', '' );
			$errors->add( 'shipbg_pickup_point_carrier_mismatch', __( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ) );
			return;
		}

		if ( '' === $pickup_name ) {
			$errors->add( 'shipbg_pickup_point_name', __( 'Pickup point details are incomplete. Please choose a pickup point again.', 'shipbg-for-woocommerce' ) );
		}
	}

	/**
	 * Whether the stored pickup point is the point the chosen option was quoted to.
	 *
	 * The id is the composite `carrier:service:type:pointid`; its carrier, type
	 * and point are compared with the chosen option, and the bare carrier point
	 * id of the session with the option's `pickup_point_id`.
	 *
	 * @param  string               $pickup_id        Stored composite pickup point id.
	 * @param  string               $carrier_point_id Stored bare carrier point id.
	 * @param  array<string, mixed> $option           Chosen backend option.
	 * @return bool
	 */
	private function pickup_id_fits_option( string $pickup_id, string $carrier_point_id, array $option ): bool {
		$quoted_point = (string) ( $option['pickup_point_id'] ?? '' );
		if ( '' === $quoted_point ) {
			return false;
		}

		$parts = explode( ':', $pickup_id );
		if ( count( $parts ) >= 4 ) {
			$carrier = (string) ( $option['carrier'] ?? '' );
			$type    = (string) ( $option['delivery_type'] ?? '' );
			if ( ( '' !== $parts[0] && $parts[0] !== $carrier ) || ( '' !== $parts[2] && $parts[2] !== $type ) || (string) end( $parts ) !== $quoted_point ) {
				return false;
			}
		}

		return '' === $carrier_point_id || $carrier_point_id === $quoted_point;
	}

	/**
	 * Validate optimized classic checkout using the native Woo selected rate.
	 *
	 * @param  string    $chosen  Chosen Woo shipping method.
	 * @param  \WP_Error $errors  Checkout error accumulator.
	 * @return void
	 */
	private function validate_optimized_checkout( string $chosen, \WP_Error $errors ): void {
		// A home rate kept on screen after the carrier refused the address (see
		// ShipBGShippingMethod::keep_rejected_home_options) is orientation only.
		// The session map describes the latest quote, so a fixed address clears it.
		$unavailable_reason = UnavailableRate::reason_for_rate( $this->get_session_value( UnavailableRate::SESSION_KEY, array() ), $chosen );
		if ( '' !== $unavailable_reason ) {
			$errors->add(
				'shipbg_rate_unavailable',
				sprintf(
					/* translators: %s: the carrier's reason followed by what the customer can do. */
					__( 'Home delivery is not possible: %s', 'shipbg-for-woocommerce' ),
					UnavailableRate::customer_notice( $unavailable_reason )
				)
			);
			return;
		}

		if ( ! $this->is_optimized_pickup_method( $chosen ) ) {
			if ( ! $this->has_optimized_address_rate_meta( $chosen ) ) {
				$errors->add( 'shipbg_option_required', __( 'Please select a shipping option.', 'shipbg-for-woocommerce' ) );
			}
			return;
		}

		$delivery_options = $this->get_delivery_options();
		$is_fallback      = ! empty( $delivery_options['is_fallback'] );
		$pickup_name      = (string) $this->get_session_value( 'shipbg_pickup_point_name', '' );

		if ( $is_fallback ) {
			if ( '' === trim( $pickup_name ) ) {
				$errors->add( 'shipbg_pickup_point_required', __( 'Please enter your preferred pickup office to continue.', 'shipbg-for-woocommerce' ) );
			}
			return;
		}

		$carrier_point_id = (string) $this->get_session_value( 'shipbg_carrier_point_id', '' );
		if ( '' === $carrier_point_id ) {
			$errors->add( 'shipbg_pickup_point_required', __( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ) );
			return;
		}

		// The rate is quoted to its own point; the point stored with the order
		// must be that point, never another one from the session.
		$rate_meta    = $this->optimized_rate_meta_for_method( $chosen );
		$quoted_point = (string) ( $rate_meta['_shipbg_pickup_point_id'] ?? '' );
		if ( '' === $quoted_point || $quoted_point !== $carrier_point_id ) {
			$errors->add( 'shipbg_pickup_point_carrier_mismatch', __( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ) );
			return;
		}

		if ( '' === $pickup_name ) {
			$errors->add( 'shipbg_pickup_point_name', __( 'Pickup point details are incomplete. Please choose a pickup point again.', 'shipbg-for-woocommerce' ) );
		}
	}

	/**
	 * Copy canonical shipping meta from the WC shipping item onto the order.
	 *
	 * WC core copies WC_Shipping_Rate::meta_data onto the shipping item; this
	 * hook then mirrors the ShipBG-prefixed keys onto the order so checkout
	 * webhooks and the admin metabox can read them straight off the order.
	 *
	 * @param  \WC_Order_Item_Shipping $item          Shipping item.
	 * @param  string                  $_package_key  Package key (unused).
	 * @param  array<string, mixed>    $_package      Package data (unused).
	 * @param  \WC_Order               $order         Order object.
	 * @return void
	 */
	public function save_order_shipping_item_meta( $item, $_package_key, $_package, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$this->order_meta_writer->persist( $item, $order );
	}

	/**
	 * Give each classic rate the price of the option highlighted under it.
	 *
	 * @param  array<int, array<string, mixed>> $packages  Shipping packages.
	 * @return array<int, array<string, mixed>>
	 */
	public function adjust_rate_for_selected_option( array $packages ): array {
		if ( ! WC()->session ) {
			return $packages;
		}

		$delivery_options = WC()->session->get( 'shipbg_delivery_options', null );
		if ( ! is_array( $delivery_options ) ) {
			return $packages;
		}

		$single_package = 1 === count( $packages );
		$options        = $this->classic_rate_options( $delivery_options, $single_package );
		foreach ( $packages as &$package ) {
			if ( empty( $package['rates'] ) ) {
				continue;
			}

			foreach ( $package['rates'] as $rate_id => $rate ) {
				$base = (string) preg_replace( '/:\d+$/', '', (string) $rate_id );
				if ( ! isset( $options[ $base ] ) || ! $rate instanceof \WC_Shipping_Rate ) {
					continue;
				}
				$option = $options[ $base ];
				if ( ! isset( $option['price']['amount'] ) ) {
					continue;
				}
				$this->reprice_rate( $rate, (int) $option['price']['amount'] );
				// The composite pickup rate names the point of the option it is priced as.
				$point_json = PickupRatePoint::meta_value( $option );
				if ( 'shipbg_pickup_point' === $base && '' !== $point_json ) {
					$rate->add_meta_data( PickupRatePoint::META_KEY, $point_json );
				}
			}
		}
		unset( $package );

		return $packages;
	}

	/**
	 * The option each classic rate is priced as, by rate id.
	 *
	 * The shipping method adds both classic rates at the cheapest option's
	 * price, but the classic checkout highlights the customer's selection or
	 * else the first card of the delivery type, so each rate takes that
	 * option's price (#585). The optimized and Blocks checkouts and the outage
	 * fallback show no such default card: only the selected option's rate is
	 * repriced there. The session holds one package's options, so a cart with
	 * several shipping packages keeps that behaviour too.
	 *
	 * @param  array<string, mixed> $delivery_options  Session delivery options.
	 * @param  bool                 $single_package    Whether the cart ships in one package.
	 * @return array<string, array<string, mixed>>
	 */
	private function classic_rate_options( array $delivery_options, bool $single_package ): array {
		$options  = array();
		$selected = $this->find_selected_delivery_option();
		if ( null !== $selected ) {
			$is_pickup = isset( $selected['delivery_type'] ) && $this->is_pickup_delivery_option_type( (string) $selected['delivery_type'] );
			$options[ $is_pickup ? 'shipbg_pickup_point' : 'shipbg_to_address' ] = $selected;
		}

		if (
			$single_package
			&& ! \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized()
			&& ! \ShipBG\WooCommerce\Blocks\BlockCheckoutContext::is_block_request()
			&& empty( $delivery_options['is_fallback'] )
		) {
			$options += array(
				'shipbg_to_address'   => $this->default_card( $this->build_recommendations( $delivery_options, 'address', '' ), 'address' ),
				'shipbg_pickup_point' => $this->default_card( $this->build_recommendations( $delivery_options, 'pickup', '' ), 'pickup' ),
			);
		}

		return array_filter( $options, 'is_array' );
	}

	/**
	 * The card the classic checkout highlights before the customer picks one:
	 * the first card, when it can be selected (a pickup card needs a point).
	 *
	 * @param  array<int, array<string, mixed>> $recommendations  Cards in display order.
	 * @param  string                           $delivery_type    'address' | 'pickup'.
	 * @return array<string, mixed>|null
	 */
	private function default_card( array $recommendations, string $delivery_type ): ?array {
		if ( empty( $recommendations[0]['id'] ) ) {
			return null;
		}
		if ( 'pickup' === $delivery_type && '' === $this->carrier_point_id_from_option( $recommendations[0] ) ) {
			return null;
		}

		return $recommendations[0];
	}

	/**
	 * Give a classic rate the selected option's price, VAT included.
	 *
	 * The shipping method added the rate at the cheapest option's price, so
	 * cost and taxes are both split again from the selected price, taxed as
	 * the method taxed the rate.
	 *
	 * @param  \WC_Shipping_Rate $rate          Classic ShipBG rate.
	 * @param  int               $amount_cents  Selected option's price including VAT, minor units.
	 * @return void
	 */
	private function reprice_rate( \WC_Shipping_Rate $rate, int $amount_cents ): void {
		$taxable = $this->is_rate_taxable( $rate );
		if ( null === $taxable ) {
			return;
		}

		$split = InclusiveShippingTax::split( $amount_cents, $taxable );
		$rate->set_cost( $split['cost'] );
		$rate->set_taxes( $split['taxes'] );
	}

	/**
	 * Whether the ShipBG rates on the cart are taxed for this customer.
	 *
	 * Asked of the method instance behind the first ShipBG rate, so it holds
	 * whichever checkout mode calculated the (possibly cached) rates.
	 *
	 * @return bool|null Null (logged) when the cart has no ShipBG rate or its
	 *                   method instance does not exist.
	 */
	private function are_shipbg_rates_taxable(): ?bool {
		foreach ( WC()->shipping()->get_packages() as $package ) {
			$rates = isset( $package['rates'] ) && is_array( $package['rates'] ) ? $package['rates'] : array();
			foreach ( $rates as $rate ) {
				if ( $rate instanceof \WC_Shipping_Rate && 'shipbg' === $rate->get_method_id() ) {
					return $this->is_rate_taxable( $rate );
				}
			}
		}

		Logger::error( 'Classic ShipBG delivery options without a ShipBG rate on the cart; the selector is not shown.' );
		return null;
	}

	/**
	 * Whether a rate is taxed for this customer, by its shipping method instance.
	 *
	 * @param  \WC_Shipping_Rate $rate  Rate.
	 * @return bool|null Null (logged) when the method instance does not exist.
	 */
	private function is_rate_taxable( \WC_Shipping_Rate $rate ): ?bool {
		$method = \WC_Shipping_Zones::get_shipping_method( $rate->get_instance_id() );
		if ( false === $method ) {
			Logger::error( sprintf( 'Shipping method instance %d of rate %s not found; the rate keeps its price.', $rate->get_instance_id(), $rate->get_id() ) );
			return null;
		}

		return $method->is_taxable();
	}

	/**
	 * Put on each card the price its rate shows: the VAT-inclusive ShipBG
	 * price when the cart shows prices with VAT, else the cost without the
	 * VAT in it. The card template only prints `_shipbg_display_price`.
	 *
	 * @param  array<int, array<string, mixed>> $recommendations  Cards.
	 * @param  bool                             $taxable          Whether the ShipBG rates are taxed for this customer.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_display_prices( array $recommendations, bool $taxable ): array {
		$with_vat = WC()->cart->display_prices_including_tax();
		foreach ( $recommendations as &$option ) {
			if ( ! isset( $option['price']['amount'] ) || ! is_numeric( $option['price']['amount'] ) ) {
				continue;
			}
			$amount                          = (int) $option['price']['amount'];
			$option['_shipbg_display_price'] = $with_vat
				? Money::to_decimal( $amount )
				: InclusiveShippingTax::split( $amount, $taxable )['cost'];
		}
		unset( $option );

		return $recommendations;
	}

	/**
	 * Keep Woo's chosen rate aligned with the ShipBG method posted by checkout AJAX.
	 *
	 * @internal
	 *
	 * @param  string               $default_method  WooCommerce default shipping method.
	 * @param  array<string, mixed> $rates           Available package rates.
	 * @param  string               $_chosen_method  Previously chosen method.
	 * @return string
	 */
	public function handle_woocommerce_shipping_chosen_method( $default_method, $rates, $_chosen_method ): string {
		if ( ! is_array( $rates ) ) {
			return (string) $default_method;
		}

		$posted_method = $this->get_posted_shipbg_shipping_method();
		if ( '' === $posted_method ) {
			// Nothing posted (block checkout / Store API): WooCommerce has just
			// reset to the first rate because the set of rates changed. Keep the
			// customer's rate only when it is one we kept on screen after the
			// carrier refused the address — losing it would flip the checkout to
			// another carrier and hide the reason. Ordinary choices follow Woo.
			$previous = (string) $_chosen_method;
			if (
				'' !== $previous
				&& isset( $rates[ $previous ] )
				&& '' !== UnavailableRate::reason_for_rate( $this->get_session_value( UnavailableRate::SESSION_KEY, array() ), $previous )
			) {
				return $previous;
			}

			return (string) $default_method;
		}

		foreach ( $rates as $rate_id => $_rate ) {
			$rate_base = (string) preg_replace( '/:\d+$/', '', (string) $rate_id );
			if ( $posted_method === $rate_base ) {
				return (string) $rate_id;
			}
		}

		return (string) $default_method;
	}

	/**
	 * Persist the current selection to user meta for next-visit pre-fill.
	 *
	 * @param  \WC_Order $order  Created order.
	 * @return void
	 */
	public function save_customer_preferences( \WC_Order $order ): void {
		$user_id = $order->get_customer_id();
		if ( 0 === $user_id ) {
			return;
		}

		$delivery_type   = (string) $this->get_session_value( 'shipbg_delivery_type', 'address' );
		$selected_option = $this->find_selected_delivery_option();

		update_user_meta( $user_id, '_shipbg_last_delivery_type', $delivery_type );

		if ( is_array( $selected_option ) ) {
			update_user_meta( $user_id, '_shipbg_last_carrier', (string) ( $selected_option['carrier'] ?? '' ) );
		}

		if ( 'pickup' === $delivery_type ) {
			$pickup_point_id = (string) $this->get_session_value( 'shipbg_pickup_point_id', '' );
			$pickup_name     = is_array( $selected_option ) ? (string) ( $selected_option['location_name'] ?? '' ) : '';

			if ( '' !== $pickup_point_id ) {
				update_user_meta( $user_id, '_shipbg_last_pickup_point_id', $pickup_point_id );
				update_user_meta( $user_id, '_shipbg_last_pickup_point_name', $pickup_name );
			}
		}
	}

	// ---------------------------------------------------------------------
	// Internal helpers
	// ---------------------------------------------------------------------

	/**
	 * Resolve the currently "effective" delivery type.
	 *
	 * The WooCommerce chosen shipping method is authoritative. `shipbg_pickup_point`
	 * forces 'pickup', `shipbg_to_address` forces 'address'. Without a shipbg
	 * method chosen (first visit, or a non-shipbg method), we fall back to the
	 * session value, then to the customer preference, then default to 'address'.
	 * Finally, flip if the chosen type has no options but the other does.
	 *
	 * Anchoring to the chosen WC method prevents the broken state where session
	 * keys from a previous order (`shipbg_delivery_type=pickup`) survive into the
	 * next checkout while WC has reset to the default rate (`shipbg_to_address`).
	 *
	 * @param  array<string, mixed> $delivery_options  Current delivery options.
	 * @return string  'address' | 'pickup'
	 */
	private function get_effective_delivery_type( array $delivery_options ): string {
		$chosen = $this->get_selected_shipping_method();

		if ( 'shipbg_pickup_point' === $chosen ) {
			$type = 'pickup';
		} elseif ( 'shipbg_to_address' === $chosen ) {
			$type = 'address';
		} else {
			$type = (string) $this->get_session_value( 'shipbg_delivery_type', '' );

			if ( '' === $type ) {
				$prefs = $this->get_customer_preferences();
				if ( is_array( $prefs ) && ! empty( $prefs['delivery_type'] ) ) {
					$type = (string) $prefs['delivery_type'];
				}
			}

			if ( 'pickup' !== $type && 'address' !== $type ) {
				$type = 'address';
			}
		}

		$has_home   = ! empty( $delivery_options['home_options'] );
		$has_pickup = ! empty( $delivery_options['pickup_options'] );

		if ( 'pickup' === $type && ! $has_pickup && $has_home ) {
			$type = 'address';
		}
		if ( 'address' === $type && ! $has_home && $has_pickup ) {
			$type = 'pickup';
		}

		return $type;
	}

	/**
	 * Fetch and clean the current delivery options from the session.
	 *
	 * @return array<string, mixed>
	 */
	private function get_delivery_options(): array {
		$options = $this->get_session_value( 'shipbg_delivery_options', null );
		if ( ! is_array( $options ) ) {
			return array();
		}

		// Discard stale data from a previous plugin version that may not match the new schema.
		if ( ( $options['_schema_version'] ?? '' ) !== SHIPBG_VERSION ) {
			$this->set_session_value( 'shipbg_delivery_options', null );
			return array();
		}

		unset( $options['_schema_version'] );
		return $options;
	}

	/**
	 * Apply the server's default recommendation before rendering the checkout
	 * fragment so the browser does not need a follow-up update_checkout just
	 * to persist the same selection.
	 *
	 * @param  array<int, array<string, mixed>> $recommendations     Recommendation cards.
	 * @param  string                           $delivery_type       'address' | 'pickup'.
	 * @param  string                           $selected_option_id  Current selected option id.
	 * @return string
	 */
	private function default_selection_from_recommendations( array $recommendations, string $delivery_type, string $selected_option_id ): string {
		if ( '' !== $selected_option_id || empty( $recommendations[0]['id'] ) ) {
			return $selected_option_id;
		}

		$option = $this->default_card( $recommendations, $delivery_type );
		if ( null === $option ) {
			$this->set_session_value( 'shipbg_selected_option_id', '' );
			$this->set_session_value( 'shipbg_delivery_type', 'pickup' );
			$this->set_session_value( 'shipbg_pickup_point_id', '' );
			$this->set_session_value( 'shipbg_carrier_point_id', '' );
			$this->set_session_value( 'shipbg_pickup_point_name', '' );
			return '';
		}

		$selected_option_id = (string) $option['id'];
		$this->set_session_value( 'shipbg_selected_option_id', $selected_option_id );
		$this->set_session_value( 'shipbg_delivery_type', $delivery_type );

		if ( 'pickup' !== $delivery_type ) {
			$this->set_session_value( 'shipbg_pickup_point_id', '' );
			$this->set_session_value( 'shipbg_carrier_point_id', '' );
			$this->set_session_value( 'shipbg_pickup_point_name', '' );
			return $selected_option_id;
		}

		$this->set_session_value( 'shipbg_pickup_point_id', $selected_option_id );
		$this->set_session_value( 'shipbg_carrier_point_id', $this->carrier_point_id_from_option( $option ) );
		$this->set_session_value( 'shipbg_pickup_point_name', $this->pickup_point_name_from_option( $option ) );
		return $selected_option_id;
	}

	/**
	 * Resolve the carrier-native pickup-point id from a delivery option.
	 *
	 * @param  array<string, mixed> $option Delivery option.
	 * @return string
	 */
	private function carrier_point_id_from_option( array $option ): string {
		$metadata = isset( $option['metadata'] ) && is_array( $option['metadata'] ) ? $option['metadata'] : array();
		return (string) ( $option['pickup_point_id'] ?? $metadata['pickup_point_id'] ?? $metadata['carrier_point_id'] ?? '' );
	}

	/**
	 * Compose the human-readable pickup point label stored in session.
	 *
	 * @param  array<string, mixed> $option Delivery option.
	 * @return string
	 */
	private function pickup_point_name_from_option( array $option ): string {
		$name    = (string) ( $option['location_name'] ?? $option['name'] ?? '' );
		$address = (string) ( $option['address'] ?? '' );
		return '' !== $address ? $name . ', ' . $address : $name;
	}

	/**
	 * Store backend-resolved recipient coordinates for the next checkout quote.
	 *
	 * @param  array<string, mixed> $delivery_options  Current delivery options.
	 * @return void
	 */
	private function hydrate_recipient_coordinates( array $delivery_options ): void {
		$coordinates = $delivery_options['customer_coordinates'] ?? null;
		if ( ! is_array( $coordinates ) ) {
			return;
		}

		$latitude  = $coordinates['latitude'] ?? null;
		$longitude = $coordinates['longitude'] ?? null;
		if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) ) {
			return;
		}

		$this->set_session_value( 'shipbg_recipient_lat', (string) $latitude );
		$this->set_session_value( 'shipbg_recipient_lng', (string) $longitude );
	}

	/**
	 * Locate a delivery option by ID across home_options and pickup_options.
	 *
	 * @param  array<string, mixed> $delivery_options  Grouped options.
	 * @param  string               $id                Option ID.
	 * @return array<string, mixed>|null
	 */
	private function find_option_by_id( array $delivery_options, string $id ): ?array {
		if ( '' === $id ) {
			return null;
		}

		$groups = array( 'home_options', 'pickup_options', 'recommended' );
		foreach ( $groups as $group ) {
			if ( empty( $delivery_options[ $group ] ) || ! is_array( $delivery_options[ $group ] ) ) {
				continue;
			}
			foreach ( $delivery_options[ $group ] as $option ) {
				if ( is_array( $option ) && isset( $option['id'] ) && (string) $option['id'] === $id ) {
					return $option;
				}
			}
		}

		return null;
	}

	/**
	 * Resolve a composite option id by (carrier, pickup_point_id) lookup.
	 *
	 * Counterpart to the JS synthetic composite (`<carrier>::<type>:<pointId>`)
	 * written by `SelectionController.selectPickupAtPoint` when the carrier
	 * hasn't yet appeared in `pickup_options`. The next `/checkout/options`
	 * round-trip produces a real option for that pickup_point_id with the
	 * proper service_code; we match it here so the selection survives the
	 * "discard stale" gate.
	 *
	 * @param  array<string, mixed> $delivery_options  Current delivery options.
	 * @param  string               $selected_id       Composite id from session.
	 * @return array<string, mixed>|null
	 */
	private function resolve_option_by_pickup_point_id( array $delivery_options, string $selected_id ): ?array {
		$parts = explode( ':', $selected_id );
		if ( count( $parts ) < 4 ) {
			return null;
		}

		$carrier  = (string) $parts[0];
		$point_id = (string) end( $parts );
		if ( '' === $carrier || '' === $point_id ) {
			return null;
		}
		// From contract 2026-10-28 on the selection names a carrier service too
		// (empty in the JS synthetic composite, which then matches any service).
		$service_code = ServiceSelectionContract::lists_every_service( $delivery_options ) ? (string) $parts[1] : '';

		foreach ( array( 'pickup_options', 'home_options' ) as $group ) {
			if ( empty( $delivery_options[ $group ] ) || ! is_array( $delivery_options[ $group ] ) ) {
				continue;
			}
			foreach ( $delivery_options[ $group ] as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				if ( (string) ( $option['carrier'] ?? '' ) !== $carrier ) {
					continue;
				}
				if ( (string) ( $option['pickup_point_id'] ?? '' ) !== $point_id ) {
					continue;
				}
				if ( '' !== $service_code && (string) ( $option['service_code'] ?? '' ) !== $service_code ) {
					continue;
				}
				return $option;
			}
		}

		return null;
	}

	/**
	 * Build recommendation cards — one option per configured carrier.
	 *
	 * Customers must always see every carrier the merchant has enabled, so
	 * the previous "only show options with a backend-assigned tag" gate
	 * (which hid every carrier that wasn't tagged cheapest/fastest) is
	 * gone. Instead the pool is walked in order (backend pre-ranks by
	 * price) and the first option for each carrier wins its slot. Tagged
	 * options keep their badge for visual emphasis; untagged options
	 * render as a plain card.
	 *
	 * @param  array<string, mixed> $delivery_options   Full delivery options payload.
	 * @param  string               $delivery_type      'pickup' | 'address'.
	 * @param  string               $selected_option_id Currently-selected option ID (may be empty).
	 * @return array<int, array<string, mixed>>
	 */
	private function build_recommendations( array $delivery_options, string $delivery_type, string $selected_option_id ): array {
		$pool = ( 'pickup' === $delivery_type )
			? ( isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array() )
			: ( isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array() );

		if ( empty( $pool ) ) {
			return array();
		}

		$picks           = array();
		$picked_ids      = array();
		$picked_carriers = array();
		$per_service     = ServiceSelectionContract::lists_every_service( $delivery_options );

		foreach ( $pool as $option ) {
			if ( ! is_array( $option ) || empty( $option['id'] ) || isset( $picked_ids[ (string) $option['id'] ] ) ) {
				continue;
			}

			$carrier = isset( $option['carrier'] ) ? (string) $option['carrier'] : '';
			// From contract 2026-10-28 on every carrier service gets its own card.
			$slot = $this->recommendation_slot( $option, $per_service );
			if ( '' === $carrier || isset( $picked_carriers[ $slot ] ) ) {
				continue;
			}

			if ( ! empty( $option['tag'] ) ) {
				$option['_shipbg_tag'] = (string) $option['tag'];
			}

			$picks[ $slot ]                       = $this->name_service_card( $option, $per_service, $delivery_type, $pool );
			$picked_ids[ (string) $option['id'] ] = true;
			$picked_carriers[ $slot ]             = true;
		}

		// Show the user's custom selection when it isn't already represented
		// (e.g. they picked a Speedy office that isn't the cheapest Speedy
		// option we surfaced): it takes the place of the card of its own
		// carrier and delivery type (and from contract 2026-10-28 on service).
		if ( '' !== $selected_option_id && ! isset( $picked_ids[ $selected_option_id ] ) ) {
			foreach ( $pool as $option ) {
				if ( is_array( $option ) && isset( $option['id'] ) && (string) $option['id'] === $selected_option_id ) {
					$option['_shipbg_tag'] = 'selected';
					// It replaces the card of its own carrier and type (and service).
					$picks[ $this->recommendation_slot( $option, $per_service ) ] = $this->name_service_card( $option, $per_service, $delivery_type, $pool );
					break;
				}
			}
		}

		return array_values( $picks );
	}

	/**
	 * Recommendation slot of an option: its carrier and delivery type (office and locker are separate), from contract 2026-10-28 on also its carrier service.
	 *
	 * @param  array<string, mixed> $option      Backend option.
	 * @param  bool                 $per_service Whether every carrier service gets its own card.
	 * @return string
	 */
	private function recommendation_slot( array $option, bool $per_service ): string {
		$carrier = isset( $option['carrier'] ) ? (string) $option['carrier'] : '';
		$type    = isset( $option['delivery_type'] ) ? (string) $option['delivery_type'] : '';
		$slot    = $carrier . ':' . $type;

		return $per_service ? $slot . ':' . (string) ( $option['service_code'] ?? '' ) : $slot;
	}

	/**
	 * Set the card name (`_shipbg_name`) of a carrier service card from contract 2026-10-28 on.
	 *
	 * Address cards of a service the merchant named (`checkout_name`) carry the
	 * backend checkout_label. Pickup cards name the service only where the
	 * carrier offers several at that office. Any other card keeps the name it
	 * had before 2026-10-28.
	 *
	 * @param  array<string, mixed> $option        Backend option.
	 * @param  bool                 $per_service   Whether every carrier service gets its own card.
	 * @param  string               $delivery_type 'pickup' | 'address'.
	 * @param  array<int, mixed>    $pool          Options of that delivery type.
	 * @return array<string, mixed>
	 */
	private function name_service_card( array $option, bool $per_service, string $delivery_type, array $pool ): array {
		if ( ! $per_service ) {
			return $option;
		}

		$named = isset( $option['checkout_name'] ) && is_string( $option['checkout_name'] ) && '' !== trim( $option['checkout_name'] );
		if ( 'pickup' === $delivery_type ) {
			$name = ServiceSelectionContract::pickup_service_label( $option, $pool );
		} else {
			$name = $named ? (string) ( $option['checkout_label'] ?? '' ) : '';
		}
		if ( '' !== $name ) {
			$option['_shipbg_name'] = $name;
		}

		return $option;
	}

	/**
	 * Find the currently selected ShipBG delivery option from the session.
	 *
	 * @return array<string, mixed>|null
	 */
	private function find_selected_delivery_option(): ?array {
		$selected_id      = (string) $this->get_session_value( 'shipbg_selected_option_id', '' );
		$delivery_options = $this->get_session_value( 'shipbg_delivery_options', null );

		if ( '' === $selected_id || ! is_array( $delivery_options ) ) {
			return null;
		}

		$option = $this->find_option_by_id( $delivery_options, $selected_id );
		if ( null !== $option ) {
			return $option;
		}

		return $this->resolve_option_by_pickup_point_id( $delivery_options, $selected_id );
	}

	/**
	 * Whether the given delivery option type maps to a pickup-style delivery.
	 *
	 * @param string $delivery_type Delivery option type ("office", "locker", "postbox", ...).
	 * @return bool
	 */
	private function is_pickup_delivery_option_type( string $delivery_type ): bool {

		return ServiceType::is_pickup( $delivery_type );
	}

	/**
	 * Whether an optimized native ShipBG rate is a pickup carrier/type rate.
	 *
	 * @param  string $method_id  Chosen Woo shipping method.
	 * @return bool
	 */
	private function is_optimized_pickup_method( string $method_id ): bool {
		$meta          = $this->optimized_rate_meta_for_method( $method_id );
		$delivery_type = isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '';
		if ( '' !== $delivery_type ) {
			return ServiceType::is_pickup( $delivery_type );
		}

		$base = (string) preg_replace( '/:\d+$/', '', $method_id );
		if ( 0 !== strpos( $base, 'shipbg_' ) ) {
			return false;
		}

		$parts         = explode( '_', $base );
		$delivery_type = (string) end( $parts );

		return $this->is_pickup_delivery_option_type( $delivery_type );
	}

	/**
	 * Whether the optimized native address rate carries ShipBG rate meta.
	 *
	 * @param  string $method_id  Chosen Woo shipping method.
	 * @return bool
	 */
	private function has_optimized_address_rate_meta( string $method_id ): bool {
		$meta = $this->optimized_rate_meta_for_method( $method_id );
		if ( empty( $meta ) ) {
			return false;
		}

		$delivery_type = isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '';

		return '' !== $delivery_type && ! $this->is_pickup_delivery_option_type( $delivery_type );
	}

	/**
	 * Read cached optimized rate meta for a selected Woo rate.
	 *
	 * @param  string $method_id  Chosen Woo shipping method.
	 * @return array<string, mixed>
	 */
	private function optimized_rate_meta_for_method( string $method_id ): array {
		$all_meta = $this->get_session_value( ShipBGShippingMethod::SESSION_RATE_META_KEY, array() );
		$all_meta = is_array( $all_meta ) ? $all_meta : array();
		$base     = (string) preg_replace( '/:\d+$/', '', $method_id );

		foreach ( $all_meta as $package_meta ) {
			if ( ! is_array( $package_meta ) ) {
				continue;
			}

			foreach ( array( $method_id, $base ) as $candidate ) {
				if ( isset( $package_meta[ $candidate ] ) && is_array( $package_meta[ $candidate ] ) ) {
					return $package_meta[ $candidate ];
				}
			}
		}

		return array();
	}

	/**
	 * Get the currently chosen shipping method ID for the first package.
	 *
	 * @return string
	 */
	private function get_selected_shipping_method(): string {

		// During form submission WooCommerce updates the `chosen_shipping_methods`
		// session value *after* validation, so prefer the just-posted value when
		// it's available.
		$posted = '';
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by has_valid_checkout_nonce() in the same condition.
		if ( $this->has_valid_checkout_nonce() && isset( $_POST['shipping_method'][0] ) ) {
			$posted = sanitize_text_field( wp_unslash( (string) $_POST['shipping_method'][0] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' !== $posted ) {
			return (string) preg_replace( '/:\d+$/', '', $posted );
		}
		$chosen_methods = $this->get_session_value( 'chosen_shipping_methods', array() );
		if ( ! is_array( $chosen_methods ) || ! isset( $chosen_methods[0] ) ) {
			return '';
		}
		// Rates include a ":n" instance suffix (e.g. shipbg_pickup_point:5). Strip it.
		return (string) preg_replace( '/:\d+$/', '', (string) $chosen_methods[0] );
	}

	/**
	 * Read the ShipBG method posted by WooCommerce checkout AJAX.
	 *
	 * @return string
	 */
	private function get_posted_shipbg_shipping_method(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies update_order_review before calculating the fragment; this only mirrors the posted shipping method.
		if ( empty( $_POST['shipping_method'] ) || ! is_array( $_POST['shipping_method'] ) || ! isset( $_POST['shipping_method'][0] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See justification above.
		$posted = is_scalar( $_POST['shipping_method'][0] ) ? sanitize_text_field( wp_unslash( (string) $_POST['shipping_method'][0] ) ) : '';
		$base   = (string) preg_replace( '/:\d+$/', '', $posted );

		return 0 === strpos( $base, 'shipbg_' ) ? $base : '';
	}

	/**
	 * Determine whether the current checkout POST is nonce-verified.
	 *
	 * @return bool
	 */
	private function has_valid_checkout_nonce(): bool {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This method performs the nonce verification.
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This method performs the nonce verification.
		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['woocommerce-process-checkout-nonce'] ) );

		return false !== wp_verify_nonce( $nonce, 'woocommerce-process_checkout' );
	}
	/**
	 * Get the customer's last-used delivery preferences (logged-in users only).
	 *
	 * @return array<string, string>|null
	 */
	private function get_customer_preferences(): ?array {
		$user_id = get_current_user_id();
		if ( 0 === $user_id ) {
			return null;
		}

		$delivery_type     = get_user_meta( $user_id, '_shipbg_last_delivery_type', true );
		$carrier           = get_user_meta( $user_id, '_shipbg_last_carrier', true );
		$pickup_point_id   = get_user_meta( $user_id, '_shipbg_last_pickup_point_id', true );
		$pickup_point_name = get_user_meta( $user_id, '_shipbg_last_pickup_point_name', true );

		if ( empty( $delivery_type ) && empty( $carrier ) ) {
			return null;
		}

		return array(
			'delivery_type'     => is_string( $delivery_type ) ? $delivery_type : '',
			'carrier'           => is_string( $carrier ) ? $carrier : '',
			'pickup_point_id'   => is_string( $pickup_point_id ) ? $pickup_point_id : '',
			'pickup_point_name' => is_string( $pickup_point_name ) ? $pickup_point_name : '',
		);
	}

	/**
	 * Build the carrier-slug → icon URL map used by the frontend.
	 *
	 * @return array<string, string>
	 */
	private function get_carrier_icons(): array {
		$plugin_url = plugin_dir_url( SHIPBG_PLUGIN_FILE );
		$plugin_dir = plugin_dir_path( SHIPBG_PLUGIN_FILE );
		$icons      = array();

		$carriers = \ShipBG\WooCommerce\Services\CarrierService::filter_available_carriers( array( 'econt', 'speedy', 'boxnow', 'sameday', 'bgpost', 'a1post', 'postone', 'direx', 'pigeon' ) );
		foreach ( $carriers as $slug ) {
			$path = 'assets/images/carriers/' . $slug . '.png';
			if ( file_exists( $plugin_dir . $path ) ) {
				$icons[ $slug ] = $plugin_url . $path;
			}
		}

		/**
		 * Filter the carrier icon map exposed to the classic checkout JS.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $icons  Map of carrier slug → icon URL.
		 */
		return (array) apply_filters( 'shipbg_checkout_carrier_icons', $icons );
	}

	/**
	 * Labels localized to the frontend JS + templates.
	 *
	 * @return array<string, string>
	 */
	private function get_js_labels(): array {
		$labels = array(
			'to_address'         => __( 'To Address', 'shipbg-for-woocommerce' ),
			'to_pickup_point'    => __( 'To Pickup Point', 'shipbg-for-woocommerce' ),
			'select_point'       => __( 'Select a pickup point', 'shipbg-for-woocommerce' ),
			'search_point'       => __( 'Search for a pickup point', 'shipbg-for-woocommerce' ),
			'search_placeholder' => __( 'Search by office name...', 'shipbg-for-woocommerce' ),
			'search_or_address'  => __( 'Search office or enter address...', 'shipbg-for-woocommerce' ),
			'browse_map'         => __( 'Browse on map', 'shipbg-for-woocommerce' ),
			'loading'            => __( 'Loading...', 'shipbg-for-woocommerce' ),
			'searching'          => __( 'Searching...', 'shipbg-for-woocommerce' ),
			'no_results'         => __( 'No results found', 'shipbg-for-woocommerce' ),
			'error'              => __( 'Error fetching pickup points', 'shipbg-for-woocommerce' ),
			'select'             => __( 'Select', 'shipbg-for-woocommerce' ),
			'selected'           => __( 'Selected', 'shipbg-for-woocommerce' ),
			'close'              => __( 'Close', 'shipbg-for-woocommerce' ),
			'list'               => __( 'List', 'shipbg-for-woocommerce' ),
			'map'                => __( 'Map', 'shipbg-for-woocommerce' ),
			'search'             => __( 'Search', 'shipbg-for-woocommerce' ),
			'you_are_here'       => __( 'You are here', 'shipbg-for-woocommerce' ),
			'no_options'         => __( 'Enter your address to see shipping options.', 'shipbg-for-woocommerce' ),
			'addresses'          => __( 'Addresses', 'shipbg-for-woocommerce' ),
			'offices'            => __( 'Offices', 'shipbg-for-woocommerce' ),
			'tag_closest'        => __( 'Closest', 'shipbg-for-woocommerce' ),
			'tag_cheapest'       => __( 'Cheapest', 'shipbg-for-woocommerce' ),
			'tag_fastest'        => __( 'Fastest', 'shipbg-for-woocommerce' ),
			'tag_recommended'    => __( 'Recommended', 'shipbg-for-woocommerce' ),
			'tag_selected'       => __( 'Your pick', 'shipbg-for-woocommerce' ),
		);

		return PickerLabels::filter( $labels, \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ? 'optimized' : 'classic' );
	}

	/**
	 * Get a value from the WooCommerce session safely.
	 *
	 * @param  string $key       Session key.
	 * @param  mixed  $fallback  Fallback value.
	 * @return mixed
	 */
	private function get_session_value( string $key, $fallback = null ) {
		return WC()->session ? WC()->session->get( $key, $fallback ) : $fallback;
	}

	/**
	 * Set a value in the WooCommerce session safely.
	 *
	 * @param  string $key    Session key.
	 * @param  mixed  $value  Value to set.
	 * @return void
	 */
	private function set_session_value( string $key, $value ): void {
		if ( WC()->session ) {
			WC()->session->set( $key, $value );
		}
	}
}
