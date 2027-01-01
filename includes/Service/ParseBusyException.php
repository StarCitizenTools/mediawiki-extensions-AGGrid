<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Service;

use RuntimeException;

/**
 * Thrown when a page could not be parsed because PoolCounter's queue for it was full or
 * the wait timed out. Temporary, unlike a page that has no obtainable parse.
 */
class ParseBusyException extends RuntimeException {
}
