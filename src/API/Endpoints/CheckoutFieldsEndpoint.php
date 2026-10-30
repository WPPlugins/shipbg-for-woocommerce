<?php
/**
 * CheckoutFieldsEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Admin\CheckoutFieldsNotice;

/**
 * REST endpoint for adjusting WooCommerce checkout fields required by ShipBG.
 *
 * @since 1.0.0
 */
class CheckoutFieldsEndpoint extends RestController {

	/**
	 * REST base path for this endpoint.
	 *
	 * @var string
	 */
	protected $rest_base = 'checkout';

	/**
	 * Register the REST routes exposed by this endpoint.
	 *
	 * @return void
	 */
	public function register_routes() {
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
			'/cache/clear',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'clear_cache' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);
	}

	/**
	 * Mark the billing phone field as required.
	 *
	 * @return \WP_REST_Response
	 */
	public function fix_phone() {
		update_option( 'woocommerce_checkout_phone_field', 'required' );

		$notice = new CheckoutFieldsNotice();
		$notice->clear_cache();

		return $this->success_response(
			array(
				'message'        => __( 'Billing phone field set to required.', 'shipbg-for-woocommerce' ),
				'phone_required' => 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' ),
			)
		);
	}

	/**
	 * Clear the cached checkout-fields notice state.
	 *
	 * @return \WP_REST_Response
	 */
	public function clear_cache() {
		$notice = new CheckoutFieldsNotice();
		$notice->clear_cache();

		return $this->success_response(
			array( 'message' => __( 'Cache cleared.', 'shipbg-for-woocommerce' ) )
		);
	}
}
