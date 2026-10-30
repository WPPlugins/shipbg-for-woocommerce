<?php
/**
 * Contact dialog for a carrier setup problem.
 *
 * @package ShipBG\WooCommerce
 * @since   1.7.0
 *
 * @var array<string, string> $state Prefilled contact details.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<dialog id="shipbg-concierge-dialog" class="shipbg-account-dialog shipbg-concierge-dialog" aria-labelledby="shipbg-concierge-title">
	<form novalidate>
		<h2 id="shipbg-concierge-title"><?php esc_html_e( 'How should we contact you?', 'shipbg-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Leave a direct contact path and the ShipBG team will help finish the setup faster.', 'shipbg-for-woocommerce' ); ?></p>
		<p class="description"><?php esc_html_e( 'We filled in the details we found in your store settings and profile. You can change them.', 'shipbg-for-woocommerce' ); ?></p>
		<p class="shipbg-concierge-dialog__field">
			<label for="shipbg-concierge-email"><?php esc_html_e( 'Email', 'shipbg-for-woocommerce' ); ?></label>
			<input id="shipbg-concierge-email" type="email" name="contact_email" class="regular-text" value="<?php echo esc_attr( $state['email'] ); ?>" autocomplete="email">
		</p>
		<p class="shipbg-concierge-dialog__field">
			<label for="shipbg-concierge-phone"><?php esc_html_e( 'Phone / Viber', 'shipbg-for-woocommerce' ); ?></label>
			<input id="shipbg-concierge-phone" type="tel" name="contact_phone" class="regular-text" value="<?php echo esc_attr( $state['phone'] ); ?>" autocomplete="tel">
			<span class="description"><?php esc_html_e( 'Used only to coordinate setup support for this request.', 'shipbg-for-woocommerce' ); ?></span>
		</p>
		<div class="notice notice-error inline" role="alert" hidden><p></p></div>
		<div class="shipbg-account-dialog__actions">
			<button type="button" class="button" data-shipbg-concierge-cancel><?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?></button>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Send request', 'shipbg-for-woocommerce' ); ?></button>
		</div>
	</form>
</dialog>
