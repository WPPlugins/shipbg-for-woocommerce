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
use ShipBG\WooCommerce\Core\Logger;

/**
 * Label generation and retrieval service.
 *
 * Provides methods for generating shipping labels via the ShipBG API,
 * announcing a newly ready label to listeners, retrieving label download
 * URLs, and proxying label PDF downloads to avoid exposing ShipBG URLs
 * directly to the browser.
 *
 * @since 1.0.0
 */
class LabelService {

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Client $client API client instance.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Generate a shipping label for a shipment.
	 *
	 * Calls the ShipBG API to generate a label and returns the full
	 * shipment data including tracking code and label URL.
	 *
	 * @since 1.0.0
	 *
	 * The backend resolves the courier account from the shipment itself, so
	 * this request carries no account: a WooCommerce-supplied account could
	 * only ever disagree with the contract the shipment was booked under.
	 *
	 * A non-empty $label_format re-renders the label in that format for this
	 * shipment — the recovery path when a merchant's label printer misbehaves
	 * and they need the same parcel on different stock. Omit it and the backend
	 * uses the format saved on the shipment's own courier account.
	 *
	 * @param string $shipment_id  ShipBG shipment UUID.
	 * @param string $label_format Carrier-specific format (Speedy A4/A6/A4_4xA6, Pigeon default/a4, BoxNow pdf/zpl).
	 *
	 * @return array<string, mixed> Shipment data with tracking code and label info.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function generate( string $shipment_id, string $label_format = '' ): array {
		$body = array();

		if ( '' !== $label_format ) {
			$body['paper_size'] = $label_format;
		}

		$response = $this->client->post(
			'/shipments/' . $shipment_id . ':generate-label',
			$body,
			// Every invocation receives a fresh key; only its transport retry
			// reuses that key. Explicit re-renders therefore still reach the carrier.
			array( 'idempotent' => true )
		);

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
	 * Tell listeners that a shipment's label has just become ready.
	 *
	 * Call this after the order has saved the label state, and only once per
	 * label: the listeners include the customer's tracking email. A failing
	 * listener is logged, not thrown, because the shipment and its label
	 * already exist at the carrier.
	 *
	 * @since 1.8.5
	 *
	 * @param array<string, mixed> $shipment    Shipment payload from the ShipBG API.
	 * @param \WC_Order            $order       Order that owns the shipment.
	 * @param string               $shipment_id ShipBG shipment UUID.
	 *
	 * @return void
	 */
	public function announce_generated( array $shipment, \WC_Order $order, string $shipment_id ): void {
		try {
			/**
			 * Fires after a shipment's label becomes ready.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, mixed> $shipment    Shipment payload from the ShipBG API.
			 * @param \WC_Order            $order       Order that owns the shipment.
			 * @param string               $shipment_id ShipBG shipment UUID.
			 */
			do_action( 'shipbg_label_generated', $shipment, $order, $shipment_id );
		} catch ( \Throwable $e ) {
			Logger::error( 'shipbg_label_generated listener failed: ' . $e->getMessage() );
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

		self::send_label_headers( 'label-' . $shipment_id, $format, strlen( $body ), $inline );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is a binary label payload (PDF/ZPL/EPL); escaping would corrupt it.
		exit( $body );
	}

	/**
	 * Send HTTP headers for a label download response.
	 *
	 * @since 1.0.0
	 * @since 1.9.0 Public and static, so every label download sends the same headers.
	 *
	 * @param string $name           File name without its extension.
	 * @param string $format         Label format: 'pdf' or 'zpl'.
	 * @param int    $content_length Length of the content in bytes.
	 * @param bool   $inline         Whether to render inline in the browser.
	 *
	 * @return void
	 */
	public static function send_label_headers( string $name, string $format, int $content_length, bool $inline = false ): void {
		$content_type = 'zpl' === $format ? 'application/octet-stream' : 'application/pdf';
		$extension    = 'zpl' === $format ? 'zpl' : 'pdf';
		$filename     = sanitize_file_name( $name ) . '.' . $extension;
		$disposition  = $inline ? 'inline' : 'attachment';

		nocache_headers();

		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . $filename . '"' );
		header( 'Content-Length: ' . $content_length );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}
}
