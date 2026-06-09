<?php
/**
 * DismissibleNotices file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.6.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reusable persistent-dismiss mechanism for ShipBG admin notices.
 *
 * WordPress' native `is-dismissible` only hides a notice for the current page
 * load. Some merchants intentionally run a configuration our advisory notices
 * warn about (e.g. they deliberately leave "Hide shipping costs until an
 * address is entered" off) and do not want to be nagged on every admin page.
 *
 * This helper stores a per-notice dismissal in a single `wp_options` array.
 * Each notice supplies a stable `$id` and an optional `$signature` describing
 * the exact problem state it is reporting. A notice stays hidden only while its
 * current signature still matches the dismissed one — so a notice whose
 * underlying problem *changes* (a new checkout-field issue, a different missing
 * sender field) re-surfaces, while a purely advisory notice (empty signature)
 * stays dismissed for good. Operational/hard-dependency alerts (API
 * unreachable, WooCommerce inactive) deliberately do NOT use this mechanism.
 *
 * @since 1.6.0
 */
class DismissibleNotices {

	/**
	 * Option key holding the map of dismissed notices: id => signature.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'shipbg_dismissed_notices';

	/**
	 * AJAX action name used to record a dismissal.
	 *
	 * @var string
	 */
	const AJAX_ACTION = 'shipbg_dismiss_notice';

	/**
	 * Whether the shared dismiss script has already been enqueued this request.
	 *
	 * @var bool
	 */
	private static $assets_enqueued = false;

	/**
	 * Register the AJAX handler. Called once from Plugin bootstrap.
	 *
	 * @return void
	 */
	public static function register_ajax(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'handle_ajax' ) );
	}

	/**
	 * Whether a notice has been dismissed for the current problem signature.
	 *
	 * @param string $id        Stable notice identifier.
	 * @param string $signature Optional signature describing the problem state.
	 * @return bool True when the stored dismissal still matches.
	 */
	public static function is_dismissed( string $id, string $signature = '' ): bool {
		$dismissed = get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $dismissed ) || ! array_key_exists( $id, $dismissed ) ) {
			return false;
		}

		return (string) $dismissed[ $id ] === $signature;
	}

	/**
	 * Build the data attributes that mark a notice container as dismissible.
	 *
	 * Echo this inside the opening `<div class="notice …"` tag so the shared
	 * script can locate the container and read its signature.
	 *
	 * @param string $id        Stable notice identifier.
	 * @param string $signature Optional signature describing the problem state.
	 * @return string Escaped attribute string.
	 */
	public static function container_attrs( string $id, string $signature = '' ): string {
		return sprintf(
			'data-shipbg-notice="%s" data-shipbg-signature="%s"',
			esc_attr( $id ),
			esc_attr( $signature )
		);
	}

	/**
	 * Render the "Close & don't show again" button for a notice.
	 *
	 * Enqueues the shared dismiss script on first use. The button works for any
	 * notice container marked with {@see self::container_attrs()}; the shared
	 * script reads the id + signature from that container on click.
	 *
	 * @param string|null $label Optional button label override.
	 * @return string Escaped button HTML.
	 */
	public static function dismiss_button( ?string $label = null ): string {
		self::enqueue_assets();

		$label = null !== $label ? $label : __( 'Close & don\'t show again', 'shipbg-for-woocommerce' );

		return sprintf(
			'<button type="button" class="button button-link shipbg-notice-dismiss">%s</button>',
			esc_html( $label )
		);
	}

	/**
	 * Register and enqueue the shared dismiss script (once per request).
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) {
			return;
		}

		self::$assets_enqueued = true;

		$handle = 'shipbg-dismissible-notices';
		wp_register_script( $handle, false, array(), defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0', true );
		wp_enqueue_script( $handle );

		wp_localize_script(
			$handle,
			'shipbg_notice',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::AJAX_ACTION ),
				'action'   => self::AJAX_ACTION,
			)
		);

		$script = '(function(){'
			. 'function send(id,sig){'
			. 'var data=new URLSearchParams();'
			. 'data.append("action",shipbg_notice.action);'
			. 'data.append("notice_id",id);'
			. 'data.append("signature",sig);'
			. 'data.append("_wpnonce",shipbg_notice.nonce);'
			. 'fetch(shipbg_notice.ajax_url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:data.toString()});'
			. '}'
			. 'document.addEventListener("click",function(e){'
			. 'var notice=e.target.closest("[data-shipbg-notice]");'
			. 'if(!notice){return;}'
			. 'var btn=e.target.closest(".shipbg-notice-dismiss");'
			. 'var nativeX=e.target.closest(".notice-dismiss");'
			. 'if(!btn&&!nativeX){return;}'
			. 'if(btn){e.preventDefault();}'
			. 'send(notice.getAttribute("data-shipbg-notice"),notice.getAttribute("data-shipbg-signature")||"");'
			. 'if(btn){notice.style.display="none";}'
			. '});'
			. '})();';

		wp_add_inline_script( $handle, $script );
	}

	/**
	 * AJAX handler: record a notice dismissal.
	 *
	 * @return void
	 */
	public static function handle_ajax(): void {
		check_ajax_referer( self::AJAX_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'shipbg-for-woocommerce' ) ), 403 );
		}

		$id = isset( $_POST['notice_id'] ) ? sanitize_key( wp_unslash( $_POST['notice_id'] ) ) : '';

		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing notice id.', 'shipbg-for-woocommerce' ) ), 400 );
		}

		$signature = isset( $_POST['signature'] ) ? sanitize_text_field( wp_unslash( $_POST['signature'] ) ) : '';

		$dismissed = get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}

		$dismissed[ $id ] = $signature;
		update_option( self::OPTION_KEY, $dismissed, false );

		wp_send_json_success();
	}
}
