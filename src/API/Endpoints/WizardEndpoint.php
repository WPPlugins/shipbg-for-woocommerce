<?php
/**
 * WizardEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Admin\CheckoutFieldsNotice;
use ShipBG\WooCommerce\Admin\ShippingZoneSetup;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\DefaultCustomerLocation;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

/**
 * Wizard Endpoint class
 *
 * Handles setup wizard operations.
 *
 * @since 1.0.0
 */
class WizardEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'wizard';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/checkout-mode',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'checkout_appearance' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_checkout_mode' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
					'args'                => array(
						'mode' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( CheckoutModeSetting::MODE_CLASSIC, CheckoutModeSetting::MODE_OPTIMIZED ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/zone',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'setup_zone' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/fix-phone',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'fix_phone' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/default-location',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'set_default_location' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/finish',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'finish' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/preflight',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'check_preflight' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);
	}

	/**
	 * Setup shipping zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function setup_zone() {
		$result = ShippingZoneSetup::setup_zone();

		if ( is_wp_error( $result ) ) {
			return $this->error_response(
				$result->get_error_code(),
				$result->get_error_message(),
				400
			);
		}

		return $this->success_response( $result );
	}

	/**
	 * Fix checkout phone field.
	 *
	 * @return \WP_REST_Response
	 */
	public function fix_phone() {
		update_option( 'woocommerce_checkout_phone_field', 'required' );
		( new CheckoutFieldsNotice() )->clear_cache();

		return $this->success_response(
			array(
				'message'        => __( 'Billing phone field set to required.', 'shipbg-for-woocommerce' ),
				'phone_required' => 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' ),
			)
		);
	}

	/**
	 * Set WooCommerce default customer location to the store base address.
	 *
	 * @return \WP_REST_Response
	 */
	public function set_default_location() {
		DefaultCustomerLocation::use_shop_base_address();

		return $this->success_response(
			array(
				'message'                     => __( 'Default customer location set to shop base address.', 'shipbg-for-woocommerce' ),
				'default_location_configured' => DefaultCustomerLocation::is_configured(),
			)
		);
	}

	/**
	 * Finish wizard.
	 *
	 * @return \WP_REST_Response
	 */
	public function finish() {
		update_option( 'shipbg_setup_wizard_completed', 'yes' );

		return $this->success_response(
			array(
				'redirect' => \admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=general' ),
			)
		);
	}

	/**
	 * Run preflight checks.
	 *
	 * @return \WP_REST_Response
	 */
	public function check_preflight() {
		$token           = ( new AuthService() )->get_token();
		$carrier_service = empty( $token ) ? null : new CarrierService( new Client( Plugin::get_api_url(), $token ) );
		$checks          = ( new CheckoutFieldsNotice( $carrier_service ) )->get_wizard_checks();

		return $this->success_response( $checks );
	}

	/**
	 * Describe the active WooCommerce checkout surface and saved appearance.
	 *
	 * @return \WP_REST_Response
	 */
	public function checkout_appearance() {
		return $this->success_response(
			array(
				'mode'   => CheckoutModeSetting::get_mode(),
				'blocks' => ( new CheckoutFieldsNotice() )->is_blocks_checkout(),
			)
		);
	}

	/**
	 * Save a merchant's explicit classic-checkout appearance choice.
	 *
	 * @param \WP_REST_Request $request Requested appearance.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_checkout_mode( \WP_REST_Request $request ) {
		$mode = $request->get_param( 'mode' );
		if ( ( new CheckoutFieldsNotice() )->is_blocks_checkout() ) {
			return $this->error_response( 'blocks_checkout', __( 'Your store uses the WooCommerce checkout block.', 'shipbg-for-woocommerce' ), 409 );
		}
		update_option( CheckoutModeSetting::OPTION_KEY, $mode );
		return $this->checkout_appearance();
	}
}
