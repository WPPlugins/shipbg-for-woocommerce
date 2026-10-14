<?php
/**
 * TrackingEmail file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Emails;

use ShipBG\WooCommerce\Services\CarrierService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Tracking email class.
 *
 * Extends WC_Email to send tracking information to the customer
 * when a shipping label is generated via the ShipBG API.
 *
 * @since 1.0.0
 */
class TrackingEmail extends \WC_Email {

	/**
	 * Tracking code for the shipment.
	 *
	 * @var string
	 */
	public $tracking_code = '';

	/**
	 * Carrier identifier.
	 *
	 * @var string
	 */
	public $carrier = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = 'shipbg_tracking';
		$this->customer_email = true;
		$this->title          = __( 'ShipBG Tracking Information', 'shipbg-for-woocommerce' );
		$this->description    = __( 'Sent to the customer when a shipping label is generated.', 'shipbg-for-woocommerce' );
		$this->template_html  = 'emails/shipbg-tracking.php';
		$this->template_plain = 'emails/plain/shipbg-tracking.php';
		$this->template_base  = SHIPBG_PLUGIN_DIR . 'templates/';

		$this->placeholders = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);

		// Defaults.
		$this->subject = __( 'Your order #{order_number} has been shipped', 'shipbg-for-woocommerce' );
		$this->heading = __( 'Your order is on its way!', 'shipbg-for-woocommerce' );

		parent::__construct();
	}

	/**
	 * Get the default email subject.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your order #{order_number} has been shipped', 'shipbg-for-woocommerce' );
	}

	/**
	 * Get the default email heading.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your order is on its way!', 'shipbg-for-woocommerce' );
	}

	/**
	 * Trigger the email.
	 *
	 * Called when the 'shipbg_label_generated' action fires.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment    Shipment data from ShipBG API.
	 * @param \WC_Order            $order       The WooCommerce order.
	 * @param string               $shipment_id The ShipBG shipment UUID.
	 *
	 * @return void
	 */
	public function trigger( $shipment, $order, $shipment_id = '' ) {
		$this->setup_locale();

		if ( ! $order instanceof \WC_Order ) {
			$this->restore_locale();
			return;
		}

		$this->object        = $order;
		$this->tracking_code = isset( $shipment['tracking_code'] ) ? (string) $shipment['tracking_code'] : '';
		$this->carrier       = isset( $shipment['carrier'] ) ? (string) $shipment['carrier'] : '';
		$this->recipient     = $this->get_option( 'recipient', $order->get_billing_email() );

		if ( ! $this->tracking_code ) {
			$this->restore_locale();
			return;
		}

		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();
	}

	/**
	 * Get the HTML content for the email.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array(
				'order'              => $this->object,
				'tracking_code'      => $this->tracking_code,
				'carrier'            => $this->carrier,
				'carrier_name'       => CarrierService::display_name( $this->carrier ),
				'tracking_url'       => $this->get_tracking_url(),
				'button_style'       => $this->get_button_style(),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	/**
	 * Get the plain text content for the email.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array(
				'order'              => $this->object,
				'tracking_code'      => $this->tracking_code,
				'carrier'            => $this->carrier,
				'carrier_name'       => CarrierService::display_name( $this->carrier ),
				'tracking_url'       => $this->get_tracking_url(),
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	/**
	 * Fill the settings-page preview with a sample shipment.
	 *
	 * WooCommerce previews emails with a dummy order but knows nothing of a
	 * tracking number, so the preview would show empty Carrier and Tracking Code
	 * rows and no button.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Email $email The email WooCommerce is about to preview.
	 *
	 * @return \WC_Email
	 */
	public static function prepare_preview( $email ) {
		if ( $email instanceof self ) {
			$email->tracking_code = '12345678901';
			$email->carrier       = 'speedy';
		}

		return $email;
	}

	/**
	 * Inline style of the "Track Your Shipment" button: the store's email accent
	 * colour (WooCommerce → Settings → Emails → Accent, the colour WooCommerce
	 * uses for buttons and links) with text that stays readable on it.
	 *
	 * @return string
	 */
	private function get_button_style() {
		$accent = (string) get_option( 'woocommerce_email_base_color' );

		return sprintf(
			'display: inline-block; padding: 10px 20px; background-color: %s; color: %s; text-decoration: none; border-radius: 4px;',
			$accent,
			wc_light_or_dark( $accent, '#202020', '#ffffff' )
		);
	}

	/**
	 * Get the tracking URL for the current carrier and tracking code.
	 *
	 * Returns a carrier-specific tracking URL when known, or an empty string
	 * if no URL template is available for the carrier.
	 *
	 * @since 1.0.0
	 *
	 * @return string Tracking URL or empty string.
	 */
	private function get_tracking_url() {
		$carrier       = strtolower( $this->carrier );
		$tracking_code = rawurlencode( $this->tracking_code );

		// The formats the carriers' own WooCommerce plugins send to customers;
		// Econt's old track-shipment.html?shipmentNumber= page redirects to a 404.
		// Speedy's page follows the language the email is written in: trigger()
		// switches to the store's locale before rendering.
		$speedy_language = 0 === strpos( get_locale(), 'bg' ) ? 'bg' : 'en';
		$urls            = array(
			'econt'  => 'https://www.econt.com/services/track-shipment/' . $tracking_code,
			'speedy' => 'https://www.speedy.bg/' . $speedy_language . '/track-shipment?shipmentNumber=' . $tracking_code,
		);

		/**
		 * Filter the carrier tracking URLs map.
		 *
		 * Allows adding or overriding tracking URL templates for carriers.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $urls          Carrier tracking URLs keyed by lowercase carrier name.
		 * @param string                $tracking_code The tracking code (already URL-encoded).
		 * @param string                $carrier       The carrier identifier (lowercase).
		 */
		$urls = apply_filters( 'shipbg_carrier_tracking_urls', $urls, $tracking_code, $carrier );

		return isset( $urls[ $carrier ] ) ? $urls[ $carrier ] : '';
	}

	/**
	 * Initialize form fields for the email settings.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_form_fields() {
		/* translators: %s: list of placeholders */
		$placeholder_text = sprintf( __( 'Available placeholders: %s', 'shipbg-for-woocommerce' ), '<code>' . implode( '</code>, <code>', array_keys( $this->placeholders ) ) . '</code>' );

		$this->form_fields = array(
			'enabled'            => array(
				'title'   => __( 'Enable/Disable', 'shipbg-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable this email notification', 'shipbg-for-woocommerce' ),
				'default' => 'no',
			),
			'subject'            => array(
				'title'       => __( 'Subject', 'shipbg-for-woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_subject(),
				'default'     => '',
			),
			'heading'            => array(
				'title'       => __( 'Email heading', 'shipbg-for-woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_heading(),
				'default'     => '',
			),
			'additional_content' => array(
				'title'       => __( 'Additional content', 'shipbg-for-woocommerce' ),
				'description' => __( 'Text to appear below the main email content.', 'shipbg-for-woocommerce' ) . ' ' . $placeholder_text,
				'css'         => 'width:400px; height: 75px;',
				'placeholder' => __( 'N/A', 'shipbg-for-woocommerce' ),
				'type'        => 'textarea',
				'default'     => $this->get_default_additional_content(),
				'desc_tip'    => true,
			),
			'email_type'         => array(
				'title'       => __( 'Email type', 'shipbg-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Choose which format of email to send.', 'shipbg-for-woocommerce' ),
				'default'     => 'html',
				'class'       => 'email_type wc-enhanced-select',
				'options'     => $this->get_email_type_options(),
				'desc_tip'    => true,
			),
		);
	}
}
