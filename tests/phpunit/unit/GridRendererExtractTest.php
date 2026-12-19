<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Unit;

use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Parser\ParserOutput;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\GridRenderer
 */
class GridRendererExtractTest extends MediaWikiUnitTestCase {

	private static function inline( array $rows ): array {
		return [ 'rows' => $rows, 'hash' => GridRenderer::contentKey( $rows ) ];
	}

	private static function source( string $source, array $spec ): array {
		return [ 'source' => $source, 'spec' => $spec, 'hash' => GridRenderer::contentKey( $spec ) ];
	}

	/** Queue a grid the way render()/renderSource() do. */
	private static function queue( ParserOutput $po, string $setKey, string $prefix, array $grid ): void {
		$po->appendExtensionData( $setKey, $grid['hash'] );
		$po->setExtensionData( $prefix . $grid['hash'], $grid );
	}

	public function testExtractInlineGridsReadsEveryKeyInTheSet(): void {
		$a = self::inline( [ [ 'a' => 1 ] ] );
		$b = self::inline( [ [ 'b' => 2 ] ] );
		$po = new ParserOutput();
		self::queue( $po, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, $a );
		self::queue( $po, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, $b );

		$this->assertSame(
			[ $a['hash'] => $a, $b['hash'] => $b ],
			GridRenderer::extractInlineGrids( $po )
		);
	}

	public function testExtractInlineGridsEmptyWhenNoneQueued(): void {
		$this->assertSame( [], GridRenderer::extractInlineGrids( new ParserOutput() ) );
	}

	public function testExtractSkipsAKeyWhoseGridIsMissing(): void {
		$po = new ParserOutput();
		$po->appendExtensionData( GridRenderer::INLINE_KEYS, sha1( 'orphan' ) );

		$this->assertSame( [], GridRenderer::extractInlineGrids( $po ) );
	}

	public function testExtractSourceGridsReadsAnIndependentKeyspace(): void {
		$source = self::source( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$po = new ParserOutput();
		self::queue( $po, GridRenderer::SOURCE_KEYS, GridRenderer::SOURCE_KEY_PREFIX, $source );
		// An inline grid on the same page must not bleed into the source extraction.
		self::queue( $po, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, self::inline( [] ) );

		$this->assertSame( [ $source['hash'] => $source ], GridRenderer::extractSourceGrids( $po ) );
	}

	public function testExtractIncludesZeroRowGrid(): void {
		$empty = self::inline( [] );
		$po = new ParserOutput();
		self::queue( $po, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, $empty );

		$grids = GridRenderer::extractInlineGrids( $po );
		$this->assertArrayHasKey( $empty['hash'], $grids );
		$this->assertSame( [], $grids[$empty['hash']]['rows'] );
	}

	public function testExtractReadsPositionalKeysFromAnOlderParse(): void {
		// A ParserOutput cached by AGGrid 0.8.0 or earlier: grids under contiguous
		// positional keys, identical grids repeated. They come back by content key.
		$a = self::inline( [ [ 'a' => 1 ] ] );
		$b = self::inline( [ [ 'b' => 2 ] ] );
		$po = new ParserOutput();
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '0', $a );
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '1', $b );
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '2', $a );
		// A gap at index 3 stops the probe; index 4 must not be reached.
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '4', self::inline( [ [ 'c' => 3 ] ] ) );

		$this->assertSame(
			[ $a['hash'] => $a, $b['hash'] => $b ],
			GridRenderer::extractInlineGrids( $po )
		);
	}

	public function testExtractReadsPositionalSourceKeysFromAnOlderParse(): void {
		$source = self::source( 'smw', [ 'query' => '[[Category:Foo]]' ] );
		$po = new ParserOutput();
		$po->setExtensionData( GridRenderer::LEGACY_SOURCE_PREFIX . '0', $source );

		$this->assertSame( [ $source['hash'] => $source ], GridRenderer::extractSourceGrids( $po ) );
	}

	public function testExtractMergesBothFormats(): void {
		$current = self::inline( [ [ 'a' => 1 ] ] );
		$older = self::inline( [ [ 'b' => 2 ] ] );
		$po = new ParserOutput();
		self::queue( $po, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, $current );
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '0', $older );
		$po->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '1', $current );

		$this->assertSame(
			[ $current['hash'] => $current, $older['hash'] => $older ],
			GridRenderer::extractInlineGrids( $po )
		);
	}

	public function testHasLegacyKeys(): void {
		$this->assertFalse( GridRenderer::hasLegacyKeys( new ParserOutput() ) );

		$current = new ParserOutput();
		self::queue( $current, GridRenderer::INLINE_KEYS, GridRenderer::INLINE_KEY_PREFIX, self::inline( [] ) );
		$this->assertFalse( GridRenderer::hasLegacyKeys( $current ) );

		$olderInline = new ParserOutput();
		$olderInline->setExtensionData( GridRenderer::LEGACY_INLINE_PREFIX . '0', self::inline( [] ) );
		$this->assertTrue( GridRenderer::hasLegacyKeys( $olderInline ) );

		$olderSource = new ParserOutput();
		$olderSource->setExtensionData(
			GridRenderer::LEGACY_SOURCE_PREFIX . '0', self::source( 'smw', [ 'query' => 'x' ] )
		);
		$this->assertTrue( GridRenderer::hasLegacyKeys( $olderSource ) );
	}

	public function testContentKeyIsTheSha1OfTheJson(): void {
		$rows = [ [ 'name' => 'Aurora', 'price' => 25 ] ];
		$this->assertSame( sha1( (string)json_encode( $rows ) ), GridRenderer::contentKey( $rows ) );
	}

	public function testIsContentKey(): void {
		$this->assertTrue( GridRenderer::isContentKey( sha1( 'x' ) ) );
		$this->assertFalse( GridRenderer::isContentKey( '' ) );
		$this->assertFalse( GridRenderer::isContentKey( '42' ) );
		$this->assertFalse( GridRenderer::isContentKey( strtoupper( sha1( 'x' ) ) ) );
		$this->assertFalse( GridRenderer::isContentKey( sha1( 'x' ) . "\n" ) );
	}
}
