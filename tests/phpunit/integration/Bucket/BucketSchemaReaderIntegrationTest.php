<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration\Bucket;

use MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketSchemaReader;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWikiIntegrationTestCase;

/**
 * Reads `bucket_schemas` through the installed Bucket extension's connection, which under
 * PHPUnit is the cloned test DB. The parsing itself is covered by the unit test of the
 * same class.
 *
 * @covers \MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketSchemaReader
 * @group Database
 */
class BucketSchemaReaderIntegrationTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'Bucket' ) ) {
			$this->markTestSkipped( 'The Bucket extension is required to read its schema table.' );
		}
		$this->overrideConfigValues( [
			'BucketDBuser' => 'aggrid_test',
			'BucketDBpassword' => 'aggrid_test',
		] );
	}

	public function testReadsFieldsOfAStoredSchema(): void {
		$schema = [
			'_page_id' => [ 'type' => 'INTEGER', 'index' => false, 'repeated' => false ],
			'_index' => [ 'type' => 'INTEGER', 'index' => false, 'repeated' => false ],
			'page_name' => [ 'type' => 'PAGE', 'index' => true, 'repeated' => false ],
			'value' => [ 'type' => 'INTEGER', 'index' => true, 'repeated' => false ],
			'tags' => [ 'type' => 'TEXT', 'index' => true, 'repeated' => true ],
		];
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'bucket_schemas' )
			->row( [ 'bucket_name' => 'aggrid_test_item', 'schema_json' => json_encode( $schema ) ] )
			->caller( __METHOD__ )
			->execute();

		$this->assertSame(
			[
				'page_name' => [ 'type' => 'PAGE', 'repeated' => false, 'indexed' => true ],
				'value' => [ 'type' => 'INTEGER', 'repeated' => false, 'indexed' => true ],
				'tags' => [ 'type' => 'TEXT', 'repeated' => true, 'indexed' => true ],
			],
			( new BucketSchemaReader() )->getFields( 'aggrid_test_item' )
		);
	}

	public function testUnknownBucketHasNoFields(): void {
		$this->assertSame( [], ( new BucketSchemaReader() )->getFields( 'aggrid_test_no_such_bucket' ) );
	}
}
