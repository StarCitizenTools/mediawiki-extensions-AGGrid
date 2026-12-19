<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Parser\ParserOutput;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\GridRenderer
 */
class GridRendererTest extends MediaWikiIntegrationTestCase {

	/**
	 * ParserOutputFlags::PREVENT_SELECTIVE_UPDATE, by value so the test also runs on cores
	 * where the flag is not an enum case yet.
	 */
	private const PREVENT_SELECTIVE_UPDATE = 'prevent-selective-update';

	private function getRenderer(): GridRenderer {
		return $this->getServiceContainer()->getService( 'AGGrid.GridRenderer' );
	}

	private function options( string $name = 'Aurora' ): array {
		return [
			'columnDefs' => [ 1 => [ 'field' => 'name' ], 2 => [ 'field' => 'price' ] ],
			'rowData' => [ 1 => [ 'name' => $name, 'price' => 25 ] ],
		];
	}

	private function decodeOptions( string $html ): array {
		$this->assertSame( 1, preg_match( '/data-mw-aggrid-options="([^"]*)"/', $html, $m ) );
		return json_decode( htmlspecialchars_decode( $m[1], ENT_QUOTES ), true );
	}

	/** Render an inline grid with one row named $name into $po; return its token. */
	private function renderInline( string $name, ParserOutput $po ): string {
		return $this->token( $this->getRenderer()->render( $this->options( $name ), $po, 7, 42, false ) );
	}

	private function token( string $html ): string {
		$this->assertSame( 1, preg_match( '/data-mw-aggrid-token="([0-9a-f]{40})"/', $html, $m ) );
		return $m[1];
	}

	public function testCanonicalParseSplitsRowDataIntoExtensionData(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( $this->options(), $po, 7, 42, false );

		$this->assertStringContainsString( 'data-mw-aggrid-pageid="7"', $html );
		$this->assertStringNotContainsString( 'data-mw-aggrid-index', $html );
		$this->assertStringNotContainsString( 'Aurora', $html );

		$decoded = $this->decodeOptions( $html );
		$this->assertArrayHasKey( 0, $decoded['columnDefs'], 'columnDefs normalized to a list' );
		$this->assertArrayNotHasKey( 'rowData', $decoded, 'rowData removed from the attribute' );

		$token = $this->token( $html );
		$this->assertSame( [ $token => true ], $po->getExtensionData( GridRenderer::INLINE_KEYS ) );
		$grid = $po->getExtensionData( GridRenderer::INLINE_KEY_PREFIX . $token );
		$this->assertIsArray( $grid );
		$this->assertArrayHasKey( 0, $grid['rows'], 'rowData normalized to a list' );
		$this->assertSame( 'Aurora', $grid['rows'][0]['name'] );
		$this->assertSame( $token, $grid['hash'] );
		$this->assertSame( GridRenderer::contentKey( $grid['rows'] ), $token, 'token is the rows hash' );
		$this->assertStringNotContainsString( 'data-mw-aggrid-rev', $html );
	}

	public function testStripsHtmlOptionsFromThePlaceholder(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( [
			'columnDefs' => [ [ 'field' => 'name', 'icons' => [ 'menu' => '<img src=x onerror=alert(1)>' ] ] ],
			'rowData' => [ [ 'name' => 'Aurora' ] ],
			'overlayNoRowsTemplate' => '<img src=x onerror=alert(1)>',
		], $po, 7, 42, false );

		$this->assertStringNotContainsString( 'onerror', $html );
		$decoded = $this->decodeOptions( $html );
		$this->assertArrayNotHasKey( 'overlayNoRowsTemplate', $decoded );
		$this->assertArrayNotHasKey( 'icons', $decoded['columnDefs'][0] );
		$this->assertSame( 'name', $decoded['columnDefs'][0]['field'] );
	}

	public function testStripsHtmlOptionsFromAPreviewPlaceholder(): void {
		// Preview embeds rowData inline; a cell field sharing a stripped name is data.
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( [
			'columnDefs' => [ [ 'field' => 'template' ] ],
			'rowData' => [ [ 'template' => 'Standard' ] ],
			'overlayLoadingTemplate' => '<img src=x onerror=alert(1)>',
		], $po, 7, 42, true );

		$this->assertStringNotContainsString( 'onerror', $html );
		$decoded = $this->decodeOptions( $html );
		$this->assertArrayNotHasKey( 'overlayLoadingTemplate', $decoded );
		$this->assertSame( 'Standard', $decoded['rowData'][0]['template'], 'cell data kept' );
	}

	public function testStripsExpressionOptionsFromThePlaceholder(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( [
			'columnDefs' => [ [ 'field' => 'name', 'valueGetter' => 'window.pwned = 1' ] ],
			'rowData' => [ [ 'name' => '=window.pwned = 1' ] ],
			'enableCellExpressions' => true,
			'rowClassRules' => [ 'red' => 'window.pwned = 1' ],
		], $po, 7, 42, false );

		$this->assertStringNotContainsString( 'pwned', $html );
		$decoded = $this->decodeOptions( $html );
		$this->assertSame( [ [ 'field' => 'name' ] ], $decoded['columnDefs'] );
		$this->assertArrayNotHasKey( 'enableCellExpressions', $decoded );
		$this->assertArrayNotHasKey( 'rowClassRules', $decoded );
	}

