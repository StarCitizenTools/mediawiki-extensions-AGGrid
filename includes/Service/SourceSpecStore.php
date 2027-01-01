<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Reads and writes backend query specs in the aggrid_source table.
 */
class SourceSpecStore {

	public function __construct(
		private readonly IConnectionProvider $dbProvider
	) {
	}

	/**
	 * Replace all stored specs for a page; a no-op when the set of content keys is
	 * unchanged.
	 *
	 * @param int $pageId
	 * @param array $grids Grids as [ 'source' => string, 'spec' => array, 'hash' => string ],
	 *   keyed by content key (as GridRenderer::extractSourceGrids() returns them).
	 *   Duplicate hashes are stored once.
	 */
	public function replaceForPage( int $pageId, array $grids ): void {
		$dbw = $this->dbProvider->getPrimaryDatabase();

		$byHash = [];
		foreach ( $grids as $grid ) {
			$byHash[(string)$grid['hash']] ??= $grid;
		}

		$existing = $dbw->newSelectQueryBuilder()
			->select( 'ags_hash' )
			->from( 'aggrid_source' )
			->where( [ 'ags_page_id' => $pageId ] )
			->caller( __METHOD__ )->fetchFieldValues();
		if ( !ContentKeySet::differs( $existing, array_keys( $byHash ) ) ) {
			return;
		}

		// With nothing stored, a DELETE would only lock the gap where the page's rows go,
		// and pages saved for the first time at the same moment would deadlock on it.
		if ( $existing ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'aggrid_source' )
				->where( [ 'ags_page_id' => $pageId ] )
				->caller( __METHOD__ )->execute();
		}

		if ( !$byHash ) {
			return;
		}

		$rows = [];
		// ags_grid_index is an ordinal among the page's distinct grids, kept unique for
		// the primary key; lookups go by ags_hash.
		$ordinal = 0;
		foreach ( $byHash as $hash => $grid ) {
			$specJson = json_encode( $grid['spec'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( $specJson === false ) {
				throw new RuntimeException( 'AGGrid: failed to JSON-encode spec for page ' . $pageId );
			}
			$rows[] = [
				'ags_page_id' => $pageId,
				'ags_grid_index' => $ordinal++,
				'ags_source' => $grid['source'],
				'ags_spec' => $specJson,
				'ags_hash' => (string)$hash,
			];
		}
		// Another request may have stored the same parse since the read above. If it stored a
		// different one, the page's next store miss rebuilds the rows.
		$dbw->newInsertQueryBuilder()
			->insertInto( 'aggrid_source' )
			->ignore()
			->rows( $rows )
			->caller( __METHOD__ )->execute();
	}

	public function deleteForPage( int $pageId ): void {
		$this->dbProvider->getPrimaryDatabase()
			->newDeleteQueryBuilder()
			->deleteFrom( 'aggrid_source' )
			->where( [ 'ags_page_id' => $pageId ] )
			->caller( __METHOD__ )->execute();
	}

	/**
	 * Read a stored spec by the grid's content key (the handle's token). Matches on
	 * ags_hash, so it also finds specs stored by AGGrid 0.8.0 and earlier.
	 *
	 * @param int $pageId
	 * @param string $key
	 * @return array{source: string, spec: array}|null
	 */
	public function getSource( int $pageId, string $key ): ?array {
		$row = $this->dbProvider->getReplicaDatabase()
			->newSelectQueryBuilder()
			->select( [ 'ags_source', 'ags_spec' ] )
			->from( 'aggrid_source' )
			->where( [ 'ags_page_id' => $pageId, 'ags_hash' => $key ] )
			->limit( 1 )
			->caller( __METHOD__ )->fetchRow();

		if ( $row === false ) {
			return null;
		}
		return [
			'source' => (string)$row->ags_source,
			'spec' => json_decode( $row->ags_spec, true ),
		];
	}
}
