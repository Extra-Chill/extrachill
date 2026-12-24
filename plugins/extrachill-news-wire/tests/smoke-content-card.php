<?php
/**
 * Focused smoke coverage for News Wire card media and badges.
 *
 * Run with: php tests/smoke-content-card.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'EC_NEWS_WIRE_TOPIC_TAXONOMY', 'wire_topic' );

$has_featured_image = false;

function the_ID() {
	echo '42';
}

function post_class( $class ) {
	echo 'class="' . $class . '"';
}

function has_post_thumbnail() {
	global $has_featured_image;
	return $has_featured_image;
}

function the_permalink() {
	echo 'https://wire.example.test/story';
}

function get_permalink() {
	return 'https://wire.example.test/story';
}

function the_title_attribute() {
	echo 'Test Festival Story';
}

function the_post_thumbnail( $size ) {
	echo '<img src="https://wire.example.test/image.jpg" alt="Original image alt" data-size="' . $size . '">';
}

// The theme's real badge code runs against these WordPress doubles.
$story_terms = array();
$term_orders = array();

function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args );
}

function get_post_type() {
	return 'news_wire';
}

function get_object_taxonomies() {
	return array( 'wire_topic', 'artist', 'festival', 'location', 'venue', 'genre' );
}

function get_taxonomy( $taxonomy ) {
	return (object) array( 'sort' => 'artist' === $taxonomy );
}

function get_the_terms( $post_id, $taxonomy ) {
	global $story_terms;
	return $story_terms[ $taxonomy ] ?? false;
}

function get_term_link( $term ) {
	return 'https://wire.example.test/' . $term->taxonomy . '/' . $term->slug . '/';
}

function is_wp_error() {
	return false;
}

function apply_filters( $hook, $value ) {
	return $value;
}

function sanitize_html_class( $value ) {
	return $value;
}

function wp_kses_post( $value ) {
	return $value;
}

// Answers only the theme's stored term order query.
$wpdb = new class() {
	public $term_relationships = 'term_relationships';
	public $term_taxonomy      = 'term_taxonomy';

	public function prepare( $query, $post_id, $taxonomy ) {
		return $taxonomy;
	}

	public function get_results( $taxonomy ) {
		global $story_terms, $term_orders;
		$rows = array();
		foreach ( $story_terms[ $taxonomy ] as $term ) {
			$rows[] = (object) array(
				'term_taxonomy_id' => $term->term_taxonomy_id,
				'term_order'       => $term_orders[ $term->name ] ?? 0,
			);
		}
		return $rows;
	}
};

require_once dirname( __DIR__, 3 ) . '/themes/extrachill/inc/core/templates/taxonomy-badges.php';
require_once dirname( __DIR__ ) . '/includes/card-badges.php';

function get_the_ID() {
	return 42;
}

function the_title( $before, $after ) {
	echo $before . 'Test Festival Story' . $after;
}

function esc_url( $value ) {
	return $value;
}

function get_post_time() {
	return 1000;
}

function current_time() {
	return 2000;
}

function get_the_date( $format = '' ) {
	return DATE_W3C === $format ? '2026-08-14T12:00:00+00:00' : 'August 14, 2026 at 12:00pm';
}

function esc_attr( $value ) {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

function human_time_diff() {
	return '17 mins';
}

function esc_html( $value ) {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

function get_the_excerpt() {
	return 'A focused card excerpt.';
}

function wp_trim_words( $text ) {
	return $text;
}

function expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Render a card.
 *
 * @param bool                   $with_image Whether the story has a featured image.
 * @param array<string,string[]> $terms      Term names by taxonomy, in get_the_terms() (name) order.
 * @param array<string,int>      $orders     Stored term order by term name.
 */
function render_card( $with_image, array $terms = array(), array $orders = array() ) {
	global $has_featured_image, $story_terms, $term_orders;
	static $next_id = 1;

	$has_featured_image = $with_image;
	$term_orders        = $orders;
	$story_terms        = array();
	foreach ( $terms as $taxonomy => $names ) {
		foreach ( $names as $name ) {
			$id                         = $next_id++;
			$story_terms[ $taxonomy ][] = (object) array(
				'term_id'          => $id,
				'term_taxonomy_id' => $id,
				'taxonomy'         => $taxonomy,
				'slug'             => strtolower( str_replace( ' ', '-', $name ) ),
				'name'             => $name,
				'count'            => 1,
			);
		}
	}

	ob_start();
	require dirname( __DIR__ ) . '/templates/content-card.php';
	return ob_get_clean();
}

