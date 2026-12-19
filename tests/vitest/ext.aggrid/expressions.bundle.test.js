// Against the vendored bundle: AG Grid compiles string expressions with `new Function`, so
// this proves that an expression from wikitext reaches none of its evaluators once mountGrid
// has parsed the config. The control runs the same config through createGrid unstripped, so a
// trigger that stops reaching its evaluator fails here instead of passing vacuously.
const fs = require( 'fs' );
const { mountGrid } = require( '../../../modules/ext.aggrid/mountGrid.js' );

const BUNDLE = '../../../modules/lib/ag-grid-community/ag-grid-community.min.js';

// An expression that records which option ran it, and returns something truthy.
function mark( name ) {
	return `( window.__aggridExpr = window.__aggridExpr || [] ).push( '${ name }' )`;
}

// Every option GridOptionSanitizer strips as an expression, each with its own mark.
const EXPRESSION_OPTIONS = [
	'valueGetter', 'valueFormatter', 'valueParser', 'valueSetter', 'filterValueGetter',
	'headerValueGetter', 'cellClassRules', 'rowClassRules', 'enableCellExpressions'
];

function attackConfig() {
	return {
		domLayout: 'autoHeight',
		enableCellExpressions: true,
		rowClassRules: { poc: mark( 'rowClassRules' ) },
		columnDefs: [
			{
				field: 'a',
				editable: true,
				filter: 'agTextColumnFilter',
				valueGetter: mark( 'valueGetter' ),
				valueFormatter: mark( 'valueFormatter' ),
				valueParser: mark( 'valueParser' ),
				valueSetter: mark( 'valueSetter' ),
				filterValueGetter: mark( 'filterValueGetter' ),
				headerValueGetter: mark( 'headerValueGetter' ),
				cellClassRules: { poc: mark( 'cellClassRules' ) }
			},
			{ field: 'b' }
		],
		rowData: [ { a: 'x', b: `=${ mark( 'enableCellExpressions' ) }` } ]
	};
}

// Drive every path that evaluates one of the options above. Rendering the grid (autoHeight)
// covers headerValueGetter and both class-rule options.
function exercise( api, el ) {
	const node = api.getDisplayedRowAtIndex( 0 );
	api.getCellValue( { rowNode: node, colKey: 'a', useFormatter: true } );
	api.getCellValue( { rowNode: node, colKey: 'b' } );
	api.setFilterModel( { a: { filterType: 'text', type: 'contains', filter: '1' } } );
	api.setFilterModel( null );
	// A UI edit runs valueParser on the typed text, then valueSetter.
	api.startEditingCell( { rowIndex: 0, colKey: 'a' } );
	const input = el.querySelector( '.ag-cell-editor input' );
	input.value = 'y';
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	api.stopEditing();
}

function container() {
	const el = document.createElement( 'div' );
	el.className = 'ext-aggrid';
	document.body.appendChild( el );
	return el;
}

beforeAll( () => {
	global.agGrid = require( BUNDLE );
} );

beforeEach( () => {
	delete window.__aggridExpr;
	document.body.innerHTML = '';
} );

afterAll( () => {
	delete global.agGrid;
	delete window.__aggridExpr;
	document.body.innerHTML = '';
} );

it( 'control: the bundle evaluates every one of these options when it reaches it', () => {
	const el = container();
	exercise( global.agGrid.createGrid( el, attackConfig() ), el );
	expect( [ ...new Set( window.__aggridExpr ) ].sort() )
		.toEqual( [ ...EXPRESSION_OPTIONS ].sort() );
} );

it( 'runs none of them once mountGrid has parsed the config', () => {
	let api = null;
	global.mw.hook = ( name ) => ( {
		fire: ( first ) => {
			if ( name === 'ext.aggrid.gridReady' ) {
				api = first;
			}
		}
	} );
	const el = container();
	el.setAttribute( 'data-mw-aggrid-options', JSON.stringify( attackConfig() ) );
	mountGrid( el );
	delete global.mw.hook;

	exercise( api, el );
	expect( window.__aggridExpr ).toBeUndefined();
	// The "=" cell is plain text again.
	expect( api.getCellValue( { rowNode: api.getDisplayedRowAtIndex( 0 ), colKey: 'b' } ) )
		.toBe( `=${ mark( 'enableCellExpressions' ) }` );
} );

it( 'has no expression call sites beyond those these options reach', () => {
	// Every call of AG Grid's expression evaluator in 37.0.0, one per option above except
	// that cellClassRules and rowClassRules share one, and enableCellExpressions goes through
	// valueGetter's. If an AG Grid bump changes this count, find each `.evaluate(` call in
	// the bundle, add any new option that reaches one to GridOptionSanitizer.php and
	// mountGrid.js (and to this file), then update the count.
	const src = fs.readFileSync( require.resolve( BUNDLE ), 'utf8' );
	expect( src.match( /\.evaluate\(/g ) ).toHaveLength( 7 );
} );
