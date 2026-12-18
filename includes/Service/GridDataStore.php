<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use MediaWiki\Extension\AGGrid\DataSource\DataSource;

/**
 * Contract for reading and writing grid rows persisted for a page.
 *
 * Grids are addressed by content key (the sha1 of their rows, which is also the
 * placeholder's token), so a page's grids form a set: identical grids share one
 * entry, and a lookup never depends on the grid's position on the page.
 */
interface GridDataStore extends DataSource {

	/**
	 * Replace all stored grids for a page. Implementations may no-op when the
	 * incoming set of content keys is unchanged.
	 *
	 * @param int $pageId
	 * @param array $grids Grids as [ 'rows' => array, 'hash' => string(sha1 hex) ], keyed
	 *   by content key (as GridRenderer::extractInlineGrids() returns them). Duplicate
	 *   hashes are stored once.
	 */
	public function replaceForPage( int $pageId, array $grids ): void;

	/**
	 * Delete all stored grids for a page.
	 *
	 * @param int $pageId
	 */
	public function deleteForPage( int $pageId ): void;
}
