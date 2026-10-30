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
	 * Parse an amount a merchant typed into a field (metabox, pricing rule,
	 * fallback price) into integer minor units.
	 *
	 * Exactly one decimal mark, "." or ",", followed by one or two digits; digits
	 * only otherwise. "4,50" and "4.50" are both 450. Anything ambiguous or
	 * malformed ("1,234", "1.234,50", "1 234", "4,5,0", ",5", "5,", "abc") throws:
	 * no thousands separators, no stripping, no guessing. The public REST
	 * endpoint keeps the dot-only parse_decimal().
	 *
	 * @param mixed $value Raw typed amount.
	 * @throws InvalidMoneyException When the value is not a valid amount.
	 * @return int Minor units.
	 */
	public static function parse_merchant_decimal( $value ): int {
		if ( ! is_string( $value ) ) {
			return self::parse_decimal( $value );
		}

		return self::parse_decimal( self::parse_merchant_number( $value, 2 ) );
	}

	/**
	 * Parse a non-negative decimal number a merchant typed (an amount, a weight,
	 * a dimension) into a canonical dot-decimal string.
	 *
	 * The one rule behind every merchant-typed decimal field: digits only, at
	 * most one decimal mark, "." or ",", followed by 1 to `$decimals` digits.
	 * The digits are kept exactly as typed; only the mark is normalised.
	 * Anything else ("1,234" for 2 decimals, "1.234,5", "1 234", "4,5,0", ",5",
	 * "5,", "-1", "1e3", "abc") throws: no thousands separators, no stripping,
	 * no guessing. Browsers silently turn "1,5" into 15 in a type="number"
	 * input, so these fields are plain text inputs and this is their only parser.
	 *
	 * @param mixed $value    Raw typed number.
	 * @param int   $decimals Maximum number of fraction digits, at least 1.
	 * @throws InvalidMoneyException When the value is not a valid number.
	 * @return string Canonical dot-decimal string, for example "1.5".
	 */
	public static function parse_merchant_number( $value, int $decimals ): string {
		if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new InvalidMoneyException( 'Number must be text or a number.' );
		}

		$number = trim( $value );
		if ( $decimals < 1 || 1 !== preg_match( '/^[0-9]+(?:[.,][0-9]{1,' . $decimals . '})?$/D', $number ) ) {
			throw new InvalidMoneyException( 'Number must be non-negative with at most one decimal mark (. or ,) and a limited number of decimal places.' );
		}

		return str_replace( ',', '.', $number );
	}

	/**
	 * Like parse_merchant_number() but returns null for invalid input.
	 *
	 * @param mixed $value    Raw typed number.
	 * @param int   $decimals Maximum number of fraction digits.
	 * @return string|null Canonical dot-decimal string, or null when invalid.
	 */
	public static function try_parse_merchant_number( $value, int $decimals ): ?string {
		try {
			return self::parse_merchant_number( $value, $decimals );
		} catch ( InvalidMoneyException $e ) {
			return null;
		}
	}

	/**
	 * Write a stored number (float, int or numeric string) as a plain
	 * dot-decimal string for a form field, without exponent notation or
	 * float-sum noise. A non-numeric string is returned unchanged.
	 *
	 * @param mixed $value     Stored number.
	 * @param int   $precision Fraction digits kept before trailing zeros are trimmed.
	 * @return string Plain decimal such as "1.35"; '' for null or ''.
	 */
	public static function number_to_string( $value, int $precision = 6 ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( ! is_numeric( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}

		$text = number_format( (float) $value, $precision, '.', '' );

		return false === strpos( $text, '.' ) ? $text : rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * Like parse_merchant_decimal() but returns null for invalid input.
	 *
	 * @param mixed $value Raw typed amount.
	 * @return int|null Minor units, or null when invalid.
	 */
	public static function try_parse_merchant_decimal( $value ): ?int {
		try {
			return self::parse_merchant_decimal( $value );
		} catch ( InvalidMoneyException $e ) {
			return null;
		}
	}

	/**
	 * Like try_parse_merchant_decimal() but also rejects zero.
	 *
	 * @param mixed $value Raw typed amount.
	 * @return int|null Positive minor units, or null when invalid or zero.
	 */
	public static function try_parse_positive_merchant_decimal( $value ): ?int {
		$minor_units = self::try_parse_merchant_decimal( $value );

		return null !== $minor_units && $minor_units > 0 ? $minor_units : null;
	}

	/**
	 * Show a dot decimal the way the store writes amounts, so a re-save of the
	 * shown value round-trips through parse_merchant_decimal().
	 *
	 * Only a "," store separator is applied; any other separator is not an
	 * accepted decimal mark and the dot is kept.
	 *
	 * @param string $dot_decimal Decimal string such as "4.50".
	 * @return string Same amount with the store's decimal mark.
	 */
	public static function to_merchant_display( string $dot_decimal ): string {
		$separator = function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.';

		return ',' === $separator ? str_replace( '.', ',', $dot_decimal ) : $dot_decimal;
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
