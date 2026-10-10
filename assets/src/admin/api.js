import apiFetch from '@wordpress/api-fetch';

const data = window.anchormenderData || {};

apiFetch.use( apiFetch.createRootURLMiddleware( data.restUrl ? data.restUrl.replace( /anchormender\/v1\/?$/, '' ) : '/wp-json/' ) );
apiFetch.use( apiFetch.createNonceMiddleware( data.nonce || '' ) );

const base = '/anchormender/v1';

function qs( query ) {
	if ( ! query ) {
		return '';
	}
	const params = new URLSearchParams();
	Object.entries( query ).forEach( ( [ k, v ] ) => {
		if ( v === undefined || v === null || v === '' || ( Array.isArray( v ) && ! v.length ) ) {
			return;
		}
		params.set( k, Array.isArray( v ) ? v.join( ',' ) : v );
	} );
	const s = params.toString();
	return s ? '?' + s : '';
}

export const api = {
	get: ( path, query ) => apiFetch( { path: base + path + qs( query ) } ),
	post: ( path, body ) => apiFetch( { path: base + path, method: 'POST', data: body || {} } ),
	patch: ( path, body ) => apiFetch( { path: base + path, method: 'PATCH', data: body || {} } ),
	del: ( path ) => apiFetch( { path: base + path, method: 'DELETE' } ),
	exportUrl: ( query ) => data.restUrl.replace( /\/?$/, '' ) + '/report.csv' + qs( { ...query, _wpnonce: data.nonce } ),
};

export function relative( datetime ) {
	if ( ! datetime ) {
		return '';
	}
	const then = new Date( datetime.replace( ' ', 'T' ) + 'Z' ).getTime();
	const diff = Math.max( 0, Date.now() - then ) / 1000;
	if ( diff < 60 ) {
		return 'just now';
	}
	if ( diff < 3600 ) {
		return Math.round( diff / 60 ) + ' min ago';
	}
	if ( diff < 86400 ) {
		return Math.round( diff / 3600 ) + ' h ago';
	}
	return Math.round( diff / 86400 ) + ' d ago';
}

export default data;

