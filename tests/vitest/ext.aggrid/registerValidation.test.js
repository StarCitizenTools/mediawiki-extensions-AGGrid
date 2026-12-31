describe( 'registerValidation', () => {
	let registerModules;

	// The file runs on load and exports nothing, so each test evaluates it afresh.
	function run() {
		vi.resetModules();
		// Concat, not a template literal, so Vite can statically analyse this import.
		// eslint-disable-next-line prefer-template
		return import( '../../../modules/ext.aggrid/registerValidation.js?t=' + Date.now() );
	}

	beforeEach( () => {
		registerModules = vi.fn();
		global.agGrid = {
			ValidationModule: { name: 'validation' },
			ModuleRegistry: { registerModules }
		};
		global.mw = { log: { warn: vi.fn() } };
	} );

	afterEach( () => {
		delete global.agGrid;
		delete global.mw;
	} );

	it( 'registers the ValidationModule', async () => {
		await run();
		expect( registerModules ).toHaveBeenCalledWith( [ global.agGrid.ValidationModule ] );
		expect( global.mw.log.warn ).not.toHaveBeenCalled();
	} );

	it( 'warns instead of throwing when registration fails', async () => {
		registerModules.mockImplementation( () => {
			throw new Error( 'ModuleRegistry is not a function' );
		} );
		await run();
		expect( global.mw.log.warn ).toHaveBeenCalled();
	} );
} );
