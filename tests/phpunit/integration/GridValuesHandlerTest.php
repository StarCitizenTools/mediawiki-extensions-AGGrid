<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use InvalidArgumentException;
use MediaWiki\Extension\AGGrid\DataSource\Backend;
use MediaWiki\Extension\AGGrid\DataSource\BackendDataSource;
use MediaWiki\Extension\AGGrid\DataSource\BackendRegistry;
use MediaWiki\Extension\AGGrid\DataSource\CachePolicy;
use MediaWiki\Extension\AGGrid\Rest\GridValuesHandler;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWikiIntegrationTestCase;
use RuntimeException;

/**
 * @covers \MediaWiki\Extension\AGGrid\Rest\GridValuesHandler
 */
class GridValuesHandlerTest extends MediaWikiIntegrationTestCase {
	use HandlerTestTrait;
	use MockAuthorityTrait;

	private const PAGE_ID = 42;
	/** The grid's content key (the spec hash) the requests carry. */
	private const TOKEN = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';
	private const CACHE_MAX_AGE = 120;

	/**
	 * @param array|null $source Source spec returned by the stub SourceSpecStore.
	 * @param BackendDataSource|null $dataSource Backend source returned by registry->get(),
	 *   or null to make registry->get() throw InvalidArgumentException.
	 * @param bool $anonCanRead Value returned by PermissionManager::userCan for the anon user.
	 * @param bool $titleExists When false, TitleFactory::newFromID returns null.
	 * @param array|null $populated Value returned by GridDataPopulator::populateFromParse
	 *   (the store-miss fallback); null means the parse yielded no grid for this page.
	 */
	private function newHandler(
		?array $source,
		?BackendDataSource $dataSource,
		bool $anonCanRead = true,
		bool $titleExists = true,
		?array $populated = null
	): GridValuesHandler {
		$title = $this->createMock( Title::class );
		$title->method( 'getPrefixedText' )->willReturn( 'AGGridPageFixture' );

		$titleFactory = $this->createMock( TitleFactory::class );
		$titleFactory->method( 'newFromID' )->willReturn( $titleExists ? $title : null );

		$specStore = $this->createMock( SourceSpecStore::class );
		// Every lookup goes by the request's content key, never by a positional index.
		$specStore->method( 'getSource' )->with( self::PAGE_ID, self::TOKEN )->willReturn( $source );

		$registry = $this->createMock( BackendRegistry::class );
		if ( $dataSource === null ) {
			$registry->method( 'get' )->willThrowException(
				new InvalidArgumentException( 'No backend registered for type: bogus' )
			);
		} else {
			$backend = $this->createMock( Backend::class );
			$backend->method( 'getDataSource' )->willReturn( $dataSource );
			$registry->method( 'get' )->willReturn( $backend );
		}

		$permissionManager = $this->createMock( PermissionManager::class );
		$permissionManager->method( 'userCan' )->willReturn( $anonCanRead );

		$userFactory = $this->createMock( UserFactory::class );
		$userFactory->method( 'newAnonymous' )->willReturn(
			$this->createMock( User::class )
		);

		$populator = $this->createMock( GridDataPopulator::class );
		$populator->method( 'populateFromParse' )->willReturn( $populated );

		return new GridValuesHandler(
			$registry,
			$specStore,
			$permissionManager,
			$titleFactory,
			$userFactory,
			$populator
		);
	}

	/**
	 * Build a stub BackendDataSource whose getColumnValues returns the standard fixture.
	 */
	private function fakeDataSource( bool $throws = false ): BackendDataSource {
		$ds = $this->createMock( BackendDataSource::class );
		if ( $throws ) {
			$ds->method( 'getColumnValues' )->willThrowException(
				new RuntimeException( 'secret internal detail' )
			);
		} else {
			$ds->method( 'getColumnValues' )->willReturn( [
				'values' => [
					[ 'key' => 'A', 'label' => 'A' ],
					[ 'key' => 'B', 'label' => 'B' ],
				],
				'partial' => true,
			] );
		}
		$ds->method( 'getCachePolicy' )->willReturn( new CachePolicy( self::CACHE_MAX_AGE ) );
		return $ds;
	}

	/**
	 * @param string $column
	 * @param int|null $index The positional index the legacy route carries, or null for the
	 *   index-free route.
	 */
	private function request( string $column = 'myCol', ?int $index = null ): RequestData {
		$pathParams = [ 'pageid' => self::PAGE_ID, 'token' => self::TOKEN ];
		if ( $index !== null ) {
			$pathParams['index'] = $index;
		}
		return new RequestData( [ 'pathParams' => $pathParams, 'queryParams' => [ 'column' => $column ] ] );
	}

	private function smwSpec(): array {
		return [ 'source' => 'smw', 'spec' => [ 'query' => '[[Category:Foo]]' ] ];
	}

