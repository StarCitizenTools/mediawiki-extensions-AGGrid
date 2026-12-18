<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid\Tests\Unit;

use MediaWiki\Extension\AGGrid\Service\ContentKeySet;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\AGGrid\Service\ContentKeySet
 */
class ContentKeySetTest extends MediaWikiUnitTestCase {

	public static function provideDiffers(): iterable {
		yield 'both empty' => [ [], [], false ];
		yield 'same keys' => [ [ 'a', 'b' ], [ 'a', 'b' ], false ];
		yield 'order ignored' => [ [ 'b', 'a' ], [ 'a', 'b' ], false ];
		yield 'stored repeats ignored (0.8.0 layout)' => [ [ 'a', 'a', 'b' ], [ 'a', 'b' ], false ];
		yield 'key added' => [ [ 'a' ], [ 'a', 'b' ], true ];
		yield 'key removed' => [ [ 'a', 'b' ], [ 'a' ], true ];
		yield 'key replaced' => [ [ 'a' ], [ 'b' ], true ];
		yield 'all removed' => [ [ 'a' ], [], true ];
	}

	/**
	 * @dataProvider provideDiffers
	 */
	public function testDiffers( array $stored, array $incoming, bool $expected ): void {
		$this->assertSame( $expected, ContentKeySet::differs( $stored, $incoming ) );
	}
}
