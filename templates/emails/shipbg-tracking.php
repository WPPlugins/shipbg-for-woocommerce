<?php
/**
 * ShipBG Tracking Email (HTML)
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
 * @var string    $button_style
 * @var string    $email_heading
 * @var string    $additional_content
 * @var bool      $sent_to_admin
 * @var bool      $plain_text
 * @var \WC_Email $email
 */

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p>
	<?php
	printf(
		/* translators: %s: Customer first name. */
		esc_html__( 'Hi %s,', 'shipbg-for-woocommerce' ),
		esc_html( $order->get_billing_first_name() )
	);
	?>
</p>

<p><?php esc_html_e( 'Great news! Your order has been shipped and is on its way to you.', 'shipbg-for-woocommerce' ); ?></p>

<table cellspacing="0" cellpadding="6" border="1" style="border-collapse: collapse; width: 100%; border-color: #e5e5e5; margin-bottom: 20px;">
	<tr>
		<th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8; border-color: #e5e5e5;">
			<?php esc_html_e( 'Order Number', 'shipbg-for-woocommerce' ); ?>
		</th>
		<td style="padding: 12px; border-color: #e5e5e5;">
			#<?php echo esc_html( $order->get_order_number() ); ?>
		</td>
	</tr>
	<tr>
		<th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8; border-color: #e5e5e5;">
			<?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?>
		</th>
		<td style="padding: 12px; border-color: #e5e5e5;">
			<?php echo esc_html( $carrier_name ); ?>
		</td>
	</tr>
	<tr>
		<th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8; border-color: #e5e5e5;">
			<?php esc_html_e( 'Tracking Code', 'shipbg-for-woocommerce' ); ?>
		</th>
		<td style="padding: 12px; border-color: #e5e5e5;">
			<?php if ( $tracking_url ) : ?>
				<a href="<?php echo esc_url( $tracking_url ); ?>"><?php echo esc_html( $tracking_code ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $tracking_code ); ?>
			<?php endif; ?>
		</td>
	</tr>
</table>

<?php if ( $tracking_url ) : ?>
<p>
	<a href="<?php echo esc_url( $tracking_url ); ?>" style="<?php echo esc_attr( $button_style ); ?>">
		<?php esc_html_e( 'Track Your Shipment', 'shipbg-for-woocommerce' ); ?>
	</a>
</p>
<?php endif; ?>

<?php

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

// The merchant's own text from this email's settings.
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
