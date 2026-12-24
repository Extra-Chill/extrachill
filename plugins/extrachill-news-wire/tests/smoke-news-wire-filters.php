<?php
/**
 * Focused coverage for the items News Wire adds to the theme's filter bar.
 * NewsWireArchiveTemplateTest.php covers the rendered archive.
 *
 * Run with: php tests/smoke-news-wire-filters.php
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Term {
	public function __construct( public string $slug, public string $name ) {}
}

$is_wire_archive = true;
$request         = array();
$terms           = array(
	'festival' => array( new WP_Term( 'bonnaroo', 'Bonnaroo' ) ),
	'location' => array( new WP_Term( 'ohio', 'Ohio' ) ),
);

function add_filter() {}
function __( $text ) { return $text; }
function is_post_type_archive() { return $GLOBALS['is_wire_archive']; }
function get_post_type_archive_link() { return 'https://wire.example.test/news/'; }
function get_query_var( $name ) { return $GLOBALS['request'][ $name ] ?? ''; }
function get_search_query() { return $GLOBALS['request']['s'] ?? ''; }
function get_terms( $args ) { return $GLOBALS['terms'][ $args['taxonomy'] ]; }
function get_term_by( $field, $slug ) { return 'quiet-fest' === $slug ? new WP_Term( $slug, 'Quiet Fest' ) : false; }

require dirname( __DIR__ ) . '/includes/core/filter-bar.php';

function expect_filter( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$theme_items = array(
	array( 'type' => 'dropdown', 'id' => 'filter-bar-child-terms', 'name' => 'child_term_redirect' ),
	array( 'type' => 'dropdown', 'id' => 'filter-bar-sort', 'name' => 'sort' ),
	array( 'type' => 'search', 'id' => 'filter-bar-search', 'name' => 's' ),
);

$items = ec_news_wire_filter_bar_items( $theme_items );
expect_filter( array( 'festival', 'location', 'sort', 's' ) === array_column( $items, 'name' ), 'Festival and Location must come before sort and search, without the sub-location dropdown.' );
expect_filter( array( '' => 'All Festivals', 'bonnaroo' => 'Bonnaroo' ) === $items[0]['options'], 'Festival must list "All" first, then the festivals with stories.' );
expect_filter( array( '' => 'All Locations', 'ohio' => 'Ohio' ) === $items[1]['options'], 'Location must list "All" first, then the locations with stories.' );
foreach ( array( $items[0], $items[1] ) as $item ) {
	expect_filter( true === $item['searchable'] && '' !== $item['label'], 'Both filters must opt in to type-to-find with a label.' );
	expect_filter( '' === $item['current'], 'Nothing is selected without a filter.' );
}

// Existing filtered URLs preselect their terms and offer a reset.
$request = array( 'festival' => 'bonnaroo', 'location' => 'ohio' );
$items   = ec_news_wire_filter_bar_items( $theme_items );
expect_filter( 'bonnaroo' === $items[0]['current'] && 'ohio' === $items[1]['current'], 'The request must preselect both filters.' );
expect_filter( array( 'type' => 'reset', 'url' => 'https://wire.example.test/news/' ) === end( $items ), 'An active filter must add a reset link.' );

$request = array( 'festival' => 'quiet-fest' );
$items   = ec_news_wire_filter_bar_items( $theme_items );
expect_filter( 'Quiet Fest' === $items[0]['options']['quiet-fest'], 'A linked festival without stories must still show its name.' );

$request = array( 's' => 'lineup' );
$items   = ec_news_wire_filter_bar_items( $theme_items );
expect_filter( 'reset' === end( $items )['type'], 'A search must add a reset link.' );

// No terms: no empty dropdown.
$request           = array();
$terms['location'] = array();
expect_filter( array( 'festival', 'sort', 's' ) === array_column( ec_news_wire_filter_bar_items( $theme_items ), 'name' ), 'A filter with no choices must be left out.' );

expect_filter( 'https://wire.example.test/news/' === ec_news_wire_filter_bar_form_action( '/news/page/3/' ), 'Filters must submit to the first page.' );
$is_wire_archive = false;
expect_filter( ec_news_wire_filter_bar_items( $theme_items ) === $theme_items, 'Other pages must keep their items.' );
expect_filter( '/shop/' === ec_news_wire_filter_bar_form_action( '/shop/' ), 'Other pages must keep their form action.' );

print "News Wire filter bar smoke test passed.\n";