	public function testReturnsValuesBodyAndPublicCache(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource() );
		$response = $this->executeHandler( $handler, $this->request() );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			[ [ 'key' => 'A', 'label' => 'A' ], [ 'key' => 'B', 'label' => 'B' ] ],
			$body['values']
		);
		$this->assertTrue( $body['partial'] );
		$this->assertSame(
			'public, max-age=' . self::CACHE_MAX_AGE,
			$response->getHeaderLine( 'Cache-Control' )
		);
	}

	public function testPrivateCacheWhenAnonCannotRead(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource(), false );
		$response = $this->executeHandler( $handler, $this->request() );

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( 'private, max-age=0', $response->getHeaderLine( 'Cache-Control' ) );
	}

	public function testForbiddenWhenRequesterCannotRead(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource() );
		$this->expectExceptionCode( 403 );
		$this->executeHandler(
			$handler,
			$this->request(),
			[],
			[],
			[],
			[],
			$this->mockAnonNullAuthority()
		);
	}

	public function testUnknownPageIs404(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource(), true, false );
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $handler, $this->request() );
	}

	public function testUnknownHandleIs404(): void {
		$handler = $this->newHandler( null, $this->fakeDataSource() );
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $handler, $this->request() );
	}

	public function testStoreMissPopulatesSpecFromParse(): void {
		// aggrid_source has no spec (store miss), but the page's current parse carries
		// it — the same self-heal as /page, via the shared BackendHandlerTrait.
		$handler = $this->newHandler(
			null,
			$this->fakeDataSource(),
			true,
			true,
			[
				'inline' => [],
				'source' => [
					self::TOKEN => [
						'source' => 'smw',
						'spec' => [ 'query' => '[[Category:Foo]]' ],
						'hash' => self::TOKEN,
					],
				],
			]
		);
		$response = $this->executeHandler( $handler, $this->request() );

		$this->assertSame( 200, $response->getStatusCode() );
		$body = json_decode( (string)$response->getBody(), true );
		$this->assertSame(
			[ [ 'key' => 'A', 'label' => 'A' ], [ 'key' => 'B', 'label' => 'B' ] ],
			$body['values']
		);
	}

	public function testUnknownSourceTypeIs404(): void {
		$handler = $this->newHandler(
			[ 'source' => 'bogus', 'spec' => [] ],
			null
		);
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $handler, $this->request() );
	}

	public function testBackendQueryErrorIs400WithoutLeak(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource( true ) );
		try {
			$this->executeHandler( $handler, $this->request() );
			$this->fail( 'Expected a 400 to be thrown' );
		} catch ( LocalizedHttpException $e ) {
			$this->assertSame( 400, $e->getCode() );
			$this->assertTrue(
				Message::newFromSpecifier( $e->getMessageValue() )->exists(),
				'The error message is defined'
			);
			$this->assertStringNotContainsString( 'secret internal detail', $e->getMessage() );
		}
	}

	public function testMissingColumnParamIsValidationError(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource() );
		// Omit the required 'column' query parameter — expect a 400-level validation error.
		$requestWithoutColumn = new RequestData( [
			'pathParams' => [
				'pageid' => self::PAGE_ID,
				'token' => self::TOKEN,
			],
			'queryParams' => [],
		] );
		$this->expectExceptionCode( 400 );
		$this->executeHandler( $handler, $requestWithoutColumn );
	}

	public function testResolvedSpecIsThreadedToGetColumnValues(): void {
		// Regression guard (mirrors GridPageHandler): on a store miss the handler passes the
		// populator-resolved spec to getColumnValues so it serves from it, not the store.
		$spec = [ 'query' => '[[Category:FromParse]]' ];
		$ds = $this->createMock( BackendDataSource::class );
		$ds->method( 'getCachePolicy' )->willReturn( new CachePolicy( self::CACHE_MAX_AGE ) );
		$ds->expects( $this->once() )
			->method( 'getColumnValues' )
			->with( self::PAGE_ID, self::TOKEN, 'myCol', $spec )
			->willReturn( [ 'values' => [], 'partial' => false ] );

		$handler = $this->newHandler(
			null,
			$ds,
			true,
			true,
			[
				'inline' => [],
				'source' => [ self::TOKEN => [ 'source' => 'smw', 'spec' => $spec, 'hash' => self::TOKEN ] ],
			]
		);
		$response = $this->executeHandler( $handler, $this->request() );
		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testLegacyRouteIgnoresTheIndex(): void {
		$handler = $this->newHandler( $this->smwSpec(), $this->fakeDataSource() );
		$response = $this->executeHandler( $handler, $this->request( 'myCol', 3 ) );
		$this->assertSame( 200, $response->getStatusCode() );
	}

	public function testColumnIsPassedToDataSource(): void {
		$ds = $this->createMock( BackendDataSource::class );
		$ds->method( 'getCachePolicy' )->willReturn( new CachePolicy( self::CACHE_MAX_AGE ) );
		$ds->expects( $this->once() )
			->method( 'getColumnValues' )
			->with( self::PAGE_ID, self::TOKEN, 'mySpecificCol' )
			->willReturn( [ 'values' => [], 'partial' => false ] );

		$handler = $this->newHandler( $this->smwSpec(), $ds );
		$response = $this->executeHandler( $handler, $this->request( 'mySpecificCol' ) );
		$this->assertSame( 200, $response->getStatusCode() );
	}
}
