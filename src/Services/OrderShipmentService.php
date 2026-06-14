<?php
/**
 * OrderShipmentService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ConnectionException;
use ShipBG\WooCommerce\API\Exceptions\RateLimitException;
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Shipping\ServiceType;

/**
 * Order shipment service.
 *
 * Handles shipment-related operations for the order metabox.
 *
 * @since 1.0.0
 */
class OrderShipmentService {

	/**
	 * Sender settings instance.
	 *
	 * @var SenderSettings
	 */
	private $sender_settings;

	/**
	 * Constructor.
	 *
	 * @param SenderSettings $sender_settings Sender settings instance.
	 */
	public function __construct( SenderSettings $sender_settings ) {
		$this->sender_settings = $sender_settings;
	}

	/**
	 * Recalculate shipping for an order.
	 *
	 * @param int   $order_id  Order ID.
	 * @param array $form_data Form data from the request.
	 * @return array<string, mixed>
	 */
	public function recalculate_shipping( int $order_id, array $form_data ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
			);
		}

		if ( 0 === count( $order->get_items() ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Add products before recalculating shipping', 'shipbg-for-woocommerce' ),
			);
		}

		if ( empty( $order->get_shipping_city() ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Set a shipping address first', 'shipbg-for-woocommerce' ),
			);
		}

		$root = isset( $form_data['root'] ) && is_array( $form_data['root'] ) ? $form_data['root'] : array();

		$carrier_meta = isset( $root['courier'] ) && '' !== (string) $root['courier']
			? sanitize_title( (string) $root['courier'] )
			: sanitize_title( (string) $order->get_meta( '_shipbg_carrier' ) );

		$service_type_meta = isset( $root['service_type'] ) && '' !== (string) $root['service_type']
			? sanitize_text_field( (string) $root['service_type'] )
			: sanitize_text_field( (string) $order->get_meta( '_shipbg_service_type' ) );

		if ( '' === $carrier_meta || '' === $service_type_meta ) {
			return array(
				'success' => false,
				'error'   => __( 'Carrier and service type are required', 'shipbg-for-woocommerce' ),
			);
		}

		$pickup_point_id   = isset( $root['pickup_point_id'] ) ? sanitize_text_field( (string) $root['pickup_point_id'] ) : '';
		$pickup_point_name = isset( $root['pickup_point_name'] ) ? sanitize_text_field( (string) $root['pickup_point_name'] ) : '';

		$parcel = isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array();
		$weight = isset( $parcel['weight'] ) && is_numeric( $parcel['weight'] ) ? (float) $parcel['weight'] : 0.0;
		if ( $weight <= 0 ) {
			return array(
				'success' => false,
				'error'   => __( 'Weight is required for recalculation', 'shipbg-for-woocommerce' ),
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
			);
		}

		try {
			$shipping_country = $order->get_shipping_country();
			$recipient_name   = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
			$recipient        = array(
				'name'         => '' !== $recipient_name ? $recipient_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'phone'        => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
				'city'         => $order->get_shipping_city(),
				'postal_code'  => $order->get_shipping_postcode(),
				'country_code' => ! empty( $shipping_country ) ? $shipping_country : 'BG',
				'street'       => $order->get_shipping_address_1(),
			);

			$sender_settings = $this->sender_settings->get_sender_address();
			$sender          = array(
				'name'          => isset( $sender_settings['name'] ) ? (string) $sender_settings['name'] : '',
				'phone'         => isset( $sender_settings['phone'] ) ? (string) $sender_settings['phone'] : '',
				'city'          => isset( $sender_settings['city'] ) ? (string) $sender_settings['city'] : '',
				'postal_code'   => isset( $sender_settings['postal_code'] ) ? (string) $sender_settings['postal_code'] : '',
				'country_code'  => isset( $sender_settings['country_code'] ) ? strtoupper( (string) $sender_settings['country_code'] ) : 'BG',
				'street'        => isset( $sender_settings['street'] ) ? (string) $sender_settings['street'] : '',
				'street_number' => isset( $sender_settings['street_number'] ) ? (string) $sender_settings['street_number'] : '',
			);

			$parcel_payload = array( 'weight' => $weight );
			if ( isset( $parcel['length'] ) && is_numeric( $parcel['length'] ) ) {
				$parcel_payload['length'] = (float) $parcel['length'];
			}
			if ( isset( $parcel['width'] ) && is_numeric( $parcel['width'] ) ) {
				$parcel_payload['width'] = (float) $parcel['width'];
			}
			if ( isset( $parcel['height'] ) && is_numeric( $parcel['height'] ) ) {
				$parcel_payload['height'] = (float) $parcel['height'];
			}

			$options = array();
			if ( isset( $form_data['options'] ) && is_array( $form_data['options'] ) ) {
				$posted_options = $form_data['options'];

				if ( isset( $posted_options['cod_amount'] ) && is_numeric( $posted_options['cod_amount'] ) ) {
					$options['cod_amount'] = (float) $posted_options['cod_amount'];
				}

				if ( isset( $posted_options['declared_value'] ) && is_numeric( $posted_options['declared_value'] ) ) {
					$options['declared_value'] = (int) round( (float) $posted_options['declared_value'] * 100 );
				}

				if ( isset( $posted_options['fragile'] ) ) {
					$options['fragile'] = (bool) $posted_options['fragile'];
				}

				if ( isset( $posted_options['note'] ) ) {
					$options['note'] = sanitize_text_field( (string) $posted_options['note'] );
				}
			}

			// Default declared_value to the order's net total (same as
			// CreateShipmentAction) so rate-calculation triggers Speedy
			// insurance premium even when the metabox JS doesn't echo
			// declared_value back in form_data.
			if ( ! isset( $options['declared_value'] ) ) {
				$subtotal = (float) $order->get_subtotal();
				if ( $subtotal > 0 ) {
					$options['declared_value'] = (int) round( $subtotal * 100 );
				}
			}

			$carrier_options = isset( $form_data['carrier_options'] ) && is_array( $form_data['carrier_options'] )
				? $form_data['carrier_options']
				: array();

			if ( ! empty( $root['pickup_point_id'] ) ) {
				$recipient['office_id'] = sanitize_text_field( (string) $root['pickup_point_id'] );

				if ( ! isset( $carrier_options[ $carrier_meta ] ) || ! is_array( $carrier_options[ $carrier_meta ] ) ) {
					$carrier_options[ $carrier_meta ] = array();
				}
				$carrier_options[ $carrier_meta ]['pickup_point_id'] = sanitize_text_field( (string) $root['pickup_point_id'] );
			}

			$carrier_options = self::normalize_carrier_options_for_rates( $carrier_options );

			// The Speedy declared-value (insurance) toggle is settings-page-only
			// (no metabox control), so the metabox form never echoes it back.
			// Inject it from the merchant's saved carrier defaults so the
			// recalculated quote gates insurance exactly like checkout and
			// shipment creation do.
			if ( in_array( $carrier_meta, array( 'speedy', 'sameday' ), true ) && ! isset( $carrier_options[ $carrier_meta ]['declared_value_enabled'] ) ) {
				$declared_value_enabled = $this->get_declared_value_enabled_default( $carrier_meta, $token );
				if ( null !== $declared_value_enabled ) {
					$carrier_options[ $carrier_meta ] = isset( $carrier_options[ $carrier_meta ] ) && is_array( $carrier_options[ $carrier_meta ] )
						? $carrier_options[ $carrier_meta ]
						: array();

					$carrier_options[ $carrier_meta ]['declared_value_enabled'] = $declared_value_enabled;
				}
			}

			$categories = array();
			foreach ( $order->get_items() as $item ) {
				$terms = get_the_terms( $item->get_product_id(), 'product_cat' );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$categories = array_merge( $categories, wp_list_pluck( $terms, 'slug' ) );
				}
			}

			$context = array(
				'calculation_source' => 'order',
				'order_total'        => (int) round( (float) $order->get_subtotal() * 100 ),
				'product_categories' => array_values( array_unique( $categories ) ),
				'carrier_options'    => $carrier_options,
			);

			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$rate_service = new RateService( $client );

			$is_pickup_service = in_array( $service_type_meta, array( 'door_to_office', 'office_to_office' ), true );
			$rate_type         = $is_pickup_service ? 'pickup' : 'home';
			$result            = $rate_service->calculate( $sender, $recipient, $parcel_payload, $options, array( $carrier_meta ), $context );
			$rates             = isset( $result['rates'] ) && is_array( $result['rates'] ) ? $result['rates'] : array();

			if ( 0 === count( $rates ) ) {
				$error_messages = array();
				if ( isset( $result['errors'] ) && is_array( $result['errors'] ) ) {
					foreach ( $result['errors'] as $err ) {
						if ( is_array( $err ) && ! empty( $err['message'] ) ) {
							$error_messages[] = sanitize_text_field( (string) $err['message'] );
						}
					}
				}

				return array(
					'success' => false,
					'error'   => ! empty( $error_messages )
						? implode( ' ', $error_messages )
						: __( 'No rates available for this destination. Check the shipping address and carrier settings.', 'shipbg-for-woocommerce' ),
				);
			}

			$matched_rate = null;
			foreach ( $rates as $candidate_rate ) {
				if ( ! is_array( $candidate_rate ) ) {
					continue;
				}

				$candidate_carrier  = isset( $candidate_rate['carrier'] ) ? sanitize_title( (string) $candidate_rate['carrier'] ) : '';
				$candidate_delivery = isset( $candidate_rate['delivery_type'] ) ? sanitize_text_field( (string) $candidate_rate['delivery_type'] ) : '';

				// Backend rates emit canonical pickup delivery types (office /
				// locker / postbox); 'pickup_point' is only the legacy alias.
				// Match any of them so an office/locker order recalculates
				// instead of failing with "no matching rate".
				$candidate_is_pickup = in_array( $candidate_delivery, array( 'pickup_point', 'office', 'locker', 'postbox' ), true );
				if ( $carrier_meta === $candidate_carrier && $is_pickup_service === $candidate_is_pickup ) {
					$matched_rate = $candidate_rate;
					break;
				}
			}

			if ( ! is_array( $matched_rate ) ) {
				return array(
					'success' => false,
					'error'   => __( 'No matching rate found for the selected carrier and service type', 'shipbg-for-woocommerce' ),
				);
			}

			$price_eur = isset( $matched_rate['rate_amount'] ) && is_numeric( $matched_rate['rate_amount'] )
				? (float) $matched_rate['rate_amount']
				: 0.0;
			$price     = (int) round( $price_eur * 100 );

			$is_intentional_zero = \ShipBG\WooCommerce\Services\RateSnapshot::is_intentional_zero_rate( $order );

			if ( $price <= 0 && ! ( 0 === $price && $is_intentional_zero ) ) {
				return array(
					'success' => false,
					'error'   => __( 'Cannot recalculate to zero rate — no pricing rule applied. Check carrier account configuration.', 'shipbg-for-woocommerce' ),
				);
			}

			$currency   = isset( $matched_rate['rate_currency'] ) ? sanitize_text_field( (string) $matched_rate['rate_currency'] ) : '';
			$svc_code   = isset( $matched_rate['service_code'] ) ? sanitize_text_field( (string) $matched_rate['service_code'] ) : '';
			$account_id = isset( $matched_rate['carrier_account_id'] ) ? sanitize_text_field( (string) $matched_rate['carrier_account_id'] ) : '';
			$est_days   = isset( $matched_rate['estimated_days'] ) ? absint( $matched_rate['estimated_days'] ) : 0;

			if ( 'pickup' === $rate_type && '' === $pickup_point_id ) {
				return array(
					'success' => false,
					'error'   => __( 'Pickup point is required for this service type', 'shipbg-for-woocommerce' ),
				);
			}

			$shipment_id     = $order->get_meta( '_shipbg_shipment_id' );
			$shipment_status = $order->get_meta( '_shipbg_status' );

			if ( $shipment_id && in_array( $shipment_status, array( 'draft', 'rated' ), true ) ) {
				try {
					$cancel_token = $auth_service->get_token();
					if ( ! empty( $cancel_token ) ) {
						$shipment_client = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $cancel_token );
						$shipment_svc    = new ShipmentService( $shipment_client, $this->sender_settings );
						$shipment_svc->cancel( $shipment_id );
					}
				} catch ( ApiException $e ) {
					Logger::error( sprintf( 'Failed to cancel shipment %s for recalculation: %s', $shipment_id, $e->getMessage() ) );
				}

				$order->add_order_note(
					sprintf(
						/* translators: %s: ShipBG shipment identifier. */
						__( 'Previous shipment (%s) cancelled for shipping recalculation.', 'shipbg-for-woocommerce' ),
						$shipment_id
					)
				);

				$order->delete_meta_data( '_shipbg_shipment_id' );
				$order->delete_meta_data( '_shipbg_status' );
				$order->delete_meta_data( '_shipbg_tracking_code' );
				$order->delete_meta_data( '_shipbg_label_url' );
			}

			$metabox_settings                      = isset( $form_data['raw'] ) && is_array( $form_data['raw'] ) ? $form_data['raw'] : array();
			$metabox_settings['courier']           = $carrier_meta;
			$metabox_settings['service_type']      = $service_type_meta;
			$metabox_settings['pickup_point_id']   = 'pickup' === $rate_type ? $pickup_point_id : '';
			$metabox_settings['pickup_point_name'] = 'pickup' === $rate_type ? $pickup_point_name : '';

			$current_shipping = 0;
			foreach ( $order->get_shipping_methods() as $item ) {
				$mid = (string) $item->get_method_id();
				if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
					$current_shipping += (int) round( (float) $item->get_total() * 100 );
				}
			}

			if ( $current_shipping > 0 && $price === $current_shipping ) {
				$order->update_meta_data( '_shipbg_carrier', $carrier_meta );
				$order->update_meta_data( '_shipbg_carrier_account_id', $account_id );
				$order->update_meta_data( '_shipbg_service_type', $service_type_meta );
				$order->update_meta_data( '_shipbg_service_code', $svc_code );
				$order->update_meta_data( '_shipbg_delivery_type', ServiceType::with_recipient( $service_type_meta, 'pickup' === $rate_type ) );
				$order->update_meta_data( '_shipbg_pickup_point_id', 'pickup' === $rate_type ? $pickup_point_id : '' );
				$order->update_meta_data( '_shipbg_pickup_point_name', 'pickup' === $rate_type ? $pickup_point_name : '' );
				$order->update_meta_data( '_shipbg_metabox_settings', $metabox_settings );
				$order->save();

				return array(
					'success' => true,
					'message' => __( 'Shipping rate confirmed — no price change.', 'shipbg-for-woocommerce' ),
				);
			}

			if ( $current_shipping > 0 && $price !== $current_shipping ) {
				$pending_data = array(
					'carrier_meta'      => $carrier_meta,
					'service_type_meta' => $service_type_meta,
					'rate_type'         => $rate_type,
					'price'             => $price,
					'currency'          => $currency,
					'svc_code'          => $svc_code,
					'account_id'        => $account_id,
					'est_days'          => $est_days,
					'pickup_point_id'   => $pickup_point_id,
					'pickup_point_name' => $pickup_point_name,
					'form_data'         => $form_data,
				);

				set_transient( 'shipbg_pending_rate_' . $order_id, $pending_data, 600 );

				return array(
					'success'            => true,
					'needs_confirmation' => true,
					'old_price'          => $current_shipping,
					'new_price'          => $price,
					'delta'              => $price - $current_shipping,
					'currency'           => $currency,
					'carrier'            => $carrier_meta,
					'service_type'       => $service_type_meta,
					'payment_method'     => $order->get_payment_method(),
					'order_status'       => $order->get_status(),
				);
			}

			foreach ( $order->get_shipping_methods() as $item_id => $item ) {
				$mid = (string) $item->get_method_id();
				if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
					$order->remove_item( $item_id );
				}
			}

			$method_id    = ( 'pickup' === $rate_type ) ? 'shipbg_pickup_point' : 'shipbg_to_address';
			$method_title = ( 'pickup' === $rate_type )
				? __( 'ShipBG — To Pickup Point', 'shipbg-for-woocommerce' )
				: __( 'ShipBG — To Address', 'shipbg-for-woocommerce' );

			$shipping_item = new \WC_Order_Item_Shipping();
			$shipping_item->set_method_id( $method_id );
			$shipping_item->set_method_title( $method_title );
			$shipping_item->set_total( (float) $price / 100.0 );
			$shipping_item->add_meta_data( 'carrier', $carrier_meta );
			$shipping_item->add_meta_data( 'carrier_account_id', $account_id );
			$shipping_item->add_meta_data( 'service_type', $service_type_meta );
			$shipping_item->add_meta_data( 'service_code', $svc_code );
			$shipping_item->add_meta_data( 'estimated_days', $est_days );
			$shipping_item->add_meta_data( 'currency', $currency );

			if ( 'pickup' === $rate_type ) {
				$shipping_item->add_meta_data( 'pickup_point_id', $pickup_point_id );
				$shipping_item->add_meta_data( 'pickup_point_name', $pickup_point_name );
			}

			$order->add_item( $shipping_item );

			$order->update_meta_data( '_shipbg_carrier', $carrier_meta );
			$order->update_meta_data( '_shipbg_carrier_account_id', $account_id );
			$order->update_meta_data( '_shipbg_service_type', $service_type_meta );
			$order->update_meta_data( '_shipbg_service_code', $svc_code );
			$order->update_meta_data( '_shipbg_pickup_point_id', 'pickup' === $rate_type ? $pickup_point_id : '' );
			$order->update_meta_data( '_shipbg_pickup_point_name', 'pickup' === $rate_type ? $pickup_point_name : '' );
			$order->update_meta_data( '_shipbg_metabox_settings', $metabox_settings );

			$order->calculate_totals();
			$order->save();

			$carrier_display = ucfirst( $carrier_meta );
			$service_display = str_replace( '_', ' ', $service_type_meta );
			$price_display   = number_format( $price / 100, 2 ) . ' ' . $currency;

			$note = sprintf(
				/* translators: 1: carrier name. 2: service type. 3: price with currency. */
				__( 'ShipBG: Recalculated and applied shipping rate — %1$s %2$s (%3$s).', 'shipbg-for-woocommerce' ),
				$carrier_display,
				$service_display,
				$price_display
			);

			if ( 'pickup' === $rate_type && '' !== $pickup_point_name ) {
				$note .= ' ' . sprintf(
					/* translators: %s: pickup point display name. */
					__( 'Pickup point: %s.', 'shipbg-for-woocommerce' ),
					$pickup_point_name
				);
			}

			$order->add_order_note( $note );
			$order->save();

			return array(
				'success' => true,
				'message' => $note,
			);
		} catch ( RateLimitException $e ) {
			Logger::error( 'recalculate_shipping rate limited: ' . $e->getMessage() );
			return array(
				'success'     => false,
				'error'       => sprintf(
					/* translators: %d: number of seconds to wait before retrying. */
					__( 'Too many requests. Please try again in %d seconds.', 'shipbg-for-woocommerce' ),
					$e->get_retry_after()
				),
				'retry_after' => $e->get_retry_after(),
			);
		} catch ( ConnectionException $e ) {
			Logger::error( 'recalculate_shipping timeout: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => __( 'Rate calculation timed out. The carrier API may be slow — try again.', 'shipbg-for-woocommerce' ),
			);
		} catch ( ApiException $e ) {
			Logger::error( 'recalculate_shipping API error: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'recalculate_shipping error: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => __( 'Unexpected error during rate calculation.', 'shipbg-for-woocommerce' ),
			);
		}
	}

	/**
	 * Apply a previously recalculated shipping rate.
	 *
	 * @param int    $order_id          Order ID.
	 * @param string $financial_action  Financial action.
	 * @return array<string, mixed>
	 */
	public function apply_recalculated_rate( int $order_id, string $financial_action ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
			);
		}

		$allowed_actions = array( 'update_total', 'absorb', 'refund', 'credit' );
		if ( ! in_array( $financial_action, $allowed_actions, true ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid financial action', 'shipbg-for-woocommerce' ),
			);
		}

		$pending_key  = 'shipbg_pending_rate_' . $order_id;
		$pending_data = get_transient( $pending_key );

		if ( ! is_array( $pending_data ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Rate expired, please recalculate again', 'shipbg-for-woocommerce' ),
			);
		}

		delete_transient( $pending_key );

		$carrier_meta      = isset( $pending_data['carrier_meta'] ) ? sanitize_title( (string) $pending_data['carrier_meta'] ) : '';
		$service_type_meta = isset( $pending_data['service_type_meta'] ) ? sanitize_text_field( (string) $pending_data['service_type_meta'] ) : '';
		$rate_type         = isset( $pending_data['rate_type'] ) ? sanitize_key( (string) $pending_data['rate_type'] ) : 'home';
		$price             = isset( $pending_data['price'] ) ? absint( $pending_data['price'] ) : 0;
		$currency          = isset( $pending_data['currency'] ) ? sanitize_text_field( (string) $pending_data['currency'] ) : '';
		$svc_code          = isset( $pending_data['svc_code'] ) ? sanitize_text_field( (string) $pending_data['svc_code'] ) : '';
		$account_id        = isset( $pending_data['account_id'] ) ? sanitize_text_field( (string) $pending_data['account_id'] ) : '';
		$est_days          = isset( $pending_data['est_days'] ) ? absint( $pending_data['est_days'] ) : 0;
		$pickup_point_id   = isset( $pending_data['pickup_point_id'] ) ? sanitize_text_field( (string) $pending_data['pickup_point_id'] ) : '';
		$pickup_point_name = isset( $pending_data['pickup_point_name'] ) ? sanitize_text_field( (string) $pending_data['pickup_point_name'] ) : '';
		$form_data         = isset( $pending_data['form_data'] ) && is_array( $pending_data['form_data'] ) ? $pending_data['form_data'] : array();

		if ( '' === $carrier_meta || '' === $service_type_meta || $price <= 0 ) {
			return array(
				'success' => false,
				'error'   => __( 'Stored rate data is invalid. Please recalculate again.', 'shipbg-for-woocommerce' ),
			);
		}

		$old_shipping_total_cents = 0;
		$old_shipping_total       = 0.0;

		foreach ( $order->get_shipping_methods() as $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				$old_shipping_total_cents += (int) round( (float) $item->get_total() * 100 );
				$old_shipping_total       += (float) $item->get_total();
			}
		}

		$price_delta = $price - $old_shipping_total_cents;

		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				$order->remove_item( $item_id );
			}
		}

		$method_id    = ( 'pickup' === $rate_type ) ? 'shipbg_pickup_point' : 'shipbg_to_address';
		$method_title = ( 'pickup' === $rate_type )
			? __( 'ShipBG — To Pickup Point', 'shipbg-for-woocommerce' )
			: __( 'ShipBG — To Address', 'shipbg-for-woocommerce' );

		$shipping_item = new \WC_Order_Item_Shipping();
		$shipping_item->set_method_id( $method_id );
		$shipping_item->set_method_title( $method_title );
		$shipping_item->set_total( (float) $price / 100.0 );
		$shipping_item->add_meta_data( 'carrier', $carrier_meta );
		$shipping_item->add_meta_data( 'carrier_account_id', $account_id );
		$shipping_item->add_meta_data( 'service_type', $service_type_meta );
		$shipping_item->add_meta_data( 'service_code', $svc_code );
		$shipping_item->add_meta_data( 'estimated_days', $est_days );
		$shipping_item->add_meta_data( 'currency', $currency );

		if ( 'pickup' === $rate_type ) {
			$shipping_item->add_meta_data( 'pickup_point_id', $pickup_point_id );
			$shipping_item->add_meta_data( 'pickup_point_name', $pickup_point_name );
		}

		$order->add_item( $shipping_item );

		$order->update_meta_data( '_shipbg_carrier', $carrier_meta );
		$order->update_meta_data( '_shipbg_carrier_account_id', $account_id );
		$order->update_meta_data( '_shipbg_service_type', $service_type_meta );
		$order->update_meta_data( '_shipbg_service_code', $svc_code );
		$order->update_meta_data( '_shipbg_pickup_point_id', 'pickup' === $rate_type ? $pickup_point_id : '' );
		$order->update_meta_data( '_shipbg_pickup_point_name', 'pickup' === $rate_type ? $pickup_point_name : '' );

		$metabox_settings                      = isset( $form_data['raw'] ) && is_array( $form_data['raw'] ) ? $form_data['raw'] : array();
		$metabox_settings['courier']           = $carrier_meta;
		$metabox_settings['service_type']      = $service_type_meta;
		$metabox_settings['pickup_point_id']   = 'pickup' === $rate_type ? $pickup_point_id : '';
		$metabox_settings['pickup_point_name'] = 'pickup' === $rate_type ? $pickup_point_name : '';
		$order->update_meta_data( '_shipbg_metabox_settings', $metabox_settings );

		$this->execute_financial_action( $order, $financial_action, $price_delta, $old_shipping_total );

		$carrier_display = ucfirst( $carrier_meta );
		$service_display = str_replace( '_', ' ', $service_type_meta );
		$price_display   = number_format( $price / 100, 2 ) . ' ' . $currency;
		$delta_display   = number_format( abs( $price_delta ) / 100, 2 ) . ' ' . $currency;

		$note = sprintf(
			/* translators: 1: carrier name. 2: service type. 3: price with currency. */
			__( 'ShipBG: Recalculated and applied shipping rate — %1$s %2$s (%3$s).', 'shipbg-for-woocommerce' ),
			$carrier_display,
			$service_display,
			$price_display
		);

		if ( 'pickup' === $rate_type && '' !== $pickup_point_name ) {
			$note .= ' ' . sprintf(
				/* translators: %s: pickup point display name. */
				__( 'Pickup point: %s.', 'shipbg-for-woocommerce' ),
				$pickup_point_name
			);
		}

		$action_notes = array(
			'update_total' => __( 'Order totals were updated.', 'shipbg-for-woocommerce' ),
			'absorb'       => __( 'Merchant absorbed the shipping difference (order totals unchanged).', 'shipbg-for-woocommerce' ),
			/* translators: %s: refund amount with currency. */
			'refund'       => sprintf( __( 'Automatic refund attempt for %s was triggered.', 'shipbg-for-woocommerce' ), $delta_display ),
			/* translators: %s: credit amount with currency. */
			'credit'       => sprintf( __( 'Store credit coupon flow was triggered for %s.', 'shipbg-for-woocommerce' ), $delta_display ),
		);

		if ( isset( $action_notes[ $financial_action ] ) ) {
			$note .= ' ' . $action_notes[ $financial_action ];
		}

		$order->add_order_note( $note );
		$order->save();

		return array( 'success' => true );
	}

	/**
	 * Execute the selected financial action after applying a new shipping rate.
	 *
	 * @param \WC_Order $order              WooCommerce order instance.
	 * @param string    $action             Selected financial action.
	 * @param int       $price_delta_cents  Difference between new and old shipping amount in cents.
	 * @param float     $old_shipping_total Previous shipping total amount.
	 * @return void
	 */
	private function execute_financial_action( \WC_Order $order, string $action, int $price_delta_cents, float $old_shipping_total ): void {
		$old_shipping_total = (float) $old_shipping_total;
		$delta_amount       = abs( $price_delta_cents ) / 100.0;

		switch ( $action ) {
			case 'update_total':
				$order->calculate_totals();
				break;

			case 'absorb':
				break;

			case 'refund':
				if ( $price_delta_cents >= 0 ) {
					break;
				}

				$refund = wc_create_refund(
					array(
						'amount'         => $delta_amount,
						'reason'         => __( 'Shipping rate adjustment', 'shipbg-for-woocommerce' ),
						'order_id'       => $order->get_id(),
						'refund_payment' => true,
					)
				);

				if ( is_wp_error( $refund ) ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: refund amount with currency. 2: error message returned by the gateway. */
							__( 'ShipBG: Automatic refund of %1$s failed: %2$s. Please process manually.', 'shipbg-for-woocommerce' ),
							wc_price( $delta_amount ),
							$refund->get_error_message()
						)
					);
				}

				$order->calculate_totals();
				break;

			case 'credit':
				if ( $price_delta_cents >= 0 ) {
					break;
				}

				$coupon_code = 'shipbg-credit-' . $order->get_id() . '-' . wp_generate_password( 6, false );
				$coupon      = new \WC_Coupon();
				$coupon->set_code( $coupon_code );
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( $delta_amount );
				$coupon->set_usage_limit( 1 );
				$coupon->set_email_restrictions( array( $order->get_billing_email() ) );
				$coupon->set_description( sprintf( 'ShipBG shipping credit from order #%d', $order->get_id() ) );
				$coupon->save();

				$order->update_meta_data( '_shipbg_credit_coupon', $coupon_code );
				$order->add_order_note(
					sprintf(
						/* translators: 1: generated coupon code. 2: coupon amount with currency. */
						__( 'ShipBG: Store credit coupon %1$s created for %2$s.', 'shipbg-for-woocommerce' ),
						$coupon_code,
						wc_price( $delta_amount )
					)
				);

				$order->calculate_totals();
				break;
		}
	}

	/**
	 * Create a shipment for an order.
	 *
	 * @param int   $order_id  Order ID.
	 * @param array $form_data Form data.
	 * @return array<string, mixed>
	 */
	public function create_shipment( int $order_id, array $form_data ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
			);
		}

		$root    = isset( $form_data['root'] ) && is_array( $form_data['root'] ) ? $form_data['root'] : array();
		$parcel  = isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array();
		$options = isset( $form_data['options'] ) && is_array( $form_data['options'] ) ? $form_data['options'] : array();

		$carrier_meta      = sanitize_title( (string) $order->get_meta( '_shipbg_carrier' ) );
		$service_type_meta = sanitize_text_field( (string) $order->get_meta( '_shipbg_service_type' ) );
		$service_code_meta = sanitize_text_field( (string) $order->get_meta( '_shipbg_service_code' ) );

		if ( '' === $carrier_meta || '' === $service_type_meta ) {
			return array(
				'success' => false,
				'error'   => __( 'Carrier and service type must be set before creating a shipment', 'shipbg-for-woocommerce' ),
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
			);
		}

		$overrides = array(
			'courier'      => $carrier_meta,
			'service_type' => $service_type_meta,
		);

		if ( '' !== $service_code_meta ) {
			$overrides['service_code'] = $service_code_meta;
		}

		$carrier_account_id = sanitize_text_field( (string) $order->get_meta( '_shipbg_carrier_account_id' ) );
		if ( '' !== $carrier_account_id ) {
			$overrides['courier_account_id'] = $carrier_account_id;
		}

		if ( isset( $parcel['weight'] ) && is_numeric( $parcel['weight'] ) ) {
			$overrides['weight'] = (float) $parcel['weight'];
		}
		if ( isset( $parcel['count'] ) && is_numeric( $parcel['count'] ) ) {
			$overrides['count'] = (int) $parcel['count'];
		}
		foreach ( array( 'length', 'width', 'height' ) as $dim ) {
			if ( isset( $parcel[ $dim ] ) && is_numeric( $parcel[ $dim ] ) ) {
				$overrides[ $dim ] = (float) $parcel[ $dim ];
			}
		}

		if ( isset( $options['cod_amount'] ) && is_numeric( $options['cod_amount'] ) ) {
			$overrides['cod_amount'] = (float) $options['cod_amount'];
		}
		if ( isset( $options['declared_value'] ) && is_numeric( $options['declared_value'] ) ) {
			// Backend reads options.declared_value as integer cents (the rate +
			// create paths both divide by 100). The metabox posts major BGN.
			$overrides['declared_value'] = (int) round( (float) $options['declared_value'] * 100 );
		}
		if ( ! empty( $options['fragile'] ) ) {
			$overrides['fragile'] = true;
		}
		if ( isset( $options['note'] ) && '' !== (string) $options['note'] ) {
			$overrides['note'] = sanitize_text_field( (string) $options['note'] );
		}

		$pickup_point_id = sanitize_text_field( (string) $order->get_meta( '_shipbg_pickup_point_id' ) );
		if ( '' !== $pickup_point_id ) {
			$overrides['pickup_point_id']   = $pickup_point_id;
			$overrides['pickup_point_name'] = sanitize_text_field( (string) $order->get_meta( '_shipbg_pickup_point_name' ) );
		}

		$carrier_options = isset( $form_data['carrier_options'] ) && is_array( $form_data['carrier_options'] )
			? $form_data['carrier_options']
			: array();
		if ( ! empty( $carrier_options ) ) {
			$overrides['carrier_options'] = $carrier_options;
		}

		try {
			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$shipment_svc = new ShipmentService( $client, $this->sender_settings );
			$shipment     = $shipment_svc->create_from_order( $order, $overrides );

			$shipment_id = isset( $shipment['id'] ) ? (string) $shipment['id'] : '';
			$note_parts  = array(
				sprintf(
					/* translators: 1: carrier name. 2: service type. */
					__( 'ShipBG: Shipment created — %1$s %2$s.', 'shipbg-for-woocommerce' ),
					ucfirst( $carrier_meta ),
					str_replace( '_', ' ', $service_type_meta )
				),
			);

			if ( ! empty( $shipment['tracking_code'] ) ) {
				/* translators: %s: carrier tracking code. */
				$note_parts[] = sprintf( __( 'Tracking: %s.', 'shipbg-for-woocommerce' ), $shipment['tracking_code'] );
			}

			// The backend's POST /shipments only persists the shipment record;
			// it does NOT call the carrier's separate "render label" endpoint
			// for carriers like Speedy where label bytes only exist after a
			// dedicated POST /shipments/{id}:generate-label call. Plugin must
			// chain the generate-label step here so /shipments/{id}/label
			// can actually return PDF bytes when the user clicks Print Label.
			$label_url = '';
			if ( ! empty( $shipment_id ) ) {
				try {
					$carrier_svc  = new CarrierService( $client );
					$label_svc    = new LabelService( $client, $carrier_svc );
					$label_result = $label_svc->generate( $shipment_id, $carrier_account_id );

					$label_url = rest_url( 'shipbg/v1/shipments/' . $shipment_id . '/label' )
						. '?download=1&inline=1&_wpnonce=' . wp_create_nonce( 'wp_rest' );
					$order->update_meta_data( '_shipbg_label_url', $label_url );
					$order->update_meta_data( '_shipbg_status', 'label_generated' );

					if ( ! empty( $label_result['tracking_code'] ) ) {
						$shipment['tracking_code'] = $label_result['tracking_code'];
					}
				} catch ( ApiException $e ) {
					Logger::error( 'generate_label after create failed: ' . $e->getMessage() );
					$order->update_meta_data( '_shipbg_status', 'shipment_created' );
					/* translators: %s: error message from the label generation. */
					$note_parts[] = sprintf( __( 'Label generation failed: %s', 'shipbg-for-woocommerce' ), $e->getMessage() );
				}
			}

			$order->add_order_note( implode( ' ', $note_parts ) );

			if ( ! empty( $shipment['tracking_code'] ) ) {
				$order->update_meta_data( '_shipbg_tracking_code', sanitize_text_field( (string) $shipment['tracking_code'] ) );
			}

			$order->save();

			return array(
				'success'   => true,
				'label_url' => $label_url,
				'message'   => implode( ' ', $note_parts ),
			);
		} catch ( RateLimitException $e ) {
			Logger::error( 'create_shipment rate limited: ' . $e->getMessage() );
			return array(
				'success'     => false,
				'error'       => sprintf(
					/* translators: %d: number of seconds to wait before retrying. */
					__( 'Too many requests. Please try again in %d seconds.', 'shipbg-for-woocommerce' ),
					$e->get_retry_after()
				),
				'retry_after' => $e->get_retry_after(),
				'type'        => $e->get_type(),
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'create_shipment error: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
				'type'    => method_exists( $e, 'get_type' ) ? $e->get_type() : null,
			);
		}
	}

	/**
	 * Cancel a shipment.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>
	 * @throws ApiException Re-thrown when the carrier rejects the cancellation for a reason other than already cancelled.
	 */
	public function cancel_shipment( int $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
			);
		}

		$shipment_id = (string) $order->get_meta( '_shipbg_shipment_id' );
		if ( '' === $shipment_id ) {
			return array(
				'success' => false,
				'error'   => __( 'No shipment to cancel', 'shipbg-for-woocommerce' ),
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
			);
		}

		try {
			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$shipment_svc = new ShipmentService( $client, $this->sender_settings );

			try {
				$shipment_svc->cancel( $shipment_id );
			} catch ( ApiException $e ) {
				if ( false === strpos( strtolower( $e->getMessage() ), 'cannot be cancelled' ) ) {
					throw $e;
				}
			}

			// Keep aligned with CancelEndpoint::cancel_shipment — both paths
			// must return the order to its pre-shipment state.
			$meta_keys = array(
				'_shipbg_shipment_id',
				'_shipbg_tracking_code',
				'_shipbg_carrier_shipment_id',
				'_shipbg_label_url',
				'_shipbg_status',
				'_shipbg_rate_amount',
				'_shipbg_rate_currency',
				'_shipbg_tracking_events',
				'_shipbg_tracking_status',
				'_shipbg_rate_snapshot',
				'_shipbg_metabox_settings',
			);
			foreach ( $meta_keys as $key ) {
					$order->delete_meta_data( $key );
			}
			$order->add_order_note(
				sprintf(
					/* translators: %s: ShipBG shipment identifier. */
					__( 'ShipBG: Shipment %s cancelled.', 'shipbg-for-woocommerce' ),
					$shipment_id
				)
			);
			$order->save();

			return array( 'success' => true );
		} catch ( RateLimitException $e ) {
			Logger::error( 'cancel_shipment rate limited: ' . $e->getMessage() );
			return array(
				'success'     => false,
				'error'       => sprintf(
					/* translators: %d: number of seconds to wait before retrying. */
					__( 'Too many requests. Please try again in %d seconds.', 'shipbg-for-woocommerce' ),
					$e->get_retry_after()
				),
				'retry_after' => $e->get_retry_after(),
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'cancel_shipment error: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}
	}

	/**
	 * Get order sync data for the metabox.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null
	 */
	/**
	 * Convert metabox flat fields into the nested shape the backend's
	 * QuoteRateCommand + RateRequestBuilder expect. The shipment-create
	 * path runs the same transform inside ShipmentService; mirror it here
	 * so /rates:quote sees the same options and the calculated price
	 * matches the actual carrier invoice.
	 *
	 * @param array<string, mixed> $carrier_options Flat per-carrier options posted from the metabox.
	 * @return array<string, mixed>
	 */
	private static function normalize_carrier_options_for_rates( array $carrier_options ): array {
		if (
			isset( $carrier_options['speedy']['obp_option'] )
			&& is_string( $carrier_options['speedy']['obp_option'] )
			&& '' !== $carrier_options['speedy']['obp_option']
		) {
			if ( ! isset( $carrier_options['speedy']['open_before_payment'] ) ) {
				$carrier_options['speedy']['open_before_payment'] = array(
					'option' => $carrier_options['speedy']['obp_option'],
				);
			}
			unset( $carrier_options['speedy']['obp_option'] );
		}

		return $carrier_options;
	}

	/**
	 * Read the merchant's Speedy declared-value (insurance) toggle from the
	 * saved carrier defaults (`courier_account.settings.speedy_defaults`).
	 *
	 * Returns null when no defaults are available for the carrier (no account,
	 * or the defaults endpoint failed) so the caller leaves the option unset
	 * and the backend keeps its default (insurance off).
	 *
	 * @since 1.7.0
	 *
	 * @param string $carrier Carrier slug (speedy, sameday).
	 * @param string $token   API token for the defaults request.
	 * @return bool|null True/false when the merchant has defaults, null when unknown.
	 */
	private function get_declared_value_enabled_default( string $carrier, string $token ) {
		try {
			$client          = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$carrier_service = new CarrierService( $client );
			$defaults        = array_merge( $carrier_service->get_defaults( 'live' ), $carrier_service->get_defaults( 'test' ) );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- surfacing a defaults-fetch failure for admins; no WC context here.
			error_log( sprintf( 'ShipBG: Failed to load %s carrier defaults: %s', $carrier, $e->getMessage() ) );

			return null;
		}

		if ( ! isset( $defaults[ $carrier ] ) || ! is_array( $defaults[ $carrier ] ) ) {
			return null;
		}

		return ! empty( $defaults[ $carrier ]['declared_value_enabled'] );
	}

	/**
	 * Return the canonical shipment-sync payload for an order so the metabox
	 * and recalc paths build identical bodies against the backend.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<string, mixed>|null Sync payload or null when the order is missing.
	 */
	public function get_order_sync_data( int $order_id ): ?array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$total_weight = 0.0;
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && $product->get_weight() ) {
				$total_weight += (float) $product->get_weight() * (int) $item->get_quantity();
			}
		}

		if ( $total_weight <= 0 ) {
			$total_weight = 1.0;
		}

		$is_cod     = 'cod' === $order->get_payment_method();
		$subtotal   = (float) $order->get_subtotal();
		$cod_amount = $is_cod ? $subtotal : 0.0;

		return array(
			'weight'         => round( $total_weight, 2 ),
			'cod_amount'     => round( $cod_amount, 2 ),
			'shipping_total' => round( (float) $order->get_shipping_total(), 2 ),
			'declared_value' => round( (float) $order->get_subtotal(), 2 ),
			'is_cod'         => $is_cod,
		);
	}
}
