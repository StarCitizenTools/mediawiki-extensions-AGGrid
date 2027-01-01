<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Rest;

use MediaWiki\Extension\AGGrid\DataSource\CachePolicyResolver;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\GridDataStore;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\ParseBusyException;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use Wikimedia\Message\MessageValue;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * GET /aggrid/v0/grid/{pageid}/{token}/rows
 *
 * Serves a stored grid's rows. The {token} segment is the grid's content key: the
 * sha1 of its rows. It is both the lookup key and the cache key; when rows change
 * the hash changes, yielding a new URL and invalidating any cached response.
 *
 * Also routed as /aggrid/v0/grid/{pageid}/{token}/{index}/rows, the URL AGGrid
 * 0.8.0 and earlier built from placeholders that carried a positional index. The
 * index is ignored: the token alone identifies the grid, and old placeholders carry
 * the same content-hash token. That route can go once no such page or client is
 * still served.
 */
class GridRowsHandler extends SimpleHandler {

	public function __construct(
		private readonly GridDataStore $store,
		private readonly PermissionManager $permissionManager,
		private readonly TitleFactory $titleFactory,
		private readonly UserFactory $userFactory,
		private readonly GridDataPopulator $populator,
		private readonly CachePolicyResolver $cachePolicyResolver
	) {
	}

	/**
	 * @param int $pageid
	 * @param string $token The grid's content key (sha1 of its rows).
	 * @param int|null $index Positional index from the legacy route; ignored.
	 * @return \MediaWiki\Rest\Response
	 */
	public function run( int $pageid, string $token, ?int $index = null ) {
		$title = $this->titleFactory->newFromID( $pageid );
		if ( !$title ) {
			throw new LocalizedHttpException( new MessageValue( 'rest-nonexistent-title' ), 404 );
		}
		if ( !$this->getAuthority()->authorizeRead( 'read', $title ) ) {
			throw new LocalizedHttpException(
				new MessageValue( 'rest-permission-denied-title', [ $title->getPrefixedText() ] ),
				403
			);
		}

		// Anything but a content key names no grid; 404 without touching the store or parser.
		$rows = null;
		if ( GridRenderer::isContentKey( $token ) ) {
			$rows = $this->store->getRows( $pageid, $token );
			// Not stored: re-derive from the page's CURRENT parse. This covers a grid added via a
			// transcluded template with no per-page edit (issue #31), a store that lags the HTML
			// (SMW's ParserCachePurgeJob re-parses the page to new rows but never runs
			// LinksUpdateComplete), and replica lag. populateFromParse reads the current
			// ParserOutput and schedules a deferred aggrid_data rebuild, so later requests hit
			// the store. A token absent from the current parse too (HTML older than the page's
			// current content) is a 404: no other grid's rows are a safe substitute.
			if ( $rows === null ) {
				try {
					$extracted = $this->populator->populateFromParse( $pageid );
				} catch ( ParseBusyException ) {
					throw new LocalizedHttpException( new MessageValue( 'aggrid-rest-busy' ), 503 );
				}
				// array_key_exists (not truthiness) so a real zero-row grid serves [] rather than 404ing.
				if ( $extracted !== null && array_key_exists( $token, $extracted['inline'] ) ) {
					$rows = $extracted['inline'][$token]['rows'];
				}
			}
		}
		if ( $rows === null ) {
			throw new LocalizedHttpException(
				new MessageValue( 'rest-nonexistent-title', [ $title->getPrefixedText() ] ),
				404
			);
		}

		$response = $this->getResponseFactory()->createJson( [ 'rows' => $rows ] );

		$anonCanRead = $this->permissionManager->userCan(
			'read', $this->userFactory->newAnonymous(), $title
		);
		if ( !$anonCanRead ) {
			$response->setHeader( 'Cache-Control', 'private, max-age=0' );
		} else {
			// The URL's token is the hash of exactly these rows, so this URL can only ever serve
			// them: safe to cache at the anon/CDN edge.
			$policy = $this->cachePolicyResolver->forSource( 'inline' );
			$response->setHeader( 'Cache-Control', $policy->toPublicCacheControl() );
		}
		return $response;
	}

	/**
	 * @inheritDoc
	 */
	public function getParamSettings() {
		return [
			'pageid' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'token' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			// Only in the legacy route's path; ignored (see the class doc).
			'index' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false,
			],
		];
	}
}
