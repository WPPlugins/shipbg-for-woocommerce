<?php
/**
 * ShipBG deactivation choice modal.
 *
 * @package ShipBG\WooCommerce
 *
 * @var string $action   Admin-post action.
 * @var string $modal_id WooCommerce modal template identifier.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<script type="text/html" id="tmpl-<?php echo esc_attr( $modal_id ); ?>">
	<div class="wc-backbone-modal shipbg-deactivation-modal">
		<div class="wc-backbone-modal-content">
			<section class="wc-backbone-modal-main" role="dialog" aria-modal="true" aria-labelledby="shipbg-deactivation-modal-title">
				<header class="wc-backbone-modal-header">
					<h1 id="shipbg-deactivation-modal-title"><?php esc_html_e( 'Deactivate ShipBG', 'shipbg-for-woocommerce' ); ?></h1>
					<button type="button" class="modal-close modal-close-link dashicons dashicons-no-alt">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'shipbg-for-woocommerce' ); ?></span>
					</button>
				</header>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<article>
						<p><?php esc_html_e( 'What should happen to the local ShipBG data on this WordPress site?', 'shipbg-for-woocommerce' ); ?></p>
						<p class="description">
							<?php esc_html_e( 'Deleting removes local settings and ShipBG metadata. It does not delete your ShipBG account or carrier accounts.', 'shipbg-for-woocommerce' ); ?>
						</p>
					</article>
					<footer>
						<div class="inner">
							<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
							<?php wp_nonce_field( $action ); ?>
							<button type="submit" name="shipbg_data_action" value="keep" class="button button-primary button-large">
								<?php esc_html_e( 'Keep data and deactivate', 'shipbg-for-woocommerce' ); ?>
							</button>
							<button type="submit" name="shipbg_data_action" value="delete" class="button button-large">
								<?php esc_html_e( 'Delete local data and deactivate', 'shipbg-for-woocommerce' ); ?>
							</button>
							<button type="button" class="button button-large modal-close">
								<?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?>
							</button>
						</div>
					</footer>
				</form>
			</section>
		</div>
	</div>
	<div class="wc-backbone-modal-backdrop modal-close"></div>
</script>
