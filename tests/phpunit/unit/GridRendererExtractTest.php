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
