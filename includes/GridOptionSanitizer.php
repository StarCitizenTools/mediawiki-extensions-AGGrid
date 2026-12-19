<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AGGrid;

/**
 * Removes the author-supplied gridOptions that would let a wikitext author run script in every
 * reader's browser (stored XSS):
 *
 * - options AG Grid renders as HTML rather than text;
 * - options AG Grid accepts as a string expression, which its expression service compiles into
 *   a function with `new Function`. A function can't cross from Lua, so from wikitext these
 *   options can only carry such an expression.
 *
 * Neither has a safe use from wikitext: custom cell/header HTML and value logic come from JS
 * registered through the ext.aggrid.register hook (trusted site JS), which the client applies
 * after this strip.
 *
 * Re-check both key lists when the vendored AG Grid bundle is upgraded — a new version may add
 * options that take an HTML string or an expression.
 */
final class GridOptionSanitizer {

	/** Keys whose value AG Grid renders as HTML, anywhere in the options tree. */
	private const HTML_OPTION_KEYS = [
		'overlayNoRowsTemplate' => true,
		'overlayLoadingTemplate' => true,
		'icons' => true,
		'template' => true,
	];

	/**
	 * Keys whose string value AG Grid evaluates as JavaScript, anywhere in the options tree.
	 * cellClassRules and rowClassRules map class names to expressions. enableCellExpressions
	 * makes AG Grid evaluate every cell value that starts with "=", so it goes even though
	 * rowData stays.
	 */
	private const EXPRESSION_OPTION_KEYS = [
		'valueGetter' => true,
		'valueFormatter' => true,
		'valueParser' => true,
		'valueSetter' => true,
		'filterValueGetter' => true,
		'headerValueGetter' => true,
		'cellClassRules' => true,
		'rowClassRules' => true,
		'enableCellExpressions' => true,
	];

	/** Every key strip() removes. */
	private const UNSAFE_OPTION_KEYS = self::HTML_OPTION_KEYS + self::EXPRESSION_OPTION_KEYS;

	/**
	 * Recursively remove the HTML-string and expression option keys. `rowData` is left
	 * untouched: its values are cell data, and a field may share a name with a stripped option.
	 *
	 * @param array $options gridOptions (or a nested fragment).
	 * @return array
	 */
	public static function strip( array $options ): array {
		$clean = [];
		foreach ( $options as $key => $value ) {
			if ( isset( self::UNSAFE_OPTION_KEYS[$key] ) ) {
				continue;
			}
			if ( $key === 'rowData' || !is_array( $value ) ) {
				$clean[$key] = $value;
				continue;
			}
			$clean[$key] = self::strip( $value );
		}
		return $clean;
	}
}
