<?php
/**
 * PrivacyHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\\WC_Abstract_Privacy' ) ) {
	return;
}

/**
 * Handles WordPress GDPR privacy tools integration.
 */
class PrivacyHandler extends \WC_Abstract_Privacy {

	private const META_KEYS = array(
		'_shipbg_shipment_id',
		'_shipbg_carrier',
		'_shipbg_tracking_code',
		'_shipbg_label_url',
		'_shipbg_label_ready',
		'_shipbg_status',
		'_shipbg_service_type',
		'_shipbg_pickup_point_id',
		'_shipbg_pickup_point_name',
		'_shipbg_rate_amount',
		'_shipbg_rate_currency',
		'_shipbg_metabox_settings',
	);

	/**
	 * Initialize privacy handler with exporter and eraser.
	 */
	public function __construct() {
		parent::__construct( 'ShipBG for WooCommerce' );

		\call_user_func(
			array( $this, 'add_exporter' ),
			'shipbg-order-data',
			__( 'ShipBG order shipping data', 'shipbg-for-woocommerce' ),
			array( $this, 'order_data_exporter' )
		);

		\call_user_func(
			array( $this, 'add_eraser' ),
			'shipbg-order-data',
			__( 'ShipBG order shipping data', 'shipbg-for-woocommerce' ),
			array( $this, 'order_data_eraser' )
		);
	}

	/**
	 * Get the privacy policy content for the admin suggestion.
	 *
	 * @return string
	 */
	public function get_privacy_message() {
		$message = sprintf(
			/* translators: 1: opening anchor tag to privacy policy, 2: closing anchor tag, 3: opening anchor tag to terms page, 4: closing anchor tag. */
			__( 'ShipBG for WooCommerce sends order data to the ShipBG API to create and manage shipments. This includes recipient address, parcel dimensions, and order reference. Read the ShipBG Privacy Policy at %1$shttps://shipbg.com/privacy%2$s and Terms of Service at %3$shttps://shipbg.com/terms%4$s.', 'shipbg-for-woocommerce' ),
			'<a href="https://shipbg.com/privacy" target="_blank" rel="noopener noreferrer">',
			'</a>',
			'<a href="https://shipbg.com/terms" target="_blank" rel="noopener noreferrer">',
			'</a>'
		);

		return \call_user_func( 'wpautop', $message );
	}

	/**
	 * Export ShipBG-related personal data for an order.
	 *
	 * @param  string $email_address Customer email address.
	 * @param  int    $page          Page number.
	 * @return array<string, mixed>
	 */
	public function order_data_exporter( $email_address, $page = 1 ) {
		$orders = $this->get_orders_by_email( (string) $email_address, (int) $page );

		$data_to_export = array();

		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$order_data = array();

			foreach ( self::META_KEYS as $meta_key ) {
				$meta_value = $order->get_meta( $meta_key, true );

				if ( ! $this->has_meta_value( $meta_value ) ) {
					continue;
				}

				$order_data[] = array(
					'name'  => $meta_key,
					'value' => $this->normalize_meta_value( $meta_value ),
				);
			}

			if ( empty( $order_data ) ) {
				continue;
			}

			$order_id = \call_user_func( array( $order, 'get_id' ) );

			$data_to_export[] = array(
				'group_id'    => 'woocommerce_orders',
				'group_label' => __( 'WooCommerce Orders', 'shipbg-for-woocommerce' ),
				'item_id'     => 'order-' . (string) $order_id,
				'data'        => $order_data,
			);
		}

		return array(
			'data' => $data_to_export,
			'done' => count( $orders ) < 10,
		);
	}

	/**
	 * Erase ShipBG-related personal data from orders.
	 *
	 * @param  string $email_address Customer email address.
	 * @param  int    $page          Page number.
	 * @return array<string, mixed>
	 */
	public function order_data_eraser( $email_address, $page = 1 ) {
		$orders = $this->get_orders_by_email( (string) $email_address, (int) $page );

		$items_removed = false;

		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$order_modified = false;

			foreach ( self::META_KEYS as $meta_key ) {
				$meta_value = $order->get_meta( $meta_key, true );

				if ( ! $this->has_meta_value( $meta_value ) ) {
					continue;
				}

				$order->delete_meta_data( $meta_key );
				$order_modified = true;
			}

			if ( $order_modified ) {
				$order->save();
				$items_removed = true;
			}
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $orders ) < 10,
		);
	}

	/**
	 * Get WooCommerce orders by customer email address.
	 *
	 * @param  string $email Customer email.
	 * @param  int    $page  Page number.
	 * @return array<int, \WC_Order>
	 */
	private function get_orders_by_email( string $email, int $page ): array {
		$customer = sanitize_email( $email );

		$user = \call_user_func( 'get_user_by', 'email', $customer );
		if ( $user && isset( $user->ID ) ) {
			$customer = array(
				(int) $user->ID,
				$customer,
			);
		}

		$orders = wc_get_orders(
			array(
				'customer' => $customer,
				'limit'    => 10,
				'page'     => max( 1, $page ),
				'return'   => 'objects',
				'orderby'  => 'date',
				'order'    => 'DESC',
			)
		);

		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Check if an order has any ShipBG meta values.
	 *
	 * @param  mixed $meta_value Meta value.
	 * @return bool
	 */
	private function has_meta_value( $meta_value ): bool {
		if ( null === $meta_value ) {
			return false;
		}

		if ( is_string( $meta_value ) ) {
			return '' !== trim( $meta_value );
		}

		if ( is_array( $meta_value ) ) {
			return ! empty( $meta_value );
		}

		return true;
	}

	/**
	 * Normalize a meta value to a string for export.
	 *
	 * @param  mixed $meta_value Meta value.
	 * @return string
	 */
	private function normalize_meta_value( $meta_value ): string {
		if ( is_scalar( $meta_value ) ) {
			return (string) $meta_value;
		}

		$encoded = wp_json_encode( $meta_value );

		return false === $encoded ? '' : $encoded;
	}
}
