<?php
/**
 * ShipBG Tracking Email (plain text)
 *
 * @package ShipBG\WooCommerce\Templates
 * @version 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Template variables available to this email template.

 * @var \WC_Order $order
 * @var string    $tracking_code
 * @var string    $carrier       Carrier slug, e.g. "speedy".
 * @var string    $carrier_name  Carrier name for display, e.g. "Speedy".
 * @var string    $tracking_url
 * @var string    $email_heading
 * @var string    $additional_content
 * @var bool      $sent_to_admin
 * @var bool      $plain_text
 * @var \WC_Email $email
 */

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

printf(
	/* translators: %s: Customer first name. */
	esc_html__( 'Hi %s,', 'shipbg-for-woocommerce' ),
	esc_html( $order->get_billing_first_name() )
);
echo "\n\n";

echo esc_html__( 'Great news! Your order has been shipped and is on its way to you.', 'shipbg-for-woocommerce' ) . "\n\n";

echo "----------\n\n";

printf(
	/* translators: %s: Order number. */
	esc_html__( 'Order Number: #%s', 'shipbg-for-woocommerce' ),
	esc_html( $order->get_order_number() )
);
echo "\n";

printf(
	/* translators: %s: Carrier name. */
	esc_html__( 'Carrier: %s', 'shipbg-for-woocommerce' ),
	esc_html( $carrier_name )
);
echo "\n";

printf(
	/* translators: %s: Tracking code. */
	esc_html__( 'Tracking Code: %s', 'shipbg-for-woocommerce' ),
	esc_html( $tracking_code )
);
echo "\n";

if ( $tracking_url ) {
	printf(
		/* translators: %s: Tracking URL. */
		esc_html__( 'Track your shipment: %s', 'shipbg-for-woocommerce' ),
		esc_url( $tracking_url )
	);
	echo "\n";
}

echo "\n----------\n\n";

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

echo "\n----------------------------------------\n\n";

do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

// The merchant's own text from this email's settings.
if ( $additional_content ) {
	echo "\n\n----------------------------------------\n\n";
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n";
}

do_action( 'woocommerce_email_footer', $email );
