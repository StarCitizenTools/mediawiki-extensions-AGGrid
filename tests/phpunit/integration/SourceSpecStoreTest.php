<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IMaintainableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\SourceSpecStore
 * @group Database
 */
class SourceSpecStoreTest extends MediaWikiIntegrationTestCase {

	/**
	 * @inheritDoc
	 */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		return [
			'create' => [ 'aggrid_source' ],
			'scripts' => [ dirname( __DIR__, 3 ) . '/sql/' . $db->getType() . '/patch-aggrid_source.sql' ],
		];
	}

	private function store(): SourceSpecStore {
		return $this->getServiceContainer()->getService( 'AGGrid.SourceSpecStore' );
	}

	private function grid( string $source, array $spec ): array {
		return [ 'source' => $source, 'spec' => $spec, 'hash' => GridRenderer::contentKey( $spec ) ];
	}

	/** @param array[] $grids */
	private function keyed( array $grids ): array {
		return array_column( $grids, null, 'hash' );
	}

	private function storedIndices( int $pageId ): array {
		return array_map( 'intval', $this->getDb()->newSelectQueryBuilder()
			->select( 'ags_grid_index' )
			->from( 'aggrid_source' )->where( [ 'ags_page_id' => $pageId ] )
			->orderBy( 'ags_grid_index' )
			->caller( __METHOD__ )->fetchFieldValues() );
	}

	public function testReplaceAndReadByContentKey(): void {
		$store = $this->store();
		$foo = $this->grid( 'smw', [ 'query' => '[[Category:Foo]]', 'printouts' => [ 'Name' ] ] );
		$bar = $this->grid( 'bucket', [ 'bucket' => 'bar' ] );
		$store->replaceForPage( 100, $this->keyed( [ $foo, $bar ] ) );

		$this->assertSame( [ 'source' => 'smw', 'spec' => $foo['spec'] ], $store->getSource( 100, $foo['hash'] ) );
		$this->assertSame( [ 'source' => 'bucket', 'spec' => $bar['spec'] ], $store->getSource( 100, $bar['hash'] ) );
		$this->assertNull( $store->getSource( 100, sha1( 'unknown' ) ), 'unknown key → null' );
		$this->assertNull( $store->getSource( 999, $foo['hash'] ), 'unknown page → null' );
	}

	public function testLosingTheRaceToStoreAPageIsHarmless(): void {
		$grids = $this->keyed( [
			$this->grid( 'smw', [ 'query' => '[[Category:Foo]]' ] ),
			$this->grid( 'bucket', [ 'bucket' => 'bar' ] ),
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
		( new SourceSpecStore( $dbProvider ) )->replaceForPage( 100, $grids );

		$this->assertSame( [ 0, 1 ], $this->storedIndices( 100 ) );
	}

	public function testIdenticalSpecsAreStoredOnce(): void {
		$foo = $this->grid( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$this->store()->replaceForPage( 100, [ $foo, $foo ] );

		$this->assertSame( [ 0 ], $this->storedIndices( 100 ) );
	}

	public function testUnchangedReplaceIsNoOp(): void {
		$store = $this->store();
		$spec = [ 'query' => '[[Category:Foo]]' ];
		$store->replaceForPage( 100, $this->keyed( [ $this->grid( 'smw', $spec ) ] ) );

		// Call again with same hash but different spec content — if hash-skip works,
		// the original spec should still be returned (no rewrite occurred).
		$hash = GridRenderer::contentKey( $spec );
		$store->replaceForPage( 100, [ $hash => [
			'source' => 'smw',
			'spec' => [ 'query' => '[[Category:Bar]]' ],
			'hash' => $hash,
		] ] );

		$result = $store->getSource( 100, $hash );
		$this->assertIsArray( $result );
		$this->assertSame( $spec, $result['spec'], 'Original spec preserved — write was skipped' );
	}

	public function testDeleteForPage(): void {
		$store = $this->store();
		$foo = $this->grid( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$store->replaceForPage( 100, $this->keyed( [ $foo ] ) );
		$store->deleteForPage( 100 );

		$this->assertNull( $store->getSource( 100, $foo['hash'] ) );
	}

	public function testReplaceWithNewData(): void {
		$store = $this->store();
		$old = $this->grid( 'smw', [ 'query' => '[[Category:Old]]' ] );
		$new = $this->grid( 'smw', [ 'query' => '[[Category:New]]' ] );
		$store->replaceForPage( 100, $this->keyed( [ $old ] ) );
		$store->replaceForPage( 100, $this->keyed( [ $new ] ) );

		$this->assertSame( $new['spec'], $store->getSource( 100, $new['hash'] )['spec'] );
		$this->assertNull( $store->getSource( 100, $old['hash'] ) );
	}

	public function testReplaceEmptyGridsDeletesRows(): void {
		$store = $this->store();
		$foo = $this->grid( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$store->replaceForPage( 100, $this->keyed( [ $foo ] ) );
		$store->replaceForPage( 100, [] );

		$this->assertNull( $store->getSource( 100, $foo['hash'] ) );
	}

	public function testReadsSpecsStoredInThePositionalLayout(): void {
		// AGGrid 0.8.0 and earlier keyed rows by grid position; ags_hash held the same key.
		$foo = $this->grid( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$this->getDb()->newInsertQueryBuilder()->insertInto( 'aggrid_source' )->rows( [
			[
				'ags_page_id' => 100,
				'ags_grid_index' => 3,
				'ags_source' => 'smw',
				'ags_spec' => json_encode( $foo['spec'] ),
				'ags_hash' => $foo['hash'],
			],
		] )->caller( __METHOD__ )->execute();

		$this->assertSame(
			[ 'source' => 'smw', 'spec' => $foo['spec'] ],
			$this->store()->getSource( 100, $foo['hash'] )
		);
	}
}
