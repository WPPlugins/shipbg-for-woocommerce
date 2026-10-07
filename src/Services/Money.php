<?php
/**
 * The single place where plugin money is parsed, converted and formatted.
 *
 * Every monetary value inside the plugin and on the backend wire is an integer
 * of ISO 4217 minor units (cents). A decimal exists only at an edge: a human
 * typing an amount, a REST parameter, or a WooCommerce getter. Each edge
 * converts exactly once through this class; unit is never inferred from a
 * value's magnitude.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Money value helper (static, stateless).
 */
final class Money {

	/**
	 * Parse a human/REST decimal (major units) into integer minor units.
	 *
	 * Accepts a non-negative number with at most two fraction digits. Zero is a
	 * valid amount; absence is the caller's concern and is never represented
	 * as zero here.
	 *
	 * @param mixed $value Raw decimal amount (string, int or float).
	 * @throws InvalidMoneyException When the value is not a valid amount.
	 * @return int Minor units.
	 */
	public static function parse_decimal( $value ): int {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			throw new InvalidMoneyException( 'Amount must be a number.' );
		}
		if ( is_float( $value ) && ( is_nan( $value ) || is_infinite( $value ) ) ) {
			throw new InvalidMoneyException( 'Amount must be a finite number.' );
		}

		$amount = trim( (string) $value );
		if ( 1 !== preg_match( '/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount ) ) {
			throw new InvalidMoneyException( 'Amount must be a non-negative number with no more than two decimal places.' );
		}

		$parts     = explode( '.', $amount, 2 );
		$whole     = ltrim( $parts[0], '0' );
		$whole     = '' === $whole ? '0' : $whole;
		$fraction  = str_pad( $parts[1] ?? '', 2, '0' );
		$max_whole = (string) intdiv( PHP_INT_MAX, 100 );

		if (
			strlen( $whole ) > strlen( $max_whole )
			|| ( strlen( $whole ) === strlen( $max_whole ) && strcmp( $whole, $max_whole ) > 0 )
			|| ( $whole === $max_whole && (int) $fraction > PHP_INT_MAX % 100 )
		) {
			throw new InvalidMoneyException( 'Amount is too large.' );
		}

		return ( (int) $whole * 100 ) + (int) $fraction;
	}

	/**
	 * Like parse_decimal() but returns null for invalid input.
	 *
	 * @param mixed $value Raw decimal amount.
	 * @return int|null Minor units, or null when invalid.
	 */
	public static function try_parse_decimal( $value ): ?int {
		try {
			return self::parse_decimal( $value );
		} catch ( InvalidMoneyException $e ) {
			return null;
		}
	}

	/**
	 * Like try_parse_decimal() but also rejects zero (e.g. cash on delivery).
	 *
	 * @param mixed $value Raw decimal amount.
	 * @return int|null Positive minor units, or null when invalid or zero.
	 */
	public static function try_parse_positive_decimal( $value ): ?int {
		$minor_units = self::try_parse_decimal( $value );

		return null !== $minor_units && $minor_units > 0 ? $minor_units : null;
	}

	/**
	 * Validate that a value is already integer minor units.
	 *
	 * Strict on purpose: no float, numeric-string or magnitude guessing.
	 *
	 * @param mixed $value Candidate minor units.
	 * @throws InvalidMoneyException When the value is not a non-negative int.
	 * @return int Minor units.
	 */
	public static function assert_minor_units( $value ): int {
		if ( ! is_int( $value ) || $value < 0 ) {
			throw new InvalidMoneyException( 'Amount must be a non-negative integer number of minor units.' );
		}

		return $value;
	}

	/**
	 * Convert a WooCommerce store amount (decimal getter value) to minor units.
	 *
	 * WooCommerce computes totals as floats, possibly with more than two
	 * decimals before display rounding, so this edge rounds to the cent the
	 * way WooCommerce itself does (`wc_format_decimal( $amount, 2 )`).
	 *
	 * @param mixed $amount WooCommerce amount (float, int or numeric string).
	 * @throws InvalidMoneyException When the amount is not numeric.
	 * @return int Minor units (signed).
	 */
	public static function from_store_amount( $amount ): int {
		return self::from_store_sum( $amount );
	}

	/**
	 * Convert the sum of WooCommerce store amounts to minor units, rounding once.
	 *
	 * Summing before rounding matches how WooCommerce totals are produced;
	 * rounding each addend first can differ by a cent.
	 *
	 * @param mixed ...$amounts WooCommerce amounts (float, int, numeric string; '' and null count as 0).
	 * @throws InvalidMoneyException When an amount is not numeric.
	 * @return int Minor units (signed).
	 */
	public static function from_store_sum( ...$amounts ): int {
		$sum = 0.0;
		foreach ( $amounts as $amount ) {
			if ( '' === $amount || null === $amount ) {
				continue;
			}
			if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) ) {
				throw new InvalidMoneyException( 'Store amount must be numeric.' );
			}
			$sum += (float) $amount;
		}

		$decimal = function_exists( 'wc_format_decimal' )
			? (string) wc_format_decimal( $sum, 2 )
			: number_format( $sum, 2, '.', '' ); // Same rounding wc_format_decimal() applies.

		$negative = '-' === substr( $decimal, 0, 1 );
		$minor    = self::parse_decimal( $negative ? substr( $decimal, 1 ) : $decimal );

		return $negative ? -$minor : $minor;
	}

	/**
	 * Format minor units as a decimal string with two fraction digits.
	 *
	 * @param int $minor_units Minor units (signed).
	 * @return string Decimal string such as "17.43".
	 */
	public static function to_decimal( int $minor_units ): string {
		$sign      = $minor_units < 0 ? '-' : '';
		$remainder = $minor_units < 0 ? -( $minor_units % 100 ) : $minor_units % 100;
		$whole     = $minor_units < 0 ? -intdiv( $minor_units, 100 ) : intdiv( $minor_units, 100 );

		return sprintf( '%s%d.%02d', $sign, $whole, $remainder );
	}

	/**
	 * Format minor units with a currency code.
	 *
	 * @param int    $minor_units Minor units.
	 * @param string $currency    ISO 4217 code.
	 * @return string E.g. "1.20 EUR".
	 */
	public static function format( int $minor_units, string $currency ): string {
		return self::to_decimal( $minor_units ) . ' ' . $currency;
	}
}
