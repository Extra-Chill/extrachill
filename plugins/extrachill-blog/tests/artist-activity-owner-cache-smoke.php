<?php
/**
 * Artist timeline renders from owner caches, never cross-site HTTP (#1835).
 *
 * Drives the public render path, extrachill_blog_render_artist_activity(),
 * with the real network owner-projection reader. Events and Community
 * projections live in their owner blogs' transients. A warm cache renders
 * owner rows with no transport call; a cold cache renders nothing for that
 * source, schedules an owner-side refresh, and still makes no HTTP request.
 *
 * Run with: php tests/artist-activity-owner-cache-smoke.php
 *
 * @package ExtraChillBlog
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {}
class WP_Post {}
class WP_Term {
	public $term_id = 12;
	public $slug    = 'test-artist';
	public $name    = 'Test Artist';
}

$GLOBALS['blog']           = 1;
$GLOBALS['owner_cache']    = array();
$GLOBALS['scheduled']      = array();
$GLOBALS['transport']      = array();
$GLOBALS['profile']        = null;
$GLOBALS['blog_switches']  = array();

function add_action() {}
function add_filter() {}
function __( $text ) { return $text; }
function esc_html__( $text ) { return $text; }
function esc_html_e( $text ) { echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function sanitize_html_class( $class ) { return preg_replace( '/[^A-Za-z0-9_-]/', '-', $class ); }
function get_option() { return 'F j, Y'; }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function wp_json_encode( $value ) { return json_encode( $value ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stub.
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_paged() { return false; }
function extrachill_blog_is_main_taxonomy_archive( $taxonomy ) { return 'artist' === $taxonomy; }
function get_queried_object() { return new WP_Term(); }
function get_posts() { return array(); }
function ec_get_blog_id( $site_key ) {
	return array( 'main' => 1, 'community' => 2, 'artist' => 4, 'events' => 7 )[ $site_key ] ?? 0;
}
function get_current_blog_id() { return $GLOBALS['blog']; }
function switch_to_blog( $blog_id ) {
	$GLOBALS['blog_switches'][] = (int) $blog_id;
	$GLOBALS['blog']            = (int) $blog_id;
}
function restore_current_blog() { $GLOBALS['blog'] = 1; }
function get_transient( $key ) { return $GLOBALS['owner_cache'][ get_current_blog_id() ][ $key ] ?? false; }
function set_transient( $key, $value ) {
	if ( 'ec_owner_projection_pending' !== $key ) {
		throw new LogicException( 'Consumers must not write owner projections.' );
	}
	$GLOBALS['owner_cache'][ get_current_blog_id() ][ $key ] = $value;
	return true;
}
function wp_next_scheduled( $hook ) {
	foreach ( $GLOBALS['scheduled'] as $event ) {
		if ( get_current_blog_id() === $event[0] && $hook === $event[1] ) {
			return 1;
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['scheduled'][] = array( get_current_blog_id(), $hook, $args );
	return true;
}
function ec_get_artist_profile_activity( $slug ) {
	return 'test-artist' === $slug ? $GLOBALS['profile'] : null;
}
// Any cross-site transport is a regression.
function ec_cross_site_rest_request() {
	$GLOBALS['transport'][] = func_get_args();
	throw new LogicException( 'Artist timeline renders must not make cross-site HTTP requests.' );
}
function ec_cross_site_rest_request_http() {
	$GLOBALS['transport'][] = func_get_args();
	throw new LogicException( 'Artist timeline renders must not make cross-site HTTP requests.' );
}
function wp_remote_get() {
	$GLOBALS['transport'][] = func_get_args();
	throw new LogicException( 'Artist timeline renders must not make HTTP requests.' );
}

require dirname( __DIR__, 2 ) . '/extrachill-network/inc/owner-projections/owner-projections.php';
require dirname( __DIR__ ) . '/inc/core/cross-site-abilities.php';
require dirname( __DIR__ ) . '/inc/archive/artist-pillar.php';

function owner_cache_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function render_artist_activity() {
	ob_start();
	extrachill_blog_render_artist_activity();
	return (string) ob_get_clean();
}

$events_input    = array(
	'taxonomy'  => 'artist',
	'term_slug' => 'test-artist',
	'scope'     => 'all',
	'limit'     => 4,
);
$community_input = array(
	'limit'       => 4,
	'artist_slug' => 'test-artist',
);

// Cold owner caches: the panel renders nothing and each owner queues the key.
$pending_entry = static fn( $name, $input ) => array(
	ec_owner_projection_key( $name, $input ) => array(
		'name'  => $name,
		'input' => $input,
	),
);
$html = render_artist_activity();
owner_cache_assert( '' === $html, 'A cold miss renders the empty state.' );
owner_cache_assert( array() === $GLOBALS['transport'], 'A cold miss makes no HTTP request.' );
owner_cache_assert(
	array(
		array( 7, 'ec_drain_owner_projections', array() ),
		array( 2, 'ec_drain_owner_projections', array() ),
	) === $GLOBALS['scheduled'],
	'A cold miss queues one argument-less drain in each owner blog cron.'
);
owner_cache_assert( $pending_entry( 'events-artist-activity', $events_input ) === $GLOBALS['owner_cache'][7]['ec_owner_projection_pending'], 'The events key joins the events pending set.' );
owner_cache_assert( $pending_entry( 'community-recent-activity', $community_input ) === $GLOBALS['owner_cache'][2]['ec_owner_projection_pending'], 'The community key joins the community pending set.' );
render_artist_activity();
owner_cache_assert( 2 === count( $GLOBALS['scheduled'] ) && 1 === count( $GLOBALS['owner_cache'][7]['ec_owner_projection_pending'] ) && 1 === count( $GLOBALS['owner_cache'][2]['ec_owner_projection_pending'] ), 'A repeated cold render queues nothing new.' );
owner_cache_assert( 1 === get_current_blog_id(), 'The render restores the main blog.' );

// Warm owner caches: owner rows render in-process, newest first.
$GLOBALS['scheduled']   = array();
$GLOBALS['owner_cache'] = array(
	7 => array(
		ec_owner_projection_key( 'events-artist-activity', $events_input ) => array(
			'schema_version' => '1',
			'items'          => array(
				array(
					'title'         => 'Test Artist at The Royal',
					'permalink'     => 'https://events.example.test/events/royal/',
					'date_iso'      => '2026-09-01T20:00:00+00:00',
					'date_display'  => 'September 1, 2026',
					'venue_name'    => 'The Royal',
					'time_display'  => '8:00 pm',
					'timing'        => 'upcoming',
					'relationships' => array(
						'venue' => array(
							'name' => 'The Royal',
							'slug' => 'the-royal',
							'url'  => 'https://events.example.test/venue/the-royal/',
						),
					),
				),
			),
		),
	),
	2 => array(
		ec_owner_projection_key( 'community-recent-activity', $community_input ) => array(
			'schema_version' => '1',
			'items'          => array(
				array(
					'canonical_url' => 'https://community.example.test/t/test-artist-thread/',
					'title'         => 'Test Artist thread',
					'timestamp'     => '2026-08-20T12:00:00+00:00',
					'activity_type' => 'discussion',
					'actor'         => array(
						'user_id'      => 3,
						'display_name' => 'Fan',
						'profile_url'  => null,
					),
					'relationships' => array(
						'forum'   => array(
							'name'          => 'Music',
							'slug'          => 'music',
							'canonical_url' => 'https://community.example.test/forums/music/',
						),
						'artists' => array(),
					),
				),
			),
		),
	),
);
$GLOBALS['profile'] = array(
	'link'         => 'https://artist.example.test/artists/test-artist/',
	'modified_gmt' => '2026-08-10T09:00:00+00:00',
);

$html = render_artist_activity();
owner_cache_assert( array() === $GLOBALS['transport'], 'A warm render makes no HTTP request.' );
owner_cache_assert( array() === $GLOBALS['scheduled'], 'A warm render schedules no refresh.' );
owner_cache_assert( 1 === get_current_blog_id(), 'A warm render restores the main blog.' );
owner_cache_assert( false !== strpos( $html, 'href="https://events.example.test/events/royal/">Test Artist at The Royal</a>' ), 'Events rows render from the events owner cache.' );
owner_cache_assert( false !== strpos( $html, 'The Royal, 8:00 pm' ) && false !== strpos( $html, 'venue-badge' ), 'Events rows keep venue context and badges.' );
owner_cache_assert( false !== strpos( $html, 'Community discussion' ) && false !== strpos( $html, 'Test Artist thread' ), 'Community rows render from the community owner cache.' );
owner_cache_assert( false !== strpos( $html, 'Artist profile updated' ) && false !== strpos( $html, 'https://artist.example.test/artists/test-artist/' ), 'The artist profile stamp renders from the in-process read.' );
owner_cache_assert(
	strpos( $html, 'Test Artist at The Royal' ) < strpos( $html, 'Test Artist thread' )
	&& strpos( $html, 'Test Artist thread' ) < strpos( $html, 'Artist profile updated' ),
	'Rows sort newest first across owners.'
);

// A corrupt or future-schema owner value is a miss, not a render.
$GLOBALS['owner_cache'][7] = array( ec_owner_projection_key( 'events-artist-activity', $events_input ) => array( 'schema_version' => '2', 'items' => array() ) );
$GLOBALS['owner_cache'][2] = array();
$GLOBALS['profile']        = null;
$html                      = render_artist_activity();
owner_cache_assert( '' === $html, 'Unsupported envelopes render nothing.' );
owner_cache_assert( array() === $GLOBALS['transport'], 'Unsupported envelopes make no HTTP request.' );

fwrite( STDOUT, "Artist activity owner cache tests passed.\n" );
