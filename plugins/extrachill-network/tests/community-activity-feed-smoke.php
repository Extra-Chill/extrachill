<?php
/**
 * Community activity adapter: reads the one community activity feed (#1653).
 *
 * Covers that the sidebar widget and the blog homepage card read the
 * community-owned projection of the
 * `extrachill/community-recent-public-activity` result from the community
 * blog cache, in-process (no local query or merge, no HTTP), for every item
 * type, item mapping for topics, replies, and article and event comments,
 * type narrowing, cold misses, the rendered "commented on" line, and the blog
 * homepage card rendering comment items (#1835).
 *
 * Run: php tests/community-activity-feed-smoke.php
 *
 * @package ExtraChill\Network
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ec_activity_blog']      = 1;
$GLOBALS['ec_activity_cache']     = array();
$GLOBALS['ec_activity_scheduled'] = array();
$GLOBALS['ec_activity_transport'] = array();

function ec_get_blog_id( $site_key ) {
	return array(
		'main'      => 1,
		'community' => 2,
		'events'    => 7,
	)[ $site_key ] ?? 0;
}
function get_current_blog_id() {
	return $GLOBALS['ec_activity_blog'];
}
function switch_to_blog( $blog_id ) {
	$GLOBALS['ec_activity_blog'] = (int) $blog_id;
}
function restore_current_blog() {
	$GLOBALS['ec_activity_blog'] = 1;
}
function get_transient( $key ) {
	return $GLOBALS['ec_activity_cache'][ get_current_blog_id() ][ $key ] ?? false;
}
function set_transient( $key, $value ) {
	$GLOBALS['ec_activity_cache'][ get_current_blog_id() ][ $key ] = $value;
	return true;
}
function wp_next_scheduled( $hook ) {
	foreach ( $GLOBALS['ec_activity_scheduled'] as $event ) {
		if ( get_current_blog_id() === $event[0] && $hook === $event[1] ) {
			return 1;
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['ec_activity_scheduled'][] = array( get_current_blog_id(), $hook, $args );
	return true;
}
function add_action() {}
function wp_json_encode( $value ) {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stub for wp_json_encode().
}
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, (array) $args );
}
function absint( $value ) {
	return abs( (int) $value );
}
function ec_cross_site_rest_request( $site_key, $method, $path, $args ) {
	$GLOBALS['ec_activity_transport'][] = compact( 'site_key', 'method', 'path', 'args' );
	return null;
}
/**
 * Store a projection in the community blog cache, as the owner would.
 *
 * @param array $input    Ability input.
 * @param mixed $envelope Stored value.
 */
function seed_activity_projection( $input, $envelope ) {
	$GLOBALS['ec_activity_cache'][2][ ec_owner_projection_key( 'community-recent-activity', $input ) ] = $envelope;
}
function esc_html__( $text ) {
	return $text;
}
function __( $text ) {
	return $text;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return (string) $url;
}
function wp_kses_post( $html ) {
	return $html;
}
function human_time_diff() {
	return '1 hour';
}

require dirname( __DIR__ ) . '/inc/owner-projections/owner-projections.php';
require dirname( __DIR__ ) . '/inc/community-activity/community-activity.php';

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
};

$forum = array(
	'name'          => 'General',
	'slug'          => 'general',
	'canonical_url' => 'https://community.example.test/forums/general/',
);

