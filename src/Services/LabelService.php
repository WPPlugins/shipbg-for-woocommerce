<?php
/**
 * LabelService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

/**
 * Label generation and retrieval service.
 *
 * Provides methods for generating shipping labels via the ShipBG API,
 * retrieving label download URLs, storing tracking data in WooCommerce
 * order meta, and proxying label PDF downloads to avoid exposing
 * ShipBG URLs directly to the browser.
 *
 * @since 1.0.0
 */
class LabelService {

	/**
	 * Order meta key for the tracking code.
	 *
	 * @var string
	 */
	const META_TRACKING_CODE = '_shipbg_tracking_code';

	/**
	 * Order meta key for the label URL.
	 *
	 * @var string
	 */
	const META_LABEL_URL = '_shipbg_label_url';

	/**
	 * Order meta key for the carrier shipment ID.
	 *
	 * @var string
	 */
	const META_CARRIER_SHIPMENT_ID = '_shipbg_carrier_shipment_id';

	/**
	 * Order meta key for the last error message.
	 *
	 * @var string
	 */
	const META_LAST_ERROR = '_shipbg_last_error';

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private $carrier_service;

	/**
	 * Constructor.
	 *
	 * @param Client         $client API client instance.
	 * @param CarrierService $carrier_service Carrier service instance.
	 */
	public function __construct( Client $client, CarrierService $carrier_service ) {
		$this->client          = $client;
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Generate a shipping label for a shipment.
	 *
	 * Calls the ShipBG API to generate a label and returns the full
	 * shipment data including tracking code and label URL.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id       ShipBG shipment UUID.
	 * @param string $carrier_account_id Carrier account UUID.
	 *
	 * @return array<string, mixed> Shipment data with tracking code and label info.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function generate( string $shipment_id, string $carrier_account_id ): array {
		$endpoint = '/shipments/' . $shipment_id . ':generate-label';

		$body = array(
			'courier_account_id' => $carrier_account_id,
		);

		// Wire Speedy label paper size preference from carrier settings.
		try {
			$accounts = $this->carrier_service->list_accounts();
			foreach ( $accounts as $account ) {
				if ( isset( $account['id'] ) && $account['id'] === $carrier_account_id && 'speedy' === ( $account['carrier'] ?? '' ) ) {
					$body['paper_size'] = $account['settings']['speedy_defaults']['label_paper_size'] ?? 'A4';
					break;
				}
			}
		} catch ( ApiException $e ) {
			// Silently ignore - account lookup is optional for paper size.
			unset( $e );
		}

		$response = $this->client->post( $endpoint, $body, array( 'idempotent' => true ) );

		return $response['data'] ?? $response;
	}

	/**
	 * Get the label download URL for a shipment.
	 *
	 * Retrieves the label URL and format from the ShipBG API.
	 * The returned URL points to the ShipBG storage backend and
	 * should not be exposed directly to the browser — use
	 * download_label() to proxy the download instead.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 * @param string $format      Label format: 'pdf' or 'zpl'. Default 'pdf'.
	 *
	 * @return array{url: string, format: string} Label URL and format.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_label_url( string $shipment_id, string $format = 'pdf' ): array {
		$query = array();

		if ( 'pdf' !== $format ) {
			$query['format'] = $format;
		}

		$response = $this->client->get(
			'/shipments/' . $shipment_id . '/label',
			$query
		);

		$data = $response['data'] ?? $response;

		return array(
			'url'    => isset( $data['url'] ) ? (string) $data['url'] : '',
			'format' => isset( $data['format'] ) ? (string) $data['format'] : $format,
		);
	}

	/**
	 * Generate a label and store tracking data in a WooCommerce order.
	 *
	 * Higher-level method that:
	 * 1. Calls generate() to create the label via ShipBG API.
	 * 2. Stores tracking code, label URL, and carrier shipment ID in order meta.
	 * 3. Adds a WooCommerce order note with the tracking code.
	 * 4. Fires the 'shipbg_label_generated' action for downstream integrations.
	 *
	 * On failure, stores the error message in order meta and adds an error order note.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $shipment_id       ShipBG shipment UUID.
	 * @param string    $carrier_account_id Carrier account UUID.
	 * @param \WC_Order $order             WooCommerce order instance.
	 *
	 * @return array<string, mixed> Shipment data with tracking info on success.
	 *
	 * @throws ApiException Re-thrown after storing error data in order meta.
	 */
	public function generate_and_store( string $shipment_id, string $carrier_account_id, \WC_Order $order ): array {
		try {
			$shipment = $this->generate( $shipment_id, $carrier_account_id );

			$tracking_code       = isset( $shipment['tracking_code'] ) ? (string) $shipment['tracking_code'] : '';
			$label_url           = isset( $shipment['label_url'] ) ? (string) $shipment['label_url'] : '';
			$carrier_shipment_id = isset( $shipment['carrier_shipment_id'] ) ? (string) $shipment['carrier_shipment_id'] : '';

			$order->update_meta_data( self::META_TRACKING_CODE, $tracking_code );
			$order->update_meta_data( self::META_LABEL_URL, $label_url );
			$order->update_meta_data( self::META_CARRIER_SHIPMENT_ID, $carrier_shipment_id );

			// Clear any previous error.
			$order->delete_meta_data( self::META_LAST_ERROR );

			$order->save();

			$order->add_order_note(
				sprintf(
					/* translators: %s: Tracking code from the shipping carrier. */
					__( 'Shipment label generated. Tracking: %s', 'shipbg-for-woocommerce' ),
					$tracking_code
				)
			);

			/**
			 * Fires after a shipping label is successfully generated and stored.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, mixed> $shipment The shipment data from ShipBG API.
			 * @param \WC_Order            $order    The WooCommerce order.
			 * @param string               $shipment_id The ShipBG shipment UUID.
			 */
			do_action( 'shipbg_label_generated', $shipment, $order, $shipment_id );

			return $shipment;
		} catch ( ApiException $exception ) {
			$error_message = $exception->getMessage();

			$order->update_meta_data( self::META_LAST_ERROR, $error_message );
			$order->save();

			$order->add_order_note(
				sprintf(
					/* translators: %s: Error message from the shipping API. */
					__( 'Label generation failed: %s', 'shipbg-for-woocommerce' ),
					$error_message
				)
			);

			throw $exception;
		}
	}

	/**
	 * Proxy a label PDF download through WordPress.
	 *
	 * Fetches the label from the ShipBG storage URL and streams it
	 * directly to the browser. This prevents exposing internal ShipBG
	 * URLs to end users.
	 *
	 * Sends appropriate HTTP headers for PDF or ZPL content and terminates
	 * the request after output. Must be called before any output is sent.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 * @param string $format      Label format: 'pdf' or 'zpl'. Default 'pdf'.
	 * @param bool   $inline      Whether to render inline in the browser.
	 *
	 * @return void Outputs the label content and terminates execution.
	 *
	 * @throws ApiException If the label URL cannot be retrieved.
	 */
	public function download_label( string $shipment_id, string $format = 'pdf', bool $inline = false ): void {
		$query = array( 'download' => '1' );

		if ( $inline ) {
			$query['inline'] = '1';
		}

		if ( 'pdf' !== $format ) {
			$query['format'] = $format;
		}

		$url = $this->client->get_download_url( '/shipments/' . $shipment_id . '/label', $query );

		// Keep timeout as integer after filters for the raw HTTP client.
		$timeout = (int) apply_filters( 'shipbg_label_download_timeout', 30, $shipment_id, $format );

		$response = $this->client->raw_get( $url, $timeout );

		if ( is_wp_error( $response ) ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: Error message from the HTTP request. */
						__( 'Failed to download label: %s', 'shipbg-for-woocommerce' ),
						$response->get_error_message()
					)
				),
				esc_html__( 'Label Download Error', 'shipbg-for-woocommerce' ),
				array( 'response' => 502 )
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );

