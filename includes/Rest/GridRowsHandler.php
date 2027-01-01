<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Rest;

use MediaWiki\Extension\AGGrid\DataSource\CachePolicyResolver;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\GridDataStore;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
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
	use GridHandlerTrait;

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
		$outdated = false;
		if ( GridRenderer::isContentKey( $token ) ) {
			$rows = $this->store->getRows( $pageid, $token );
			// Not stored: re-derive from the page's CURRENT parse. This covers a grid added via a
			// transcluded template with no per-page edit (issue #31), a store that lags the HTML
			// (SMW's ParserCachePurgeJob re-parses the page to new rows but never runs
			// LinksUpdateComplete), and replica lag. populateFromParse reads the current
			// ParserOutput and schedules a deferred aggrid_data rebuild, so later requests hit
			// the store.
			if ( $rows === null ) {
				$extracted = $this->populateOrThrow( $pageid );
				$inline = $extracted['inline'] ?? [];
				if ( isset( $inline[$token] ) ) {
					$rows = $inline[$token]['rows'];
				} elseif (
					count( $inline ) === 1 &&
					$this->getValidatedParams()['revid'] === $title->getLatestRevID()
				) {
					// The HTML (e.g. from a CDN) is older than the data behind its grid. The page has
					// not been edited since, so the token means its only inline grid: serve the current
					// rows. An old revision, or a page with more grids, stays a 404 rather than risk
					// showing the wrong data.
					$rows = reset( $inline )['rows'];
					$outdated = true;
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

		if ( $outdated ) {
			$response->setHeader( 'Cache-Control', 'no-store' );
		} elseif ( !$this->permissionManager->userCan( 'read', $this->userFactory->newAnonymous(), $title ) ) {
			$response->setHeader( 'Cache-Control', 'private, max-age=0' );
		} else {
			// The URL's token is the hash of exactly these rows: safe to cache at the anon/CDN edge.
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
			// The page revision the client's HTML shows. Only used when the token is outdated.
			'revid' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false,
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
