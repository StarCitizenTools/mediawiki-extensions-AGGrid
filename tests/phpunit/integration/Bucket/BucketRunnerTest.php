<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration\Bucket;

use MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketQueryException;
use MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketRunner;
use MediaWiki\Extension\Bucket\Exception\BucketException;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWikiIntegrationTestCase;

/**
 * Runs BucketRunner against the installed Bucket extension, so a Bucket class that AGGrid
 * names but Bucket no longer provides fails here rather than as a 500 from the REST API.
 *
 * A query on a bucket that does not exist goes through Bucket's real query parsing up to
 * the schema lookup, which runs against the cloned test DB (Bucket uses the test
 * connection under PHPUnit), and then throws Bucket's own exception. Successful queries
 * need a bucket table, which Bucket creates with DDL and grants when a schema page is
 * saved; this test does not set one up.
 *
 * @covers \MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketRunner
 * @covers \MediaWiki\Extension\AGGrid\DataSource\Bucket\BucketQueryException
 * @group Database
 */
class BucketRunnerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'Bucket' ) ) {
			$this->markTestSkipped( 'The Bucket extension is required to run BucketRunner against it.' );
		}
		// Bucket checks these before it opens any connection; without them every query fails
		// with a ConfigException instead of reaching Bucket's query code.
		$this->overrideConfigValues( [
			'BucketDBuser' => 'aggrid_test',
			'BucketDBpassword' => 'aggrid_test',
		] );
	}

	private static function queryOnMissingBucket(): array {
		return [
			'bucketName' => 'aggrid_test_no_such_bucket',
			'selects' => [ 'name' ],
			'joins' => [],
			'wheres' => [ 'op' => 'AND', 'operands' => [] ],
		];
	}

	public static function provideMethods(): iterable {
		yield 'select' => [ 'select' ];
		yield 'count' => [ 'count' ];
	}

	/**
	 * @dataProvider provideMethods
	 */
	public function testBucketQueryErrorBecomesBucketQueryException( string $method ): void {
		try {
			( new BucketRunner() )->$method( self::queryOnMissingBucket() );
			$this->fail( 'Expected a BucketQueryException for a bucket that does not exist' );
		} catch ( BucketQueryException $e ) {
			$this->assertInstanceOf( BucketException::class, $e->getPrevious() );
			$this->assertStringContainsString( 'aggrid_test_no_such_bucket', $e->getMessage() );
		}
	}
}
