<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\InlineDataStore;
use MediaWiki\Extension\AGGrid\Service\ParseBusyException;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Page\WikiPage;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\PoolCounter\PoolCounter;
use MediaWiki\PoolCounter\PoolCounterFactory;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Status\Status;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IMaintainableDatabase;
use Wikimedia\Rdbms\ReadOnlyMode;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\GridDataPopulator
 * @group Database
 */
class GridDataPopulatorTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Bucket' ) ) {
			// Saving the fixture page otherwise fires Bucket's writePuts against
			// bucket_pages through its restricted DB user, which cannot reach the cloned
			// test tables. The populator under test writes the stores directly.
			$this->clearHook( 'LinksUpdateComplete' );
		}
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

	private function inlineStore(): InlineDataStore {
		return $this->getServiceContainer()->getService( 'AGGrid.InlineDataStore' );
	}

	private function sourceStore(): SourceSpecStore {
		return $this->getServiceContainer()->getService( 'AGGrid.SourceSpecStore' );
	}

	private static function aurora(): array {
		$rows = [ [ 'name' => 'Aurora' ] ];
		return [ 'rows' => $rows, 'hash' => GridRenderer::contentKey( $rows ) ];
	}

	/** The rows the inline store holds for the Aurora grid on a page, or null. */
	private function storedAurora( int $pageId ): ?array {
		return $this->inlineStore()->getRows( $pageId, self::aurora()['hash'] );
	}

	private static function fooSpec(): array {
		$spec = [ 'query' => '[[Category:Foo]]' ];
		return [ 'source' => 'smw', 'spec' => $spec, 'hash' => GridRenderer::contentKey( $spec ) ];
	}

	/**
	 * A ParserOutput carrying one inline grid and one backend grid, queued under their
	 * content keys as GridRenderer does.
	 */
	private function cannedParserOutput(): ParserOutput {
		$po = new ParserOutput();
		foreach ( [
			[ GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, self::aurora() ],
			[ GridRenderer::SOURCE_KEYS, GridRenderer::SOURCE_KEY_PREFIX, self::fooSpec() ],
		] as [ $setKey, $prefix, $grid ] ) {
			$po->appendExtensionData( $setKey, $grid['hash'] );
			$po->setExtensionData( $prefix . $grid['hash'], $grid );
		}
		return $po;
	}

	/**
	 * @param ParserOutputAccess $poa
	 * @param ReadOnlyMode|null $readOnlyMode
	 * @param WikiPageFactory|null $wikiPageFactory
	 */
	private function newPopulator(
		ParserOutputAccess $poa,
		?ReadOnlyMode $readOnlyMode = null,
		?WikiPageFactory $wikiPageFactory = null
	): GridDataPopulator {
		$services = $this->getServiceContainer();
		return new GridDataPopulator(
			$wikiPageFactory ?? $services->getWikiPageFactory(),
			$poa,
			$this->inlineStore(),
			$this->sourceStore(),
			$readOnlyMode ?? $services->getReadOnlyMode()
		);
	}

	/**
	 * A WikiPageFactory whose page has canonical parser options that select the given
	 * parser, whatever this core's default is.
	 */
	private function pageFactoryUsing( int $pageId, bool $useParsoid ): WikiPageFactory {
		$real = $this->getServiceContainer()->getWikiPageFactory()->newFromID( $pageId );
		$options = ParserOptions::newFromAnon();
		$options->setUseParsoid( $useParsoid );
		$page = $this->createMock( WikiPage::class );
		$page->method( 'exists' )->willReturn( true );
		$page->method( 'toPageRecord' )->willReturn( $real->toPageRecord() );
		$page->method( 'makeParserOptions' )->willReturn( $options );
		$factory = $this->createMock( WikiPageFactory::class );
		$factory->method( 'newFromID' )->willReturn( $page );
		return $factory;
	}

	/**
	 * A ParserOutput as AGGrid 0.8.0 left it after a Parsoid parse: positional keys merged
	 * down to the page's last grid.
	 */
	private function olderParsoidParserOutput(): ParserOutput {
		$po = new ParserOutput();
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '0', [
			'rows' => [ [ 'name' => 'Last' ] ],
			'hash' => GridRenderer::contentKey( [ [ 'name' => 'Last' ] ] ),
		] );
		return $po;
	}

	/** A ParserOutputAccess that serves $po from the parser cache (no parse). */
	private function cachedPoa( ParserOutput $po ): ParserOutputAccess {
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->method( 'getCachedParserOutput' )->willReturn( $po );
		return $poa;
	}

	private function newPageId( string $name ): int {
		return $this->getExistingTestPage( $name )->getId();
	}

	public function testRebuildWritesBothStoresFromTheParse(): void {
		$pageId = $this->newPageId( 'AGGridPopulatorRebuild' );
		$this->newPopulator( $this->cachedPoa( $this->cannedParserOutput() ) )->rebuild( $pageId );

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $this->storedAurora( $pageId ) );
		$this->assertSame(
			[ 'source' => 'smw', 'spec' => [ 'query' => '[[Category:Foo]]' ] ],
			$this->sourceStore()->getSource( $pageId, self::fooSpec()['hash'] )
		);
	}

	public function testRebuildReturnsTheExtractedGridsByContentKey(): void {
		$pageId = $this->newPageId( 'AGGridPopulatorReturn' );
		$extracted = $this->newPopulator( $this->cachedPoa( $this->cannedParserOutput() ) )->rebuild( $pageId );

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $extracted['inline'][self::aurora()['hash']]['rows'] );
		$this->assertSame( 'smw', $extracted['source'][self::fooSpec()['hash']]['source'] );
	}

	public function testParsoidOutputCachedInTheOlderFormatIsParsedAgain(): void {
		// 0.8.0 left only the last grid in a Parsoid parse, so the cached output cannot serve
		// the page's other grids: parse afresh (OPT_NO_CHECK_CACHE, still writing the cache).
		$pageId = $this->newPageId( 'AGGridPopulatorOlderParsoid' );
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->method( 'getCachedParserOutput' )->willReturn( $this->olderParsoidParserOutput() );
		$poa->expects( $this->once() )
			->method( 'getParserOutput' )
			->with( $this->anything(), $this->anything(), null, [ ParserOutputAccess::OPT_NO_CHECK_CACHE => true ] )
			->willReturn( Status::newGood( $this->cannedParserOutput() ) );

		$extracted = $this->newPopulator( $poa, null, $this->pageFactoryUsing( $pageId, true ) )
			->rebuild( $pageId );
		$this->assertSame( [ self::aurora()['hash'] ], array_keys( $extracted['inline'] ) );
	}

	public function testLegacyParserOutputCachedInTheOlderFormatIsUsed(): void {
		// A legacy-parser output in the 0.8.0 format holds every grid; read it as is.
		$pageId = $this->newPageId( 'AGGridPopulatorOlderLegacy' );
		$older = $this->olderParsoidParserOutput();
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->method( 'getCachedParserOutput' )->willReturn( $older );
		$poa->expects( $this->never() )->method( 'getParserOutput' );

		$extracted = $this->newPopulator( $poa, null, $this->pageFactoryUsing( $pageId, false ) )
			->rebuild( $pageId );
		$this->assertSame( GridRenderer::extractInlineGrids( $older ), $extracted['inline'] );
	}

	public function testCacheMissFallsBackToParse(): void {
		$po = $this->cannedParserOutput();
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->method( 'getCachedParserOutput' )->willReturn( null );
		$poa->expects( $this->once() )
			->method( 'getParserOutput' )
			->with( $this->anything(), $this->anything(), null, [] )
			->willReturn( Status::newGood( $po ) );

		$pageId = $this->newPageId( 'AGGridPopulatorParse' );
		$this->newPopulator( $poa )->rebuild( $pageId );

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $this->storedAurora( $pageId ) );
	}

	public function testRequestsParseInTheRestPool(): void {
		$poa = $this->createMock( ParserOutputAccess::class );
		// The second read is the deferred store write's: by then the parse is cached.
		$poa->method( 'getCachedParserOutput' )
			->willReturnOnConsecutiveCalls( null, $this->cannedParserOutput() );
		$poa->expects( $this->once() )
			->method( 'getParserOutput' )
			->with( $this->anything(), $this->anything(), null, [
				ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_REST_API,
			] )
			->willReturn( Status::newGood( $this->cannedParserOutput() ) );

		$extracted = $this->newPopulator( $poa )->populateFromParse( $this->newPageId( 'AGGridPopulatorPool' ) );
		$this->assertSame( [ self::aurora()['hash'] ], array_keys( $extracted['inline'] ) );
	}

	/**
	 * Uses core's real pool handling, so it fails if core renames the errors.
	 *
	 * @dataProvider provideBusyPoolStates
	 */
	public function testBusyPoolThrows( int $state ): void {
		$pageId = $this->newPageId( 'AGGridPopulatorBusy' );
		$pool = $this->createMock( PoolCounter::class );
		$pool->method( 'getType' )->willReturn( ParserOutputAccess::POOL_COUNTER_REST_API );
		$pool->method( 'acquireForAnyone' )->willReturn( Status::newGood( $state ) );
		$factory = $this->createMock( PoolCounterFactory::class );
		$factory->method( 'create' )->willReturn( $pool );
		$this->setService( 'PoolCounterFactory', $factory );
		$this->overrideConfigValue( MainConfigNames::ParserCacheType, CACHE_NONE );

		$populator = $this->newPopulator( $this->getServiceContainer()->getParserOutputAccess() );
		$this->expectException( ParseBusyException::class );
		$populator->populateFromParse( $pageId );
	}

	public static function provideBusyPoolStates(): iterable {
		yield 'timed out' => [ PoolCounter::TIMEOUT ];
		yield 'queue full' => [ PoolCounter::QUEUE_FULL ];
	}

	public function testFailedParseReturnsNullAndWritesNothing(): void {
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->method( 'getCachedParserOutput' )->willReturn( null );
		$poa->method( 'getParserOutput' )->willReturn( Status::newFatal( 'parser-output-error' ) );

		$pageId = $this->newPageId( 'AGGridPopulatorFailedParse' );
		$this->assertNull( $this->newPopulator( $poa )->rebuild( $pageId ) );
		$this->assertNull( $this->storedAurora( $pageId ) );
	}

	public function testMissingPageReturnsNullWithoutTouchingTheParser(): void {
		$poa = $this->createMock( ParserOutputAccess::class );
		$poa->expects( $this->never() )->method( 'getCachedParserOutput' );
		$poa->expects( $this->never() )->method( 'getParserOutput' );

		$this->assertNull( $this->newPopulator( $poa )->rebuild( 9999999 ) );
	}

	public function testReadOnlyModeSkipsTheWriteButStillReturnsTheGrids(): void {
		$readOnly = $this->createMock( ReadOnlyMode::class );
		$readOnly->method( 'isReadOnly' )->willReturn( true );

		$pageId = $this->newPageId( 'AGGridPopulatorReadOnly' );
		$extracted = $this->newPopulator( $this->cachedPoa( $this->cannedParserOutput() ), $readOnly )
			->rebuild( $pageId );

		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $extracted['inline'][self::aurora()['hash']]['rows'] );
		$this->assertNull( $this->storedAurora( $pageId ) );
	}

	public function testPopulateFromParseServesInBandAndPersistsViaDeferredWrite(): void {
		$pageId = $this->newPageId( 'AGGridPopulatorDeferred' );
		$extracted = $this->newPopulator( $this->cachedPoa( $this->cannedParserOutput() ) )
			->populateFromParse( $pageId );

		// The requested grid is returned in-band for this request (the client mounts a
		// terminal error overlay on a 404 and does not retry, so the first request must
		// itself succeed without waiting on the store write).
		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $extracted['inline'][self::aurora()['hash']]['rows'] );

		// The store write is scheduled as a POSTSEND deferred update (so it never blocks
		// the GET response) that re-derives from the parse at flush time. This CLI test
		// harness has no post-send boundary and runs deferred updates eagerly, so we
		// cannot observe the un-written intermediate state here; flush any pending
		// updates and assert the rows are persisted for the next request.
		DeferredUpdates::doUpdates();
		$this->assertSame( [ [ 'name' => 'Aurora' ] ], $this->storedAurora( $pageId ) );
	}
}