function badge_labels( $card ) {
	preg_match_all( '/<a href="[^"]+" class="taxonomy-badge [^"]+">([^<]*)<\/a>/', $card, $matches );
	return $matches[1];
}

function expect_badges( array $expected, $card, $message ) {
	$actual = badge_labels( $card );
	expect( $expected === $actual, $message . ' Got: ' . implode( ', ', $actual ) );
}

$festival_terms = array(
	'location'   => array( 'Austin', 'Texas' ),
	'festival'   => array( 'Levitation' ),
	'venue'      => array( 'Stubbs' ),
	'artist'     => array( 'Alpha Band', 'Headliner' ),
	'wire_topic' => array( 'Festivals' ),
	'genre'      => array( 'Psych' ),
);
$billing        = array(
	'Headliner'  => 1,
	'Alpha Band' => 2,
);

// Photo.
$image_card = render_card( true, $festival_terms, $billing );

expect( false !== strpos( $image_card, 'class="news-wire-card-image"' ), 'Image cards must retain the media wrapper.' );
expect( false !== strpos( $image_card, 'src="https://wire.example.test/image.jpg"' ), 'Image cards must render the featured image.' );
expect( false !== strpos( $image_card, 'alt="Original image alt"' ), 'Image cards must preserve attachment alt output.' );
expect( false !== strpos( $image_card, 'class="card-link-target"' ), 'Image cards must retain the whole-card title link.' );

// No photo.
$text_card = render_card( false, $festival_terms, $billing );

expect( false === strpos( $text_card, 'news-wire-card-image' ), 'Image-less cards must not render a media region.' );
expect( false === strpos( $text_card, 'News Wire' ), 'Image-less cards must not render placeholder text.' );
expect( false === strpos( $text_card, '<img' ), 'Image-less cards must not render an image element.' );
expect( 1 === preg_match( '/<article[^>]*>\s*<div class="news-wire-card-content">\s*<div class="taxonomy-badges"/', $text_card ), 'Image-less cards must start with their badges.' );
expect( false !== strpos( $text_card, 'class="card-link-target"' ), 'Image-less cards must retain the whole-card title link.' );
expect( false === strpos( file_get_contents( dirname( __DIR__ ) . '/assets/news-wire.css' ), 'news-wire-card-image--fallback' ), 'The placeholder styles must be gone.' );

// Festival story: one each of festival, lead artist (by billing, not name) and location.
expect_badges( array( 'Levitation', 'Headliner', 'Austin' ), $text_card, 'Festival stories must show festival, lead artist, location.' );
expect( badge_labels( $image_card ) === badge_labels( $text_card ), 'Badges must not depend on the photo.' );
expect(
	false !== strpos( $text_card, '<a href="https://wire.example.test/festival/levitation/" class="taxonomy-badge festival-badge festival-levitation badge-palette-' ),
	'Card badges must keep the theme classes, palette and link.'
);

// Tour story with many terms.
$tour_terms = array(
	'location'   => array( 'Austin', 'Boston', 'Chicago' ),
	'venue'      => array( 'Venue A', 'Venue B', 'Venue C' ),
	'artist'     => array( 'Aaa Opener', 'Hey Arnold', 'Support Act' ),
	'wire_topic' => array( 'Tours' ),
	'genre'      => array( 'Funk', 'Jazz', 'Soul' ),
);
$tour_card  = render_card( false, $tour_terms, array( 'Hey Arnold' => 1, 'Aaa Opener' => 2, 'Support Act' => 3 ) );
expect_badges( array( 'Tours', 'Hey Arnold' ), $tour_card, 'Tour stories must show topic, lead artist.' );

// The story page still renders the full set through the theme.
ob_start();
extrachill_display_taxonomy_badges( 42 );
expect( 13 === count( badge_labels( ob_get_clean() ) ), 'The full badge set must be unchanged outside cards.' );

// Neither festival, topic nor artist: the first available badge.
expect_badges(
	array( 'Ohio' ),
	render_card( false, array( 'location' => array( 'Ohio' ), 'genre' => array( 'Funk' ) ) ),
	'Other stories must show their first available badge.'
);

// No terms: straight to the headline.
$bare_card = render_card( false );
expect( false === strpos( $bare_card, 'taxonomy-badge' ), 'Stories without terms must not render badges.' );
expect( 1 === preg_match( '/<div class="news-wire-card-content">\s*<header>/', $bare_card ), 'Stories without terms must start with the headline.' );

print "News Wire content card smoke test passed.\n";