// The owner projection holds the feed already merged by date.
$feed = array(
	'schema_version' => '1',
	'items'          => array(
		array(
			'canonical_url' => 'https://community.example.test/topic/twenty/#post-30',
			'title'         => 'Topic Twenty',
			'timestamp'     => '2026-08-03T12:00:00+00:00',
			'activity_type' => 'reply',
			'actor'         => array(
				'user_id'      => 7,
				'display_name' => 'User 7',
				'profile_url'  => 'https://community.example.test/u/7',
			),
			'relationships' => array(
				'forum'   => $forum,
				'artists' => array(),
			),
		),
		array(
			'canonical_url' => 'https://events.example.test/e/amanda/#comment-501',
			'title'         => 'Comment on Amanda Russell at The Royal',
			'timestamp'     => '2026-08-02T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 0,
				'display_name' => 'Guest',
				'profile_url'  => null,
			),
			'relationships' => array(
				'post' => array(
					'name'          => 'Amanda Russell at The Royal',
					'kind'          => 'event',
					'canonical_url' => 'https://events.example.test/e/amanda/',
				),
			),
		),
		array(
			'canonical_url' => 'https://community.example.test/topic/twenty/',
			'title'         => 'Topic Twenty',
			'timestamp'     => '2026-08-01T12:00:00+00:00',
			'activity_type' => 'discussion',
			'actor'         => array(
				'user_id'      => 7,
				'display_name' => 'User 7',
				'profile_url'  => 'https://community.example.test/u/7',
			),
			'relationships' => array(
				'forum'   => $forum,
				'artists' => array(),
			),
		),
		array(
			'canonical_url' => 'https://example.test/a-review/#comment-77',
			'title'         => 'Comment on A Review',
			'timestamp'     => '2026-07-31T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 8,
				'display_name' => 'User 8',
				'profile_url'  => 'https://community.example.test/u/8',
			),
			'relationships' => array(
				'post' => array(
					'name'          => 'A Review',
					'kind'          => 'article',
					'canonical_url' => 'https://example.test/a-review/',
				),
			),
		),
		array( 'activity_type' => 'unknown' ),
	),
);

seed_activity_projection( array( 'limit' => 5 ), $feed );
$items = extrachill_get_community_activity_items( 5 );
$assert( array() === $GLOBALS['ec_activity_transport'], 'The adapter reads the owner cache without transport.' );
$assert( array() === $GLOBALS['ec_activity_scheduled'], 'A warm owner cache schedules no refresh.' );
$assert( 1 === get_current_blog_id(), 'Reading the owner cache restores the blog context.' );

$assert( array( 'Reply', 'Comment', 'Topic', 'Comment' ) === array_column( $items, 'type' ), 'Feed order is kept and unknown items are dropped.' );
$assert(
	array( 'type', 'username', 'user_profile_url', 'topic_title', 'forum_title', 'date_time', 'forum_url', 'topic_url', 'site_key' ) === array_keys( $items[1] ),
	'Every item exposes the renderer keys.'
);
$assert( array( 'community', 'events', 'community', 'main' ) === array_column( $items, 'site_key' ), 'Items name the site hosting their link: forum items community, event comments events, article comments main.' );
$assert( 'Amanda Russell at The Royal' === $items[1]['topic_title'], 'Comment items carry the event title.' );
$assert( 'https://events.example.test/e/amanda/#comment-501' === $items[1]['topic_url'], 'Comment items link to the comment anchor.' );
$assert( '' === $items[1]['user_profile_url'] && '' === $items[1]['forum_url'], 'Guest comments carry no profile or forum link.' );
$assert( 'General' === $items[0]['forum_title'], 'Forum items carry their forum.' );

$assert( extrachill_get_community_activity_items( 5 ) === $items, 'A second read returns the same items.' );

// Type narrowing stays available to callers and keys its own projection.
$narrowed = array(
	'limit'          => 3,
	'activity_types' => array( 'discussion', 'reply' ),
);
$assert( array() === extrachill_get_community_activity_items( 3, array( 'activity_types' => array( 'discussion', 'reply' ) ) ), 'A cold narrowed read renders nothing.' );
$assert(
	array( array( 2, 'ec_drain_owner_projections', array() ) ) === $GLOBALS['ec_activity_scheduled'],
	'A cold miss queues one argument-less drain on the community blog.'
);
$assert(
	array(
		ec_owner_projection_key( 'community-recent-activity', $narrowed ) => array(
			'name'  => 'community-recent-activity',
			'input' => $narrowed,
		),
	) === $GLOBALS['ec_activity_cache'][2]['ec_owner_projection_pending'],
	'A cold miss queues that exact input in the community pending set.'
);
$assert( array() === $GLOBALS['ec_activity_transport'], 'A cold miss makes no HTTP request.' );
$assert( 1 === get_current_blog_id(), 'Scheduling restores the blog context.' );

