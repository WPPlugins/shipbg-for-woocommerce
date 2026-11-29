export const pickupSearchUrl = ( base, query, address ) => {
	const params = new URLSearchParams( { query: query.trim() } );
	if ( address.country?.trim() ) {
		params.set( 'recipient_country_code', address.country.trim() );
	}
	if ( address.city?.trim() ) {
		params.set( 'bias_city', address.city.trim() );
	}
	return `${ base }pickup-points?${ params }`;
};

export const groupPickupSearchResults = ( points, city ) => {
	const grouped = Boolean( city && points.length && points.every( point =>
		typeof point.in_bias_city === 'boolean' && typeof point.strong_match === 'boolean'
	) );
	if ( ! grouped ) {
		return { grouped: false, local: [], elsewhere: [], flat: points };
	}
	return {
		grouped: true,
		local: points.filter( point => point.in_bias_city === true ),
		elsewhere: points.filter( point => point.in_bias_city === false ),
		flat: [],
	};
};

export const formatPickupSearchCity = ( template, city ) => {
	const formatted = /^[вфvf]/iu.test( city.trim() )
		? template
		: template.replace( /(^|\s)([Вв])ъв(?= %s)/gu, '$1$2' );
	return formatted.replace( '%s', () => city );
};
