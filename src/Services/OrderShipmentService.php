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
	 * Order address service instance.
	 *
	 * @var OrderAddressService
	 */
	private $order_address_service;

	/**
	 * Constructor.
	 *
	 * @param SenderSettings      $sender_settings       Sender settings instance.
	 * @param OrderAddressService $order_address_service Order address service instance.
	 */
	public function __construct( SenderSettings $sender_settings, OrderAddressService $order_address_service ) {
		$this->sender_settings       = $sender_settings;
		$this->order_address_service = $order_address_service;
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

		$delivery_address = $this->order_address_service->read_delivery_address( $order );
		if ( '' === trim( $delivery_address['city'] ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Set a shipping address first', 'shipbg-for-woocommerce' ),
			);
		}

		$active_shipment_error = self::get_active_shipment_error( $order );
		if ( null !== $active_shipment_error ) {
			return $active_shipment_error;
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
			$recipient_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
			$recipient      = array(
				'name'         => '' !== $recipient_name ? $recipient_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'phone'        => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
				'city'         => $delivery_address['city'],
				'postal_code'  => $delivery_address['postcode'],
				'country_code' => $delivery_address['country'],
				'street'       => $delivery_address['address_1'],
			);

			$sender = array();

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
			if ( isset( $parcel['description'] ) && '' !== (string) $parcel['description'] ) {
				$parcel_payload['description'] = sanitize_textarea_field( (string) $parcel['description'] );
			}

			$options = array();
			if ( isset( $form_data['options'] ) && is_array( $form_data['options'] ) ) {
				$posted_options = $form_data['options'];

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

			if ( 'cod' === $order->get_payment_method() ) {
				$paid_amount    = $order->get_meta( '_paid_amount', true );
				$shipping_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
				$cod_amount     = (float) $order->get_total()
					- $shipping_total
					- ( is_numeric( $paid_amount ) ? (float) $paid_amount : 0.0 );
				if ( $cod_amount > 0 ) {
					$options['cod_amount'] = $cod_amount;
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

			// The selected office travels in carrier_options only. `to_address`
			// is an AddressData DTO with no office field, so an office_id there
			// was silently discarded by the backend.
			if ( ! empty( $root['pickup_point_id'] ) ) {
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

			$categories       = array();
			$shipping_classes = array();
			foreach ( $order->get_items() as $item ) {
				$terms = get_the_terms( $item->get_product_id(), 'product_cat' );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$categories = array_merge( $categories, wp_list_pluck( $terms, 'slug' ) );
				}

				$product = $item->get_product();
				if ( $product instanceof \WC_Product ) {
					$shipping_class = $product->get_shipping_class();
					if ( '' !== $shipping_class ) {
						$shipping_classes[] = $shipping_class;
					}
				}
			}

			$context = array(
				'calculation_source'       => 'order',
				'order_total'              => (int) round( (float) $order->get_subtotal() * 100 ),
				'product_categories'       => array_values( array_unique( $categories ) ),
				'product_shipping_classes' => array_values( array_unique( $shipping_classes ) ),
				'carrier_options'          => $carrier_options,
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

			if ( 'pickup' === $rate_type && '' === $pickup_point_id ) {
				return array(
					'success' => false,
					'error'   => __( 'Pickup point is required for this service type', 'shipbg-for-woocommerce' ),
				);
			}

			$selected_rate = self::normalize_selected_rate( $matched_rate );

			// A zero price is only legitimate when THIS quote carries a pricing
			// rule that produced it. The order's previous snapshot describes the
			// carrier the merchant is moving away from and must not license a
			// free rate on the new one.
			if ( $selected_rate['price'] <= 0 && array() === $selected_rate['applied_rules'] ) {
				return array(
					'success' => false,
					'error'   => __( 'Cannot recalculate to zero rate — no pricing rule applied. Check carrier account configuration.', 'shipbg-for-woocommerce' ),
				);
			}

			if ( '' === $selected_rate['account_id'] ) {
				return array(
					'success' => false,
					'error'   => __( 'The quote did not identify which carrier account priced it. Reconnect the carrier in ShipBG settings and recalculate.', 'shipbg-for-woocommerce' ),
				);
			}

			$metabox_settings                      = isset( $form_data['raw'] ) && is_array( $form_data['raw'] ) ? $form_data['raw'] : array();
			$metabox_settings['courier']           = $carrier_meta;
			$metabox_settings['service_type']      = $service_type_meta;
			$metabox_settings['pickup_point_id']   = 'pickup' === $rate_type ? $pickup_point_id : '';
			$metabox_settings['pickup_point_name'] = 'pickup' === $rate_type ? $pickup_point_name : '';

			$selection = array(
				'service_type'      => $service_type_meta,
				'rate_type'         => $rate_type,
				'pickup_point_id'   => $pickup_point_id,
				'pickup_point_name' => $pickup_point_name,
				'metabox_settings'  => $metabox_settings,
			);

			$current_shipping = self::get_shipbg_shipping_total_cents( $order );
			$price            = $selected_rate['price'];

			if ( $current_shipping > 0 && $price !== $current_shipping ) {
				set_transient(
					'shipbg_pending_rate_' . $order_id,
					array(
						'selected_rate' => $selected_rate,
						'selection'     => $selection,
					),
					600
				);

				return array(
					'success'            => true,
					'needs_confirmation' => true,
					'old_price'          => $current_shipping,
					'new_price'          => $price,
					'delta'              => $price - $current_shipping,
					'currency'           => $selected_rate['currency'],
					'carrier'            => $selected_rate['carrier'],
					'service_type'       => $service_type_meta,
					'payment_method'     => $order->get_payment_method(),
					'order_status'       => $order->get_status(),
				);
			}

			$price_unchanged = $current_shipping > 0 && $price === $current_shipping;

			$this->apply_selected_rate( $order, $selected_rate, $selection );

			if ( ! $price_unchanged ) {
				$order->calculate_totals();
			}

			$note = self::build_applied_rate_note( $selected_rate, $selection );
			$order->add_order_note( $note );
			$order->save();

			return array(
				'success' => true,
				'message' => $price_unchanged
					? __( 'Shipping rate confirmed — no price change.', 'shipbg-for-woocommerce' )
					: $note,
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

		$active_shipment_error = self::get_active_shipment_error( $order );
		if ( null !== $active_shipment_error ) {
			return $active_shipment_error;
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

		$selected_rate = isset( $pending_data['selected_rate'] ) && is_array( $pending_data['selected_rate'] )
			? self::normalize_selected_rate( $pending_data['selected_rate'] )
			: null;
		$selection     = isset( $pending_data['selection'] ) && is_array( $pending_data['selection'] )
			? $pending_data['selection']
			: array();

		if (
			null === $selected_rate
			|| '' === $selected_rate['carrier']
			|| '' === $selected_rate['account_id']
			|| $selected_rate['price'] <= 0
			|| empty( $selection['service_type'] )
		) {
			return array(
				'success' => false,
				'error'   => __( 'Stored rate data is invalid. Please recalculate again.', 'shipbg-for-woocommerce' ),
			);
		}

		$price                    = $selected_rate['price'];
		$old_shipping_total_cents = self::get_shipbg_shipping_total_cents( $order );
		$old_shipping_total       = (float) $old_shipping_total_cents / 100.0;
		$price_delta              = $price - $old_shipping_total_cents;

		$this->apply_selected_rate( $order, $selected_rate, $selection );

		$this->execute_financial_action( $order, $financial_action, $price_delta, $old_shipping_total );

		$delta_display = number_format( abs( $price_delta ) / 100, 2 ) . ' ' . $selected_rate['currency'];
		$note          = self::build_applied_rate_note( $selected_rate, $selection );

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
	 * Reduce a normalized `/rates:quote` rate to the canonical selected-rate
	 * value the whole recalculation flow travels on.
	 *
	 * @param array<string, mixed> $rate Rate as returned by RateService::normalize_rates().
	 * @return array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string}
	 */
	private static function normalize_selected_rate( array $rate ): array {
		$applied_rules = isset( $rate['applied_rules'] ) && is_array( $rate['applied_rules'] )
			? array_values( $rate['applied_rules'] )
			: array();

		$price = isset( $rate['price'] ) && is_numeric( $rate['price'] )
			? (int) $rate['price']
			: (int) round( ( isset( $rate['rate_amount'] ) && is_numeric( $rate['rate_amount'] ) ? (float) $rate['rate_amount'] : 0.0 ) * 100 );

		return array(
			'carrier'        => isset( $rate['carrier'] ) ? sanitize_title( (string) $rate['carrier'] ) : '',
			'account_id'     => isset( $rate['account_id'] )
				? sanitize_text_field( (string) $rate['account_id'] )
				: ( isset( $rate['carrier_account_id'] ) ? sanitize_text_field( (string) $rate['carrier_account_id'] ) : '' ),
			'service_code'   => isset( $rate['service_code'] ) ? sanitize_text_field( (string) $rate['service_code'] ) : '',
			'price'          => $price,
			'currency'       => isset( $rate['currency'] )
				? sanitize_text_field( (string) $rate['currency'] )
				: ( isset( $rate['rate_currency'] ) ? sanitize_text_field( (string) $rate['rate_currency'] ) : '' ),
			'estimated_days' => isset( $rate['estimated_days'] ) ? absint( $rate['estimated_days'] ) : 0,
			'applied_rules'  => $applied_rules,
			'rate_source'    => isset( $rate['rate_source'] ) && is_string( $rate['rate_source'] ) && '' !== $rate['rate_source']
				? (string) $rate['rate_source']
				: RateSnapshot::derive_rate_source( $applied_rules ),
		);
	}

	/**
	 * Sum of the order's ShipBG shipping lines, in minor units.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 * @return int
	 */
	private static function get_shipbg_shipping_total_cents( \WC_Order $order ): int {
		$total = 0;

		foreach ( $order->get_shipping_methods() as $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				$total += (int) round( (float) $item->get_total() * 100 );
			}
		}

		return $total;
	}

	/**
	 * Refuse rate work while the order still points at a shipment.
	 *
	 * Cancellation is an explicit merchant action: an order that already has a
	 * shipment must be cancelled through the Cancel Shipment button — and the
	 * backend must confirm it — before its rate can be replaced. Recalculating
	 * around a live shipment would leave the carrier holding a parcel booked
	 * against pricing the order no longer describes.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 * @return array<string, mixed>|null Error payload when blocked, null when free to proceed.
	 */
	private static function get_active_shipment_error( \WC_Order $order ): ?array {
		if ( '' === (string) $order->get_meta( '_shipbg_shipment_id' ) ) {
			return null;
		}

		return array(
			'success' => false,
			'error'   => __( 'This order already has a shipment. Cancel it first, then recalculate the shipping rate.', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Write one selected rate onto the order and its ShipBG shipping item.
	 *
	 * The single writer for all three recalculation outcomes (no price change,
	 * immediate apply, confirmed price change) so carrier, courier account,
	 * service, price and pricing snapshot can never drift apart. Totals and the
	 * order note stay with the caller — the confirmed-change path decides those
	 * from the merchant's financial action.
	 *
	 * @param \WC_Order                                                                                                                                                                  $order         WooCommerce order instance.
	 * @param array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string} $selected_rate Canonical selected rate.
	 * @param array<string, mixed>                                                                                                                                                       $selection     Metabox selection context.
	 * @return void
	 */
	private function apply_selected_rate( \WC_Order $order, array $selected_rate, array $selection ): void {
		$service_type      = isset( $selection['service_type'] ) ? sanitize_text_field( (string) $selection['service_type'] ) : '';
		$is_pickup         = 'pickup' === ( isset( $selection['rate_type'] ) ? sanitize_key( (string) $selection['rate_type'] ) : 'home' );
		$pickup_point_id   = $is_pickup && isset( $selection['pickup_point_id'] ) ? sanitize_text_field( (string) $selection['pickup_point_id'] ) : '';
		$pickup_point_name = $is_pickup && isset( $selection['pickup_point_name'] ) ? sanitize_text_field( (string) $selection['pickup_point_name'] ) : '';

		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				$order->remove_item( $item_id );
			}
		}

		$shipping_item = new \WC_Order_Item_Shipping();
		$shipping_item->set_method_id( $is_pickup ? 'shipbg_pickup_point' : 'shipbg_to_address' );
		$shipping_item->set_method_title(
			$is_pickup
				? __( 'ShipBG — To Pickup Point', 'shipbg-for-woocommerce' )
				: __( 'ShipBG — To Address', 'shipbg-for-woocommerce' )
		);
		$shipping_item->set_total( (float) $selected_rate['price'] / 100.0 );
		$shipping_item->add_meta_data( 'carrier', $selected_rate['carrier'] );
		$shipping_item->add_meta_data( 'carrier_account_id', $selected_rate['account_id'] );
		$shipping_item->add_meta_data( 'service_type', $service_type );
		$shipping_item->add_meta_data( 'service_code', $selected_rate['service_code'] );
		$shipping_item->add_meta_data( 'estimated_days', $selected_rate['estimated_days'] );
		$shipping_item->add_meta_data( 'currency', $selected_rate['currency'] );

		if ( $is_pickup ) {
			$shipping_item->add_meta_data( 'pickup_point_id', $pickup_point_id );
			$shipping_item->add_meta_data( 'pickup_point_name', $pickup_point_name );
		}

		$snapshot = RateSnapshot::build(
			array(
				'carrier'            => $selected_rate['carrier'],
				'carrier_account_id' => $selected_rate['account_id'],
				'service_code'       => $selected_rate['service_code'],
				'final_amount'       => $selected_rate['price'],
				'currency'           => $selected_rate['currency'],
				'applied_rules'      => $selected_rate['applied_rules'],
				'rate_source'        => $selected_rate['rate_source'],
			)
		);

		// Mirror the canonical rate onto the item as well as the order: the
		// checkout writer does the same, and ShipmentService reads the order
		// copy when it builds the create-shipment body.
		$shipping_item->add_meta_data( '_shipbg_rate_amount', (string) $selected_rate['price'] );
		$shipping_item->add_meta_data( '_shipbg_rate_currency', $selected_rate['currency'] );
		$shipping_item->add_meta_data( '_shipbg_rate_snapshot', $snapshot );

		$order->add_item( $shipping_item );

		$order->update_meta_data( '_shipbg_carrier', $selected_rate['carrier'] );
		$order->update_meta_data( '_shipbg_carrier_account_id', $selected_rate['account_id'] );
		$order->update_meta_data( '_shipbg_service_type', $service_type );
		$order->update_meta_data( '_shipbg_service_code', $selected_rate['service_code'] );
		$order->update_meta_data( '_shipbg_delivery_type', ServiceType::with_recipient( $service_type, $is_pickup ) );
		$order->update_meta_data( '_shipbg_pickup_point_id', $pickup_point_id );
		$order->update_meta_data( '_shipbg_pickup_point_name', $pickup_point_name );
		$order->update_meta_data( '_shipbg_rate_amount', (string) $selected_rate['price'] );
		$order->update_meta_data( '_shipbg_rate_currency', $selected_rate['currency'] );
		$order->update_meta_data( '_shipbg_rate_snapshot', $snapshot );

		if ( isset( $selection['metabox_settings'] ) && is_array( $selection['metabox_settings'] ) ) {
			$order->update_meta_data( '_shipbg_metabox_settings', $selection['metabox_settings'] );
		}
	}

	/**
	 * Compose the order note describing an applied rate.
	 *
	 * @param array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string} $selected_rate Canonical selected rate.
	 * @param array<string, mixed>                                                                                                                                                       $selection     Metabox selection context.
	 * @return string
	 */
	private static function build_applied_rate_note( array $selected_rate, array $selection ): string {
		$service_type = isset( $selection['service_type'] ) ? (string) $selection['service_type'] : '';

		$note = sprintf(
			/* translators: 1: carrier name. 2: service type. 3: price with currency. */
			__( 'ShipBG: Recalculated and applied shipping rate — %1$s %2$s (%3$s).', 'shipbg-for-woocommerce' ),
			ucfirst( $selected_rate['carrier'] ),
			str_replace( '_', ' ', $service_type ),
			number_format( $selected_rate['price'] / 100, 2 ) . ' ' . $selected_rate['currency']
		);

		$pickup_point_name = isset( $selection['pickup_point_name'] ) ? (string) $selection['pickup_point_name'] : '';
		if ( 'pickup' === ( isset( $selection['rate_type'] ) ? (string) $selection['rate_type'] : '' ) && '' !== $pickup_point_name ) {
			$note .= ' ' . sprintf(
				/* translators: %s: pickup point display name. */
				__( 'Pickup point: %s.', 'shipbg-for-woocommerce' ),
				$pickup_point_name
			);
		}

		return $note;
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
			$overrides['carrier_account_id'] = $carrier_account_id;
		}

		if ( isset( $parcel['weight'] ) && is_numeric( $parcel['weight'] ) ) {
			$overrides['weight'] = (float) $parcel['weight'];
		}
		if ( isset( $parcel['count'] ) && is_numeric( $parcel['count'] ) ) {
			$overrides['count'] = (int) $parcel['count'];
		}
		if ( isset( $parcel['description'] ) && '' !== (string) $parcel['description'] ) {
			$overrides['description'] = sanitize_textarea_field( (string) $parcel['description'] );
		}
		foreach ( array( 'length', 'width', 'height' ) as $dim ) {
			if ( isset( $parcel[ $dim ] ) && is_numeric( $parcel[ $dim ] ) ) {
				$overrides[ $dim ] = (float) $parcel[ $dim ];
			}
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
			$shipment     = $shipment_svc->create_from_order( $order, $overrides, array( 'creation_source' => 'metabox' ) );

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
					$label_svc    = new LabelService( $client );
					$label_result = $label_svc->generate( $shipment_id );

					$label_url = rest_url( 'shipbg/v1/shipments/' . $shipment_id . '/label' )
						. '?download=1&inline=1&_wpnonce=' . wp_create_nonce( 'wp_rest' );
					ShipmentService::project_lifecycle_meta( $order, $label_result );

					if ( ! empty( $label_result['tracking_code'] ) ) {
						$shipment['tracking_code'] = $label_result['tracking_code'];
					}
				} catch ( ApiException $e ) {
					Logger::error( 'generate_label after create failed: ' . $e->getMessage() );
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

			$shipment = $shipment_svc->cancel( $shipment_id );

			// Backend shipment status is the only authority on whether the
			// carrier actually released the parcel. It answers idempotently for
			// an already-cancelled shipment, so nothing has to be inferred from
			// error prose — and a carrier rejection stays a failure with every
			// order field intact.
			$status = isset( $shipment['status'] ) ? (string) $shipment['status'] : '';
			if ( 'cancelled' !== $status ) {
				return array(
					'success' => false,
					'error'   => sprintf(
						/* translators: %s: shipment status reported by the ShipBG backend. */
						__( 'ShipBG did not confirm the cancellation (shipment status: %s). The shipment is still active.', 'shipbg-for-woocommerce' ),
						'' !== $status ? $status : __( 'unknown', 'shipbg-for-woocommerce' )
					),
				);
			}

			// Clear only what the cancelled shipment owned. Carrier choice,
			// pickup selection, pricing snapshot and the merchant's metabox
			// input survive so a replacement shipment can be created without
			// re-entering anything.
			$meta_keys = array(
				'_shipbg_shipment_id',
				'_shipbg_tracking_code',
				'_shipbg_carrier_shipment_id',
				'_shipbg_label_url',
				'_shipbg_label_ready',
				'_shipbg_status',
				'_shipbg_tracking_events',
				'_shipbg_tracking_status',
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

		$subtotal = (float) $order->get_subtotal();

		return array(
			'weight'         => round( $total_weight, 2 ),
			'shipping_total' => round( (float) $order->get_shipping_total(), 2 ),
			'declared_value' => round( (float) $order->get_subtotal(), 2 ),
		);
	}
}