// The blog homepage card reads every item type and renders comment items.
$card_path   = dirname( __DIR__, 2 ) . '/extrachill-blog/inc/home/templates/section-community.php';
$card_source = (string) file_get_contents( $card_path );
$assert( ! str_contains( $card_source, 'activity_types' ), 'The blog homepage card does not narrow item types.' );

function is_user_logged_in() {
	return false;
}
function esc_html_e( $text ) {
	echo htmlspecialchars( (string) $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub for esc_html_e().
}
function extrachill_blog_bridge_url( $url, $site_key ) {
	return $url . '|bridge=' . $site_key;
}
seed_activity_projection( array( 'limit' => 3 ), $feed );
$GLOBALS['ec_activity_scheduled'] = array();
ob_start();
require $card_path;
$card_html = (string) ob_get_clean();
$assert( array() === $GLOBALS['ec_activity_scheduled'] && array() === $GLOBALS['ec_activity_transport'], 'The homepage card reads the every-type limit-3 projection in-process.' );
$assert( 4 === substr_count( $card_html, '<span class="home-community-activity-title">' ), 'The card renders every item the feed returns, comments included.' );
$assert( str_contains( $card_html, 'href="https://events.example.test/e/amanda/#comment-501|bridge=events"' ) && str_contains( $card_html, 'Amanda Russell at The Royal' ), 'Event comments link to the comment anchor, bridged to the events site.' );
$assert( str_contains( $card_html, 'Guest · Comment' ), 'Comment items show the commenter and the Comment type.' );
$assert( str_contains( $card_html, 'class="home-community-activity-item ec-cross-site-link" href="https://community.example.test/topic/twenty/#post-30|bridge=community"' ), 'Forum items keep the bridged community link.' );

// An article comment on the homepage links within the main site, unbridged.
$assert( str_contains( $card_html, '<a class="home-community-activity-item" href="https://example.test/a-review/#comment-77">' ), 'Article comments link within the main site with the existing item class.' );
$assert( str_contains( $card_html, 'User 8 · Comment' ), 'Article comments show the commenter.' );

// A cold or invalid owner cache renders the empty state without transport.
$GLOBALS['ec_activity_cache'] = array();
$assert( array() === extrachill_get_community_activity_items( 4 ), 'A cold miss returns no items.' );
seed_activity_projection( array( 'limit' => 4 ), array( 'schema_version' => '2', 'items' => $feed['items'] ) );
$assert( array() === extrachill_get_community_activity_items( 4 ), 'An unsupported envelope returns no items.' );
$assert( array() === $GLOBALS['ec_activity_transport'], 'Misses never fall back to HTTP.' );
ob_start();
extrachill_render_community_activity( array( 'limit' => 4 ) );
$empty_html = (string) ob_get_clean();
$assert( str_contains( $empty_html, 'No recent activity.' ), 'The renderer shows the empty state on a miss.' );

ob_start();
extrachill_render_community_activity(
	array(
		'items'          => $items,
		'render_wrapper' => false,
		'item_class'     => 'sidebar-activity-card',
	)
);
$html = (string) ob_get_clean();
$assert( 4 === substr_count( $html, 'class="community-activity-card sidebar-activity-card"' ), 'Every item renders with the existing activity card classes.' );
$assert( str_contains( $html, 'Guest commented on <a id="topic-2" href="https://events.example.test/e/amanda/#comment-501">Amanda Russell at The Royal</a>' ), 'Comments render a "commented on" line.' );
$assert( str_contains( $html, 'replied to <a id="topic-1"' ) && str_contains( $html, 'posted <a id="topic-3"' ), 'Forum items keep their lines.' );
$assert( str_contains( $html, '<a href="https://community.example.test/u/8">User 8</a> commented on <a id="topic-4" href="https://example.test/a-review/#comment-77">A Review</a>' ), 'Article comments render the same "commented on" line.' );

$widget = (string) file_get_contents( dirname( __DIR__ ) . '/inc/community-activity/sidebar-widget.php' );
$assert( str_contains( $widget, 'extrachill_get_community_activity_items( 5 )' ) && ! str_contains( $widget, 'include_comments' ), 'The sidebar widget reads the whole feed.' );

echo "Community activity feed adapter checks passed.\n";
