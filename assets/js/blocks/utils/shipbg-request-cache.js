/**
 * Page-session memory for read-only lookups (geocode, pickup points), keyed by
 * the full request URL (country, city and postcode are part of it, so another
 * address never reads an earlier answer). Only resolved values are stored: an
 * aborted or failed request is never remembered, a value `shouldStore` refuses
 * (an empty answer may be a lookup that failed upstream) is not either, and an
 * in-flight request is not shared, so each caller keeps its own AbortSignal.
 */
export const createRequestCache = ( limit = 60 ) => {
	const values = new Map();

	return {
		get( key, load, signal, shouldStore = () => true ) {
			if ( values.has( key ) ) {
				return Promise.resolve( values.get( key ) );
			}

			return load( signal ).then( ( value ) => {
				if ( signal?.aborted || ! shouldStore( value ) ) {
					return value;
				}
				values.set( key, value );
				if ( values.size > limit ) {
					values.delete( values.keys().next().value );
				}
				return value;
			} );
		},
		has: ( key ) => values.has( key ),
		clear: () => values.clear(),
	};
};
