<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\DataSource;

/**
 * A source of grid rows for a stored or queryable grid handle. The inline source
 * is the only implementation today; backend sources (Bucket/Cargo/SMW) will
 * implement the same contract.
 */
interface DataSource {

	/**
	 * @param int $pageId
	 * @param string $key The grid's content key (the handle's token).
	 * @return array|null Decoded rows, or null if the handle is unknown (a real
	 *   zero-row grid returns []).
	 */
	public function getRows( int $pageId, string $key ): ?array;
}
