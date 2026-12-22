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
	'The account sits alone on the left.'     => '/#masthead > \.user-avatar-container \{\s*grid-area: 1 \/ 1;/',
	'Search, bell and cart share the right.'  => '/#masthead > \.search-icon,\s*#masthead > \.notification-bell-icon,\s*#masthead > \.cart-icon \{\s*grid-area: 1 \/ 3;/',
	'An empty cart hides beside the bell.'    => '/\.notification-bell-icon ~ \.cart-icon\.is-empty \{\s*display: none;/',
);

foreach ( $checks as $message => $pattern ) {
	if ( ! preg_match( $pattern, $css ) ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

echo "PASS: phone header layout\n";
