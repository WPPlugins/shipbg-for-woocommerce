<?php
/**
 * CarrierRoutingPage file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Core\Capabilities;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\CarrierService;

/**
 * Carrier Routing Page class.
 *
 * Renders the Carrier Routing section under WooCommerce → Settings → ShipBG.
 * Registers REST API endpoints that proxy to the ShipBG backend:
 * - GET    /carrier-routing  — list carrier routing configuration.
 * - PUT    /carrier-routing  — update carrier routing configuration.
 *
 * @since 1.0.0
 */
class CarrierRoutingPage {

	/**
	 * Menu slug for the admin page.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'shipbg-carrier-routing';

	/**
	 * API client instance.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Carrier-account discovery error exposed to the admin UI.
	 *
	 * @var string
	 */
	private $carrier_discovery_error = '';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client|null $client API client instance (null if not connected).
	 */
	public function __construct( $client ) {
		$this->client = $client;
	}

	/**
	 * Initialize WordPress hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Render the admin page content.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		wc_get_template(
			'admin/carrier-routing.php',
			array(),
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * Enqueue scripts and styles on the carrier routing page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'shipbg' !== $tab || 'carrier_routing' !== $section ) {
			return;
		}

		wp_enqueue_style(
			'shipbg-carrier-routing',
			SHIPBG_PLUGIN_URL . 'assets/css/admin/carrier-routing.css',
			array(),
			SHIPBG_VERSION
		);

		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_enqueue_script(
			'shipbg-carrier-routing',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/carrier-routing.js',
			array( 'jquery', 'jquery-ui-sortable', 'wp-api-fetch' ),
			SHIPBG_VERSION,
			true
		);

		$carriers = $this->get_carriers_for_delivery_type_js();

		wp_localize_script(
			'shipbg-carrier-routing',
			'ShipBGCarrierRouting',
			array(
				'ajaxRestUrl'    => esc_url_raw( rest_url( 'shipbg/v1/carrier-routing' ) ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'i18n'           => $this->get_i18n_strings(),
				'deliveryTypes'  => array(
					array(
						'key'   => 'address',
						'label' => __( 'To address', 'shipbg-for-woocommerce' ),
					),
					array(
						'key'   => 'office',
						'label' => __( 'To office', 'shipbg-for-woocommerce' ),
					),
					array(
						'key'   => 'locker',
						'label' => __( 'To locker', 'shipbg-for-woocommerce' ),
					),
				),
				'carriers'       => $carriers,
				'discoveryError' => $this->carrier_discovery_error,
			)
		);
	}

	/**
	 * Register REST API routes for carrier routing management.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		// GET / PUT carrier-routing.
		register_rest_route(
			'shipbg/v1',
			'/carrier-routing',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_list' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'handle_update' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);
	}

	/**
	 * Permission callback for carrier routing REST endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @return bool|\WP_Error True if permitted, WP_Error otherwise.
	 */
	public function check_permission() {
		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			return new \WP_Error(
				'shipbg_rest_forbidden',
				__( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * REST handler: list carrier routing configuration.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_list( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST API.
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		try {
			$response = $this->client->get( '/carrier-routing' );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * REST handler: update carrier routing configuration.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_update( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		try {
			$response = $this->client->put( '/carrier-routing', $body );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * Check if the API client is configured.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error|null Null if configured, WP_Error otherwise.
	 *
	 * @phpstan-assert !null $this->client
	 */
	private function require_api_client() {
		if ( ! $this->client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		return null;
	}

	/**
	 * Get the list of configured carriers with delivery methods for the JS UI.
	 *
	 * Fetches carrier accounts from the ShipBG API and returns an array of
	 * slug/name/delivery_methods tuples. A discovery failure is kept separately
	 * so JavaScript can block editing instead of treating it as an empty catalog.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{slug: string, name: string, delivery_methods: array<string>}>
	 */
	private function get_carriers_for_delivery_type_js(): array {
		$this->carrier_discovery_error = '';

		if ( ! $this->client instanceof Client ) {
			$this->carrier_discovery_error = __( 'ShipBG API is not connected. Carrier routing cannot be edited.', 'shipbg-for-woocommerce' );

			return array();
		}

		try {
			$response = $this->client->get( '/carrier-accounts' );
			$accounts = is_array( $response ) ? $response : array();
		} catch ( ApiException $e ) {
			$this->carrier_discovery_error = $e->getMessage();

			return array();
		}

		$carriers = array();
		$seen     = array();

		foreach ( $accounts as $account ) {
			$slug = isset( $account['carrier'] ) ? (string) $account['carrier'] : '';

			if ( '' === $slug || isset( $seen[ $slug ] ) ) {
				continue;
			}

			$seen[ $slug ] = true;
			$name          = CarrierService::CARRIERS[ $slug ] ?? $slug;

			// Get delivery methods for this carrier from CarrierService.
			$delivery_methods = array_keys( CarrierService::get_carrier_delivery_methods( $slug ) );

			$carriers[] = array(
				'slug'             => $slug,
				'name'             => $name,
				'delivery_methods' => $delivery_methods,
			);
		}

		return $carriers;
	}

	/**
	 * Get internationalised strings for JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Translation strings keyed by identifier.
	 */
	private function get_i18n_strings(): array {
		return array(
			'saving'        => __( 'Saving…', 'shipbg-for-woocommerce' ),
			'saved'         => __( 'Saved', 'shipbg-for-woocommerce' ),
			'errorSaving'   => __( 'Error saving configuration.', 'shipbg-for-woocommerce' ),
			'errorLoading'  => __( 'Error loading configuration.', 'shipbg-for-woocommerce' ),
			'enabled'       => __( 'Enabled', 'shipbg-for-woocommerce' ),
			'disabled'      => __( 'Disabled', 'shipbg-for-woocommerce' ),
			'dragToReorder' => __( 'Drag to reorder', 'shipbg-for-woocommerce' ),
		);
	}
}
