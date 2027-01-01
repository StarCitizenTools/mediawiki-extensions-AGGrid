<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Reads and writes inline grid rows in the aggrid_data table.
 */
final class InlineDataStore implements GridDataStore {

	public function __construct(
		private readonly IConnectionProvider $dbProvider
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function replaceForPage( int $pageId, array $grids ): void {
		$dbw = $this->dbProvider->getPrimaryDatabase();

		$byHash = [];
		foreach ( $grids as $grid ) {
			$byHash[(string)$grid['hash']] ??= $grid;
		}

		$existing = $dbw->newSelectQueryBuilder()
			->select( 'agd_hash' )
			->from( 'aggrid_data' )
			->where( [ 'agd_page_id' => $pageId ] )
			->caller( __METHOD__ )->fetchFieldValues();
		if ( !ContentKeySet::differs( $existing, array_keys( $byHash ) ) ) {
			return;
		}

		// With nothing stored, a DELETE would only lock the gap where the page's rows go,
		// and pages saved for the first time at the same moment would deadlock on it.
		if ( $existing ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'aggrid_data' )
				->where( [ 'agd_page_id' => $pageId ] )
				->caller( __METHOD__ )->execute();
		}

		if ( !$byHash ) {
			return;
		}

		$rows = [];
		// agd_grid_index is an ordinal among the page's distinct grids, kept unique for
		// the primary key; lookups go by agd_hash.
		$ordinal = 0;
		foreach ( $byHash as $hash => $grid ) {
			$rowsJson = json_encode( $grid['rows'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( $rowsJson === false ) {
				throw new RuntimeException( 'AGGrid: failed to JSON-encode rows for page ' . $pageId );
			}
			$rows[] = [
				'agd_page_id' => $pageId,
				'agd_grid_index' => $ordinal++,
				'agd_rows' => $rowsJson,
				'agd_row_count' => count( $grid['rows'] ),
				'agd_hash' => (string)$hash,
			];
		}
		// Another request may have stored the same parse since the read above. If it stored a
		// different one, the page's next store miss rebuilds the rows.
		$dbw->newInsertQueryBuilder()
			->insertInto( 'aggrid_data' )
			->ignore()
			->rows( $rows )
			->caller( __METHOD__ )->execute();
	}

	/**
	 * @inheritDoc
	 */
	public function deleteForPage( int $pageId ): void {
		$this->dbProvider->getPrimaryDatabase()
			->newDeleteQueryBuilder()
			->deleteFrom( 'aggrid_data' )
			->where( [ 'agd_page_id' => $pageId ] )
			->caller( __METHOD__ )->execute();
	}

	/**
	 * @inheritDoc
	 *
	 * Matches on agd_hash, so it also finds rows stored by AGGrid 0.8.0 and earlier,
	 * which kept one row per grid position (identical grids repeated) under the same
	 * hash.
	 */
	public function getRows( int $pageId, string $key ): ?array {
		$blob = $this->dbProvider->getReplicaDatabase()
			->newSelectQueryBuilder()
			->select( 'agd_rows' )
			->from( 'aggrid_data' )
			->where( [ 'agd_page_id' => $pageId, 'agd_hash' => $key ] )
			->limit( 1 )
			->caller( __METHOD__ )->fetchField();

		if ( $blob === false ) {
			return null;
		}
		return json_decode( $blob, true );
	}
}
