<?php
/**
 * Focused regression coverage for the News Wire archive filter markup.
 * NewsWireFiltersJsTest.js covers what the script does with it.
 *
 * Run with: php tests/smoke-news-wire-filters.php
 */

$template = file_get_contents( dirname( __DIR__ ) . '/templates/archive-news_wire.php' );
$script   = file_get_contents( dirname( __DIR__ ) . '/assets/news-wire.js' );

function expect_filter( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

expect_filter( false !== strpos( $template, '<form class="festival-filter-controls"' ), 'Filters must use a form for no-JS submission.' );
expect_filter( false !== strpos( $template, 'method="get"' ), 'The filter form must preserve query-parameter behavior.' );

foreach ( array( 'festival', 'location' ) as $filter ) {
	expect_filter( false !== strpos( $template, 'for="' . $filter . '-filter"' ), ucfirst( $filter ) . ' select must have a visible label.' );
	expect_filter( false !== strpos( $template, 'id="' . $filter . '-filter" name="' . $filter . '"' ), ucfirst( $filter ) . ' select must submit its established query parameter.' );
	expect_filter( false === strpos( $template, 'id="' . $filter . '-search' ), ucfirst( $filter ) . ' must not render a second field for the script to reveal.' );
}

expect_filter( false !== strpos( $template, "selected( \$current_festival, \$festival['slug'], false )" ), 'Festival preselection must render server-side.' );
expect_filter( false !== strpos( $template, 'selected( $current_location, $location->slug, false )' ), 'Location preselection must render server-side.' );
expect_filter( false === strpos( $script, 'window.location.href' ), 'JavaScript must not replace native form navigation.' );

print "News Wire filter accessibility smoke test passed.\n";
