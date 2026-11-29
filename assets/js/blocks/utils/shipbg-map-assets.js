/**
 * Loads the map library (Leaflet, script and style)
 * the first time the map modal is opened, instead of on every checkout page.
 *
 * `assets` is `{ leaflet_js, leaflet_css }`
 * as exposed by ShipBGBlocksIntegration. The promise is cached per asset set, a
 * failed load is dropped so the next open can retry.
 */
const cache = new Map();

const loadStyle = ( doc, url ) =>
	new Promise( ( resolve, reject ) => {
		const link = doc.createElement( 'link' );
		link.rel = 'stylesheet';
		link.href = url;
		link.onload = () => resolve();
		link.onerror = () => reject( new Error( `Failed to load ${ url }` ) );
		doc.head.appendChild( link );
	} );

const loadScript = ( doc, url ) =>
	new Promise( ( resolve, reject ) => {
		const script = doc.createElement( 'script' );
		script.src = url;
		script.async = false;
		script.onload = () => resolve();
		script.onerror = () => reject( new Error( `Failed to load ${ url }` ) );
		doc.head.appendChild( script );
	} );

export const loadMapAssets = ( assets, doc = document, win = window ) => {
	const key = JSON.stringify( assets || {} );
	if ( cache.has( key ) ) {
		return cache.get( key );
	}

	if ( ! assets?.leaflet_js ) {
		return Promise.reject( new Error( 'Map assets are not configured' ) );
	}

	const styles = [ assets.leaflet_css ]
		.filter( Boolean )
		.map( ( url ) => loadStyle( doc, url ) );
	const scripts = win.L?.version
		? Promise.resolve()
		: loadScript( doc, assets.leaflet_js );

	const promise = Promise.all( [ ...styles, scripts ] ).then( () => win.L );
	cache.set( key, promise );
	promise.catch( () => cache.delete( key ) );

	return promise;
};

export const resetMapAssetsCache = () => cache.clear();
