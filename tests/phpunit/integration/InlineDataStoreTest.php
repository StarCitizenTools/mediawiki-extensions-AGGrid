<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\InlineDataStore;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IMaintainableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\InlineDataStore
 * @covers \MediaWiki\Extension\AGGrid\Service\ContentKeySet
 * @group Database
 */
class InlineDataStoreTest extends MediaWikiIntegrationTestCase {

	/**
	 * @inheritDoc
	 */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		return [
			'create' => [ 'aggrid_data' ],
			'scripts' => [ dirname( __DIR__, 3 ) . '/sql/' . $db->getType() . '/tables-generated.sql' ],
		];
	}

	private function store(): InlineDataStore {
		return $this->getServiceContainer()->getService( 'AGGrid.InlineDataStore' );
	}

	private function grid( array $rows ): array {
		return [ 'rows' => $rows, 'hash' => GridRenderer::contentKey( $rows ) ];
	}

	/** @param array[] $grids */
	private function keyed( array $grids ): array {
		return array_column( $grids, null, 'hash' );
	}

	private function storedRows( int $pageId ): array {
		$res = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'agd_grid_index', 'agd_hash', 'agd_row_count' ] )
			->from( 'aggrid_data' )->where( [ 'agd_page_id' => $pageId ] )
			->orderBy( 'agd_grid_index' )
			->caller( __METHOD__ )->fetchResultSet();
		$out = [];
		foreach ( $res as $row ) {
			$out[] = [ (int)$row->agd_grid_index, (string)$row->agd_hash, (int)$row->agd_row_count ];
		}
		return $out;
	}

	public function testReplaceAndReadByContentKey(): void {
		$store = $this->store();
		$aurora = $this->grid( [ [ 'name' => 'Aurora' ] ] );
		$borealis = $this->grid( [ [ 'name' => 'Borealis' ] ] );
		$store->replaceForPage( 100, $this->keyed( [ $aurora, $borealis ] ) );

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $store->getRows( 100, $aurora['hash'] ) );
		$this->assertSame( [ [ 'name' => 'Borealis' ] ], $store->getRows( 100, $borealis['hash'] ) );
		$this->assertNull( $store->getRows( 100, sha1( 'unknown' ) ), 'unknown key → null' );
		$this->assertNull( $store->getRows( 999, $aurora['hash'] ), 'unknown page → null' );
	}

	public function testLosingTheRaceToStoreAPageIsHarmless(): void {
		$grids = $this->keyed( [
			$this->grid( [ [ 'name' => 'Aurora' ] ] ),
			$this->grid( [ [ 'name' => 'Borealis' ] ] ),
		] );
		$this->store()->replaceForPage( 100, $grids );

		// A request that read the page's rows before the ones above were stored.
		$dbw = $this->createMock( IDatabase::class );
		$dbw->method( 'newSelectQueryBuilder' )->willReturn( new SelectQueryBuilder( $dbw ) );
		$dbw->method( 'selectFieldValues' )->willReturn( [] );
		$dbw->expects( $this->never() )->method( 'newDeleteQueryBuilder' );
		$dbw->expects( $this->once() )->method( 'newInsertQueryBuilder' )
			->willReturn( $this->getDb()->newInsertQueryBuilder() );
		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		( new InlineDataStore( $dbProvider ) )->replaceForPage( 100, $grids );

		$this->assertSame( array_keys( $grids ), array_column( $this->storedRows( 100 ), 1 ) );
	}

	public function testIdenticalGridsAreStoredOnce(): void {
		$aurora = $this->grid( [ [ 'name' => 'Aurora' ] ] );
		$borealis = $this->grid( [ [ 'name' => 'Borealis' ] ] );
		// A list with a repeat (as a caller other than extractInlineGrids might pass).
		$this->store()->replaceForPage( 100, [ $aurora, $borealis, $aurora ] );

		$this->assertSame(
			[ [ 0, $aurora['hash'], 1 ], [ 1, $borealis['hash'], 1 ] ],
			$this->storedRows( 100 ),
			'one row per distinct grid, with ordinal indices'
		);
	}

	public function testUnchangedReplaceIsNoOp(): void {
		$store = $this->store();
		$aurora = $this->grid( [ [ 'name' => 'Aurora' ] ] );
		$borealis = $this->grid( [ [ 'name' => 'Borealis' ] ] );
		$store->replaceForPage( 100, $this->keyed( [ $aurora, $borealis ] ) );
		$before = $this->storedRows( 100 );

		// Same set of keys in another order: no rewrite, so the ordinals stay put.
		$store->replaceForPage( 100, $this->keyed( [ $borealis, $aurora ] ) );
		$this->assertSame( $before, $this->storedRows( 100 ) );
	}

	public function testReplaceWithNewDataAndDelete(): void {
		$store = $this->store();
		$aurora = $this->grid( [ [ 'name' => 'Aurora' ] ] );
		$borealis = $this->grid( [ [ 'name' => 'Borealis' ] ] );
		$store->replaceForPage( 100, $this->keyed( [ $aurora ] ) );
		$store->replaceForPage( 100, $this->keyed( [ $borealis ] ) );
		$this->assertSame( [ [ 'name' => 'Borealis' ] ], $store->getRows( 100, $borealis['hash'] ) );
		$this->assertNull( $store->getRows( 100, $aurora['hash'] ), 'replaced grid is gone' );

		$store->replaceForPage( 100, [] );
		$this->assertSame( [], $this->storedRows( 100 ), 'an empty set clears the page' );

		$store->replaceForPage( 100, $this->keyed( [ $aurora ] ) );
		$store->deleteForPage( 100 );
		$this->assertNull( $store->getRows( 100, $aurora['hash'] ) );
	}

	public function testDistinguishesZeroRowFromMiss(): void {
		$store = $this->store();
		$empty = $this->grid( [] );
		$store->replaceForPage( 100, $this->keyed( [ $empty ] ) );

		$this->assertSame( [], $store->getRows( 100, $empty['hash'] ), 'zero-row grid is not a miss' );
		$this->assertSame( sha1( '[]' ), $empty['hash'] );
	}

	public function testReadsRowsStoredInThePositionalLayout(): void {
		// AGGrid 0.8.0 and earlier stored one row per grid position, repeating identical
		// grids. Those rows stay readable by content key, and an unchanged set of grids
		// leaves them in place.
		$aurora = $this->grid( [ [ 'name' => 'Aurora' ] ] );
		$borealis = $this->grid( [ [ 'name' => 'Borealis' ] ] );
		$rows = [];
		foreach ( [ $aurora, $borealis, $aurora ] as $index => $grid ) {
			$rows[] = [
				'agd_page_id' => 100,
				'agd_grid_index' => $index,
				'agd_rows' => json_encode( $grid['rows'] ),
				'agd_row_count' => 1,
				'agd_hash' => $grid['hash'],
			];
		}
		$this->getDb()->newInsertQueryBuilder()->insertInto( 'aggrid_data' )->rows( $rows )
			->caller( __METHOD__ )->execute();
		$before = $this->storedRows( 100 );

		$store = $this->store();
		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $store->getRows( 100, $aurora['hash'] ) );
		$this->assertSame( [ [ 'name' => 'Borealis' ] ], $store->getRows( 100, $borealis['hash'] ) );

		$store->replaceForPage( 100, $this->keyed( [ $aurora, $borealis ] ) );
		$this->assertSame( $before, $this->storedRows( 100 ), 'same set of grids: no rewrite' );
	}
}
