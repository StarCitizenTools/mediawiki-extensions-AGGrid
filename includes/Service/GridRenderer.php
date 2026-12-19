<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use MediaWiki\Extension\AGGrid\GridOptionSanitizer;
use MediaWiki\Extension\AGGrid\LuaSequence;
use MediaWiki\Html\TemplateParser;
use MediaWiki\Parser\ParserOutput;

/**
 * Builds the client-side placeholder for an AG Grid instance.
 *
 * On a canonical parse the grid's rowData is pulled out of the page HTML and
 * queued in ParserOutput extension data (flushed to aggrid_data by
 * LinksUpdateHandler); the placeholder carries only a handle the client uses to
 * fetch the rows. On preview the rows are embedded inline so unsaved edits still
 * render via the client-side row model.
 *
 * For backend (e.g. SMW) source grids, a query spec is queued instead of rows
 * (flushed to aggrid_source by LinksUpdateHandler in a separate pass); the
 * placeholder carries a data-mw-aggrid-source attribute plus the same handle.
 *
 * Each queued grid is keyed by its content key: the sha1 of its rows (inline) or of
 * its query spec (backend), which is also the handle's token. The key depends only
 * on the grid itself, never on what the ParserOutput already holds, because a parse
 * is not always one ParserOutput: Parsoid expands each transclusion or #invoke into
 * a fresh ParserOutput and merges it into the page's with
 * ParserOutput::collectMetadata(). That merge unions set-type extension data
 * (appendExtensionData) but lets the last write win for a plain key, so a
 * "next free index" probe gives every grid index 0 and keeps only the last one.
 * With content keys, two writes to one key always carry the same value (identical
 * grids share one entry), and the placeholder, the queued grid and the stored row
 * agree across parses: legacy and Parsoid, either parser cache, and the REST
 * handlers' re-parse.
 */
final class GridRenderer {

	/**
	 * Set (appendExtensionData, union merge) of the content keys of the inline grids
	 * queued on this parse. Each key's grid is under INLINE_KEY_PREFIX . $key.
	 */
	public const INLINE_KEYS = 'ext-aggrid-inline-keys';

	/**
	 * Prefix of the per-grid extension-data key holding an inline grid's
	 * [ 'rows' => array, 'hash' => string ] under its content key.
	 */
	public const INLINE_KEY_PREFIX = 'ext-aggrid-inline:';

	/**
	 * Set of the content keys of the backend-source grids queued on this parse; the
	 * counterpart of INLINE_KEYS. Each key's grid is under SOURCE_KEY_PREFIX . $key.
	 */
	public const SOURCE_KEYS = 'ext-aggrid-source-keys';

	/**
	 * Prefix of the per-grid extension-data key holding a backend grid's
	 * [ 'source' => string, 'spec' => array, 'hash' => string ] under its content key.
	 */
	public const SOURCE_KEY_PREFIX = 'ext-aggrid-source:';

	/**
	 * Prefix of the positional per-grid keys (LEGACY_INLINE_PREFIX . 0, 1, …) that
	 * AGGrid 0.8.0 and earlier wrote. Read only, by extractInlineGrids(), for
	 * ParserOutputs that were cached before the upgrade.
	 *
	 * Transitional: remove once parser cache entries older than the upgrade have expired.
	 */
	public const LEGACY_INLINE_PREFIX = 'ext-aggrid-grid-';

	/**
	 * Prefix of the positional backend-grid keys AGGrid 0.8.0 and earlier wrote; the
	 * counterpart of LEGACY_INLINE_PREFIX.
	 *
	 * Transitional: remove together with LEGACY_INLINE_PREFIX.
	 */
	public const LEGACY_SOURCE_PREFIX = 'ext-aggrid-source-';

	public function __construct(
		private readonly TemplateParser $templateParser
	) {
	}

