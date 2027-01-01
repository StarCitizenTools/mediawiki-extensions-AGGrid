<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Rest;

use MediaWiki\Extension\AGGrid\Service\GridDataPopulator;
use MediaWiki\Extension\AGGrid\Service\ParseBusyException;
use MediaWiki\Rest\LocalizedHttpException;
use Wikimedia\Message\MessageValue;

/**
 * Shared by every REST handler that serves a grid.
 *
 * @property GridDataPopulator $populator
 */
trait GridHandlerTrait {

	/**
	 * Get the page's grids from its current parse, throwing 503 when too many requests
	 * already wait for that parse. The client retries a 503.
	 *
	 * @return array{inline: array<string,array>, source: array<string,array>}|null
	 *   See {@see GridDataPopulator::populateFromParse()}.
	 */
	private function populateOrThrow( int $pageid ): ?array {
		try {
			return $this->populator->populateFromParse( $pageid );
		} catch ( ParseBusyException ) {
			throw new LocalizedHttpException( new MessageValue( 'generic-pool-error' ), 503 );
		}
	}
}
