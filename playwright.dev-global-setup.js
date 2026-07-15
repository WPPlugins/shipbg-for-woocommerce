const { execFileSync } = require( 'node:child_process' );

const WORDPRESS_CONTAINER = 'shipbg-wordpress-1';

/**
 * The dev E2E projects exercise the classic checkout matrix and the configured
 * RO/GR pickup routes. Snapshot those merchant options, establish the suite's
 * declared preconditions, and restore the exact values after Playwright exits.
 *
 * This setup is wired only from playwright.config.js. Stage never imports it.
 */
module.exports = async function devGlobalSetup() {
	const snapshots = new Map();
	const preconditions = new Map( [
		[ 'shipbg_checkout_mode', 'classic' ],
		[ 'shipbg_pickup_point_countries', [ 'BG', 'GR', 'RO' ] ],
	] );

	try {
		for ( const [ optionName, value ] of preconditions ) {
			snapshots.set( optionName, readOption( optionName ) );
			writeOption( optionName, value );
		}
	} catch ( error ) {
		restoreOptions( snapshots );
		throw error;
	}

	return async () => {
		restoreOptions( snapshots );
	};
};

function readOption( optionName ) {
	try {
		return {
			exists: true,
			value: JSON.parse(
				wp( [ 'option', 'get', optionName, '--format=json' ] )
			),
		};
	} catch ( error ) {
		const stderr = String( error.stderr || '' );
		if ( error.status === 1 && stderr.includes( 'Could not get' ) ) {
			return { exists: false, value: null };
		}

		throw error;
	}
}

function writeOption( optionName, value ) {
	wp( [
		'option',
		'update',
		optionName,
		JSON.stringify( value ),
		'--format=json',
	] );
}

function restoreOptions( snapshots ) {
	for ( const [ optionName, snapshot ] of [ ...snapshots ].reverse() ) {
		if ( snapshot.exists ) {
			writeOption( optionName, snapshot.value );
			continue;
		}

		try {
			wp( [ 'option', 'delete', optionName ] );
		} catch ( error ) {
			const stderr = String( error.stderr || '' );
			if ( error.status !== 1 || ! stderr.includes( 'Could not delete' ) ) {
				throw error;
			}
		}
	}
}

function wp( args ) {
	return execFileSync(
		'docker',
		[
			'exec',
			WORDPRESS_CONTAINER,
			'wp',
			'--allow-root',
			...args,
		],
		{
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		}
	).trim();
}
