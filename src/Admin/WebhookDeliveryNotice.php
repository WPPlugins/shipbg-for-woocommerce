<?php
/**
 * WebhookDeliveryNotice file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.9.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Services\WebhookService;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notice for a store ShipBG cannot deliver webhooks to.
 *
 * Webhook registration runs unattended right after connecting. When it fails
 * the store keeps working — rates, labels and tracking lookups all still go
 * out — but nothing comes back: shipment status changes and tracking events
 * never reach the store. Without a notice that is invisible until a merchant
 * wonders why orders never move on their own.
 *
 * The common cause is a store URL ShipBG cannot call: a local hostname
 * (`http://shop.local`) or a plain-HTTP site. That is not something to work
 * around — ShipBG will not deliver to an unverifiable endpoint — so the notice
 * explains the impact and the fix instead.
 *
 * Self-resolves: the recorded failure is deleted the moment registration
 * succeeds. Dismissal is signature-bound, so a *different* failure re-surfaces.
 *
 * @since 1.9.0
 */
class WebhookDeliveryNotice {

	/**
	 * Stable notice identifier for the dismissal store.
	 *
	 * @var string
	 */
	const NOTICE_ID = 'webhook_delivery_blocked';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );
	}

	/**
	 * The merchant-facing description of the current failure, if any.
	 *
	 * Sourced from WebhookService, which owns both the state and the copy —
	 * this class only renders. Returns null while webhook delivery is
	 * configured, which is the normal state.
	 *
	 * @since 1.9.0
	 *
	 * @return array{reason:string,title:string,impact:string,detail:string,url:string,steps:array<int,string>,signature:string}|null
	 */
	public function get_notice(): ?array {
		return WebhookService::describe_registration_failure();
	}

	/**
	 * Render the notice on admin screens.
	 *
	 * @return void
	 */
	public function maybe_show_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$notice = $this->get_notice();

		if ( null === $notice ) {
			return;
		}

		if ( DismissibleNotices::is_dismissed( self::NOTICE_ID, $notice['signature'] ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=shipping&section=shipbg' );

		?>
		<div class="notice notice-warning" <?php echo wp_kses_post( DismissibleNotices::container_attrs( self::NOTICE_ID, $notice['signature'] ) ); ?>>
			<p><strong><?php echo esc_html( $notice['title'] ); ?></strong></p>
			<p><?php echo esc_html( $notice['impact'] ); ?></p>
			<p><?php echo esc_html( $notice['detail'] ); ?></p>
			<?php if ( '' !== $notice['url'] ) : ?>
				<p>
					<?php esc_html_e( 'Address ShipBG tried to register:', 'shipbg-for-woocommerce' ); ?>
					<code><?php echo esc_html( $notice['url'] ); ?></code>
				</p>
			<?php endif; ?>
			<ul style="list-style:disc;margin-left:20px;">
				<?php foreach ( $notice['steps'] as $step ) : ?>
					<li><?php echo esc_html( $step ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p>
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Open ShipBG settings', 'shipbg-for-woocommerce' ); ?>
				</a>
				<?php echo wp_kses_post( DismissibleNotices::dismiss_button() ); ?>
			</p>
		</div>
		<?php
	}
}
