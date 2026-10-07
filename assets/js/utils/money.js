/**
 * Shared money helper for ShipBG admin scripts.
 *
 * Mirrors the PHP `ShipBG\WooCommerce\Services\Money` rules at the one place a
 * human types an amount: DOT-only decimals, at most two decimals,
 * non-negative, 0 is valid, blank means "absent". Everything else in the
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

	const AMOUNT_PATTERN = /^(\d+)(?:\.(\d{1,2}))?$/;

	/**
	 * Parse a human-typed decimal into integer minor units.
	 *
	 * @param {*} input Raw input.
	 * @return {{absent: boolean, cents: ?number, error: ?string}} `absent` for
	 *         blank input; `error` is 'invalid' for anything that is not a
	 *         non-negative dot decimal with at most two decimals (so "4,50",
	 *         "1.234", "-1", "abc", "1e3" are all rejected).
	 */
	function parse( input ) {
		const text = input === null || input === undefined ? '' : String( input ).trim();
		if ( text === '' ) {
			return { absent: true, cents: null, error: null };
		}
		const match = AMOUNT_PATTERN.exec( text );
		if ( ! match ) {
			return { absent: false, cents: null, error: 'invalid' };
		}
		const cents = parseInt( match[ 1 ], 10 ) * 100 + parseInt( ( match[ 2 ] || '' ).padEnd( 2, '0' ) || '0', 10 );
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

	return { parse, isCents, format };
} ) );
