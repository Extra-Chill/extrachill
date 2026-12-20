<?php
/**
 * Standalone coverage for the News Wire registration and data model.
 *
 * Run with: php tests/smoke-news-wire-model.php
 *
 * @package ExtraChillNewsWire
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['nw_meta'] = array();
$GLOBALS['nw_actions'] = array();
$GLOBALS['nw_filters'] = array();
$GLOBALS['nw_post_types'] = array();
$GLOBALS['nw_taxonomies'] = array( 'festival' => (object) array( 'object_type' => array( 'post' ) ) );
$GLOBALS['nw_registered_meta'] = array();

function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['nw_actions'][ $hook ][ $priority ][] = $callback; }
function add_filter( $hook, $callback ) { $GLOBALS['nw_filters'][ $hook ][] = $callback; }
function __( $text ) { return $text; }
function _x( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function get_option( $name ) { return 'ec_news_wire_topic_terms_seeded' === $name ? '1' : false; }
function get_post_meta( $post_id, $key, $single = false ) { return $GLOBALS['nw_meta'][ $post_id ][ $key ] ?? ''; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function register_post_type( $type, $args ) { $GLOBALS['nw_post_types'][ $type ] = $args; }
function register_taxonomy( $name, $types, $args ) { $GLOBALS['nw_taxonomies'][ $name ] = (object) array( 'object_type' => $types, 'args' => $args ); }
function taxonomy_exists( $name ) { return isset( $GLOBALS['nw_taxonomies'][ $name ] ); }
function register_taxonomy_for_object_type( $name, $type ) { $GLOBALS['nw_taxonomies'][ $name ]->object_type[] = $type; }
function register_post_meta( $type, $key, $args ) { $GLOBALS['nw_registered_meta'][ $type ][ $key ] = $args; }

class WP_Term {
	public int $term_id = 42;
	public string $slug = 'sample-festival';
	public string $name = 'Sample Festival';
	public string $description = '';
}

function is_tax( $taxonomy ) { return 'festival' === $taxonomy; }
function ec_get_current_site_key() { return 'wire'; }
function get_queried_object() { return new WP_Term(); }
function sanitize_title( $value ) { return $value; }
function get_term_by( $field, $value, $taxonomy ) { return get_queried_object(); }
function is_wp_error( $value ) { return false; }
function get_term_meta( $id, $key, $single ) { return '_ec_festival_start_date' === $key ? '2026-07-31' : ''; }
function get_taxonomy( $taxonomy ) { return $GLOBALS['nw_taxonomies'][ $taxonomy ] ?? false; }
function get_posts( $args ) {
	nw_expect( in_array( 'news_wire', $args['post_type'], true ), 'The hub looks up festival stories in News Wire.' );
	return array();
}
function esc_html__( $text ) { return esc_html( $text ); }

require dirname( __DIR__ ) . '/extrachill-news-wire.php';

function nw_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

ksort( $GLOBALS['nw_actions']['init'] );
foreach ( $GLOBALS['nw_actions']['init'] as $callbacks ) {
	foreach ( $callbacks as $callback ) {
		$callback();
	}
}

nw_expect( array( 'news_wire' ) === array_keys( $GLOBALS['nw_post_types'] ), 'Plugin registers only the News Wire post type.' );
$post_type = $GLOBALS['nw_post_types']['news_wire'];
nw_expect( $post_type['public'] && $post_type['show_in_rest'], 'News Wire remains public and exposed in REST.' );
nw_expect( 'news' === $post_type['rewrite']['slug'] && $post_type['has_archive'], 'News Wire owns the /news/ archive.' );
nw_expect( array( 'news_wire' ) === $GLOBALS['nw_taxonomies']['wire_topic']->object_type, 'Topics attach to News Wire.' );
nw_expect( array( 'post', 'news_wire' ) === $GLOBALS['nw_taxonomies']['festival']->object_type, 'Festival archives still include News Wire stories.' );
ob_start();
foreach ( $GLOBALS['nw_actions']['extrachill_archive_below_description'][10] as $callback ) {
	$callback();
}
$festival_header = (string) ob_get_clean();
nw_expect( str_contains( $festival_header, 'Dates:' ) && str_contains( $festival_header, '2026-07-31' ), 'Festival term archives still render the hub header.' );
nw_expect( empty( $GLOBALS['nw_filters']['datamachine_migrations'] ), 'The finished migration is not registered.' );

nw_expect( array( 'news_wire' ) === ec_news_wire_post_types(), 'The helper returns only News Wire.' );
nw_expect( ec_news_wire_is_wire_post_type( 'news_wire' ), 'The News Wire type is recognized.' );
nw_expect( ! ec_news_wire_is_wire_post_type( 'post' ) && ! ec_news_wire_is_wire_post_type( null ), 'Other values are not wire post types.' );

// Meta definitions.
$definitions = ec_news_wire_meta_definitions();
$expected    = array( 'ec_wire_release_title', 'ec_wire_release_type', 'ec_wire_release_date', 'ec_wire_label', 'ec_wire_credit_name', 'ec_wire_credit_org', 'ec_wire_event_ids' );
nw_expect( $expected === array_keys( $definitions ) && array( 'news_wire' => $definitions ) === $GLOBALS['nw_registered_meta'], 'Every News Wire meta key must be defined.' );
foreach ( $definitions as $key => $args ) {
	nw_expect( true === $args['single'], "$key must be single." );
	nw_expect( ! empty( $args['show_in_rest'] ), "$key must be exposed in REST." );
}
nw_expect( 'array' === $definitions['ec_wire_event_ids']['type'] && 'integer' === $definitions['ec_wire_event_ids']['show_in_rest']['schema']['items']['type'], 'Event IDs are an array of integers.' );

// Sanitizers.
nw_expect( 'album' === ec_news_wire_sanitize_release_type( ' Album ' ), 'Release type is normalized.' );
nw_expect( '' === ec_news_wire_sanitize_release_type( 'mixtape' ), 'Unknown release types are rejected.' );
nw_expect( array( 12, 7 ) === ec_news_wire_sanitize_event_ids( array( '12', 0, -3, 'x', 7, 12 ) ), 'Event IDs are unique positive integers.' );
nw_expect( array( 4, 5 ) === ec_news_wire_sanitize_event_ids( '4,5' ), 'Comma-separated event IDs are accepted.' );

// Credit line.
nw_expect( '' === ec_news_wire_get_credit_line( 1 ), 'No credit renders nothing.' );
$GLOBALS['nw_meta'][2] = array(
	'ec_wire_credit_name' => 'Jane Doe',
	'ec_wire_credit_org'  => 'Pitchfork',
);
nw_expect( 'Via Jane Doe, Pitchfork' === ec_news_wire_get_credit_line( 2 ), 'Credit renders "Via {name}, {org}".' );
$GLOBALS['nw_meta'][3] = array( 'ec_wire_credit_org' => 'Pitchfork' );
nw_expect( 'Via Pitchfork' === ec_news_wire_get_credit_line( 3 ), 'Credit renders with only an organization.' );
ob_start();
ec_news_wire_render_credit( 2 );
$credit_html = (string) ob_get_clean();
nw_expect( str_contains( $credit_html, 'class="below-entry-meta ec-edge-gutter"' ), 'Credit uses theme classes.' );
nw_expect( str_contains( $credit_html, 'Via Jane Doe, Pitchfork' ), 'Credit renders its text.' );

print "News Wire model smoke test passed.\n";
