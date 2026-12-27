<?php
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI test script, not plugin runtime.
/**
 * Source-level regression coverage for header and submit search icon colors.
 *
 * Run with: php tests/header-search-icon-color.php
 *
 * @package ExtraChill
 */

$css = file_get_contents( dirname( __DIR__ ) . '/style.css' );
if ( false === $css ) {
	fwrite( STDERR, "FAIL: Cannot read style.css.\n" );
	exit( 1 );
}

$css = preg_replace( '~/\*.*?\*/~s', '', $css );

/** Return declarations for an exact selector, including grouped selectors. */
function search_icon_declarations( $css, $selector ) {
	$declarations = '';
	preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
	foreach ( $rules as $rule ) {
		$selectors = array_map( 'trim', explode( ',', $rule[1] ) );
		if ( in_array( $selector, $selectors, true ) ) {
			$declarations .= $rule[2];
		}
	}
	return $declarations;
}

/** Fail independently of PHP's assertion configuration. */
function require_search_icon_declaration( $css, $selector, $property, $value ) {
	$declarations = search_icon_declarations( $css, $selector );
	$pattern      = '/(?:^|;)\s*' . preg_quote( $property, '/' ) . '\s*:\s*' . preg_quote( $value, '/' ) . '\s*(?:;|$)/i';
	if ( ! preg_match( $pattern, $declarations ) ) {
		fwrite( STDERR, "FAIL: $selector must declare $property: $value.\n" );
		exit( 1 );
	}
}

require_search_icon_declaration( $css, '.search-icon', 'color', 'var(--header-text-color)' );
require_search_icon_declaration( $css, '.search-icon svg', 'fill', 'currentColor' );
require_search_icon_declaration( $css, '.search-icon:hover svg', 'fill', 'var(--accent)' );
require_search_icon_declaration( $css, '.search-icon:focus svg', 'fill', 'var(--accent)' );
require_search_icon_declaration( $css, '.search-icon.menu-open svg', 'transform', 'rotate(45deg)' );

/*
 * The submit button has no .search-icon class: its SVG follows the primary
 * button text color rather than receiving the header-specific color.
 */
require_search_icon_declaration( $css, '.ec-icon', 'fill', 'currentColor' );
require_search_icon_declaration( $css, '.header-search-panel .search-wrap button svg', 'fill', 'currentColor' );

// A delayed visibility would leave the field hidden when it is focused, and browsers ignore that focus.
require_search_icon_declaration( $css, '.header-search-panel.is-visible', 'transition', 'opacity 0.3s ease' );
require_search_icon_declaration( $css, '.error-404 .search-wrap button svg', 'fill', 'currentColor' );
require_search_icon_declaration( $css, 'button.button-primary', 'color', 'var(--button-primary-text-color)' );

// The deprecated variants must receive exactly the same declarations, including hover.
foreach ( array( 'primary', 'secondary', 'tertiary' ) as $index => $variant ) {
	foreach ( array( '', 'a', 'input', 'button' ) as $element ) {
		foreach ( array( '', ':hover' ) as $state ) {
			$semantic     = $element . '.button-' . $variant . $state;
			$legacy       = $element . '.button-' . ( $index + 1 ) . $state;
			$rules        = search_icon_declarations( $css, $semantic );
			$legacy_rules = search_icon_declarations( $css, $legacy );
			if ( '' === $rules || $rules !== $legacy_rules ) {
				fwrite( STDERR, "FAIL: $legacy must match $semantic.\n" );
				exit( 1 );
			}
		}
	}
}

require_search_icon_declaration( $css, 'button.button-primary:hover', 'background-color', 'var(--button-primary-hover-bg)' );

$templates = array(
	'inc/components/ui-nav.php'         => 'search-icon header-right-icon',
	'inc/core/templates/searchform.php' => 'button-primary button-medium',
);
foreach ( $templates as $path => $classes ) {
	$template = file_get_contents( dirname( __DIR__ ) . '/' . $path );
	if ( false === $template || false === strpos( $template, 'class="' . $classes . '"' ) ) {
		fwrite( STDERR, "FAIL: Expected distinct header/submit classes in $path.\n" );
		exit( 1 );
	}
}

echo "Header search icon follows header text and preserves interactions; submit icons follow primary button text.\n";
