<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserOutput;
use Wikimedia\Rdbms\ReadOnlyMode;

/**
 * Rebuilds the derived grid stores (aggrid_data / aggrid_source) for a page from
 * its current parse, decoupled from LinksUpdateComplete.
 *
 * The stores are otherwise written only on an edit/links-update (see
 * {@see \MediaWiki\Extension\AGGrid\Hooks\LinksUpdateHandler}). A grid introduced
 * via a transcluded template — with no per-page edit of the consumer — therefore
 * leaves the stores empty, and the REST rows/page/values endpoints 404
 * ("could not load the grid data"). The REST handlers call
 * {@see populateFromParse()} on a store miss to self-heal: the requested grid is
 * served in-band from the freshly-read ParserOutput (the client does not retry a
 * 404), and the stores are filled by a deferred (post-send) write so later
 * requests skip the parse entirely.
 *
 * The maintenance/refreshAggridData.php script calls {@see rebuild()} to flush
 * synchronously for bulk pre-warming / drift recovery after a template migration.
 *
 * Not final so REST handler unit tests can mock it (mirroring SourceSpecStore).
 */
class GridDataPopulator {

	public function __construct(
		private readonly WikiPageFactory $wikiPageFactory,
		private readonly ParserOutputAccess $parserOutputAccess,
		private readonly GridDataStore $inlineStore,
		private readonly SourceSpecStore $sourceStore,
		private readonly ReadOnlyMode $readOnlyMode
	) {
	}

	/**
	 * Serve-and-schedule path for the REST handlers.
	 *
	 * Reads the page's current parse and returns the queued grids so the caller can serve the
	 * requested grid in THIS response — the client mounts an error overlay on a 404 and never
	 * retries it within the page view, so a grid the page has must not 404 on its first
	 * request. (It does retry the 503 that a busy parse becomes.) The store write is deferred
	 * to POSTSEND (so it never blocks the GET) and re-derived at flush time rather than
	 * persisting the rows read here, so it does not overwrite a concurrent edit's LinksUpdate
	 * with stale rows. It also re-checks page existence at flush time (extract() returns null
	 * for a missing page), so a page deleted in the meantime is generally not resurrected —
	 * and any rows that do slip through a lagged replica read are unreachable anyway, since no
	 * title resolves to a deleted page.
	 *
	 * @param int $pageId
	 * @return array{inline: array<string,array>, source: array<string,array>}|null
	 *   The queued grids keyed by content key (the handle's token), or null when the
	 *   page has no obtainable ParserOutput (missing page or failed parse).
	 * @throws ParseBusyException
	 */
	public function populateFromParse( int $pageId ): ?array {
		$extracted = $this->extract( $pageId, usePool: true );
		if ( $extracted === null ) {
			return null;
		}
		DeferredUpdates::addCallableUpdate( function () use ( $pageId ) {
			$this->rebuild( $pageId );
		} );
		return $extracted;
	}

	/**
	 * Synchronous (re)build for the maintenance script: read the page's current
	 * parse and flush both stores in-process.
	 *
	 * @param int $pageId
	 * @param bool $forceReparse Bypass the parser cache and parse the page fresh.
	 * @return array{inline: array<string,array>, source: array<string,array>}|null
	 *   The queued grids (for tallying), or null when the page has no obtainable
	 *   ParserOutput.
	 */
	public function rebuild( int $pageId, bool $forceReparse = false ): ?array {
		$extracted = $this->extract( $pageId, $forceReparse );
		if ( $extracted === null ) {
			return null;
		}
		$this->flush( $pageId, $extracted );
		return $extracted;
	}

	/**
	 * Read the page's current canonical ParserOutput and extract the queued grids.
	 *
	 * Prefers the parser cache — a pure read, no parse — so the common REST path
	 * (fired right after a page view warmed the cache) never parses. Only on a true
	 * cache miss does it parse. The fallback parse is allowed to write the canonical
	 * parser cache (OPT_NO_UPDATE_CACHE is deliberately NOT set), warming the same entry
	 * a normal view uses, so the next view and the next REST hit are both cache hits and
	 * the reparse cost stays bounded to one page-view-equivalent per parser-cache miss.
	 *
	 * With $usePool, simultaneous fallback parses of a page share one parse through
	 * PoolCounter, on wikis that configure core's pool for REST requests (HtmlRestApi).
	 * That pool is separate from ArticleView's, so grid requests cannot fill the queue
	 * that page views wait in.
	 *
	 * @param int $pageId
	 * @param bool $forceReparse
	 * @param bool $usePool
	 * @return array{inline: array<string,array>, source: array<string,array>}|null
	 * @throws ParseBusyException If $usePool and the pool's queue is full or the wait timed out.
	 */
	private function extract( int $pageId, bool $forceReparse = false, bool $usePool = false ): ?array {
		$wikiPage = $this->wikiPageFactory->newFromID( $pageId );
		if ( !$wikiPage || !$wikiPage->exists() ) {
			return null;
		}
		$pageRecord = $wikiPage->toPageRecord();
		$parserOptions = $wikiPage->makeParserOptions( 'canonical' );

		$output = null;
		if ( !$forceReparse ) {
			$output = $this->parserOutputAccess->getCachedParserOutput( $pageRecord, $parserOptions );
			// A Parsoid parse cached by AGGrid 0.8.0 or earlier merged its positional grid keys
			// down to the last grid on the page, so it cannot serve the others. Parse afresh;
			// that also replaces the cache entry, so this happens once per page.
			if (
				$output instanceof ParserOutput &&
				$parserOptions->getUseParsoid() &&
				GridRenderer::hasLegacyKeys( $output )
			) {
				$output = null;
				$forceReparse = true;
			}
		}
		if ( !$output instanceof ParserOutput ) {
			// No options = check the cache then parse-and-cache on miss; OPT_NO_CHECK_CACHE
			// forces a fresh parse for --force-reparse.
			$options = $forceReparse ? [ ParserOutputAccess::OPT_NO_CHECK_CACHE => true ] : [];
			if ( $usePool ) {
				$options[ParserOutputAccess::OPT_POOL_COUNTER] = ParserOutputAccess::POOL_COUNTER_REST_API;
			}
			$status = $this->parserOutputAccess->getParserOutput(
				$pageRecord, $parserOptions, null, $options
			);
			if ( $status->hasMessage( 'pool-timeout' ) || $status->hasMessage( 'pool-queuefull' ) ) {
				throw new ParseBusyException( "AGGrid: too many requests are waiting to parse page $pageId" );
			}
			$output = $status->getValue();
		}
		if ( !$output instanceof ParserOutput ) {
			return null;
		}

		return [
			'inline' => GridRenderer::extractInlineGrids( $output ),
			'source' => GridRenderer::extractSourceGrids( $output ),
		];
	}

	/**
	 * Write both derived stores for the page. Read-only guarded; both replaceForPage
	 * implementations no-op when the stored set of content keys already matches, so an
	 * idempotent re-flush performs no write.
	 *
	 * @param int $pageId
	 * @param array{inline: array<string,array>, source: array<string,array>} $extracted
	 */
	private function flush( int $pageId, array $extracted ): void {
		if ( $this->readOnlyMode->isReadOnly() ) {
			return;
		}
		$this->inlineStore->replaceForPage( $pageId, $extracted['inline'] );
		$this->sourceStore->replaceForPage( $pageId, $extracted['source'] );
	}
}
