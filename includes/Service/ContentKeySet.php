<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

/**
 * Compares a page's stored grid content keys with the keys of a new parse, so the
 * stores can skip a rewrite when nothing changed.
 */
final class ContentKeySet {

	/**
	 * Whether two lists of content keys name different sets of grids. Order and
	 * repeats are ignored: positions are not significant, and rows stored by AGGrid
	 * 0.8.0 and earlier repeat a hash for each identical grid.
	 *
	 * @param string[] $stored
	 * @param string[] $incoming
	 * @return bool
	 */
	public static function differs( array $stored, array $incoming ): bool {
		$stored = array_unique( array_map( 'strval', $stored ) );
		$incoming = array_unique( array_map( 'strval', $incoming ) );
		sort( $stored );
		sort( $incoming );
		return $stored !== $incoming;
	}
}
