// Waits before each retry of a busy (503) response. Together with core's 30 s limit per
// request they outlast a slow parse, after which the data is stored and a retry is cheap.
const BUSY_RETRY_DELAYS = [ 1000, 2000, 4000, 8000 ];

/**
 * GET a grid endpoint, retrying while the server answers 503: too many requests are
 * already waiting for this page to be parsed. Any other failure rejects at once.
 *
 * @param {string} path REST path, including any query string.
 * @return {Promise<Object>} The response data; rejects with { code, status }: mw.Rest's error
 *   code and the HTTP status, if there was a response.
 */
function restGet( path ) {
	return new Promise( ( resolve, reject ) => {
		const attempt = ( retries ) => {
			new mw.Rest().get( path ).then( resolve, ( code, details ) => {
				const status = details && details.xhr && details.xhr.status;
				if ( status === 503 && retries < BUSY_RETRY_DELAYS.length ) {
					setTimeout( () => attempt( retries + 1 ), BUSY_RETRY_DELAYS[ retries ] );
				} else {
					reject( { code, status } );
				}
			} );
		};
		attempt( 0 );
	} );
}

module.exports = { restGet, BUSY_RETRY_DELAYS };