	/**
	 * @param array $gridOptions AG Grid gridOptions (columnDefs + rowData required).
	 * @param ParserOutput $parserOutput Parse to queue rows into.
	 * @param int|null $pageId Page id, or null when unknown (new/unsaved page).
	 * @param int|null $revId Revision id, or null when unknown.
	 * @param bool $isPreview Whether this is a preview parse.
	 * @return string HTML placeholder.
	 */
	public function render(
		array $gridOptions,
		ParserOutput $parserOutput,
		?int $pageId,
		?int $revId,
		bool $isPreview
	): string {
		$gridOptions = LuaSequence::normalize( $gridOptions );

		// Preview / unknown page: embed inline so the (possibly unsaved) data renders.
		if ( $isPreview || !$pageId || !$revId ) {
			return $this->buildPlaceholder( $gridOptions, null, null );
		}

		$rows = $gridOptions['rowData'] ?? [];
		unset( $gridOptions['rowData'] );

		$key = self::contentKey( $rows );
		self::queue( $parserOutput, self::INLINE_KEYS, self::INLINE_KEY_PREFIX, $key, [
			'rows' => $rows,
			'hash' => $key,
		] );

		return $this->buildPlaceholder( $gridOptions, [
			'pageid' => $pageId,
			'token' => $key,
		], null );
	}

	/**
	 * Render a placeholder for a backend-source grid (e.g. SMW query).
	 *
	 * On a canonical parse the query spec is queued in ParserOutput extension
	 * data under its content key (see SOURCE_KEYS); the placeholder carries
	 * data-mw-aggrid-source plus a handle. On preview (or unknown page) only the
	 * source attribute is emitted — the client shows an unsupported overlay since
	 * there is no stored spec to fetch.
	 *
	 * @param array $viewConfig AG Grid gridOptions without rowData (columnDefs etc.)
	 * @param array $spec Opaque query spec (e.g. { query, printouts, mainlabel }).
	 * @param ParserOutput $parserOutput Parse to queue spec into.
	 * @param int|null $pageId Page id, or null when unknown (new/unsaved page).
	 * @param int|null $revId Revision id, or null when unknown.
	 * @param bool $isPreview Whether this is a preview parse.
	 * @param string $source Source identifier (default: 'smw').
	 * @return string HTML placeholder.
	 */
	public function renderSource(
		array $viewConfig,
		array $spec,
		ParserOutput $parserOutput,
		?int $pageId,
		?int $revId,
		bool $isPreview,
		string $source = 'smw'
	): string {
		$viewConfig = LuaSequence::normalize( $viewConfig );

		// Preview / unknown page: no stored spec to fetch; emit source attr but no handle.
		if ( $isPreview || !$pageId || !$revId ) {
			return $this->buildPlaceholder( $viewConfig, null, $source );
		}

		// The key is the spec's hash alone, as the token has always been. Specs from
		// different backends cannot collide: each carries its backend's sentinel key
		// ('query' for SMW, 'bucket' for Bucket).
		$key = self::contentKey( $spec );
		self::queue( $parserOutput, self::SOURCE_KEYS, self::SOURCE_KEY_PREFIX, $key, [
			'source' => $source,
			'spec' => $spec,
			'hash' => $key,
		] );

		return $this->buildPlaceholder( $viewConfig, [
			'pageid' => $pageId,
			'token' => $key,
		], $source );
	}

	/**
	 * The content key of a grid's rows or query spec: the sha1 of its JSON encoding.
	 *
	 * This is the formula AGGrid has always used for the handle's token, so tokens in
	 * HTML and rows stored before the switch to content keys still match.
	 *
	 * @param array $data The grid's rows (inline) or query spec (backend).
	 * @return string 40 lowercase hex characters.
	 */
	public static function contentKey( array $data ): string {
		return sha1( (string)json_encode( $data ) );
	}

	/**
	 * Whether a string has the shape of a content key, so a REST handler can reject
	 * any other token before it re-parses the page looking for it.
	 */
	public static function isContentKey( string $token ): bool {
		return preg_match( '/^[0-9a-f]{40}$/D', $token ) === 1;
	}

	/**
	 * Queue a grid under its content key: add the key to the set and store the grid
	 * under its own extension-data key.
	 *
	 * Two writes to one key always carry the same value (the key is the hash of what
	 * the value holds), so ParserOutput::collectMetadata()'s last-write-wins merge
	 * loses nothing, and setExtensionData() never sees a conflicting value.
	 *
	 * @param ParserOutput $parserOutput
	 * @param string $setKey INLINE_KEYS or SOURCE_KEYS.
	 * @param string $prefix INLINE_KEY_PREFIX or SOURCE_KEY_PREFIX.
	 * @param string $key The grid's content key.
	 * @param array $grid The value to store.
	 */
	private static function queue(
		ParserOutput $parserOutput,
		string $setKey,
		string $prefix,
		string $key,
		array $grid
	): void {
		$parserOutput->appendExtensionData( $setKey, $key );
		$parserOutput->setExtensionData( $prefix . $key, $grid );
	}

