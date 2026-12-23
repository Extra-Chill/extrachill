<?php
// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI test script, not plugin runtime.
/**
 * Source-level regression coverage for the sticky header.
 *
 * The masthead and the secondary header pin together inside
 * .site-header-sticky. A body overflow of hidden turns <body> into a scroll
 * container and silently disables position: sticky, so body must use clip.
 *
 * Run with: php tests/sticky-header.php
 *
 * @package ExtraChill
 */

$theme  = dirname( __DIR__ );
$css    = file_get_contents( $theme . '/style.css' );
$header = file_get_contents( $theme . '/header.php' );
if ( false === $css || false === $header ) {
	fwrite( STDERR, "FAIL: Cannot read style.css or header.php.\n" );
	exit( 1 );
}

$css = preg_replace( '~/\*.*?\*/~s', '', $css );

/** Fail independently of PHP's assertion configuration. */
function sticky_header_require( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

/** Return declarations for an exact selector, including grouped and nested rules. */
function sticky_header_declarations( $css, $selector ) {
	$declarations = '';
	preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
	foreach ( $rules as $rule ) {
		$selectors = array_map( 'trim', explode( ',', $rule[1] ) );
		if ( in_array( $selector, $selectors, true ) ) {
			$declarations .= $rule[2] . ';';
		}
	}
	return $declarations;
}

/** Whether a selector declares property: value. */
function sticky_header_declares( $css, $selector, $property, $value ) {
	$pattern = '/(?:^|;)\s*' . preg_quote( $property, '/' ) . '\s*:\s*' . preg_quote( $value, '/' ) . '\s*(?:;|$)/i';
	return (bool) preg_match( $pattern, sticky_header_declarations( $css, $selector ) );
}

// Markup: one sticky wrapper holds the masthead and the secondary header hook.
$wrapper_open  = strpos( $header, '<div class="site-header-sticky">' );
$masthead      = strpos( $header, '<header id="masthead"' );
$after_header  = strpos( $header, "do_action( 'extrachill_after_header' )" );
$wrapper_close = strpos( $header, '</div><!-- .site-header-sticky -->' );
sticky_header_require( false !== $wrapper_open && false !== $masthead && false !== $after_header && false !== $wrapper_close, 'header.php must render .site-header-sticky, #masthead and extrachill_after_header.' );
sticky_header_require( $wrapper_open < $masthead && $masthead < $after_header && $after_header < $wrapper_close, '.site-header-sticky must wrap #masthead and extrachill_after_header.' );
sticky_header_require( $wrapper_close < strpos( $header, '<main' ), '.site-header-sticky must close before <main>.' );

// Sticky behavior stays gated by the existing sticky-header body class.
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .site-header-sticky', 'position', 'sticky' ), 'body.sticky-header .site-header-sticky must be position: sticky.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .site-header-sticky', 'top', '0' ), 'body.sticky-header .site-header-sticky must pin at top: 0.' );
sticky_header_require( sticky_header_declares( $css, 'body.admin-bar.sticky-header .site-header-sticky', 'top', 'var(--wp-admin--admin-bar--height, 0px)' ), 'The sticky header must offset below the admin bar.' );
sticky_header_require( ! sticky_header_declares( $css, 'body.sticky-header #masthead', 'position', 'sticky' ), 'Stickiness belongs to .site-header-sticky, not #masthead alone.' );

// Body overflow must never create a scroll container.
foreach ( array( 'body', 'body.search-overlay-open' ) as $selector ) {
	$declarations = sticky_header_declarations( $css, $selector );
	sticky_header_require( ! preg_match( '/overflow(?:-x|-y)?\s*:\s*(?:hidden|auto|scroll)/i', $declarations ), "$selector overflow must use clip so the sticky header keeps working." );
}
sticky_header_require( sticky_header_declares( $css, 'body', 'overflow-x', 'clip' ), 'body must clip horizontal overflow.' );
sticky_header_require( sticky_header_declares( $css, 'html:has(> body.search-overlay-open)', 'overflow', 'hidden' ), 'The search overlay must lock scroll on the root element.' );

// Compact mobile header.
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header p.site-title', 'margin', 'var(--spacing-xs) 0' ), 'The pinned mobile header must use compact title spacing.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .secondary-header', 'padding-top', 'var(--spacing-xs)' ), 'The pinned mobile secondary header must use compact padding.' );

// Phones: the masthead stays; the secondary header hides on scroll down.
$marker = strpos( $header, 'extrachill_ui_header_scroll()' );
sticky_header_require( false !== $marker && $after_header < $marker && $marker < $wrapper_close, 'The scroll marker must be a child of .site-header-sticky.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .is-scrolled-away .secondary-header', 'transform', 'translateY(-100%)' ), 'The secondary header must tuck behind the masthead.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .is-scrolled-away .secondary-header:has(:focus-visible)', 'transform', 'none' ), 'Keyboard focus must reveal the secondary header.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header #masthead', 'position', 'relative' ), 'The masthead must stack above the sliding secondary header.' );
sticky_header_require( sticky_header_declares( $css, 'body.sticky-header .site-header-sticky.is-scrolled-away', 'pointer-events', 'none' ), 'The vacated space must not block taps.' );
foreach ( array( '#masthead', 'body.sticky-header #masthead', 'body.sticky-header .site-header-sticky', 'body.sticky-header .site-header-sticky.is-scrolled-away' ) as $selector ) {
	sticky_header_require( ! preg_match( '/(?:^|;)\s*(?:transform|will-change|filter)\s*:/', sticky_header_declarations( $css, $selector ) ), "$selector must stay pinned and must not become the containing block of the fixed search overlay." );
}

echo "PASS: sticky header\n";
