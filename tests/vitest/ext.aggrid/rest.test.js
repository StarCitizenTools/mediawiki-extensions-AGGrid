const { restGet, BUSY_RETRY_DELAYS } = require( '../../../modules/ext.aggrid/rest.js' );

// mw.Rest rejects with two arguments, which a native promise cannot do.
const failure = ( status ) => ( {
	then: ( onDone, onFail ) => onFail( 'http', { xhr: { status } } )
} );

describe( 'restGet', () => {
	let get;

	beforeEach( () => {
		vi.useFakeTimers();
		get = vi.fn();
		global.mw.Rest = vi.fn();
		global.mw.Rest.prototype.get = get;
	} );

	afterEach( () => {
		vi.useRealTimers();
		delete global.mw.Rest;
	} );

	it( 'retries a busy response and resolves with the data', async () => {
		get.mockReturnValueOnce( failure( 503 ) )
			.mockReturnValueOnce( failure( 503 ) )
			.mockResolvedValue( { rows: [] } );

		const result = restGet( '/some/path' );
		expect( get ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( BUSY_RETRY_DELAYS[ 0 ] );
		expect( get ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( BUSY_RETRY_DELAYS[ 1 ] );

		await expect( result ).resolves.toEqual( { rows: [] } );
		expect( get.mock.calls ).toEqual( [ [ '/some/path' ], [ '/some/path' ], [ '/some/path' ] ] );
	} );

	it( 'gives up once the retries are used', async () => {
		get.mockReturnValue( failure( 503 ) );

		const result = expect( restGet( '/some/path' ) ).rejects.toEqual( { code: 'http', status: 503 } );
		await vi.runAllTimersAsync();

		await result;
		expect( get ).toHaveBeenCalledTimes( 1 + BUSY_RETRY_DELAYS.length );
	} );

	it( 'does not retry other failures', async () => {
		get.mockReturnValue( failure( 404 ) );

		await expect( restGet( '/some/path' ) ).rejects.toEqual( { code: 'http', status: 404 } );
		expect( vi.getTimerCount() ).toBe( 0 );
		expect( get ).toHaveBeenCalledTimes( 1 );
	} );
} );
