<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Integration;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\IMaintainableDatabase;

/**
 * Renders grids through the real legacy parser and through Parsoid, which expands each
 * transclusion and extension tag into a fresh ParserOutput and merges it into the page's.
 * Every placeholder's token must name a grid the page's ParserOutput still holds, with
 * that grid's own rows, under both parsers.
 *
 * The grids come from a tag hook rather than #invoke, so the test needs no Lua runtime.
 * {{#tag:}} calls it as a parser function, the way #invoke runs, both on the page and
 * inside a template.
 *
 * @covers \MediaWiki\Extension\AGGrid\Service\GridRenderer
 * @group Database
 */
class GridRendererParserTest extends MediaWikiIntegrationTestCase {

	private const PAGE_ID = 7;
	private const REV_ID = 42;

	protected function setUp(): void {
		parent::setUp();
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Bucket' ) ) {
			// When Bucket is also installed, saving the template page otherwise fires Bucket's
			// writePuts through its restricted DB user, which cannot reach the cloned test
			// tables. The parses under test don't depend on that post-save flush.
			$this->clearHook( 'LinksUpdateComplete' );
		}
		/** @var GridRenderer $renderer */
		$renderer = $this->getServiceContainer()->getService( 'AGGrid.GridRenderer' );
		// <aggridtestgrid name="X"/>: an inline grid with one row { name: X }.
		$grid = static function ( $input, array $args, Parser $parser ) use ( $renderer ) {
			return $renderer->render(
				[ 'columnDefs' => [ [ 'field' => 'name' ] ], 'rowData' => [ [ 'name' => $args['name'] ?? '' ] ] ],
				$parser->getOutput(), self::PAGE_ID, self::REV_ID, false
			);
		};
		// <aggridtestsource category="X"/>: a backend grid querying Category:X.
		$source = static function ( $input, array $args, Parser $parser ) use ( $renderer ) {
			return $renderer->renderSource(
				[ 'columnDefs' => [ [ 'field' => '_subject' ] ] ],
				[ 'query' => '[[Category:' . ( $args['category'] ?? '' ) . ']]' ],
				$parser->getOutput(), self::PAGE_ID, self::REV_ID, false
			);
		};
		$this->setTemporaryHook( 'ParserFirstCallInit', static function ( Parser $parser ) use ( $grid, $source ) {
			$parser->setHook( 'aggridtestgrid', $grid );
			$parser->setHook( 'aggridtestsource', $source );
		} );
		$this->editPage( 'Template:AGGridTestGrid', '{{#tag:aggridtestgrid||name={{{1}}}}}' );
	}

	/**
	 * @inheritDoc
	 */
	protected function getSchemaOverrides( IMaintainableDatabase $db ) {
		// Saving the template page fires LinksUpdateComplete, which flushes both stores.
		$dir = dirname( __DIR__, 3 ) . '/sql/' . $db->getType();
		return [
			'create' => [ 'aggrid_data', 'aggrid_source' ],
			'scripts' => [ "$dir/tables-generated.sql", "$dir/patch-aggrid_source.sql" ],
		];
	}

	public static function provideParsers(): iterable {
		yield 'legacy parser' => [ false ];
		yield 'Parsoid' => [ true ];
	}

	private function parse( string $wikitext, bool $useParsoid ): array {
		$options = ParserOptions::newFromAnon();
		// setOption, not setUseParsoid(): on MediaWiki 1.43 that takes no argument and
		// always selects Parsoid.
		$options->setOption( 'useParsoid', $useParsoid );
		$output = $this->getServiceContainer()->getContentRenderer()->getParserOutput(
			new WikitextContent( $wikitext ),
			Title::makeTitle( NS_MAIN, 'AGGridParserTest' ),
			null,
			$options
		);
		$html = method_exists( $output, 'getContentHolderText' )
			? $output->getContentHolderText()
			: $output->getRawText();
		// Only Parsoid marks up sections with data-mw-section-id.
		$this->assertSame(
			$useParsoid,
			str_contains( $html, 'data-mw-section-id' ),
			'the page was parsed by the requested parser'
		);
		return [ $output, $html ];
	}

	/**
	 * @return array<int,array{token: string, source: bool}> The placeholders in document order.
	 */
	private function placeholders( string $html ): array {
		preg_match_all( '/<div class=["\']ext-aggrid["\'][^>]*>/', $html, $m );
		$out = [];
		foreach ( $m[0] as $tag ) {
			$this->assertSame( 1, preg_match( '/data-mw-aggrid-token=["\']([0-9a-f]{40})["\']/', $tag, $t ) );
			$this->assertStringNotContainsString( 'data-mw-aggrid-index', $tag );
			$out[] = [ 'token' => $t[1], 'source' => str_contains( $tag, 'data-mw-aggrid-source' ) ];
		}
		return $out;
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testEveryInlineGridKeepsItsOwnRows( bool $useParsoid ): void {
		$names = [ 'first', 'second', 'third', 'same', 'same', 'fourth' ];
		[ $output, $html ] = $this->parse(
			"<aggridtestgrid name=\"first\"/>\n\n" .
			"{{#tag:aggridtestgrid||name=second}}\n\n" .
			"{{#tag:aggridtestgrid||name=third}}\n\n" .
			"{{#tag:aggridtestgrid||name=same}}\n\n" .
			"<aggridtestgrid name=\"same\"/>\n\n" .
			"{{AGGridTestGrid|fourth}}\n",
			$useParsoid
		);

		$placeholders = $this->placeholders( $html );
		$this->assertSameSize( $names, $placeholders );
		$grids = GridRenderer::extractInlineGrids( $output );
		$this->assertCount( 5, $grids, 'five distinct grids; the identical pair shares one entry' );
		foreach ( $names as $i => $name ) {
			$token = $placeholders[$i]['token'];
			$this->assertArrayHasKey( $token, $grids, "placeholder $i ($name) resolves" );
			$this->assertSame( [ [ 'name' => $name ] ], $grids[$token]['rows'], "placeholder $i gets its own rows" );
		}
	}

	/**
	 * @dataProvider provideParsers
	 */
	public function testEverySourceGridKeepsItsOwnSpec( bool $useParsoid ): void {
		[ $output, $html ] = $this->parse(
			"<aggridtestsource category=\"Cities\"/>\n\n" .
			"<aggridtestgrid name=\"inline\"/>\n\n" .
			"{{#tag:aggridtestsource||category=Towns}}\n\n" .
			"{{#tag:aggridtestsource||category=Cities}}\n",
			$useParsoid
		);

		$placeholders = array_values( array_filter(
			$this->placeholders( $html ), static fn ( $p ) => $p['source']
		) );
		$this->assertCount( 3, $placeholders );
		$grids = GridRenderer::extractSourceGrids( $output );
		$this->assertCount( 2, $grids );
		foreach ( [ 'Cities', 'Towns', 'Cities' ] as $i => $category ) {
			$token = $placeholders[$i]['token'];
			$this->assertArrayHasKey( $token, $grids, "source placeholder $i resolves" );
			$this->assertSame( "[[Category:$category]]", $grids[$token]['spec']['query'] );
		}
		$this->assertCount( 1, GridRenderer::extractInlineGrids( $output ) );
	}

	public function testBothParsersQueueTheSameGrids(): void {
		$wikitext = "<aggridtestgrid name=\"a\"/>\n\n<aggridtestgrid name=\"b\"/>\n\n" .
			"{{AGGridTestGrid|c}}\n\n<aggridtestsource category=\"X\"/>\n";
		[ $legacy ] = $this->parse( $wikitext, false );
		[ $parsoid ] = $this->parse( $wikitext, true );

		$sorted = static function ( array $grids ): array {
			ksort( $grids );
			return $grids;
		};
		$this->assertSame(
			$sorted( GridRenderer::extractInlineGrids( $legacy ) ),
			$sorted( GridRenderer::extractInlineGrids( $parsoid ) )
		);
		$this->assertSame(
			$sorted( GridRenderer::extractSourceGrids( $legacy ) ),
			$sorted( GridRenderer::extractSourceGrids( $parsoid ) )
		);
	}
}
