describe( 'lazyMount', () => {
	let observed, intersectCb, lazyMount, loadAgGrid;

	beforeEach( async () => {
		observed = [];
		intersectCb = null;
		global.agGrid = { createGrid: vi.fn(), themeQuartz: { withParams: () => ( {} ) } };
		global.mw = {
			config: { get: () => null },
			loader: { using: vi.fn( () => Promise.resolve() ), state: vi.fn() },
			log: { error: vi.fn() }
		};
		window.agGrid = global.agGrid;
		global.IntersectionObserver = class {
			constructor( cb ) {
				intersectCb = cb;
			}

			observe( el ) {
				observed.push( el );
			}

			unobserve() {}

			disconnect() {}
		};
		// Reset modules so the singleton observer is recreated per test, ensuring
		// the IntersectionObserver constructor (which captures intersectCb) runs fresh.
		vi.resetModules();
		// Concat, not a template literal, so Vite can statically analyse this import.
		// eslint-disable-next-line prefer-template
		( { lazyMount, loadAgGrid } = await import( '../../../modules/ext.aggrid/lazyMount.js?t=' + Date.now() ) );
	} );

	afterEach( () => {
		delete global.agGrid;
		delete global.mw;
		delete global.IntersectionObserver;
		delete window.agGrid;
	} );

	function makeRoot( n ) {
		const root = document.createElement( 'div' );
		for ( let i = 0; i < n; i++ ) {
			const el = document.createElement( 'div' );
			el.className = 'ext-aggrid';
			el.setAttribute( 'data-mw-aggrid-options', '{"columnDefs":[],"rowData":[]}' );
			root.appendChild( el );
		}
		return root;
	}

	it( 'observes each not-yet-mounted placeholder', () => {
		lazyMount( makeRoot( 2 ) );
		expect( observed.length ).toBe( 2 );
	} );

	it( 'loads and mounts a placeholder when it intersects', async () => {
		lazyMount( makeRoot( 1 ) );
		const unobserve = vi.fn();
		intersectCb(
			[ { isIntersecting: true, target: observed[ 0 ] } ],
			{ unobserve }
		);
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );
		expect( unobserve ).toHaveBeenCalledWith( observed[ 0 ] );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does nothing for a non-intersecting entry', () => {
		lazyMount( makeRoot( 1 ) );
		intersectCb( [ { isIntersecting: false, target: observed[ 0 ] } ], { unobserve() {} } );
		expect( global.agGrid.createGrid ).not.toHaveBeenCalled();
	} );

	it( 'falls back to eager mount when IntersectionObserver is unavailable', async () => {
		delete global.IntersectionObserver;
		lazyMount( makeRoot( 2 ) );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'loads the bundle module once however many grids ask for it', async () => {
		await Promise.all( [ loadAgGrid(), loadAgGrid() ] );
		expect( global.mw.loader.using.mock.calls ).toEqual( [ [ 'ext.aggrid.lib' ] ] );
	} );

	it( 'retries after a failed load, clearing the error state ResourceLoader would keep', async () => {
		global.mw.loader.using.mockReturnValueOnce( Promise.reject( new Error( 'load failed' ) ) );
		await expect( loadAgGrid() ).rejects.toThrow( 'load failed' );
		expect( global.mw.loader.state ).toHaveBeenCalledWith( { 'ext.aggrid.lib': 'registered' } );

		await loadAgGrid();
		expect( global.mw.loader.using ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'does not load the bundle until a grid nears the viewport', () => {
		lazyMount( makeRoot( 1 ) );
		expect( global.mw.loader.using ).not.toHaveBeenCalled();
	} );

	it( 'logs a failed load and leaves the grid unmounted', async () => {
		global.mw.loader.using.mockReturnValue( Promise.reject( new Error( 'load failed' ) ) );
		lazyMount( makeRoot( 1 ) );
		intersectCb( [ { isIntersecting: true, target: observed[ 0 ] } ], { unobserve() {} } );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );
		expect( global.mw.log.error ).toHaveBeenCalledWith( '[ext.aggrid] load failed' );
		expect( global.agGrid.createGrid ).not.toHaveBeenCalled();
	} );
} );

describe( 'ext.aggrid.lib wiring', () => {
	it( 'is registered, but not a dependency, so pages load the bundle only on demand', async () => {
		const { existsSync, readFileSync } = await import( 'node:fs' );
		const { resolve } = await import( 'node:path' );
		// Vitest runs from the extension root (where vitest.config.js lives).
		const { ResourceModules } = JSON.parse(
			readFileSync( resolve( process.cwd(), 'extension.json' ), 'utf8' )
		);

		const { scripts, debugScripts } = ResourceModules[ 'ext.aggrid.lib' ];
		expect( scripts ).toHaveLength( 1 );
		expect( debugScripts ).toEqual( [ 'ext.aggrid/registerValidation.js' ] );
		for ( const file of [ ...scripts, ...debugScripts ] ) {
			expect( existsSync( resolve( process.cwd(), 'modules', file ) ) ).toBe( true );
		}
		expect( ResourceModules[ 'ext.aggrid' ].dependencies ).not.toContain( 'ext.aggrid.lib' );
	} );
} );
