<?php
/**
 * Smoke coverage for the single Festival Wire "On the calendar" card.
 *
 * Covers match rendering (events + artist links), no-match hiding, and the
 * per-post cache that prevents repeat cross-site lookups.
 *
 * Run with: php tests/smoke-calendar-card.php
 *
 * @package ExtraChillNewsWire
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Term {
	public $term_id;
	public $slug;
	public $name;
	public $taxonomy;

	public function __construct( $term_id, $slug, $name, $taxonomy ) {
		$this->term_id  = $term_id;
		$this->slug     = $slug;
		$this->name     = $name;
		$this->taxonomy = $taxonomy;
	}
}

class WP_Error {
	public function get_error_code() {
		return 'error';
	}
}

$GLOBALS['ec_post_terms']   = array();
$GLOBALS['ec_transients']   = array();
$GLOBALS['ec_requests']     = array();
$GLOBALS['ec_events_rows']  = array();
$GLOBALS['ec_term_links']   = array();
$GLOBALS['ec_loopback_set'] = array();

function add_action() {}
function add_filter( $hook, $callback ) {
	$GLOBALS['ec_loopback_set'][] = $hook;
}
function remove_filter() {}
function is_singular() {
	return true;
}
function get_the_ID() {
	return 7;
}
function taxonomy_exists( $taxonomy ) {
	return in_array( $taxonomy, array( 'festival', 'artist' ), true );
}
function get_the_terms( $post_id, $taxonomy ) {
	return $GLOBALS['ec_post_terms'][ $taxonomy ] ?? false;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function wp_list_pluck( $list, $field ) {
	return array_map(
		static function ( $item ) use ( $field ) {
			return $item->$field;
		},
		$list
	);
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}
function get_transient( $key ) {
	return $GLOBALS['ec_transients'][ $key ] ?? false;
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['ec_transients'][ $key ] = $value;
	return true;
}
function wp_strip_all_tags( $text ) {
	return strip_tags( $text );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_html__( $text ) {
	return esc_html( $text );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}
function extrachill_get_cross_site_term_links( $term, $taxonomy ) {
	return $GLOBALS['ec_term_links'][ $taxonomy . ':' . $term->slug ] ?? array();
}
function extrachill_cross_site_link_button( $link, $extra_class = '' ) {
	printf( '<a href="%s" class="button-tertiary button-small %s">%s %s</a>', esc_url( $link['url'] ), esc_attr( $extra_class ), esc_html( $link['term_name'] ), esc_html( $link['label'] ) );
}
function ec_cross_site_rest_request( $site_key, $method, $path, $args ) {
	$input                     = $args['query']['input'];
	$GLOBALS['ec_requests'][] = array( $site_key, $method, $path, $input );
	return array( 'upcoming' => $GLOBALS['ec_events_rows'][ $input['taxonomy'] . ':' . $input['term_slug'] ] ?? array() );
}

require dirname( __DIR__ ) . '/includes/core/calendar-card.php';

$failures = 0;
function check( $condition, $message ) {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$message}\n";
		return;
	}
	++$failures;
	echo "FAIL: {$message}\n";
}

function render_card() {
	ob_start();
	ec_wire_calendar_card();
	return (string) ob_get_clean();
}

// --- No terms: nothing rendered, nothing requested. ---
$html = render_card();
check( '' === $html, 'No festival/artist terms renders nothing.' );
check( empty( $GLOBALS['ec_requests'] ), 'No festival/artist terms makes no cross-site request.' );

// --- Terms present but nothing upcoming on events: card hidden. ---
$GLOBALS['ec_post_terms'] = array(
	'festival' => array( new WP_Term( 11, 'resonate-suwannee', 'Resonate Suwannee', 'festival' ) ),
);
$html = render_card();
check( '' === $html, 'Festival without upcoming events hides the card.' );
check( empty( $GLOBALS['ec_requests'] ), 'Festival without upcoming events skips the events-by-term lookup.' );

// --- Match: festival + artist with upcoming events on the calendar. ---
$GLOBALS['ec_transients'] = array();
$GLOBALS['ec_post_terms'] = array(
	'festival' => array( new WP_Term( 11, 'resonate-suwannee', 'Resonate Suwannee', 'festival' ) ),
	'artist'   => array( new WP_Term( 21, 'tipper', 'Tipper', 'artist' ) ),
);
$GLOBALS['ec_term_links'] = array(
	'festival:resonate-suwannee' => array(
		array(
			'site_key' => 'events',
			'url'      => 'https://events.example.test/festival/resonate-suwannee/',
			'label'    => 'Events',
			'count'    => 1,
		),
	),
	'artist:tipper'              => array(
		array(
			'site_key'  => 'events',
			'url'       => 'https://events.example.test/artist/tipper/',
			'label'     => 'Events',
			'term_name' => 'Tipper',
			'count'     => 2,
		),
		array(
			'site_key'  => 'main',
			'url'       => 'https://extrachill.example.test/artist/tipper/',
			'label'     => 'Blog Posts',
			'term_name' => 'Tipper',
			'count'     => 5,
		),
		array(
			'site_key'  => 'shop',
			'url'       => 'https://shop.example.test/artist/tipper/',
			'label'     => 'Merch',
			'term_name' => 'Tipper',
			'count'     => 1,
		),
	),
);
$festival_event                = array(
	'event_id'      => 804075,
	'title'         => 'Resonate Suwannee Music Festival 2027',
	'permalink'     => 'https://events.example.test/events/resonate-suwannee-2027/',
	'date_display'  => 'Apr 15, 2027',
	'date_iso'      => '2027-04-15T12:00:00',
	'relationships' => array(
		'venue'    => array( 'name' => 'Spirit of the Suwannee Music Park' ),
		'location' => array( 'display' => 'Live Oak, FL' ),
	),
);
$GLOBALS['ec_events_rows'] = array(
	'festival:resonate-suwannee' => array( $festival_event ),
	'artist:tipper'              => array(
		$festival_event,
		array(
			'title'        => 'Tipper at Red Rocks',
			'permalink'    => 'https://events.example.test/events/tipper-red-rocks/',
			'date_display' => 'Mar 1, 2027',
			'date_iso'     => '2027-03-01T20:00:00',
			'venue_name'   => 'Red Rocks Amphitheatre',
		),
		array( 'title' => 'Broken row without permalink' ),
	),
);

$html = render_card();
check( false !== strpos( $html, 'On the calendar' ), 'Match renders the On the calendar card.' );
check( false !== strpos( $html, 'Resonate Suwannee Music Festival 2027' ), 'Card lists the matching festival event.' );
check( false !== strpos( $html, 'https://events.example.test/events/resonate-suwannee-2027/' ), 'Card links to the event page.' );
check( false !== strpos( $html, 'Apr 15, 2027 · Spirit of the Suwannee Music Park, Live Oak, FL' ), 'Card shows date, venue and city.' );
check( 1 === substr_count( $html, 'resonate-suwannee-2027/' ), 'Duplicate event across festival and artist matches renders once.' );
check( strpos( $html, 'Tipper at Red Rocks' ) < strpos( $html, 'Resonate Suwannee Music Festival 2027' ), 'Events are sorted by start date.' );
check( false === strpos( $html, 'Broken row' ), 'Rows without a valid permalink are dropped.' );
check( false !== strpos( $html, 'Artists in this story' ), 'Artist links section renders.' );
check( false !== strpos( $html, 'https://events.example.test/artist/tipper/' ), 'Artist links to its events page.' );
check( false !== strpos( $html, 'https://extrachill.example.test/artist/tipper/' ), 'Artist links to its network artist page.' );
check( false === strpos( $html, 'shop.example.test' ), 'Artist links are limited to artist/events/main destinations.' );
check( false === strpos( $html, 'class="card' ) && false === strpos( $html, 'btn' ), 'Markup uses no unsupported design-system classes.' );
check( 2 === count( $GLOBALS['ec_requests'] ), 'Each matching term is looked up once.' );
check( 'events' === $GLOBALS['ec_requests'][0][0] && '/wp-abilities/v1/abilities/data-machine-events/events-by-term/run' === $GLOBALS['ec_requests'][0][2], 'Lookup uses the Events-owned events-by-term ability on the events site.' );
check( 'upcoming' === $GLOBALS['ec_requests'][0][3]['scope'], 'Lookup asks for upcoming events only.' );
check( in_array( 'ec_cross_site_use_http_loopback', $GLOBALS['ec_loopback_set'], true ), 'Lookup forces the events-site plugin bootstrap.' );

// --- Cache: a second view makes no cross-site requests. ---
$requests_before = count( $GLOBALS['ec_requests'] );
$html_again      = render_card();
check( $html_again === $html, 'Cached render matches the first render.' );
check( count( $GLOBALS['ec_requests'] ) === $requests_before, 'Cached render makes no cross-site request.' );

if ( $failures > 0 ) {
	echo "{$failures} calendar card check(s) failed.\n";
	exit( 1 );
}

echo "calendar card smoke passed\n";
