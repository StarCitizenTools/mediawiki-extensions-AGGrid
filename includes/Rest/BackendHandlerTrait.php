<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Rest;

use InvalidArgumentException;
use MediaWiki\Extension\AGGrid\DataSource\BackendDataSource;
use MediaWiki\Extension\AGGrid\DataSource\BackendRegistry;
use MediaWiki\Extension\AGGrid\DataSource\CachePolicy;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\GridRenderer;
use MediaWiki\Extension\AGGrid\Service\ParseBusyException;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use Wikimedia\Message\MessageValue;

/**
 * Shared helpers for REST handlers that resolve a backend grid source.
 *
 * Both {@see GridPageHandler} and {@see GridValuesHandler} need to:
 *  1. Resolve a Title from a page ID (404 on miss).
 *  2. Assert the requester can read it (403).
 *  3. Load the stored source spec by (pageId, content key) (404 on null).
 *  4. Resolve the BackendDataSource from the registry (404 on unknown type).
 *  5. Set the Cache-Control header based on anonymous readability.
 *
 * Consumers must expose $registry, $specStore, $populator, $permissionManager,
 * $titleFactory, and $userFactory as properties (injected via the constructor).
 * They must also implement getAuthority() and getResponseFactory()
 * (provided by {@see SimpleHandler}).
 *
 * @property BackendRegistry $registry
 * @property SourceSpecStore $specStore
 * @property GridDataPopulator $populator
 * @property PermissionManager $permissionManager
 * @property TitleFactory $titleFactory
 * @property UserFactory $userFactory
 * @method \MediaWiki\Permissions\Authority getAuthority()
 */
trait BackendHandlerTrait {

	/**
	 * Resolve a Title from a page ID, throwing 404 if it does not exist.
	 */
	private function resolveTitleOrThrow( int $pageid ): Title {
		/** @var TitleFactory $titleFactory */
		$title = $this->titleFactory->newFromID( $pageid );
		if ( !$title ) {
			throw new LocalizedHttpException( new MessageValue( 'rest-nonexistent-title' ), 404 );
		}
		return $title;
	}

	/**
	 * Assert the current requester has read access to $title, throwing 403 otherwise.
	 */
	private function assertCanRead( Title $title ): void {
		if ( !$this->getAuthority()->authorizeRead( 'read', $title ) ) {
			throw new LocalizedHttpException(
				new MessageValue( 'rest-permission-denied-title', [ $title->getPrefixedText() ] ),
				403
			);
		}
	}

	/**
	 * Load the stored source spec for (pageId, token), throwing 404 on null, or 503 when
	 * finding it needs a parse that too many requests already wait for.
	 *
	 * The token is the grid's content key (the sha1 of its query spec). It is the only
	 * lookup key: the positional index the legacy route carries is ignored, because old
	 * placeholders hold the same spec-hash token.
	 *
	 * @return array The spec array from SourceSpecStore::getSource().
	 */
	private function resolveSource( int $pageid, string $token, Title $title ): array {
		/** @var SourceSpecStore $specStore */
		// Anything but a content key names no grid; 404 without touching the store or parser.
		$source = null;
		if ( GridRenderer::isContentKey( $token ) ) {
			$source = $this->specStore->getSource( $pageid, $token );
			if ( $source === null ) {
				// Store miss: a backend grid added via a transcluded template (no per-page
				// edit) was never flushed to aggrid_source — see issue #31. Repopulate from
				// the page's current parse and use the queued spec for this request.
				try {
					$extracted = $this->populator->populateFromParse( $pageid );
				} catch ( ParseBusyException ) {
					throw new LocalizedHttpException( new MessageValue( 'aggrid-rest-busy' ), 503 );
				}
				if ( $extracted !== null && array_key_exists( $token, $extracted['source'] ) ) {
					$grid = $extracted['source'][$token];
					// Match SourceSpecStore::getSource()'s shape (the extracted spec also
					// carries a 'hash' the downstream consumers do not read).
					$source = [ 'source' => $grid['source'], 'spec' => $grid['spec'] ];
				}
			}
		}
		if ( $source === null ) {
			throw new LocalizedHttpException(
				new MessageValue( 'rest-nonexistent-title', [ $title->getPrefixedText() ] ),
				404
			);
		}
		return $source;
	}

	/**
	 * Resolve the BackendDataSource for the given spec, throwing 404 on unknown/unavailable type.
	 */
	private function resolveDataSource( array $source, Title $title ): BackendDataSource {
		/** @var BackendRegistry $registry */
		try {
			return $this->registry->get( $source['source'] )->getDataSource();
		} catch ( InvalidArgumentException ) {
			throw new LocalizedHttpException(
				new MessageValue( 'rest-nonexistent-title', [ $title->getPrefixedText() ] ),
				404
			);
		}
	}

	/**
	 * Set the Cache-Control header based on whether the anonymous user can read $title.
	 */
	private function applyCachePolicy( Response $response, Title $title, CachePolicy $policy ): void {
		/** @var PermissionManager $permissionManager */
		/** @var UserFactory $userFactory */
		$anonCanRead = $this->permissionManager->userCan(
			'read', $this->userFactory->newAnonymous(), $title
		);
		if ( !$anonCanRead ) {
			$response->setHeader( 'Cache-Control', 'private, max-age=0' );
			return;
		}
		$response->setHeader( 'Cache-Control', $policy->toPublicCacheControl() );
	}
}
