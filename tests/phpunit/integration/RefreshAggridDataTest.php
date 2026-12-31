<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Maintenance\RefreshAggridData;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use Wikimedia\Rdbms\IMaintainableDatabase;

require_once __DIR__ . '/../../../maintenance/refreshAggridData.php';

/**
 * Runs the script against real parses, so it also covers GridDataPopulator's use of
 * ParserOutputAccess, which GridDataPopulatorTest mocks.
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
		$this->editPage( 'Module:AGGridRefresh', <<<'LUA'
			return { main = function ( frame )
				return mw.ext.aggrid.render{
					columnDefs = { { field = 'name' } },
					rowData = { { name = frame.args[1] } },
				}
			end }
			LUA
		);
		$pageIds = [];
		foreach ( [ 'Aurora', 'Mustang' ] as $name ) {
			$this->editPage( "AGGridRefresh$name", "{{#invoke:AGGridRefresh|main|$name}}" );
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