	/**
	 * @param array $viewConfig gridOptions for the attribute (rowData omitted when fetched).
	 * @param array|null $handle [ 'pageid' => int, 'token' => string ] or null.
	 * @param string|null $source Source identifier, or null for inline grids.
	 * @return string
	 */
	private function buildPlaceholder( array $viewConfig, ?array $handle, ?string $source ): string {
		// Remove options AG Grid renders as HTML or runs as JavaScript — a wikitext author
		// must not inject markup or script.
		$viewConfig = GridOptionSanitizer::strip( $viewConfig );
		$json = json_encode( $viewConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return $this->templateParser->processTemplate( 'grid', [
			'options' => $json,
			'handle' => $handle,
			'source' => $source,
		] );
	}

	/**
	 * Collect the inline grids queued on a parse, keyed by content key.
	 *
	 * Shared by LinksUpdateHandler (the edit/links-update flush) and
	 * GridDataPopulator (the lazy REST cache-miss / maintenance flush) so both read
	 * the queue identically.
	 *
	 * @param ParserOutput $parserOutput
	 * @return array<string,array{rows: array, hash: string}>
	 */
	public static function extractInlineGrids( ParserOutput $parserOutput ): array {
		return self::extract(
			$parserOutput, self::INLINE_KEYS, self::INLINE_KEY_PREFIX, self::LEGACY_INLINE_PREFIX
		);
	}

	/**
	 * Collect the backend query specs queued on a parse, keyed by content key.
	 *
	 * @param ParserOutput $parserOutput
	 * @return array<string,array{source: string, spec: array, hash: string}>
	 */
	public static function extractSourceGrids( ParserOutput $parserOutput ): array {
		return self::extract(
			$parserOutput, self::SOURCE_KEYS, self::SOURCE_KEY_PREFIX, self::LEGACY_SOURCE_PREFIX
		);
	}

	/**
	 * Whether a parse queued grids under the positional keys of AGGrid 0.8.0 and
	 * earlier. A Parsoid parse in that format kept only the page's last grid of each
	 * kind (see the class doc), so callers can choose to parse again instead.
	 *
	 * @param ParserOutput $parserOutput
	 * @return bool
	 */
	public static function hasLegacyKeys( ParserOutput $parserOutput ): bool {
		return $parserOutput->getExtensionData( self::LEGACY_INLINE_PREFIX . '0' ) !== null
			|| $parserOutput->getExtensionData( self::LEGACY_SOURCE_PREFIX . '0' ) !== null;
	}

	/**
	 * Read the grids queued under a set of content keys, then any grids a 0.8.0-or-older
	 * parse queued under positional keys ($legacyPrefix . 0, 1, … until the first
	 * gap), and return them by content key. A positional grid's content key is the
	 * hash it carries, which is the token its placeholder holds.
	 *
	 * @param ParserOutput $parserOutput
	 * @param string $setKey
	 * @param string $prefix
	 * @param string $legacyPrefix
	 * @return array<string,array>
	 */
	private static function extract(
		ParserOutput $parserOutput,
		string $setKey,
		string $prefix,
		string $legacyPrefix
	): array {
		$grids = [];
		foreach ( array_keys( $parserOutput->getExtensionData( $setKey ) ?? [] ) as $key ) {
			$key = (string)$key;
			$grid = $parserOutput->getExtensionData( $prefix . $key );
			if ( is_array( $grid ) ) {
				$grids[$key] = $grid;
			}
		}
		for ( $index = 0; ; $index++ ) {
			$grid = $parserOutput->getExtensionData( $legacyPrefix . $index );
			if ( !is_array( $grid ) ) {
				break;
			}
			if ( isset( $grid['hash'] ) ) {
				$grids[(string)$grid['hash']] ??= $grid;
			}
		}
		return $grids;
	}
}
