const { parseConfig, mountGrid, applyFormatters } = require( '../../../modules/ext.aggrid/mountGrid.js' );

function makeEl( json ) {
	const el = document.createElement( 'div' );
	el.className = 'ext-aggrid';
	if ( json !== null ) {
		el.setAttribute( 'data-mw-aggrid-options', json );
	}
	return el;
}

describe( 'parseConfig', () => {

	it( 'parses a valid config attribute', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name"}],"rowData":[]}' );
		expect( parseConfig( el ) ).toEqual( {
			columnDefs: [ { field: 'name' } ],
			rowData: []
		} );
	} );

	it( 'returns null when the config attribute is absent', () => {
		expect( parseConfig( makeEl( null ) ) ).toBeNull();
	} );

	it( 'returns null for invalid JSON', () => {
		expect( parseConfig( makeEl( '{not json' ) ) ).toBeNull();
	} );

	it( 'strips the options AG Grid would render as HTML', () => {
		// Mirrors the server-side strip, for parser-cached pages.
		const el = makeEl( JSON.stringify( {
			overlayNoRowsTemplate: '<img src=x onerror=alert(1)>',
			icons: { menu: '<img src=x onerror=alert(1)>' },
			columnDefs: [ {
				field: 'a',
				headerComponentParams: { template: '<div onclick="alert(1)"></div>', label: 'A' }
			} ],
			rowData: []
		} ) );
		expect( parseConfig( el ) ).toEqual( {
			columnDefs: [ { field: 'a', headerComponentParams: { label: 'A' } } ],
			rowData: []
		} );
	} );

	it( 'leaves rowData cell fields that share a stripped name', () => {
		const el = makeEl( JSON.stringify( {
			columnDefs: [ { field: 'template' } ],
			rowData: [ { template: 'Standard', icons: 'none' } ]
		} ) );
		expect( parseConfig( el ).rowData ).toEqual( [ { template: 'Standard', icons: 'none' } ] );
	} );

	it( 'strips the options AG Grid would evaluate as an expression', () => {
		// Mirrors the server-side strip, for parser-cached pages. expressions.bundle.test.js
		// checks the result against the real bundle.
		const expr = 'window.pwned = 1';
		const el = makeEl( JSON.stringify( {
			enableCellExpressions: true,
			rowClassRules: { red: expr },
			defaultColDef: { sortable: true, valueGetter: expr },
			columnTypes: { money: { width: 90, valueFormatter: expr } },
			columnDefs: [
				{
					field: 'a',
					valueGetter: expr,
					valueFormatter: expr,
					valueParser: expr,
					valueSetter: expr,
					filterValueGetter: expr,
					headerValueGetter: expr,
					cellClassRules: { red: expr }
				},
				{ headerName: 'G', headerValueGetter: expr, children: [ { field: 'b', valueGetter: expr } ] }
			],
			rowData: [ { a: '=1+1', valueGetter: 'data.a' } ]
		} ) );
		expect( parseConfig( el ) ).toEqual( {
			defaultColDef: { sortable: true },
			columnTypes: { money: { width: 90 } },
			columnDefs: [ { field: 'a' }, { headerName: 'G', children: [ { field: 'b' } ] } ],
			rowData: [ { a: '=1+1', valueGetter: 'data.a' } ]
		} );
	} );
} );

