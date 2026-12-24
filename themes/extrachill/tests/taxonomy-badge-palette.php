<?php
/**
 * Check stable taxonomy badge palette slots.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/inc/core/templates/taxonomy-badges.php';

$cases = array(
	array( 'location', 'london', 'badge-palette-5' ),
	array( 'venue', 'london', 'badge-palette-13' ),
	array( 'location', 's%c3%a3o-paulo', 'badge-palette-1' ),
	array( 'location', 'oklahoma-city', 'badge-palette-9' ),
	array( 'festival', 'bonnaroo', 'badge-palette-12' ),
	array( 'artist', 'steel-petals', 'badge-palette-8' ),
	array( 'venue', '', '' ),
);

foreach ( $cases as list( $case_taxonomy, $case_slug, $case_expected ) ) {
	$actual = extrachill_taxonomy_badge_palette_class( $case_taxonomy, $case_slug );
	if ( $actual !== $case_expected ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure message, not HTML output.
		throw new RuntimeException( "Unexpected palette class for {$case_taxonomy}:{$case_slug}" );
	}
}

echo "ok - stable taxonomy badge palette slots\n";

// Search has already resolved the origin's terms. Rendering must not query
// the caller's post with the same numeric ID, or switch to the source again.
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
function sanitize_html_class( $class ) { return $class; }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_url( $value ) { return esc_attr( $value ); }
function esc_html( $value ) { return esc_attr( $value ); }
function wp_kses_post( $value ) { return $value; }

function get_post_type( $id ) {
	if ( ! $GLOBALS['ec_badges_origin'] ) {
		throw new RuntimeException( 'Unexpected post lookup while rendering the search card.' );
	}
	return 'data_machine_events';
}
function get_object_taxonomies( $type ) { return array( 'venue' ); }
function get_term( $id ) { return (object) array( 'term_id' => $id, 'slug' => 'london', 'name' => 'A & B' ); }
function get_taxonomy( $taxonomy ) { return (object) array( 'rewrite' => array( 'slug' => 'venue' ) ); }
function is_wp_error( $value ) { return false; }
function get_site_url( $id ) { return 7 === $id ? 'https://events.example' : 'https://wrong.example'; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function apply_filters( $hook, $value ) { return $value; }

$GLOBALS['ec_badges_origin'] = true;
$badges = extrachill_collect_taxonomy_badges( 42, array( 'venue' => array( 'A & B' => 11 ) ), 7 );
$GLOBALS['ec_badges_origin'] = false;
$GLOBALS['post'] = (object) array(
	'_origin_site_id' => 7,
	'taxonomy_badges' => $badges,
);
ob_start();
extrachill_display_taxonomy_badges( 42, array( 'show_wrapper' => false ) );
$badge_html = ob_get_clean();
if ( '<a href="https://events.example/venue/london/" class="taxonomy-badge venue-badge venue-london badge-palette-13">A &amp; B</a>' !== $badge_html ) {
	throw new RuntimeException( 'Search badges must render the prepared origin URL and escaped label.' );
}
echo "ok - prepared cross-site badges render without a blog or term lookup\n";

// A caller can render a chosen subset; an empty one renders nothing.
ob_start();
extrachill_display_taxonomy_badges( 42, array( 'badges' => array() ) );
if ( '' !== ob_get_clean() ) {
	throw new RuntimeException( 'An empty badge selection must not fall back to the full set.' );
}
ob_start();
extrachill_display_taxonomy_badges(
	42,
	array(
		'show_wrapper' => false,
		'badges'       => $badges,
	)
);
if ( ob_get_clean() !== $badge_html ) {
	throw new RuntimeException( 'Chosen badges must render with the standard markup.' );
}
echo "ok - a chosen badge subset keeps the standard markup\n";
