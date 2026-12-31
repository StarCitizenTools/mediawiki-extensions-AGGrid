const { mountGrid, mountAll } = require( './mountGrid.js' );

const PLACEHOLDER_SELECTOR = '.ext-aggrid';
const INIT_CLASS = 'ext-aggrid--init';
// The vendored AG Grid bundle, which defines the `agGrid` global. Loaded on demand
// rather than listed as a dependency of ext.aggrid: it is about 2 MB, and a page
// whose grids are never scrolled to should not pay for it.
const LIB_MODULE = 'ext.aggrid.lib';
// Start loading slightly before a grid scrolls into view.
const ROOT_MARGIN = '200px';

let loadPromise = null;
let observer = null;

/**
 * Load the AG Grid bundle, once. Memoised so that grids sharing a load also share
 * its failure handling.
 *
 * A failed download is forgotten, so the next grid to near the viewport retries it.
 * ResourceLoader keeps a failed module in its "error" state until the page is
 * reloaded and has no supported way to retry, hence the reset through
 * mw.loader.state(), which core marks as private.
 *
 * @return {Promise}
 */
function loadAgGrid() {
	if ( !loadPromise ) {
		// Promise.resolve() adopts mw.loader's jQuery promise as a native one.
		loadPromise = Promise.resolve( mw.loader.using( LIB_MODULE ) )
			.catch( ( e ) => {
				loadPromise = null;
				mw.loader.state( { [ LIB_MODULE ]: 'registered' } );
				throw e;
			} );
	}
	return loadPromise;
}

/**
 * Return the module-level singleton IntersectionObserver, creating it on first
 * call. Re-using the same observer across lazyMount() calls means old observers
 * are never left holding references to detached nodes (e.g. after a VisualEditor
 * save or live-preview re-render).
 *
 * @return {IntersectionObserver}
 */
function getObserver() {
	if ( !observer ) {
		observer = new IntersectionObserver( ( entries, obs ) => {
			entries.forEach( ( entry ) => {
				if ( entry.isIntersecting ) {
					loadAgGrid()
						.then( () => {
							obs.unobserve( entry.target );
							mountGrid( entry.target );
						} )
						.catch( ( e ) => mw.log.error( `[ext.aggrid] ${ e.message }` ) );
				}
			} );
		}, { rootMargin: ROOT_MARGIN } );
	}
	return observer;
}

/**
 * Lazily mount every AG Grid placeholder within a root: load the bundle and
 * mount each grid as it nears the viewport. Falls back to eager mounting where
 * IntersectionObserver is unavailable.
 *
 * @param {HTMLElement|Document} [root] Scope to search; defaults to document.
 */
function lazyMount( root ) {
	const scope = root || document;

	if ( !window.IntersectionObserver ) {
		loadAgGrid()
			.then( () => mountAll( scope ) )
			.catch( ( e ) => mw.log.error( `[ext.aggrid] ${ e.message }` ) );
		return;
	}

	const obs = getObserver();
	Array.prototype.forEach.call(
		scope.querySelectorAll( PLACEHOLDER_SELECTOR ),
		( el ) => {
			if ( !el.classList.contains( INIT_CLASS ) ) {
				obs.observe( el );
			}
		}
	);
}

module.exports = { loadAgGrid, lazyMount };