describe( 'mountGrid', () => {
	beforeEach( () => {
		global.agGrid = {
			createGrid: vi.fn(),
			themeQuartz: { withParams: () => ( { __wiki: true } ) }
		};
	} );

	afterEach( () => {
		delete global.agGrid;
	} );

	it( 'creates the grid once and marks the element initialised', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name"}],"rowData":[]}' );
		mountGrid( el );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		expect( el.classList.contains( 'ext-aggrid--init' ) ).toBe( true );
	} );

	// Per-hook-name fire spies: buildRegistry also fires ext.aggrid.register through
	// mw.hook, so a single shared fire() spy would conflate the two hooks.
	function mockHooks() {
		const fires = {};
		global.mw.hook = vi.fn( ( name ) => {
			fires[ name ] = fires[ name ] || vi.fn();
			return { fire: fires[ name ] };
		} );
		return fires;
	}

	it( 'fires ext.aggrid.gridReady once with the api on mount', () => {
		const api = { id: 'api' };
		global.agGrid.createGrid = vi.fn().mockReturnValue( api );
		const fires = mockHooks();

		const el = makeEl( '{"columnDefs":[],"rowData":[]}' );
		mountGrid( el );

		expect( global.mw.hook ).toHaveBeenCalledWith( 'ext.aggrid.gridReady' );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( fires[ 'ext.aggrid.gridReady' ] ).toHaveBeenCalledTimes( 1 );
		expect( fires[ 'ext.aggrid.gridReady' ] ).toHaveBeenCalledWith( api, el, opts );

		delete global.mw.hook;
	} );

	it( 'fires ext.aggrid.gridReady on the error mount path', () => {
		const fires = mockHooks();

		// No rowData and no fetch handle → error mount.
		const el = makeEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );

		expect( fires[ 'ext.aggrid.gridReady' ] ).toHaveBeenCalledTimes( 1 );

		delete global.mw.hook;
	} );

	it( 'fires ext.aggrid.gridReady on the backend mount path', () => {
		global.agGrid.createGrid = vi.fn().mockReturnValue( { id: 'api' } );
		const fires = mockHooks();

		// makeBackendEl (defined later in this describe) is hoisted; it carries a
		// data-mw-aggrid-source + a complete handle so mountBackend runs.
		const el = makeBackendEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );

		expect( fires[ 'ext.aggrid.gridReady' ] ).toHaveBeenCalledTimes( 1 );

		delete global.mw.hook;
	} );

	it( 'does not mount the same element twice', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name"}],"rowData":[]}' );
		mountGrid( el );
		mountGrid( el );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not mount or mark an element with no config', () => {
		const el = makeEl( null );
		mountGrid( el );
		expect( global.agGrid.createGrid ).not.toHaveBeenCalled();
		expect( el.classList.contains( 'ext-aggrid--init' ) ).toBe( false );
	} );

	it( 'applies the wiki theme when the config has none', () => {
		const el = makeEl( '{"columnDefs":[],"rowData":[]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.theme ).toEqual( { __wiki: true } );
	} );

	it( 'preserves a theme already set in the config', () => {
		const el = makeEl( '{"columnDefs":[],"rowData":[],"theme":"legacy"}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.theme ).toBe( 'legacy' );
	} );

	it( 'removes the skeleton and clears aria-busy on mount', () => {
		const el = makeEl( '{"columnDefs":[],"rowData":[]}' );
		el.setAttribute( 'aria-busy', 'true' );
		const skeleton = document.createElement( 'div' );
		skeleton.className = 'ext-aggrid__skeleton';
		el.appendChild( skeleton );

		mountGrid( el );

		expect( el.querySelector( '.ext-aggrid__skeleton' ) ).toBeNull();
		expect( el.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
	} );

	function makeHandleEl( opts ) {
		const el = document.createElement( 'div' );
		el.className = 'ext-aggrid';
		el.setAttribute( 'data-mw-aggrid-options', opts );
		el.setAttribute( 'data-mw-aggrid-pageid', '7' );
		el.setAttribute( 'data-mw-aggrid-token', '42' );
		return el;
	}

	it( 'fetches rows over REST when the placeholder carries a handle', async () => {
		const get = vi.fn().mockResolvedValue( { rows: [ { name: 'Aurora' } ] } );
		const RestMock = vi.fn();
		RestMock.prototype.get = get;
		global.mw.Rest = RestMock;

		const el = makeHandleEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );

		// Guard applied before the async fetch resolves.
		expect( el.classList.contains( 'ext-aggrid--init' ) ).toBe( true );

		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( get ).toHaveBeenCalledWith( '/aggrid/v0/grid/7/42/rows' );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowData ).toEqual( [ { name: 'Aurora' } ] );

		delete global.mw.Rest;
	} );

	it( 'fetches a cached placeholder that still carries an index by its token alone', async () => {
		// Parser-cached HTML from before content keys has data-mw-aggrid-index; the token is
		// the same content hash, so the index-free route serves it.
		const get = vi.fn().mockResolvedValue( { rows: [ { name: 'Aurora' } ] } );
		const RestMock = vi.fn();
		RestMock.prototype.get = get;
		global.mw.Rest = RestMock;

		const el = makeHandleEl( '{"columnDefs":[{"field":"name"}]}' );
		el.setAttribute( 'data-mw-aggrid-index', '3' );
		mountGrid( el );

		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( get ).toHaveBeenCalledWith( '/aggrid/v0/grid/7/42/rows' );
		expect( global.agGrid.createGrid.mock.calls[ 0 ][ 1 ].rowData ).toEqual( [ { name: 'Aurora' } ] );

		delete global.mw.Rest;
	} );

	it( 'mounts an error overlay when the handle has a page id but no token', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name"}]}' );
		el.setAttribute( 'data-mw-aggrid-pageid', '7' );

		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowData ).toEqual( [] );
		expect( opts.overlayNoRowsTemplate ).toContain( 'aggrid-error-load' );
	} );

	it( 'mounts an error overlay when there is neither rowData nor a handle', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name"}]}' );
		const skeleton = document.createElement( 'div' );
		skeleton.className = 'ext-aggrid__skeleton';
		el.appendChild( skeleton );
		el.setAttribute( 'aria-busy', 'true' );

		mountGrid( el );

		expect( el.querySelector( '.ext-aggrid__skeleton' ) ).toBeNull();
		expect( el.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowData ).toEqual( [] );
		expect( opts.overlayNoRowsTemplate ).toContain( 'aggrid-error-load' );
	} );

	it( 'wires the built-in rich-cell column types into gridOptions', () => {
		const el = makeEl( '{"columnDefs":[{"field":"name","type":"aggridLink"}],"rowData":[]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( typeof opts.columnTypes.aggridLink.cellRenderer ).toBe( 'function' );
		expect( typeof opts.columnTypes.aggridImage.cellRenderer ).toBe( 'function' );
		expect( typeof opts.columnTypes.aggridLinkList.cellRenderer ).toBe( 'function' );
	} );

	it( 'lets built-in column types win over author-supplied ones of the same name', () => {
		const el = makeEl(
			'{"columnDefs":[],"rowData":[],"columnTypes":{"aggridLink":{"width":99}}}'
		);
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( typeof opts.columnTypes.aggridLink.cellRenderer ).toBe( 'function' );
	} );

	it( 'registers the set filter component under the aggridSet name', () => {
		const el = makeEl( '{"columnDefs":[{"field":"t","filter":"aggridSet"}],"rowData":[]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( typeof opts.components.aggridSet ).toBe( 'function' );
	} );

	it( 'lets the built-in set filter win over an author-supplied one', () => {
		const el = makeEl(
			'{"columnDefs":[],"rowData":[],"components":{"aggridSet":{"x":1},"keep":{"y":2}}}'
		);
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( typeof opts.components.aggridSet ).toBe( 'function' );
		expect( opts.components.keep ).toEqual( { y: 2 } );
	} );

	// createGrid leaves a root wrapper inside the container, like the real bundle;
	// quickSearch.setup() inserts the toolbar into it.
	function stubCreateGridWithRootWrapper() {
		global.agGrid.createGrid = vi.fn( ( container ) => {
			const root = document.createElement( 'div' );
			root.className = 'ag-root-wrapper';
			container.appendChild( root );
			return { setGridOption: vi.fn() };
		} );
	}

	// As above, but the returned api carries the infinite-row-model methods the
	// backend quick-search reset uses, so backend toolbar tests can assert on them.
	function stubBackendCreateGrid() {
		const api = {
			setGridOption: vi.fn(),
			paginationGoToFirstPage: vi.fn(),
			purgeInfiniteCache: vi.fn()
		};
		global.agGrid.createGrid = vi.fn( ( container ) => {
			const root = document.createElement( 'div' );
			root.className = 'ag-root-wrapper';
			container.appendChild( root );
			return api;
		} );
		return api;
	}

	it( 'consumes quickSearch and builds the toolbar before gridReady fires', () => {
		stubCreateGridWithRootWrapper();
		let toolbarAtFire = null;
		global.mw.hook = vi.fn( ( name ) => ( {
			fire: vi.fn( ( api, gridEl ) => {
				if ( name === 'ext.aggrid.gridReady' ) {
					toolbarAtFire = gridEl.querySelector( '.ext-aggrid-toolbar' );
				}
			} )
		} ) );

		const el = makeEl( '{"columnDefs":[],"rowData":[],"quickSearch":true}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		// Consumed before createGrid — AG Grid warns about unknown gridOptions keys.
		expect( 'quickSearch' in opts ).toBe( false );
		// Built before the announce, so gridReady handlers see the final chrome.
		expect( toolbarAtFire ).not.toBeNull();
		expect( el.querySelector( '.ext-aggrid-toolbar input' ) ).not.toBeNull();

		delete global.mw.hook;
	} );

	it( 'accepts the object form and uses the author placeholder', () => {
		stubCreateGridWithRootWrapper();
		const el = makeEl(
			'{"columnDefs":[],"rowData":[],"quickSearch":{"placeholder":"Find ships…","debounceMs":0}}'
		);
		mountGrid( el );
		const input = el.querySelector( '.ext-aggrid-toolbar__input' );
		expect( input.placeholder ).toBe( 'Find ships…' );
	} );

	it( 'builds no toolbar when quickSearch is absent or false', () => {
		stubCreateGridWithRootWrapper();
		const plain = makeEl( '{"columnDefs":[],"rowData":[]}' );
		mountGrid( plain );
		expect( plain.querySelector( '.ext-aggrid-toolbar' ) ).toBeNull();

		const off = makeEl( '{"columnDefs":[],"rowData":[],"quickSearch":false}' );
		mountGrid( off );
		expect( off.querySelector( '.ext-aggrid-toolbar' ) ).toBeNull();
	} );

	// expand.buildItem() feature-detects showModal, which jsdom does not implement;
	// without this the button is (correctly) never built and these tests would pass
	// vacuously. See expand.test.js for the same stub and what it does not prove.
	function stubDialogSupport() {
		HTMLDialogElement.prototype.showModal = function () {
			this.setAttribute( 'open', '' );
		};
		HTMLDialogElement.prototype.close = function () {
			this.removeAttribute( 'open' );
		};
		return () => {
			delete HTMLDialogElement.prototype.showModal;
			delete HTMLDialogElement.prototype.close;
		};
	}

	it( 'consumes expand and builds the button before gridReady fires', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		let buttonAtFire = null;
		global.mw.hook = vi.fn( ( name ) => ( {
			fire: vi.fn( ( api, gridEl ) => {
				if ( name === 'ext.aggrid.gridReady' ) {
					buttonAtFire = gridEl.querySelector( '.ext-aggrid-toolbar__button' );
				}
			} )
		} ) );

		const el = makeEl( '{"columnDefs":[],"rowData":[],"expand":true}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		// Consumed before createGrid — AG Grid warns about unknown gridOptions keys.
		expect( 'expand' in opts ).toBe( false );
		expect( buttonAtFire ).not.toBeNull();

		delete global.mw.hook;
		restore();
	} );

	it( 'puts the expand button after the search box, aligned to the trailing edge', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		const el = makeEl( '{"columnDefs":[],"rowData":[],"quickSearch":true,"expand":true}' );
		mountGrid( el );

		const items = Array.from( el.querySelector( '.ext-aggrid-toolbar' ).children );
		expect( items ).toHaveLength( 2 );
		expect( items[ 0 ].classList.contains( 'ext-aggrid-toolbar__search' ) ).toBe( true );
		expect( items[ 1 ].querySelector( '.ext-aggrid-toolbar__button' ) ).not.toBeNull();
		expect( items[ 1 ].classList.contains( 'ext-aggrid-toolbar__item--end' ) ).toBe( true );
		restore();
	} );

	it( 'shares one toolbar between both controls', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		const el = makeEl( '{"columnDefs":[],"rowData":[],"quickSearch":true,"expand":true}' );
		mountGrid( el );
		expect( el.querySelectorAll( '.ext-aggrid-toolbar' ) ).toHaveLength( 1 );
		restore();
	} );

	it( 'builds no toolbar when expand is absent or false', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		const off = makeEl( '{"columnDefs":[],"rowData":[],"expand":false}' );
		mountGrid( off );
		expect( off.querySelector( '.ext-aggrid-toolbar' ) ).toBeNull();
		restore();
	} );

	it( 'consumes csvExport and builds the export button before gridReady fires', () => {
		stubCreateGridWithRootWrapper();
		let buttonAtFire = null;
		global.mw.hook = vi.fn( ( name ) => ( {
			fire: vi.fn( ( api, gridEl ) => {
				if ( name === 'ext.aggrid.gridReady' ) {
					buttonAtFire = gridEl.querySelector( '.ag-icon-csv' );
				}
			} )
		} ) );

		const el = makeEl( '{"columnDefs":[],"rowData":[],"csvExport":true}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		// Consumed before createGrid — AG Grid warns about unknown gridOptions keys.
		expect( 'csvExport' in opts ).toBe( false );
		expect( buttonAtFire ).not.toBeNull();

		delete global.mw.hook;
	} );

	it( 'gives every grid the CSV export defaults, named after the page', () => {
		const get = global.mw.config.get;
		global.mw.config.get = ( key ) => ( key === 'wgTitle' ? 'Dog breeds' : null );
		// No csvExport: a gadget calling api.exportDataAsCsv() gets the defaults too.
		const el = makeEl( '{"columnDefs":[],"rowData":[]}' );
		mountGrid( el );
		global.mw.config.get = get;

		const params = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ].defaultCsvExportParams;
		expect( params.fileName ).toBe( 'Dog breeds.csv' );
		const colDef = {};
		expect( params.processCellCallback( {
			value: '=1+1',
			column: { getColDef: () => colDef },
			formatValue: ( v ) => v
		} ) ).toBe( '\'=1+1' );
	} );

	it( 'lets the author\'s defaultCsvExportParams win over the built-in ones', () => {
		const get = global.mw.config.get;
		global.mw.config.get = ( key ) => ( key === 'wgTitle' ? 'Dog breeds' : null );
		const el = makeEl(
			'{"columnDefs":[],"rowData":[],"defaultCsvExportParams":{"fileName":"dogs.csv","columnSeparator":";"}}'
		);
		mountGrid( el );
		global.mw.config.get = get;

		const params = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ].defaultCsvExportParams;
		expect( params.fileName ).toBe( 'dogs.csv' );
		expect( params.columnSeparator ).toBe( ';' );
		expect( typeof params.processCellCallback ).toBe( 'function' );
	} );

	it( 'keeps the formula guard whatever defaultCsvExportParams the author sets', () => {
		const el = makeEl(
			'{"columnDefs":[],"rowData":[],"defaultCsvExportParams":{"processCellCallback":false,"suppressQuotes":true}}'
		);
		mountGrid( el );
		const params = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ].defaultCsvExportParams;
		expect( typeof params.processCellCallback ).toBe( 'function' );
		expect( 'suppressQuotes' in params ).toBe( false );
	} );

	it( 'puts the export button before expand, starting the trailing group', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		const el = makeEl( '{"columnDefs":[],"rowData":[],"quickSearch":true,"csvExport":true,"expand":true}' );
		mountGrid( el );

		const items = Array.from( el.querySelector( '.ext-aggrid-toolbar' ).children );
		expect( items ).toHaveLength( 3 );
		expect( items[ 1 ].querySelector( '.ag-icon-csv' ) ).not.toBeNull();
		expect( items[ 2 ].querySelector( '.ag-icon-maximize' ) ).not.toBeNull();
		// On both, the auto margins would split the free space between them.
		expect( items[ 1 ].classList.contains( 'ext-aggrid-toolbar__item--end' ) ).toBe( true );
		expect( items[ 2 ].classList.contains( 'ext-aggrid-toolbar__item--end' ) ).toBe( false );
		restore();
	} );

	it( 'builds no export button on the backend path', () => {
		stubBackendCreateGrid();
		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}],"csvExport":true}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( 'csvExport' in opts ).toBe( false );
		expect( el.querySelector( '.ag-icon-csv' ) ).toBeNull();
	} );

	it( 'builds the expand button on the backend path', () => {
		const restore = stubDialogSupport();
		stubBackendCreateGrid();
		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}],"expand":true}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		// Unlike quickSearch there is no backend capability gate: the control only
		// moves the grid's own DOM, so it works on every row model.
		expect( 'expand' in opts ).toBe( false );
		expect( el.querySelector( '.ext-aggrid-toolbar__button' ) ).not.toBeNull();
		restore();
	} );

	it( 'builds the quick-search toolbar on the backend path', () => {
		stubBackendCreateGrid();
		mockRest( vi.fn().mockResolvedValue( { rows: [], total: 0 } ) );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}],"quickSearch":true}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( 'quickSearch' in opts ).toBe( false );
		expect( el.querySelector( '.ext-aggrid-toolbar input' ) ).not.toBeNull();

		delete global.mw.Rest;
	} );

	it( 'routes the search term to the server and resets paging on the backend path', async () => {
		const api = stubBackendCreateGrid();
		const get = vi.fn().mockResolvedValue( { rows: [], total: 0 } );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}],"quickSearch":{"debounceMs":0}}' );
		mountGrid( el );

		const input = el.querySelector( '.ext-aggrid-toolbar__input' );
		input.value = 'frigate';
		input.dispatchEvent( new window.Event( 'input' ) );

		// Applying a term resets to the first page and purges the infinite cache so
		// the new total and rows reload from offset 0.
		expect( api.paginationGoToFirstPage ).toHaveBeenCalledTimes( 1 );
		expect( api.purgeInfiniteCache ).toHaveBeenCalledTimes( 1 );

		// The next block fetch carries the term as q=.
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		opts.datasource.getRows( makeRowsParams( { startRow: 0, endRow: 50 } ) );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		const url = decodeURIComponent( get.mock.calls[ 0 ][ 0 ] );
		expect( url ).toContain( 'q=frigate' );

		delete global.mw.Rest;
	} );

	it( 'builds no toolbar on the error mount path', () => {
		const restore = stubDialogSupport();
		stubCreateGridWithRootWrapper();
		// No rowData and no fetch handle → error mount.
		const el = makeEl( '{"columnDefs":[{"field":"name"}],"quickSearch":true,"expand":true,"csvExport":true}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( 'quickSearch' in opts ).toBe( false );
		// A button that expands a grid which could not load its rows is a dead control.
		expect( 'expand' in opts ).toBe( false );
		expect( 'csvExport' in opts ).toBe( false );
		expect( el.querySelector( '.ext-aggrid-toolbar' ) ).toBeNull();
		restore();
	} );

	it( 'builds the toolbar on the REST-fetch inline path once rows arrive', async () => {
		stubCreateGridWithRootWrapper();
		const get = vi.fn().mockResolvedValue( { rows: [ { name: 'Aurora' } ] } );
		const RestMock = vi.fn();
		RestMock.prototype.get = get;
		global.mw.Rest = RestMock;

		const el = makeHandleEl( '{"columnDefs":[{"field":"name"}],"quickSearch":true}' );
		mountGrid( el );
		// Toolbar appears only after the fetch resolves and finishMount runs.
		expect( el.querySelector( '.ext-aggrid-toolbar' ) ).toBeNull();

		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( 'quickSearch' in opts ).toBe( false );
		expect( el.querySelector( '.ext-aggrid-toolbar input' ) ).not.toBeNull();

		delete global.mw.Rest;
	} );

	function makeBackendEl( opts ) {
		const el = makeHandleEl( opts );
		el.setAttribute( 'data-mw-aggrid-source', 'smw' );
		return el;
	}

	// Build an IGetRowsParams-shaped object with spy success/fail callbacks. The
	// vendored v32 bundle invokes successCallback(rows, lastRow) / failCallback().
	function makeRowsParams( over ) {
		return Object.assign( {
			startRow: 0,
			endRow: 50,
			sortModel: [],
			filterModel: {},
			successCallback: vi.fn(),
			failCallback: vi.fn()
		}, over );
	}

	function mockRest( get ) {
		const RestMock = vi.fn();
		RestMock.prototype.get = get;
		global.mw.Rest = RestMock;
	}

	it( 'configures the Infinite Row Model with native pagination and a datasource.getRows', () => {
		global.agGrid.createGrid = vi.fn();

		const el = makeBackendEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );

		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowModelType ).toBe( 'infinite' );
		expect( opts.pagination ).toBe( true );
		expect( opts.paginationPageSize ).toBe( 50 );
		expect( opts.cacheBlockSize ).toBe( 50 );
		expect( typeof opts.datasource.getRows ).toBe( 'function' );
		// No rowData on the infinite path.
		expect( opts.rowData ).toBeUndefined();
	} );

	it( 'fetches block 0 by offset/limit, then calls successCallback with the total', async () => {
		global.agGrid.createGrid = vi.fn();

		const get = vi.fn().mockResolvedValue( {
			rows: [ { name: 'Aurora' } ], total: 137
		} );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		// Native pagination bar; the page-size selector is disabled so the user
		// can't desync paginationPageSize from cacheBlockSize (offset block mapping).
		expect( opts.rowModelType ).toBe( 'infinite' );
		expect( opts.pagination ).toBe( true );
		expect( opts.paginationPageSizeSelector ).toBe( false );
		expect( opts.paginationPageSize ).toBe( opts.cacheBlockSize );
		const params = makeRowsParams( { startRow: 0, endRow: 50 } );
		opts.datasource.getRows( params );

		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		const url = get.mock.calls[ 0 ][ 0 ];
		expect( url ).toContain( '/aggrid/v0/grid/7/42/page?' );
		expect( url ).toContain( 'offset=0' );
		expect( url ).toContain( 'size=50' );
		expect( url ).not.toContain( 'cursor=' );
		// No quick-search term active → no q parameter.
		expect( url ).not.toContain( 'q=' );
		// total is passed as the absolute last row so the page bar shows all pages.
		expect( params.successCallback ).toHaveBeenCalledWith( [ { name: 'Aurora' } ], 137 );
		expect( params.failCallback ).not.toHaveBeenCalled();

		delete global.mw.Rest;
	} );

	it( 'lets the author opt into infinite scroll with pagination=false', () => {
		global.agGrid.createGrid = vi.fn();
		mockRest( vi.fn().mockResolvedValue( { rows: [], total: 0 } ) );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}],"pagination":false}' );
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.pagination ).toBe( false );
		expect( opts.rowModelType ).toBe( 'infinite' );

		delete global.mw.Rest;
	} );

	it( 'fails the block when the response has no numeric total', async () => {
		global.agGrid.createGrid = vi.fn();
		mockRest( vi.fn().mockResolvedValue( { rows: [ { n: 1 } ] } ) );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		const params = makeRowsParams( { startRow: 0, endRow: 50 } );
		opts.datasource.getRows( params );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( params.successCallback ).not.toHaveBeenCalled();
		expect( params.failCallback ).toHaveBeenCalled();

		delete global.mw.Rest;
	} );

	it( 'requests the next block by its startRow offset', async () => {
		global.agGrid.createGrid = vi.fn();

		const get = vi.fn()
			.mockResolvedValueOnce( { rows: [ { n: 1 } ], total: 200 } )
			.mockResolvedValueOnce( { rows: [ { n: 2 } ], total: 200 } );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];

		opts.datasource.getRows( makeRowsParams( { startRow: 0, endRow: 50 } ) );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		opts.datasource.getRows( makeRowsParams( { startRow: 50, endRow: 100 } ) );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		const url = get.mock.calls[ 1 ][ 0 ];
		expect( url ).toContain( 'offset=50' );
		expect( url ).toContain( 'size=50' );

		delete global.mw.Rest;
	} );

	it( 'passes the server total as the absolute last row', async () => {
		global.agGrid.createGrid = vi.fn();

		const get = vi.fn().mockResolvedValue( {
			rows: [ { n: 1 }, { n: 2 } ], total: 2
		} );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"n"}]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];

		const first = makeRowsParams( { startRow: 0, endRow: 50 } );
		opts.datasource.getRows( first );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );
		expect( first.successCallback ).toHaveBeenCalledWith( [ { n: 1 }, { n: 2 } ], 2 );

		delete global.mw.Rest;
	} );

	it( 'serializes sortModel and filterModel into the /page request', async () => {
		global.agGrid.createGrid = vi.fn();

		const get = vi.fn().mockResolvedValue( { rows: [], total: 0 } );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"Breed"}]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];

		opts.datasource.getRows( makeRowsParams( {
			startRow: 0,
			endRow: 50,
			sortModel: [ { colId: 'Breed', sort: 'asc' } ],
			filterModel: { Breed: { values: [ 'Collie' ] } }
		} ) );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		const url = decodeURIComponent( get.mock.calls[ 0 ][ 0 ] );
		expect( url ).toContain( 'sort=' );
		expect( url ).toContain( '"colId":"Breed"' );
		expect( url ).toContain( 'filter=' );
		expect( url ).toContain( '"values":["Collie"]' );

		delete global.mw.Rest;
	} );

	it( 'gives aggridSet non-_subject columns a filterParams.valuesSource', async () => {
		global.agGrid.createGrid = vi.fn();

		// /values returns the real { key, label } object shape the SetFilter consumes.
		const get = vi.fn().mockResolvedValue( {
			values: [ { key: 'a', label: 'a' }, { key: 'b', label: 'b' } ],
			partial: false
		} );
		mockRest( get );

		const el = makeBackendEl(
			'{"columnDefs":[' +
			'{"field":"genre","filter":"aggridSet"},' +
			'{"field":"_subject","filter":"aggridSet"}' +
			']}'
		);
		mountGrid( el );

		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		const genre = opts.columnDefs[ 0 ];
		const subject = opts.columnDefs[ 1 ];
		expect( typeof genre.filterParams.valuesSource ).toBe( 'function' );
		expect( subject.filterParams ).toBeUndefined();

		// Calling it GETs /values?column=<field> and resolves { values, partial }.
		get.mockClear();
		const result = await genre.filterParams.valuesSource();
		expect( get ).toHaveBeenCalledWith( '/aggrid/v0/grid/7/42/values?column=genre' );
		expect( result ).toEqual( {
			values: [ { key: 'a', label: 'a' }, { key: 'b', label: 'b' } ],
			partial: false
		} );

		delete global.mw.Rest;
	} );

	it( 'pages a cached backend placeholder that still carries an index by its token alone', async () => {
		global.agGrid.createGrid = vi.fn();
		const get = vi.fn().mockResolvedValue( { rows: [], total: 0 } );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"name"}]}' );
		el.setAttribute( 'data-mw-aggrid-index', '3' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		opts.datasource.getRows( makeRowsParams( { startRow: 0, endRow: 50 } ) );

		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( get.mock.calls[ 0 ][ 0 ] ).toContain( '/aggrid/v0/grid/7/42/page?' );
	} );

	it( 'shows the error overlay for a backend source with an incomplete handle', () => {
		global.agGrid.createGrid = vi.fn();

		const el = makeEl( '{"columnDefs":[{"field":"name"}]}' );
		el.setAttribute( 'data-mw-aggrid-source', 'smw' );

		expect( () => mountGrid( el ) ).not.toThrow();
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowData ).toEqual( [] );
		expect( opts.overlayNoRowsTemplate ).toContain( 'aggrid-error-load' );
	} );

	it( 'fails the block when a backend page fetch rejects', async () => {
		global.agGrid.createGrid = vi.fn();

		const get = vi.fn().mockRejectedValue( new Error( 'network' ) );
		mockRest( get );

		const el = makeBackendEl( '{"columnDefs":[{"field":"name"}]}' );
		mountGrid( el );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];

		const params = makeRowsParams( { startRow: 0, endRow: 50 } );
		opts.datasource.getRows( params );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( params.failCallback ).toHaveBeenCalledTimes( 1 );
		expect( params.successCallback ).not.toHaveBeenCalled();

		delete global.mw.Rest;
	} );

	describe( 'when the HTML is older than the grid data', () => {
		const notFound = { then: ( onDone, onFail ) => onFail( 'http', { xhr: { status: 404 } } ) };
		const configGet = global.mw.config.get;
		let get;

		// The helpers give every grid the same token.
		function addGrid( makeElement, token ) {
			const el = makeElement( '{"columnDefs":[{"field":"name"}]}' );
			el.setAttribute( 'data-mw-aggrid-token', token );
			document.body.appendChild( el );
			return el;
		}

		async function mountAndGetOptions( el ) {
			mountGrid( el );
			await new Promise( ( r ) => {
				setTimeout( r, 0 );
			} );
			return global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		}

		beforeEach( () => {
			global.mw.config.get = ( key ) => ( key === 'wgRevisionId' ? 12 : null );
			get = vi.fn().mockReturnValueOnce( notFound ).mockResolvedValue( { rows: [ { name: 'Now' } ] } );
			mockRest( get );
		} );

		afterEach( () => {
			global.mw.config.get = configGet;
			delete global.mw.Rest;
			document.body.textContent = '';
		} );

		it( 'asks again with the revision for the only inline grid', async () => {
			const el = addGrid( makeHandleEl, 'old' );
			addGrid( makeBackendEl, 'spec' );
			const opts = await mountAndGetOptions( el );

			expect( get.mock.calls ).toEqual( [
				[ '/aggrid/v0/grid/7/old/rows' ],
				[ '/aggrid/v0/grid/7/old/rows?revid=12' ]
			] );
			expect( opts.rowData ).toEqual( [ { name: 'Now' } ] );
		} );

		it( 'shows the error when the HTML has another inline grid', async () => {
			const el = addGrid( makeHandleEl, 'old' );
			addGrid( makeHandleEl, 'other' );
			const opts = await mountAndGetOptions( el );

			expect( get ).toHaveBeenCalledTimes( 1 );
			expect( opts.overlayNoRowsTemplate ).toContain( 'aggrid-error-load' );
		} );
	} );

	it( 'mounts an error overlay when the row fetch fails', async () => {
		const get = vi.fn().mockRejectedValue( new Error( 'network' ) );
		const RestMock = vi.fn();
		RestMock.prototype.get = get;
		global.mw.Rest = RestMock;

		const el = makeHandleEl( '{"columnDefs":[{"field":"name"}]}' );
		const skeleton = document.createElement( 'div' );
		skeleton.className = 'ext-aggrid__skeleton';
		el.appendChild( skeleton );
		el.setAttribute( 'aria-busy', 'true' );

		mountGrid( el );
		await new Promise( ( r ) => {
			setTimeout( r, 0 );
		} );

		expect( el.querySelector( '.ext-aggrid__skeleton' ) ).toBeNull();
		expect( el.hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( global.agGrid.createGrid ).toHaveBeenCalledTimes( 1 );
		const opts = global.agGrid.createGrid.mock.calls[ 0 ][ 1 ];
		expect( opts.rowData ).toEqual( [] );
		expect( opts.overlayNoRowsTemplate ).toContain( 'aggrid-error-load' );

		delete global.mw.Rest;
	} );
} );

