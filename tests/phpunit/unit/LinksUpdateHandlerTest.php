<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Unit;

use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Extension\AGGrid\Hooks\LinksUpdateHandler;
use MediaWiki\Extension\AGGrid\Service\GridDataStore;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWiki\Parser\ParserOutput;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Hooks\LinksUpdateHandler
 */
class LinksUpdateHandlerTest extends MediaWikiUnitTestCase {

	private static function inline( array $rows ): array {
		return [ 'rows' => $rows, 'hash' => GridRenderer::contentKey( $rows ) ];
	}

	private function linksUpdate( int $pageId, ParserOutput $po ): LinksUpdate {
		$linksUpdate = $this->createMock( LinksUpdate::class );
		$linksUpdate->method( 'getPageId' )->willReturn( $pageId );
		$linksUpdate->method( 'getParserOutput' )->willReturn( $po );
		return $linksUpdate;
	}

	public function testFlushesAllQueuedGridsToStore(): void {
		$a = self::inline( [ [ 'a' => 1 ] ] );
		$b = self::inline( [ [ 'b' => 2 ] ] );
		$po = new ParserOutput();
		foreach ( [ $a, $b ] as $grid ) {
			$po->appendExtensionData( GridRenderer::INLINE_KEYS, $grid['hash'] );
			$po->setExtensionData( GridRenderer::INLINE_KEY_PREFIX . $grid['hash'], $grid );
		}

		$store = $this->createMock( GridDataStore::class );
		$store->expects( $this->once() )->method( 'replaceForPage' )->with(
			100,
			[ $a['hash'] => $a, $b['hash'] => $b ]
		);

		$sourceStore = $this->createMock( SourceSpecStore::class );
		$sourceStore->expects( $this->once() )->method( 'replaceForPage' )->with( 100, [] );

		( new LinksUpdateHandler( $store, $sourceStore ) )
			->onLinksUpdateComplete( $this->linksUpdate( 100, $po ), false );
	}

	public function testFlushesGridsFromAnOlderCachedParse(): void {
		// A links update can reuse a ParserOutput cached by AGGrid 0.8.0 or earlier.
		$a = self::inline( [ [ 'a' => 1 ] ] );
		$po = new ParserOutput();
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '0', $a );

		$store = $this->createMock( GridDataStore::class );
		$store->expects( $this->once() )->method( 'replaceForPage' )->with( 100, [ $a['hash'] => $a ] );

		$sourceStore = $this->createMock( SourceSpecStore::class );
		$sourceStore->expects( $this->once() )->method( 'replaceForPage' )->with( 100, [] );

		( new LinksUpdateHandler( $store, $sourceStore ) )
			->onLinksUpdateComplete( $this->linksUpdate( 100, $po ), false );
	}

	public function testNoGridsStillClearsThePage(): void {
		$store = $this->createMock( GridDataStore::class );
		$store->expects( $this->once() )->method( 'replaceForPage' )->with( 100, [] );

		$sourceStore = $this->createMock( SourceSpecStore::class );
		$sourceStore->expects( $this->once() )->method( 'replaceForPage' )->with( 100, [] );

		( new LinksUpdateHandler( $store, $sourceStore ) )
			->onLinksUpdateComplete( $this->linksUpdate( 100, new ParserOutput() ), false );
	}

	public function testSkipsPagesWithNoId(): void {
		$linksUpdate = $this->createMock( LinksUpdate::class );
		$linksUpdate->method( 'getPageId' )->willReturn( 0 );

		$store = $this->createMock( GridDataStore::class );
		$store->expects( $this->never() )->method( 'replaceForPage' );

		$sourceStore = $this->createMock( SourceSpecStore::class );
		$sourceStore->expects( $this->never() )->method( 'replaceForPage' );

		( new LinksUpdateHandler( $store, $sourceStore ) )->onLinksUpdateComplete( $linksUpdate, false );
	}

	public function testFlushesSourceGridsToSourceStore(): void {
		$spec = [ 'query' => '[[Category:Foo]]' ];
		$sourceGrid = [ 'source' => 'smw', 'spec' => $spec, 'hash' => GridRenderer::contentKey( $spec ) ];

		$po = new ParserOutput();
		$po->appendExtensionData( GridRenderer::SOURCE_KEYS, $sourceGrid['hash'] );
		$po->setExtensionData( GridRenderer::SOURCE_KEY_PREFIX . $sourceGrid['hash'], $sourceGrid );

		$store = $this->createMock( GridDataStore::class );
		$store->expects( $this->once() )->method( 'replaceForPage' )->with( 200, [] );

		$sourceStore = $this->createMock( SourceSpecStore::class );
		$sourceStore->expects( $this->once() )->method( 'replaceForPage' )->with(
			200,
			[ $sourceGrid['hash'] => $sourceGrid ]
		);

		( new LinksUpdateHandler( $store, $sourceStore ) )
			->onLinksUpdateComplete( $this->linksUpdate( 200, $po ), false );
	}
}
