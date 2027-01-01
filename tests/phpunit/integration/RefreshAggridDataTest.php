<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Maintenance\RefreshAggridData;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Parser\Parser;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IMaintainableDatabase;

require_once __DIR__ . '/../../../maintenance/refreshAggridData.php';

/**
 * Runs the script against real parses, so it also covers GridDataPopulator's use of
 * ParserOutputAccess, which GridDataPopulatorTest mocks. The grids come from a tag hook
 * rather than #invoke, so the test needs no Lua runtime.
 *
 * @covers \MediaWiki\Extension\AGGrid\Maintenance\RefreshAggridData
 * @covers \MediaWiki\Extension\AGGrid\Service\GridDataPopulator
 * @group Database
 */
class RefreshAggridDataTest extends MaintenanceBaseTestCase {

	/**
	 * @inheritDoc
	 */
	protected function getMaintenanceClass() {
		return RefreshAggridData::class;
	}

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

	/**
	 * @dataProvider provideOptions
	 */
	public function testFillsTheStoreForEveryPageWithAGrid( array $options ): void {
		// Saving a page would fill the store too; leave that to the script.
		$this->clearHook( 'LinksUpdateComplete' );
		// <aggridrefreshgrid name="X"/>: an inline grid with one row { name: X }.
		$renderer = $this->getServiceContainer()->getService( 'AGGrid.GridRenderer' );
		$grid = static function ( $input, array $args, Parser $parser ) use ( $renderer ) {
			$parser->addTrackingCategory( 'aggrid-tracking-category' );
			$title = Title::newFromPageReference( $parser->getPage() );
			return $renderer->render(
				[ 'columnDefs' => [ [ 'field' => 'name' ] ], 'rowData' => [ [ 'name' => $args['name'] ] ] ],
				$parser->getOutput(),
				$title->getArticleID(),
				// As in LuaLibrary: SMW parses the page mid-save, before the parser has a revision id.
				$parser->getRevisionId() ?: $title->getLatestRevID(),
				false
			);
		};
		$this->setTemporaryHook( 'ParserFirstCallInit', static function ( Parser $parser ) use ( $grid ) {
			$parser->setHook( 'aggridrefreshgrid', $grid );
		} );
		$pageIds = [];
		foreach ( [ 'Aurora', 'Mustang' ] as $name ) {
			$this->editPage( "AGGridRefresh$name", "<aggridrefreshgrid name=\"$name\"/>" );
			$pageIds[$name] = $this->getExistingTestPage( "AGGridRefresh$name" )->getId();
		}
		$store = $this->getServiceContainer()->getService( 'AGGrid.InlineDataStore' );
		$storedRows = static fn ( string $name ) => $store->getRows(
			$pageIds[$name], GridRenderer::contentKey( [ [ 'name' => $name ] ] )
		);
		$this->assertNull( $storedRows( 'Aurora' ), 'the store starts empty' );

		$this->maintenance->loadWithArgv( $options );
		$this->maintenance->execute();

		$this->expectOutputRegex( '/Scanned 2 page\(s\), refreshed 2: 2 inline grid\(s\)/' );
		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $storedRows( 'Aurora' ) );
		$this->assertSame( [ [ 'name' => 'Mustang' ] ], $storedRows( 'Mustang' ) );
	}

	public static function provideOptions(): iterable {
		yield 'from the parser cache' => [ [] ];
		yield 'from a fresh parse' => [ [ '--force-reparse' ] ];
	}
}