		if ( $status_code < 200 || $status_code > 299 ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %d: HTTP status code from the label download. */
						__( 'Label download failed with HTTP status %d.', 'shipbg-for-woocommerce' ),
						$status_code
					)
				),
				esc_html__( 'Label Download Error', 'shipbg-for-woocommerce' ),
				array( 'response' => (int) $status_code )
			);
		}

		$body = wp_remote_retrieve_body( $response );

		if ( '' === $body ) {
			wp_die(
				esc_html__( 'Label content is empty.', 'shipbg-for-woocommerce' ),
				esc_html__( 'Label Download Error', 'shipbg-for-woocommerce' ),
				array( 'response' => 502 )
			);
		}

		$this->send_label_headers( $shipment_id, $format, strlen( $body ), $inline );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is a binary label payload (PDF/ZPL/EPL); escaping would corrupt it.
		exit( $body );
	}

	/**
	 * Send HTTP headers for a label download response.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id  ShipBG shipment UUID (used in filename).
	 * @param string $format       Label format: 'pdf' or 'zpl'.
	 * @param int    $content_length Length of the content in bytes.
	 * @param bool   $inline       Whether to render inline in the browser.
	 *
	 * @return void
	 */
	private function send_label_headers( string $shipment_id, string $format, int $content_length, bool $inline = false ): void {
		$content_type = 'zpl' === $format ? 'application/octet-stream' : 'application/pdf';
		$extension    = 'zpl' === $format ? 'zpl' : 'pdf';
		$filename     = 'label-' . sanitize_file_name( $shipment_id ) . '.' . $extension;
		$disposition  = $inline ? 'inline' : 'attachment';

		nocache_headers();

		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . $filename . '"' );
		header( 'Content-Length: ' . $content_length );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}
}
