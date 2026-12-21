<?php
// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI test script, not theme runtime.
/**
 * Source-level coverage for the centered phone masthead.
 *
 * Run with: php tests/phone-header-layout.php
 *
 * @package ExtraChill
 */

$css = (string) preg_replace( '~/\*.*?\*/~s', '', (string) file_get_contents( dirname( __DIR__ ) . '/style.css' ) );

$checks = array(
	'The phone masthead is a three-column grid with equal sides, at the specificity of the base flex rule.' => '/@media \(max-width: 767px\) \{\s*header#masthead\.site-header \{[^}]*display: grid;[^}]*grid-template-columns: minmax\(0, 1fr\) auto minmax\(0, 1fr\);/',
	'The logo sits in the center column.'     => '/#masthead > \.site-branding \{\s*grid-area: 1 \/ 2;/',
	'Account and bell share the left column.' => '/#masthead > \.user-avatar-container,\s*#masthead > \.notification-bell-icon \{\s*grid-area: 1 \/ 1;/',
	'Search and cart share the right column.' => '/#masthead > \.search-icon,\s*#masthead > \.cart-icon \{\s*grid-area: 1 \/ 3;/',
);

foreach ( $checks as $message => $pattern ) {
	if ( ! preg_match( $pattern, $css ) ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

echo "PASS: phone header layout\n";
