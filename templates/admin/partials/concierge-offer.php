<?php
/**
 * Concierge offer partial.
 *
 * @package ShipBG\WooCommerce
 * @since   1.7.0
 *
 * @var array<string, mixed> $state Concierge offer state.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$source            = is_string( $state['source'] ?? null ) ? $state['source'] : 'wizard';
$pending           = true === ( $state['pending'] ?? false );
$can_submit        = true === ( $state['can_submit'] ?? false );
$selected_carriers = is_array( $state['selected_carriers'] ?? null ) ? array_values( $state['selected_carriers'] ) : array();
$notice_id         = is_string( $state['notice_id'] ?? null ) ? $state['notice_id'] : 'concierge_offer';
$notice_signature  = is_string( $state['notice_signature'] ?? null ) ? $state['notice_signature'] : '';
$offer_title       = 'settings' === $source
	? __( 'Need help finishing ShipBG setup?', 'shipbg-for-woocommerce' )
	: __( 'Need help setting up carriers?', 'shipbg-for-woocommerce' );
$offer_body        = 'settings' === $source
	? __( 'We can configure carriers and checkout for this store.', 'shipbg-for-woocommerce' )
	: __( 'We can configure everything for you using your selected carriers.', 'shipbg-for-woocommerce' );
?>
<div
	class="notice notice-info is-dismissible inline shipbg-concierge-offer<?php echo $pending ? ' is-pending' : ''; ?>"
	data-shipbg-concierge-offer
	data-source="<?php echo esc_attr( $source ); ?>"
	data-selected-carriers="<?php echo esc_attr( wp_json_encode( $selected_carriers ) ); ?>"
	data-can-submit="<?php echo esc_attr( $can_submit ? '1' : '0' ); ?>"
	<?php echo wp_kses_post( \ShipBG\WooCommerce\Admin\DismissibleNotices::container_attrs( $notice_id, $notice_signature ) ); ?>
>
	<button type="button" class="notice-dismiss">
		<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'shipbg-for-woocommerce' ); ?></span>
	</button>

	<div class="shipbg-concierge-offer__content" data-shipbg-concierge-content>
		<?php if ( $pending ) : ?>
			<strong><?php esc_html_e( 'Thanks - we\'ll be in touch', 'shipbg-for-woocommerce' ); ?></strong>
			<p><?php esc_html_e( 'Your request was sent to the ShipBG team.', 'shipbg-for-woocommerce' ); ?></p>
		<?php else : ?>
			<strong><?php echo esc_html( $offer_title ); ?></strong>
			<p><?php echo esc_html( $offer_body ); ?></p>
		<?php endif; ?>
	</div>

	<?php if ( ! $pending ) : ?>
		<div class="shipbg-concierge-offer__actions">
			<button
				type="button"
				class="button button-primary"
				data-shipbg-concierge-submit
				<?php disabled( $can_submit, false ); ?>
			>
				<?php esc_html_e( 'Do everything for me', 'shipbg-for-woocommerce' ); ?>
			</button>
			<?php echo wp_kses_post( \ShipBG\WooCommerce\Admin\DismissibleNotices::dismiss_button( __( 'No thanks', 'shipbg-for-woocommerce' ) ) ); ?>
		</div>
		<p class="shipbg-concierge-offer__message" data-shipbg-concierge-message <?php echo $can_submit ? 'hidden' : ''; ?>>
			<?php esc_html_e( 'Connect your store to ShipBG first, then we can send this request automatically.', 'shipbg-for-woocommerce' ); ?>
		</p>
	<?php endif; ?>
</div>
