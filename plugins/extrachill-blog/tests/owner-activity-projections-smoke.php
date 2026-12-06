<?php
/**
 * Focused consumer coverage for Community and Wire activity projections.
 *
 * Community rows come from the owner-published projection, read in-process
 * from the community blog cache through the real network reader. Wire rows
 * still use the cached cross-site Ability read.
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function get_error_code() { return 'projection_failed'; }
	public function get_error_message() { return ''; }
}
class WP_Post {}
class WP_Term {
	public $slug = 'test-artist';
}

$projection_filters  = array();
$projection_response = array();
$projection_request  = array();
$projection_throw    = false;

function add_action() {}
function wp_json_encode( $value ) { return json_encode( $value ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stub.
const MINUTE_IN_SECONDS = 60;
function __( $text ) { return $text; }
function get_posts() { return array(); }
function absint( $value ) { return abs( (int) $value ); }
function get_option() { return 'F j, Y'; }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function human_time_diff( $from, $to ) { return (string) ( $to - $from ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_filter( $hook, $callback ) {
	$GLOBALS['projection_filters'][ $hook ][] = $callback;
}
function remove_filter( $hook, $callback ) {
	$GLOBALS['projection_filters'][ $hook ] = array_values(
		array_filter(
			$GLOBALS['projection_filters'][ $hook ] ?? array(),
			static function ( $registered ) use ( $callback ) {
				return $registered !== $callback;
			}
		)
	);
}
$projection_blog      = 1;
$projection_cache     = array();
$projection_scheduled = array();
function ec_get_blog_id( $site_key ) {
	return array( 'main' => 1, 'community' => 2, 'events' => 7, 'artist' => 4 )[ $site_key ] ?? 0;
}
function get_current_blog_id() { return $GLOBALS['projection_blog']; }
function switch_to_blog( $blog_id ) { $GLOBALS['projection_blog'] = (int) $blog_id; }
function restore_current_blog() { $GLOBALS['projection_blog'] = 1; }
function wp_next_scheduled( $hook ) {
	foreach ( $GLOBALS['projection_scheduled'] as $event ) {
		if ( get_current_blog_id() === $event[0] && $hook === $event[1] ) {
			return 1;
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['projection_scheduled'][] = array( get_current_blog_id(), $hook, $args );
	return true;
}
function get_transient( $key ) {
	return $GLOBALS['projection_cache'][ get_current_blog_id() ][ $key ] ?? false;
}
function set_transient( $key, $value ) {
	if ( 'ec_owner_projection_pending' !== $key ) {
		return true;
	}
	$GLOBALS['projection_cache'][ get_current_blog_id() ][ $key ] = $value;
	return true;
}
function seed_community_projection( $envelope ) {
	$input = array(
		'limit'       => 4,
		'artist_slug' => 'test-artist',
	);
	$GLOBALS['projection_cache'] = array( 2 => array( ec_owner_projection_key( 'community-recent-activity', $input ) => $envelope ) );
}
function ec_cross_site_rest_request( $site_key, $method, $path, $args ) {
	if ( 'wire' !== $site_key ) {
		throw new LogicException( 'Owner projections must not use cross-site transport: ' . $site_key );
	}
	$GLOBALS['projection_request'] = compact( 'site_key', 'method', 'path', 'args' );
	if ( $GLOBALS['projection_throw'] ) {
		throw new RuntimeException( 'Transport failed.' );
	}
	return $GLOBALS['projection_response'];
}

require dirname( __DIR__, 2 ) . '/extrachill-network/inc/owner-projections/owner-projections.php';
require dirname( __DIR__ ) . '/inc/core/cross-site-abilities.php';
require dirname( __DIR__ ) . '/inc/archive/artist-pillar.php';
require dirname( __DIR__ ) . '/inc/home/homepage-queries.php';

function projection_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['projection_response'] = array(
	'schema_version' => '1',
	'items'          => array(
		array(
			'canonical_url' => 'https://community.extrachill.com/topic/test/',
			'title'         => 'Test discussion',
			'timestamp'     => '2026-08-06T12:00:00+00:00',
			'activity_type' => 'discussion',
			'actor'         => array(
				'user_id'      => 7,
				'display_name' => 'Test User',
				'profile_url'  => null,
			),
			'relationships' => array(
				'forum'   => array(
					'name'          => 'Music',
					'slug'          => 'music',
					'canonical_url' => 'https://community.extrachill.com/forums/music/',
				),
				'artists' => array(),
			),
		),
		array(
			'canonical_url' => 'https://events.extrachill.com/events/test-show/#comment-501',
			'title'         => 'Comment on Test Show',
			'timestamp'     => '2026-08-05T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 9,
				'display_name' => 'Commenter',
				'profile_url'  => 'https://community.extrachill.com/u/commenter/',
			),
			'relationships' => array(
				'post' => array(
					'name'          => 'Test Show',
					'kind'          => 'event',
					'canonical_url' => 'https://events.extrachill.com/events/test-show/',
				),
			),
		),
		array(
			'canonical_url' => 'https://extrachill.com/test-review/#comment-77',
			'title'         => 'Comment on Test Review',
			'timestamp'     => '2026-08-04T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 0,
				'display_name' => 'Guest',
				'profile_url'  => null,
			),
			'relationships' => array(
				'post' => array(
					'name'          => 'Test Review',
					'kind'          => 'article',
					'canonical_url' => 'https://extrachill.com/test-review/',
				),
			),
		),
	),
);
seed_community_projection( $GLOBALS['projection_response'] );
$community = extrachill_blog_get_artist_community_activity( new WP_Term() );
projection_assert( 3 === count( $community ), 'Community success should map the discussion and both comment items.' );
projection_assert( 'Community discussion' === $community[0]['source'], 'Community mapping should preserve the Blog source label.' );
projection_assert( 'Event comment' === $community[1]['source'] && 'Comment on Test Show' === $community[1]['title'], 'Event comments render with their own source label and owner title.' );
projection_assert( 'https://events.extrachill.com/events/test-show/#comment-501' === $community[1]['url'], 'Event comments link to the comment anchor.' );
projection_assert( 'Article comment' === $community[2]['source'] && 'https://extrachill.com/test-review/#comment-77' === $community[2]['url'], 'Article comments render with their own source label and link.' );
projection_assert( array() === $community[1]['relationships'], 'Comment rows carry no Events taxonomy badges.' );
projection_assert( array() === $GLOBALS['projection_request'], 'Community rows are read from the owner cache without transport.' );
projection_assert( array() === $GLOBALS['projection_scheduled'], 'A warm owner cache schedules no refresh.' );
projection_assert( 1 === get_current_blog_id(), 'Reading the owner cache restores the blog context.' );

// The validator accepts exactly the comment shape the owner emits.
$comment_item = $GLOBALS['projection_response']['items'][1];
projection_assert( extrachill_blog_is_community_activity_item( $comment_item ), 'A well-formed comment item is valid.' );
$bad_kind                                  = $comment_item;
$bad_kind['relationships']['post']['kind'] = 'podcast';
projection_assert( ! extrachill_blog_is_community_activity_item( $bad_kind ), 'Unknown comment post kinds are rejected.' );
$extra_key                                   = $comment_item;
$extra_key['relationships']['post']['extra'] = 'x';
projection_assert( ! extrachill_blog_is_community_activity_item( $extra_key ), 'Comment post relationships must be exact.' );
$forum_rel                  = $comment_item;
$forum_rel['relationships'] = $GLOBALS['projection_response']['items'][0]['relationships'];
projection_assert( ! extrachill_blog_is_community_activity_item( $forum_rel ), 'Comment items must not carry forum relationships.' );
$post_on_forum                  = $GLOBALS['projection_response']['items'][0];
$post_on_forum['relationships'] = $comment_item['relationships'];
projection_assert( ! extrachill_blog_is_community_activity_item( $post_on_forum ), 'Forum items must not carry comment relationships.' );
$bad_url = $comment_item;
$bad_url['relationships']['post']['canonical_url'] = 'not a url';
projection_assert( ! extrachill_blog_is_community_activity_item( $bad_url ), 'Comment post URLs must be valid.' );
$bad_type                  = $comment_item;
$bad_type['activity_type'] = 'mention';
projection_assert( ! extrachill_blog_is_community_activity_item( $bad_type ), 'Unknown activity types are rejected.' );

$GLOBALS['projection_response'] = array(
	'schema_version' => '1',
	'items'          => array(
		array(
			'canonical_url' => 'https://wire.extrachill.com/festival-wire/test/',
			'title'         => 'Test dispatch',
			'timestamp'     => '2026-08-06T12:00:00+00:00',
			'image'         => null,
			'summary'       => null,
			'source'        => 'extra-chill-news-wire',
			'type'          => 'festival-wire',
		),
	),
);
$wire = extrachill_blog_get_wire_latest( 4 );
projection_assert( 1 === count( $wire ), 'Wire success should map one homepage item.' );
projection_assert( 'Test dispatch' === $wire[0]['title'], 'Wire mapping should preserve the established title field.' );
projection_assert( 'wire' === $GLOBALS['projection_request']['site_key'], 'Wire requests must target the owner site.' );
projection_assert( false !== strpos( $GLOBALS['projection_request']['path'], 'extrachill-news-wire/get-recent-activity/run' ), 'Wire requests must execute the merged owner Ability.' );

$GLOBALS['projection_response'] = array( 'schema_version' => '1', 'items' => array() );
projection_assert( array() === extrachill_blog_get_wire_latest(), 'A versioned empty Wire result should remain empty.' );
seed_community_projection( $GLOBALS['projection_response'] );
projection_assert( array() === extrachill_blog_get_artist_community_activity( new WP_Term() ), 'A versioned empty Community result should remain empty.' );

$GLOBALS['projection_response'] = new WP_Error();
projection_assert( array() === extrachill_blog_get_wire_latest(), 'An unavailable Wire owner should fail closed.' );
$GLOBALS['projection_cache'] = array();
projection_assert( array() === extrachill_blog_get_artist_community_activity( new WP_Term() ), 'A cold Community owner cache should fail closed.' );
$cold_input = array( 'limit' => 4, 'artist_slug' => 'test-artist' );
projection_assert( array( array( 2, 'ec_drain_owner_projections', array() ) ) === $GLOBALS['projection_scheduled'], 'A cold miss queues one argument-less drain on the community blog.' );
projection_assert( array( ec_owner_projection_key( 'community-recent-activity', $cold_input ) => array( 'name' => 'community-recent-activity', 'input' => $cold_input ) ) === $GLOBALS['projection_cache'][2]['ec_owner_projection_pending'], 'A cold miss adds the key to the community pending set.' );
projection_assert( 1 === get_current_blog_id(), 'Queueing the refresh restores the blog context.' );

$GLOBALS['projection_response'] = array( 'schema_version' => '2', 'items' => array() );
projection_assert( array() === extrachill_blog_get_wire_latest(), 'An unsupported Wire schema should fail closed.' );
$GLOBALS['projection_response'] = array( 'schema_version' => '1', 'items' => array( array( 'title' => 'Incomplete' ) ) );
projection_assert( array() === extrachill_blog_get_wire_latest(), 'Malformed Wire items should be omitted.' );
seed_community_projection( array( 'schema_version' => '2', 'items' => array() ) );
projection_assert( array() === extrachill_blog_get_artist_community_activity( new WP_Term() ), 'An unsupported Community schema should fail closed.' );
seed_community_projection( array( 'schema_version' => '1', 'items' => array( array( 'title' => 'Incomplete' ) ) ) );
projection_assert( array() === extrachill_blog_get_artist_community_activity( new WP_Term() ), 'Malformed Community items should be omitted.' );

$GLOBALS['projection_throw'] = true;
try {
	extrachill_blog_request_cross_site_ability( 'wire', 'test/throw', array() );
	projection_assert( false, 'Thrown transport errors should propagate.' );
} catch ( RuntimeException $error ) {
	projection_assert( 'Transport failed.' === $error->getMessage(), 'The original transport exception should propagate.' );
}
projection_assert( empty( $GLOBALS['projection_filters']['ec_cross_site_use_http_loopback'] ), 'Thrown dispatch must remove its temporary filter.' );
projection_assert( array() === extrachill_blog_get_artist_platform_activity( new WP_Term() ), 'Artist Platform activity never falls back to cross-site transport.' );

$artist_source = file_get_contents( dirname( __DIR__ ) . '/inc/archive/artist-pillar.php' );
$home_source   = file_get_contents( dirname( __DIR__ ) . '/inc/home/homepage-queries.php' );
projection_assert( false === strpos( $artist_source, "'post_type'           => 'topic'" ), 'Blog must not query Community topic storage.' );
projection_assert( false === strpos( $artist_source, 'bbp_get_topic_permalink' ), 'Blog must not call Community permalink helpers.' );
projection_assert( false === strpos( $artist_source, 'switch_to_blog' ), 'Artist activity must not switch directly into sibling sites.' );
projection_assert( false === strpos( $artist_source, 'ec_cross_site_rest_request' ) && false === strpos( $artist_source, 'ec_cross_site_use_http_loopback' ) && false === strpos( $artist_source, 'extrachill_blog_request_cross_site_ability' ), 'Artist activity has no cross-site HTTP path.' );
projection_assert( false === strpos( $home_source, "'post_type'   => 'festival_wire'" ), 'Blog must not query Wire storage.' );
projection_assert( false === strpos( $home_source, 'switch_to_blog' ), 'Homepage activity must not switch directly into Wire.' );

fwrite( STDOUT, "Owner activity projection tests passed.\n" );