describe( 'applyFormatters', () => {
	it( 'installs a valueFormatter and consumes the format key', () => {
		const colDef = { field: 'len', format: { style: 'number', locale: 'en-US', suffix: ' m' } };
		applyFormatters( [ colDef ] );
		expect( typeof colDef.valueFormatter ).toBe( 'function' );
		expect( colDef.valueFormatter( { value: 1000 } ) ).toBe( '1,000 m' );
		// `format` is our config, not an AG Grid colDef property — it must be removed so
		// AG Grid does not warn about an unknown colDef property.
		expect( 'format' in colDef ).toBe( false );
	} );

	it( 'does not clobber an explicit valueFormatter but still consumes format', () => {
		const vf = () => 'x';
		const colDef = { field: 'a', format: { style: 'number' }, valueFormatter: vf };
		applyFormatters( [ colDef ] );
		expect( colDef.valueFormatter ).toBe( vf );
		expect( 'format' in colDef ).toBe( false );
	} );

	it( 'exports a formatted column\'s raw value, not its formatted text', () => {
		const formatted = { field: 'kg', format: { style: 'number', suffix: ' kg' } };
		const plain = { field: 'name' };
		applyFormatters( [ formatted, plain ] );
		expect( formatted.useValueFormatterForExport ).toBe( false );
		expect( 'useValueFormatterForExport' in plain ).toBe( false );
	} );

	it( 'recurses into column-group children', () => {
		const child = { field: 'c', format: { style: 'number' } };
		applyFormatters( [ { headerName: 'Group', children: [ child ] } ] );
		expect( typeof child.valueFormatter ).toBe( 'function' );
	} );
} );
