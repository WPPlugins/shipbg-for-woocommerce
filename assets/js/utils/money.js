/**
 * Shared money helper for ShipBG admin scripts.
 *
 * Mirrors the PHP `ShipBG\WooCommerce\Services\Money` rules at the one place a
 * human types an amount: one decimal mark, "." or ",", followed by at most two
 * digits ("4,50" and "4.50" are both 450; "1,234", "1.234,50", "1 234" are
 * rejected, never guessed), non-negative, 0 is valid, blank means "absent".
 * Everything else in the
 * plugin is integer minor units (cents); display strings come from cents only.
 */
( function ( root, factory ) {
	'use strict';
	const api = factory();
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	if ( root ) {
		root.ShipBGMoney = root.ShipBGMoney || api;
	}
}( typeof window !== 'undefined' ? window : null, function () {
	'use strict';

	/**
	 * Parse a human-typed non-negative decimal number (an amount, a weight, a
	 * dimension) into a canonical dot-decimal string.
	 *
	 * Mirrors PHP `Money::parse_merchant_number()`: digits only, at most one
	 * decimal mark ("." or ","), followed by 1 to `decimals` digits. The digits
	 * are kept as typed; only the mark is normalised. Browsers turn "1,5" into
	 * 15 inside type="number", so these fields are plain text inputs.
	 *
	 * @param {*}      input    Raw input.
	 * @param {number} decimals Maximum fraction digits (at least 1).
	 * @return {{absent: boolean, text: ?string, error: ?string}} `absent` for
	 *         blank input; `error` is 'invalid' for anything else that is not a
	 *         valid number ("1,234" with 2 decimals, "1.234,5", "1 234", "-1",
	 *         "1e3", "abc").
	 */
	function parseNumber( input, decimals ) {
		const text = input === null || input === undefined ? '' : String( input ).trim();
		if ( text === '' ) {
			return { absent: true, text: null, error: null };
		}
		if ( ! new RegExp( '^\\d+(?:[.,]\\d{1,' + decimals + '})?$' ).test( text ) ) {
			return { absent: false, text: null, error: 'invalid' };
		}
		return { absent: false, text: text.replace( ',', '.' ), error: null };
	}

	/**
	 * Parse a human-typed amount into integer minor units.
	 *
	 * @param {*} input Raw input.
	 * @return {{absent: boolean, cents: ?number, error: ?string}} `absent` for
	 *         blank input; `error` is 'invalid' for anything that is not a
	 *         non-negative decimal with one "." or "," mark and at most two
	 *         decimals (so "1,234", "1.234", "1.234,50", "-1", "abc", "1e3" are
	 *         all rejected).
	 */
	function parse( input ) {
		const number = parseNumber( input, 2 );
		if ( number.absent || number.error ) {
			return { absent: number.absent, cents: null, error: number.error };
		}
		const parts = number.text.split( '.' );
		const cents = parseInt( parts[ 0 ], 10 ) * 100 + parseInt( ( parts[ 1 ] || '' ).padEnd( 2, '0' ) || '0', 10 );
		if ( ! Number.isSafeInteger( cents ) ) {
			return { absent: false, cents: null, error: 'invalid' };
		}
		return { absent: false, cents, error: null };
	}

	/**
	 * Whether a value is a valid integer-cents amount (non-negative safe integer).
	 *
	 * @param {*} value Value to test.
	 * @return {boolean} Result.
	 */
	function isCents( value ) {
		return typeof value === 'number' && Number.isSafeInteger( value ) && value >= 0;
	}

	/**
	 * Format integer cents as a dot-decimal string with two decimals ("450" -> "4.50").
	 *
	 * @param {number} cents Signed integer minor units.
	 * @return {string} Display string; '' when `cents` is not a safe integer.
	 */
	function format( cents ) {
		const n = Number( cents );
		if ( cents === null || cents === '' || ! Number.isSafeInteger( n ) ) {
			return '';
		}
		const abs = Math.abs( n );
		const whole = Math.floor( abs / 100 );
		const frac = String( abs % 100 ).padStart( 2, '0' );
		return ( n < 0 ? '-' : '' ) + whole + '.' + frac;
	}

	/**
	 * Write a dot-decimal string the way the store writes amounts, so a re-save
	 * of the shown value parses back to the same number. Only a "," separator
	 * is applied; any other separator is not an accepted mark and the dot stays.
	 *
	 * @param {string} dotDecimal Decimal string such as "4.50".
	 * @param {string} separator  Store decimal separator.
	 * @return {string} Same number with the store's decimal mark.
	 */
	function toDisplay( dotDecimal, separator ) {
		return separator === ',' ? String( dotDecimal ).replace( '.', ',' ) : String( dotDecimal );
	}

	return { parse, parseNumber, isCents, format, toDisplay };
} ) );
