<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Rest\GridRowsHandler;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\InlineDataStore;
use MediaWiki\Extension\AGGrid\Service\ParseBusyException;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IMaintainableDatabase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Rest\GridRowsHandler
 * @group Database
 */
class GridRowsHandlerTest extends MediaWikiIntegrationTestCase {
	use HandlerTestTrait;
	use MockAuthorityTrait;

	protected function setUp(): void {
		parent::setUp();
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Bucket' ) ) {
			// When Bucket is also installed (a combined dev environment), saving the fixture
			// page otherwise fires Bucket's writePuts against bucket_pages through its
			// restricted DB user, which cannot reach the cloned, prefixed test tables. The
			// inline /rows path under test doesn't depend on that post-save flush.
			$this->clearHook( 'LinksUpdateComplete' );
		}
	}

	/**
	 * @inheritDoc
	 */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		// Editing a page fires LinksUpdateComplete, which flushes both the inline
		// (aggrid_data) and backend (aggrid_source) stores, so both tables must exist.
		$dir = dirname( __DIR__, 3 ) . '/sql/' . $db->getType();
		return [
			'create' => [ 'aggrid_data', 'aggrid_source' ],
			'scripts' => [ "$dir/tables-generated.sql", "$dir/patch-aggrid_source.sql" ],
		];
	}

	private static function grid( string $name ): array {
		$rows = [ [ 'name' => $name ] ];
		return [ 'rows' => $rows, 'hash' => GridRenderer::contentKey( $rows ) ];
	}

	/**
	 * @param array|null $populated Value returned by GridDataPopulator::populateFromParse
	 *   (the store-miss fallback); null means the page has no obtainable parse.
	 * @param bool $expectPopulate Whether the fallback may run at all.
	 */
	private function newHandler(
		?array $populated = null,
		bool $expectPopulate = true,
		bool $parserBusy = false
	): GridRowsHandler {
		$services = $this->getServiceContainer();
		$populator = $this->createMock( GridDataPopulator::class );
		if ( $parserBusy ) {
			$populator->method( 'populateFromParse' )->willThrowException( new ParseBusyException() );
		} elseif ( $expectPopulate ) {
			$populator->method( 'populateFromParse' )->willReturn( $populated );
		} else {
			$populator->expects( $this->never() )->method( 'populateFromParse' );
		}
		return new GridRowsHandler(
			$services->getService( 'AGGrid.InlineDataStore' ),
			$services->getPermissionManager(),
			$services->getTitleFactory(),
			$services->getUserFactory(),
			$populator,
			$services->getService( 'AGGrid.CachePolicyResolver' )
		);
	}

	/** Store Aurora and Borealis for a fixture page and return its id. */
	private function seed(): int {
		$pageId = $this->getExistingTestPage( 'AGGridRestFixture' )->getId();
		/** @var InlineDataStore $store */
		$store = $this->getServiceContainer()->getService( 'AGGrid.InlineDataStore' );
		$aurora = self::grid( 'Aurora' );
		$borealis = self::grid( 'Borealis' );
		$store->replaceForPage( $pageId, [ $aurora['hash'] => $aurora, $borealis['hash'] => $borealis ] );
		return $pageId;
	}

	/**
	 * @param int $pageId
	 * @param string $token
	 * @param int|null $index The positional index the legacy route carries, or null for the
	 *   index-free route.
	 * @param int|null $revId The revision the client's HTML shows.
	 */
	private function request( int $pageId, string $token, ?int $index = null, ?int $revId = null ): RequestData {
		$pathParams = [ 'pageid' => $pageId, 'token' => $token ];
		if ( $index !== null ) {
			$pathParams['index'] = $index;
		}
		return new RequestData( [
			'pathParams' => $pathParams,
			'queryParams' => $revId === null ? [] : [ 'revid' => $revId ],
		] );
	}

	private function latestRevId( int $pageId ): int {
		return $this->getServiceContainer()->getTitleFactory()->newFromID( $pageId )->getLatestRevID();
	}

	private function rows( $response ): array {
		$this->assertSame( 200, $response->getStatusCode() );
		return json_decode( (string)$response->getBody(), true )['rows'];
	}

	public function testServesTheGridNamedByTheTokenWithPublicCache(): void {
		$pageId = $this->seed();
		$response = $this->executeHandler(
			$this->newHandler( null, false ),
			$this->request( $pageId, self::grid( 'Borealis' )['hash'] )
		);

		$this->assertSame( [ [ 'name' => 'Borealis' ] ], $this->rows( $response ) );
		$cc = $response->getHeaderLine( 'Cache-Control' );
		$this->assertStringContainsString( 'public', $cc );
		$this->assertStringContainsString( 'max-age=86400', $cc );
		$this->assertStringContainsString( 'stale-while-revalidate=604800', $cc );
		$this->assertStringNotContainsString( 'immutable', $cc );
	}

	public function testLegacyRouteIgnoresTheIndex(): void {
		// Placeholders cached by AGGrid 0.8.0 carry a positional index next to the same
		// content-hash token; the token alone picks the grid, whatever the index says.
		$pageId = $this->seed();
		foreach ( [ 0, 1, 5 ] as $index ) {
			$response = $this->executeHandler(
				$this->newHandler( null, false ),
				$this->request( $pageId, self::grid( 'Borealis' )['hash'], $index )
			);
			$this->assertSame( [ [ 'name' => 'Borealis' ] ], $this->rows( $response ), "index $index" );
		}
	}

	public function testStoreMissServesTheGridFromTheCurrentParse(): void {
		// Not stored yet: a grid added via a transcluded template with no per-page edit
		// (issue #31), or a store that lags the HTML. The populator reads the page's current
		// parse and the handler serves the grid named by the token in this response.
		$pageId = $this->seed();
		$carrack = self::grid( 'Carrack' );
		$handler = $this->newHandler( [
			'inline' => [ $carrack['hash'] => $carrack ],
			'source' => [],
		] );
		$response = $this->executeHandler( $handler, $this->request( $pageId, $carrack['hash'] ) );

		$this->assertSame( [ [ 'name' => 'Carrack' ] ], $this->rows( $response ) );
		$this->assertStringContainsString( 'max-age=86400', $response->getHeaderLine( 'Cache-Control' ) );
	}

	public function testStoreMissServesZeroRowGrid(): void {
		// A real grid authored with zero rows must serve [] (not 404): the populate
		// path keys on token presence, not row-array truthiness.
		$pageId = $this->getExistingTestPage( 'AGGridZeroRowFixture' )->getId();
		$hash = GridRenderer::contentKey( [] );
		$handler = $this->newHandler( [
			'inline' => [ $hash => [ 'rows' => [], 'hash' => $hash ] ],
			'source' => [],
		] );
		$response = $this->executeHandler( $handler, $this->request( $pageId, $hash ) );

		$this->assertSame( [], $this->rows( $response ) );
	}

	public function testOutdatedTokenGetsTheCurrentRowsOfThePagesOnlyGrid(): void {
		// The HTML (e.g. from a CDN) shows the latest revision, but its data has changed since.
		$pageId = $this->seed();
		$carrack = self::grid( 'Carrack' );
		$response = $this->executeHandler(
			$this->newHandler( [ 'inline' => [ $carrack['hash'] => $carrack ], 'source' => [] ] ),
			$this->request( $pageId, self::grid( 'Stale' )['hash'], revId: $this->latestRevId( $pageId ) )
		);

		$this->assertSame( [ [ 'name' => 'Carrack' ] ], $this->rows( $response ) );
		$this->assertSame( 'no-store', $response->getHeaderLine( 'Cache-Control' ) );
	}

	public function testOutdatedTokenIs404WhenThePageHasSeveralGrids(): void {
		$pageId = $this->seed();
		$aurora = self::grid( 'Aurora' );
		$borealis = self::grid( 'Borealis' );
		$handler = $this->newHandler( [
			'inline' => [ $aurora['hash'] => $aurora, $borealis['hash'] => $borealis ],
			'source' => [],
		] );
		$this->expectExceptionCode( 404 );
		$this->executeHandler(
			$handler,
			$this->request( $pageId, self::grid( 'Stale' )['hash'], revId: $this->latestRevId( $pageId ) )
		);
	}

	public function testOutdatedTokenIs404UnlessTheLatestRevisionIsShown(): void {
		// An old revision must not show today's rows as its own.
		$pageId = $this->seed();
		$carrack = self::grid( 'Carrack' );
		$revIds = [ 'an older revision' => $this->latestRevId( $pageId ) - 1, 'not given' => null ];
		foreach ( $revIds as $case => $revId ) {
			$e = $this->executeHandlerAndGetHttpException(
				$this->newHandler( [ 'inline' => [ $carrack['hash'] => $carrack ], 'source' => [] ] ),
				$this->request( $pageId, self::grid( 'Stale' )['hash'], revId: $revId )
			);
			$this->assertSame( 404, $e->getCode(), $case );
		}
	}

	public function testStoreMissWhileTheParserIsBusyIs503(): void {
		$e = $this->executeHandlerAndGetHttpException(
			$this->newHandler( parserBusy: true ),
			$this->request( $this->seed(), self::grid( 'Carrack' )['hash'] )
		);
		$this->assertSame( 503, $e->getCode() );
		$this->assertInstanceOf( LocalizedHttpException::class, $e );
		$this->assertTrue(
			Message::newFromSpecifier( $e->getMessageValue() )->exists(),
			'The error message is defined'
		);
	}

	public function testStoreMissWithNoParseIs404(): void {
		$pageId = $this->getExistingTestPage( 'AGGridNoGridFixture' )->getId();
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $this->newHandler( null ), $this->request( $pageId, sha1( 'x' ) ) );
	}

	public function testMalformedTokenIs404WithoutReparsing(): void {
		$pageId = $this->seed();
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $this->newHandler( null, false ), $this->request( $pageId, 'not-a-hash' ) );
	}

	public function testForbiddenWhenRequesterCannotRead(): void {
		$pageId = $this->seed();
		$this->expectExceptionCode( 403 );
		$this->executeHandler(
			$this->newHandler(),
			$this->request( $pageId, self::grid( 'Aurora' )['hash'] ),
			[],
			[],
			[],
			[],
			$this->mockAnonNullAuthority()
		);
	}

	public function testForbiddenWhenAnExpensivePermissionHookDeniesRead(): void {
		// Core skips this hook in the quick check behind probablyCan().
		$pageId = $this->seed();
		$this->setTemporaryHook(
			'getUserPermissionsErrorsExpensive',
			static function ( $title, $user, $action, &$result ) {
				if ( $action === 'read' ) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
			}
		);
		$this->expectExceptionCode( 403 );
		$this->executeHandler(
			$this->newHandler(),
			$this->request( $pageId, self::grid( 'Aurora' )['hash'] ),
			[],
			[],
			[],
			[],
			$this->getTestUser()->getAuthority()
		);
	}

	public function testUnknownPageIs404(): void {
		$this->expectExceptionCode( 404 );
		$this->executeHandler( $this->newHandler(), $this->request( 999999, self::grid( 'Aurora' )['hash'] ) );
	}

	public function testPrivateCacheWhenAnonCannotRead(): void {
		$pageId = $this->seed();
		$this->setGroupPermissions( '*', 'read', false );

		$response = $this->executeHandler(
			$this->newHandler(),
			$this->request( $pageId, self::grid( 'Aurora' )['hash'] ),
			[],
			[],
			[],
			[],
			$this->mockRegisteredAuthorityWithPermissions( [ 'read' ] )
		);

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $this->rows( $response ) );
		$this->assertStringContainsString( 'private', $response->getHeaderLine( 'Cache-Control' ) );
	}
}
