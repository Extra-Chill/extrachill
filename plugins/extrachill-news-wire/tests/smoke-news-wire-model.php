<?php
/**
 * Standalone coverage for the News Wire data model helpers and migration gate.
 *
 * Run with: php tests/smoke-news-wire-model.php
 *
 * @package ExtraChillNewsWire
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['nw_options'] = array();
$GLOBALS['nw_meta']    = array();
$GLOBALS['nw_actions'] = array();

function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['nw_actions'][ $hook ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['nw_actions'][ $hook ][] = $callback; }
function do_action() {}
function __( $text ) { return $text; }
function _x( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function get_option( $name, $default = false ) { return $GLOBALS['nw_options'][ $name ] ?? $default; }
function get_post_meta( $post_id, $key, $single = false ) { return $GLOBALS['nw_meta'][ $post_id ][ $key ] ?? ''; }

/**
 * Minimal $wpdb double: counts and mutations are recorded, never applied.
 */
class NW_Fake_Wpdb {
	public $posts     = 'wp_posts';
	public $remaining = 3;
	public $queries   = array();
	public $updates   = 0;

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		return $this->remaining;
	}

	public function get_col( $query ) {
		$this->queries[] = $query;
		return array();
	}

	public function update() {
		++$this->updates;
		return 1;
	}
}

$GLOBALS['wpdb'] = new NW_Fake_Wpdb();

require dirname( __DIR__ ) . '/includes/news-wire-meta.php';
require dirname( __DIR__ ) . '/includes/migration/class-news-wire-post-type-migrator.php';

function nw_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Helper output.
nw_expect( array( 'festival_wire', 'news_wire' ) === ec_news_wire_post_types(), 'The transition helper must return festival_wire then news_wire.' );
nw_expect( ec_news_wire_is_wire_post_type( 'news_wire' ) && ec_news_wire_is_wire_post_type( 'festival_wire' ), 'Both wire types are wire post types.' );
nw_expect( ! ec_news_wire_is_wire_post_type( 'post' ) && ! ec_news_wire_is_wire_post_type( null ), 'Other values are not wire post types.' );

// Meta definitions.
$definitions = ec_news_wire_meta_definitions();
$expected    = array( 'ec_wire_release_title', 'ec_wire_release_type', 'ec_wire_release_date', 'ec_wire_label', 'ec_wire_credit_name', 'ec_wire_credit_org', 'ec_wire_event_ids' );
nw_expect( $expected === array_keys( $definitions ), 'Every News Wire meta key must be defined.' );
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

// Migration gate: complete and a no-op while the option is off.
$migrator = new EC_News_Wire_Post_Type_Migrator();
nw_expect( 'news-wire.post-type' === EC_News_Wire_Post_Type_Migrator::ID, 'Migration id is stable.' );
nw_expect( $migrator->is_complete(), 'Gated migration reports complete.' );
nw_expect( '1:gated' === $migrator->marker(), 'Gated marker is distinct.' );
$gated = $migrator->apply( 50 );
nw_expect( true === $gated['success'] && true === $gated['complete'] && 0 === $gated['progress'] && 'gated' === $gated['status'], 'Gated apply reports complete without progress.' );
nw_expect( 0 === $GLOBALS['wpdb']->updates, 'Gated apply never writes.' );
nw_expect( 'gated' === $migrator->inspect()['status'] && 3 === $migrator->inspect()['remaining'], 'Inspect reports the gate and remaining count.' );
foreach ( $GLOBALS['wpdb']->queries as $query ) {
	nw_expect( 0 === stripos( ltrim( $query ), 'SELECT' ), 'Gated paths only read.' );
	nw_expect( str_contains( $query, "post_status <> 'auto-draft'" ), 'Remaining excludes auto-drafts only.' );
}

// Opening the gate changes the marker so the runner re-checks.
$GLOBALS['nw_options']['ec_news_wire_migration_enabled'] = '1';
nw_expect( '1:enabled' === $migrator->marker(), 'Enabled marker invalidates the gated completion record.' );
nw_expect( ! $migrator->is_complete(), 'Enabled migration with remaining posts is incomplete.' );
$GLOBALS['wpdb']->remaining = 0;
nw_expect( $migrator->is_complete(), 'Enabled migration with nothing left is complete.' );

print "News Wire model smoke test passed.\n";
