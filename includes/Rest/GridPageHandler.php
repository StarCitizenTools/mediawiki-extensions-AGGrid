<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Rest;

use MediaWiki\Extension\AGGrid\DataSource\BackendRegistry;
use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\SourceSpecStore;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use RuntimeException;
use Wikimedia\Message\MessageValue;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * GET /aggrid/v0/grid/{pageid}/{token}/page
 *
 * Serves a single offset page of a backend-source grid for AG Grid's server-side row model.
 *
 * Mirrors {@see GridRowsHandler} (the inline endpoint): resolves the stored source spec by
 * page and content key, dispatches to the matching backend data source via the registry, and
 * returns { rows, total } with a cache header gated on anonymous readability.
 *
 * Also routed as /aggrid/v0/grid/{pageid}/{token}/{index}/page for clients of AGGrid 0.8.0
 * and earlier; the index is ignored (see {@see GridRowsHandler}).
 */
class GridPageHandler extends SimpleHandler {

	use BackendHandlerTrait;

	private const SIZE_MIN = 1;
	private const SIZE_MAX = 200;
	private const SIZE_DEFAULT = 50;

	public function __construct(
		private readonly BackendRegistry $registry,
		private readonly SourceSpecStore $specStore,
		private readonly PermissionManager $permissionManager,
		private readonly TitleFactory $titleFactory,
		private readonly UserFactory $userFactory,
		private readonly GridDataPopulator $populator
	) {
	}

	/**
	 * @param int $pageid Wiki page ID that owns the grid.
	 * @param string $token The grid's content key (sha1 of its query spec): the lookup and cache key.
	 * @param int|null $index Positional index from the legacy route; ignored.
	 * @return Response
	 */
	public function run( int $pageid, string $token, ?int $index = null ): Response {
		$title = $this->resolveTitleOrThrow( $pageid );
		$this->assertCanRead( $title );

		$source = $this->resolveSource( $pageid, $token, $title );
		$dataSource = $this->resolveDataSource( $source, $title );

		$params = $this->getValidatedParams();

		$offset = max( 0, (int)( $params['offset'] ?? 0 ) );

		$sortModel = $this->decodeModel( (string)( $params['sort'] ?? '' ) );
		$filterModel = $this->decodeModel( (string)( $params['filter'] ?? '' ) );

		$size = (int)( $params['size'] ?? self::SIZE_DEFAULT );
		$size = max( self::SIZE_MIN, min( self::SIZE_MAX, $size ) );

		$quickSearch = (string)( $params['q'] ?? '' );

		try {
			// Pass the resolved spec so the data source serves from it directly rather than
			// re-reading the store — which, on a lazy-populate self-heal (issue #31), would
			// miss the still-deferred write.
			$page = $dataSource->getPage(
				$pageid, $token, $offset, $sortModel, $filterModel, $size, $quickSearch, $source['spec']
			);
		} catch ( RuntimeException ) {
			// Do not leak the backend exception message or stack to the client.
			throw new LocalizedHttpException( new MessageValue( 'aggrid-rest-query-failed' ), 400 );
		}

		$response = $this->getResponseFactory()->createJson( [
			'rows' => $page->getRows(),
			'total' => $page->getTotal(),
		] );

		$this->applyCachePolicy( $response, $title, $dataSource->getCachePolicy() );
		return $response;
	}

	/**
	 * Decode a JSON-encoded AG Grid sort/filter model, falling back to an empty array.
	 */
	private function decodeModel( string $json ): array {
		if ( $json === '' ) {
			return [];
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/** @inheritDoc */
	public function getParamSettings(): array {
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
			'offset' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => 0,
			],
			'sort' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
			],
			'filter' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
			],
			'q' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => '',
			],
			'size' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => self::SIZE_DEFAULT,
			],
		];
	}
}
