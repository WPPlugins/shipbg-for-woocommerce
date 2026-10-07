<?php
/**
 * Merchant-facing log entries for carrier rejections reported at checkout.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the backend's `errors[]` into entries a merchant can act on.
 *
 * A carrier that refuses to quote comes back as a valid HTTP 200 whose option
 * arrays are empty and whose `errors[]` carries the carrier's own message.
 * Rendering nothing and dropping that message leaves the merchant with a
 * checkout that silently offers no ShipBG rates and no way to find out why —
 * the failure #340 reproduced with Econt's COD agreement holder rejection.
 *
 * The customer-facing checkout is deliberately untouched; these entries go to
 * WooCommerce → Status → Logs, carrying the backend request id so a rejection
 * can be traced to the exact carrier request that caused it.
 *
 * Nothing is dropped, but not every reported condition is a problem: a carrier
 * that does not serve BG → BG is reported on every single checkout, and
 * logging that at error level buries the one rejection the merchant has to
 * act on. Those permanent facts are recorded at debug level instead.
 */
class CheckoutRateErrorLog {

	/**
	 * Codes that state a standing fact about this route or this merchant's own
	 * configuration, rather than a failure the merchant should look into.
	 */
	private const ROUTINE_CODES = array(
		'route_not_supported',
		'carrier_does_not_support_capability',
		'delivery_method_disabled',
		'destination_excluded',
	);

	/**
	 * Build one entry per reported carrier rejection.
	 *
	 * @param  array<string, mixed> $delivery_options  Backend delivery options payload.
	 * @param  string               $request_id        Backend `X-Request-ID`, empty when absent.
	 * @return array<int, array{level: string, message: string}>
	 */
	public static function entries( array $delivery_options, string $request_id = '' ): array {
		$errors = isset( $delivery_options['errors'] ) && is_array( $delivery_options['errors'] )
			? $delivery_options['errors']
			: array();

		$entries = array();

		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}

			$code = self::field( $error, 'code' );

			$entries[] = array(
				'level'   => in_array( $code, self::ROUTINE_CODES, true ) ? 'debug' : 'error',
				'message' => sprintf(
					'Checkout rate rejected by %s [%s]: %s%s',
					self::field( $error, 'carrier' ),
					$code,
					self::field( $error, 'message' ),
					'' !== $request_id ? ' (ShipBG request ' . $request_id . ')' : ''
				),
			);
		}

		return $entries;
	}

	/**
	 * Read one reported field, naming it `unknown` when the backend omitted it.
	 *
	 * @param  array<string, mixed> $error  One reported rejection.
	 * @param  string               $key    Field to read.
	 * @return string
	 */
	private static function field( array $error, string $key ): string {
		$value = isset( $error[ $key ] ) ? trim( (string) $error[ $key ] ) : '';

		return '' !== $value ? $value : 'unknown';
	}
}