	public function testStripsExpressionOptionsFromASourcePlaceholder(): void {
		$html = $this->getRenderer()->renderSource(
			[ 'columnDefs' => [ [ 'field' => 'name', 'valueFormatter' => 'window.pwned = 1' ] ] ],
			[ 'query' => '[[Category:Ships]]' ],
			new ParserOutput(), 7, 42, false
		);

		$this->assertStringNotContainsString( 'pwned', $html );
		$this->assertSame( [ [ 'field' => 'name' ] ], $this->decodeOptions( $html )['columnDefs'] );
	}

	public function testDistinctGridsGetDistinctKeys(): void {
		$po = new ParserOutput();
		$aurora = $this->renderInline( 'Aurora', $po );
		$borealis = $this->renderInline( 'Borealis', $po );

		$this->assertNotSame( $aurora, $borealis );
		$grids = GridRenderer::extractInlineGrids( $po );
		$this->assertSame( [ $aurora, $borealis ], array_keys( $grids ) );
		$this->assertSame( 'Aurora', $grids[$aurora]['rows'][0]['name'] );
		$this->assertSame( 'Borealis', $grids[$borealis]['rows'][0]['name'] );
	}

	public function testIdenticalGridsShareOneEntry(): void {
		$po = new ParserOutput();
		$first = $this->renderInline( 'Aurora', $po );
		$second = $this->renderInline( 'Aurora', $po );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, GridRenderer::extractInlineGrids( $po ) );
		// The second write carried the same value, so it does not count as a conflicting
		// rewrite of the key.
		$this->assertFalse( $po->getOutputFlag( self::PREVENT_SELECTIVE_UPDATE ) );
	}

	public function testKeyDoesNotDependOnWhatTheOutputAlreadyHolds(): void {
		// The same grid gets the same key whether it is rendered first or after others,
		// so the HTML and the stored rows agree across differently shaped parses.
		$alone = $this->renderInline( 'Borealis', new ParserOutput() );

		$po = new ParserOutput();
		$this->renderInline( 'Aurora', $po );
		$afterAnother = $this->renderInline( 'Borealis', $po );

		$this->assertSame( $alone, $afterAnother );
	}

	/**
	 * Parsoid expands each transclusion or #invoke into a fresh ParserOutput and merges it into
	 * the page's with collectMetadata(), which lets the last write to a plain key win. Every
	 * grid must survive that merge, identical grids included.
	 */
	public function testEveryGridSurvivesAPerTransclusionMerge(): void {
		$names = [ 'Aurora', 'Borealis', 'Carrack', 'Dragonfly', 'Dragonfly' ];
		$page = new ParserOutput();
		$tokens = [];
		foreach ( $names as $name ) {
			$fragment = new ParserOutput();
			$tokens[] = $this->renderInline( $name, $fragment );
			$fragment->collectMetadata( $page );
		}

		$grids = GridRenderer::extractInlineGrids( $page );
		$this->assertCount( 4, $grids, 'four distinct grids; the identical pair shares an entry' );
		foreach ( $names as $i => $name ) {
			$this->assertArrayHasKey( $tokens[$i], $grids, "placeholder $i resolves" );
			$this->assertSame( $name, $grids[$tokens[$i]]['rows'][0]['name'], "placeholder $i gets its own rows" );
		}
		$this->assertFalse( $page->getOutputFlag( self::PREVENT_SELECTIVE_UPDATE ) );

		// A single legacy-parser output yields the same grids under the same keys.
		$single = new ParserOutput();
		foreach ( $names as $name ) {
			$this->renderInline( $name, $single );
		}
		$this->assertSame( $grids, GridRenderer::extractInlineGrids( $single ) );
	}

	public function testPreviewEmbedsRowDataInline(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( $this->options(), $po, 7, 42, true );

		$this->assertStringNotContainsString( 'data-mw-aggrid-pageid', $html );
		$decoded = $this->decodeOptions( $html );
		$this->assertSame( 'Aurora', $decoded['rowData'][0]['name'], 'rows embedded for preview' );
		$this->assertSame( [], GridRenderer::extractInlineGrids( $po ) );
	}

	public function testIncludesLoadingSkeleton(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render(
			[ 'columnDefs' => [ [ 'field' => 'name' ] ], 'rowData' => [] ],
			$po, 7, 42, false
		);
		$this->assertStringContainsString( 'aria-busy="true"', $html );
		$this->assertStringContainsString( 'ext-aggrid__skeleton', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
	}

	public function testInlineRenderHasNoSourceAttribute(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->render( $this->options(), $po, 7, 42, false );
		$this->assertStringNotContainsString( 'data-mw-aggrid-source', $html );
	}

	// -------------------------------------------------------------------------
	// renderSource tests
	// -------------------------------------------------------------------------

	private function viewConfig(): array {
		return [
			'columnDefs' => [
				1 => [ 'field' => '_subject' ],
				2 => [ 'field' => 'Population' ],
			],
		];
	}

	private function spec( string $category = 'Cities' ): array {
		return [
			'query' => "[[Category:$category]]",
			'printouts' => [ 'Population' ],
			'mainlabel' => 'City',
		];
	}

	/** Render a backend grid querying Category:$category into $po; return its token. */
	private function renderSourceGrid( string $category, ParserOutput $po ): string {
		return $this->token( $this->getRenderer()->renderSource(
			$this->viewConfig(), $this->spec( $category ), $po, 7, 42, false
		) );
	}

	public function testRenderSourceCanonicalParse(): void {
		$po = new ParserOutput();
		$spec = $this->spec();
		$html = $this->getRenderer()->renderSource(
			$this->viewConfig(), $spec, $po, 7, 42, false
		);

		// Source attribute present
		$this->assertStringContainsString( 'data-mw-aggrid-source="smw"', $html );

		// Handle attributes present; the token is the spec hash, as before content keys
		$this->assertStringContainsString( 'data-mw-aggrid-pageid="7"', $html );
		$token = sha1( (string)json_encode( $spec ) );
		$this->assertStringContainsString( 'data-mw-aggrid-token="' . $token . '"', $html );
		$this->assertStringNotContainsString( 'data-mw-aggrid-index', $html );

		// No rowData in the options JSON
		$decoded = $this->decodeOptions( $html );
		$this->assertArrayNotHasKey( 'rowData', $decoded );
		$this->assertArrayHasKey( 'columnDefs', $decoded );

		// Extension data queued under the content key
		$this->assertSame( [ $token => true ], $po->getExtensionData( GridRenderer::SOURCE_KEYS ) );
		$stored = $po->getExtensionData( GridRenderer::SOURCE_KEY_PREFIX . $token );
		$this->assertIsArray( $stored );
		$this->assertSame( 'smw', $stored['source'] );
		$this->assertSame( $spec, $stored['spec'] );
		$this->assertSame( $token, $stored['hash'] );

		// Nothing queued as an inline grid
		$this->assertSame( [], GridRenderer::extractInlineGrids( $po ) );
	}

	public function testRenderSourceDistinctAndIdenticalSpecs(): void {
		$po = new ParserOutput();
		$cities = $this->renderSourceGrid( 'Cities', $po );
		$towns = $this->renderSourceGrid( 'Towns', $po );
		$citiesAgain = $this->renderSourceGrid( 'Cities', $po );

		$this->assertNotSame( $cities, $towns );
		$this->assertSame( $cities, $citiesAgain );
		$this->assertSame( [ $cities, $towns ], array_keys( GridRenderer::extractSourceGrids( $po ) ) );
	}

	public function testRenderSourceGridsSurviveAPerTransclusionMerge(): void {
		$page = new ParserOutput();
		$tokens = [];
		foreach ( [ 'Cities', 'Towns', 'Villages' ] as $category ) {
			$fragment = new ParserOutput();
			$tokens[$category] = $this->renderSourceGrid( $category, $fragment );
			$fragment->collectMetadata( $page );
		}

		$grids = GridRenderer::extractSourceGrids( $page );
		$this->assertCount( 3, $grids );
		foreach ( $tokens as $category => $token ) {
			$this->assertSame( "[[Category:$category]]", $grids[$token]['spec']['query'] );
		}
	}

	public function testRenderSourceKeyspaceIndependentOfInlineGrids(): void {
		$po = new ParserOutput();
		$this->getRenderer()->render( $this->options(), $po, 7, 42, false );
		$this->getRenderer()->renderSource( $this->viewConfig(), $this->spec(), $po, 7, 42, false );

		$this->assertCount( 1, GridRenderer::extractInlineGrids( $po ) );
		$this->assertCount( 1, GridRenderer::extractSourceGrids( $po ) );
	}

	public function testRenderSourcePreviewHasSourceButNoHandle(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->renderSource(
			$this->viewConfig(), $this->spec(), $po, 7, 42, true
		);

		$this->assertStringContainsString( 'data-mw-aggrid-source="smw"', $html );
		$this->assertStringNotContainsString( 'data-mw-aggrid-pageid', $html );
		$this->assertStringNotContainsString( 'data-mw-aggrid-token', $html );
		$this->assertStringNotContainsString( 'data-mw-aggrid-index', $html );

		// Nothing queued
		$this->assertSame( [], GridRenderer::extractSourceGrids( $po ) );
	}

	public function testRenderSourceCustomSource(): void {
		$po = new ParserOutput();
		$html = $this->getRenderer()->renderSource(
			$this->viewConfig(), $this->spec(), $po, 7, 42, false, 'custom'
		);

		$this->assertStringContainsString( 'data-mw-aggrid-source="custom"', $html );

		$stored = $po->getExtensionData( GridRenderer::SOURCE_KEY_PREFIX . $this->token( $html ) );
		$this->assertSame( 'custom', $stored['source'] );
	}
}
