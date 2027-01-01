<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IMaintainableDatabase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Hooks\LinksUpdateHandler
 * @group Database
 */
class PageDeletionTest extends MediaWikiIntegrationTestCase {

	/**
	 * @inheritDoc
	 */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		$dir = dirname( __DIR__, 3 ) . '/sql/' . $db->getType();
		return [
			'create' => [ 'aggrid_data', 'aggrid_source' ],
			'scripts' => [ "$dir/tables-generated.sql", "$dir/patch-aggrid_source.sql" ],
		];
	}

	public function testDeletingAPageDropsOnlyItsGridData(): void {
		$services = $this->getServiceContainer();
		$store = $services->get( 'AGGrid.InlineDataStore' );
		$sourceStore = $services->get( 'AGGrid.SourceSpecStore' );
		$rows = [ [ 'name' => 'Aurora' ] ];
		$rowsKey = GridRenderer::contentKey( $rows );
		$spec = [ 'query' => '[[Category:Foo]]' ];
		$specKey = GridRenderer::contentKey( $spec );

		$deleted = $this->getExistingTestPage( 'AGGridDeleted' );
		$deletedId = $deleted->getId();
		$keptId = $this->getExistingTestPage( 'AGGridKept' )->getId();
		$this->runDeferredUpdates();
		foreach ( [ $deletedId, $keptId ] as $pageId ) {
			$store->replaceForPage( $pageId, [ $rowsKey => [ 'rows' => $rows, 'hash' => $rowsKey ] ] );
			$sourceStore->replaceForPage(
				$pageId, [ $specKey => [ 'source' => 'smw', 'spec' => $spec, 'hash' => $specKey ] ]
			);
		}

		$this->deletePage( $deleted );
		$this->runDeferredUpdates();

		$this->assertNull( $store->getRows( $deletedId, $rowsKey ) );
		$this->assertNull( $sourceStore->getSource( $deletedId, $specKey ) );
		$this->assertSame( $rows, $store->getRows( $keptId, $rowsKey ) );
		$this->assertNotNull( $sourceStore->getSource( $keptId, $specKey ) );
	}
}
