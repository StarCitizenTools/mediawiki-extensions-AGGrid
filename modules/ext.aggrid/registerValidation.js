/* global agGrid */

/**
 * Register AG Grid's ValidationModule. A `debugScripts` file of ext.aggrid.lib, so it
 * runs right after the bundle, and only in ResourceLoader debug mode.
 *
 * The Community bundle ships the whole validation catalogue but registers none of
 * it, so every gridOptions/colDef conflict is swallowed — including ones the grid
 * then acts on, e.g. #318 (`colDef.flex` conflicts with `gridOptions.autoSizeStrategy`,
 * where the strategy silently nulls the author's flex). Registering it here keeps the
 * warnings out of readers' consoles while making them reachable with `?debug=true`.
 */
try {
	agGrid.ModuleRegistry.registerModules( [ agGrid.ValidationModule ] );
} catch ( e ) {
	// A throw here would fail the whole module and strand every grid on the page at
	// "loading". The bundle is bumped by a bot whose pull requests do not run CI, so a
	// renamed export must degrade to "no warnings", never to "no grids".
	mw.log.warn( '[ext.aggrid] could not register AG Grid validation', e );
}
