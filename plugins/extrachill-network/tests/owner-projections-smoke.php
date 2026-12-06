<?php
/**
 * Owner-published activity projections (#1835).
 *
 * Covers the producer side: owners build projections in their own runtime
 * through their abilities and write the version-one envelope into their own
 * blog cache, keyed per artist slug; cold misses and change hooks add keys to
 * one bounded pending set per owner blog, drained by a single argument-less
 * event; the hourly backstop rebuilds seeds and active keys. And
 * the shared read helper: in-process switch_to_blog + get_transient, null on
 * a miss, blog context always restored, no transport.
 *
 * Run: php tests/owner-projections-smoke.php
 *
 * @package ExtraChill\Network
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {}

$GLOBALS['op_blog']       = 1;
$GLOBALS['op_cache']      = array();
$GLOBALS['op_ttls']       = array();
$GLOBALS['op_options']    = array();
$GLOBALS['op_scheduled']  = array();
$GLOBALS['op_recurring']  = array();
$GLOBALS['op_actions']    = array();
$GLOBALS['op_executions'] = array();
$GLOBALS['op_abilities']  = array();
$GLOBALS['op_terms']      = array();
$GLOBALS['op_post_types'] = array();
$GLOBALS['op_comments']   = array();
$GLOBALS['op_transport']  = array();

function add_action( $hook, $callback ) {
	$GLOBALS['op_actions'][ $hook ][] = $callback;
}
function wp_json_encode( $value ) {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stub for wp_json_encode().
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
function ec_get_blog_id( $site_key ) {
	return array(
		'main'      => 1,
		'community' => 2,
		'events'    => 7,
	)[ $site_key ] ?? 0;
}
function get_current_blog_id() {
	return $GLOBALS['op_blog'];
}
function switch_to_blog( $blog_id ) {
	$GLOBALS['op_stack'][] = $GLOBALS['op_blog'];
	$GLOBALS['op_blog']    = (int) $blog_id;
}
function restore_current_blog() {
	$GLOBALS['op_blog'] = array_pop( $GLOBALS['op_stack'] );
}
function get_transient( $key ) {
	return $GLOBALS['op_cache'][ get_current_blog_id() ][ $key ] ?? false;
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['op_cache'][ get_current_blog_id() ][ $key ] = $value;
	$GLOBALS['op_ttls'][ get_current_blog_id() ][ $key ]  = $ttl;
	return true;
}
function delete_transient( $key ) {
	unset( $GLOBALS['op_cache'][ get_current_blog_id() ][ $key ] );
	return true;
}
function get_option( $name, $default_value = false ) {
	return $GLOBALS['op_options'][ get_current_blog_id() ][ $name ] ?? $default_value;
}
function update_option( $name, $value ) {
	$GLOBALS['op_options'][ get_current_blog_id() ][ $name ] = $value;
	return true;
}
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['op_scheduled'] as $event ) {
		if ( get_current_blog_id() === $event[0] && $hook === $event[1] && $args === $event[2] ) {
			return $event[3];
		}
	}
	foreach ( $GLOBALS['op_recurring'] as $event ) {
		if ( get_current_blog_id() === $event[0] && $hook === $event[1] ) {
			return 1;
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['op_scheduled'][] = array( get_current_blog_id(), $hook, $args, $timestamp );
	return true;
}
function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	$GLOBALS['op_recurring'][] = array( get_current_blog_id(), $hook, $recurrence );
	return true;
}
function wp_get_ability( $name ) {
	if ( ! isset( $GLOBALS['op_abilities'][ $name ] ) ) {
		return null;
	}
	return new class( $name ) {
		private $name;
		public function __construct( $name ) {
			$this->name = $name;
		}
		public function execute( $input ) {
			$GLOBALS['op_executions'][] = array( get_current_blog_id(), $this->name, $input );
			return call_user_func( $GLOBALS['op_abilities'][ $this->name ], $input );
		}
	};
}
function wp_get_object_terms( $post_id ) {
	return $GLOBALS['op_terms'][ $post_id ] ?? array();
}
function get_post_type( $post_id ) {
	return $GLOBALS['op_post_types'][ $post_id ] ?? false;
}
final class WP_Term {
	public $slug = '';
}

function get_term_by( $field, $value ) {
	$slugs = array(
		31 => 'old-artist',
		32 => 'kept-artist',
		33 => 'new-artist',
	);
	if ( ! isset( $slugs[ $value ] ) ) {
		return false;
	}
	$term       = new WP_Term();
	$term->slug = $slugs[ $value ];
	return $term;
}
function get_comment( $comment_id ) {
	return $GLOBALS['op_comments'][ $comment_id ] ?? null;
}
function ec_cross_site_rest_request() {
	$GLOBALS['op_transport'][] = func_get_args();
	return null;
}

require dirname( __DIR__ ) . '/inc/owner-projections/owner-projections.php';
require dirname( __DIR__ ) . '/inc/owner-projections/change-hooks.php';

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
};

$events_input = array(
	'taxonomy'  => 'artist',
	'term_slug' => 'test-artist',
	'scope'     => 'all',
	'limit'     => 4,
);
$events_key   = ec_owner_projection_key( 'events-artist-activity', $events_input );

$assert( empty( $GLOBALS['op_actions']['ec_refresh_owner_projection'] ), 'The per-key refresh event is gone.' );

// Hooks are wired: drain, rebuild, backstop, and the owner change hooks.
foreach ( array( 'ec_drain_owner_projections', 'ec_rebuild_owner_projection', 'ec_owner_projection_backstop', 'init', 'wp_after_insert_post', 'before_delete_post', 'set_object_terms', 'transition_post_status', 'wp_insert_comment', 'transition_comment_status', 'edit_comment', 'delete_comment' ) as $hook ) {
	$assert( ! empty( $GLOBALS['op_actions'][ $hook ] ), "{$hook} is hooked." );
}

// Keys are per artist slug and stable.
$assert( $events_key === ec_owner_projection_key( 'events-artist-activity', ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => 'test-artist' ) ) ), 'Consumer and owner agree on the per-artist key.' );
$assert( $events_key !== ec_owner_projection_key( 'events-artist-activity', ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => 'other-artist' ) ) ), 'Each artist slug has its own key.' );
$assert( null === ec_owner_projection_normalize_community_input( array( 'artist_slug' => 'Not Valid!' ) ), 'Community inputs the owner would reject are refused.' );
$assert( null === ec_owner_projection_normalize_community_input( array( 'activity_types' => array( 'mention' ) ) ), 'Unknown activity types are refused.' );

// Read helper: miss, hit, invalid, context restore.
$assert( null === ec_read_owner_projection( 'events', $events_key ), 'A miss reads null.' );
$GLOBALS['op_cache'][7][ $events_key ] = array(
	'schema_version' => '1',
	'items'          => array( array( 'title' => 'Show' ) ),
);
$assert( array( array( 'title' => 'Show' ) ) === ec_read_owner_projection( 'events', $events_key )['items'], 'A hit reads the owner envelope.' );
$assert( 1 === get_current_blog_id() && empty( $GLOBALS['op_stack'] ), 'The read restores the blog.' );
$GLOBALS['op_cache'][7][ $events_key ] = array( 'items' => array() );
$assert( null === ec_read_owner_projection( 'events', $events_key ), 'An invalid value reads null.' );
$assert( null === ec_read_owner_projection( 'nowhere', $events_key ), 'An unknown site reads null.' );
$assert( array() === $GLOBALS['op_transport'], 'Reads never use transport.' );

// Consumer cold miss: null, one pending entry, one drain event, no transport.
$GLOBALS['op_cache'] = array();
$drain_events        = static fn() => array_map( static fn( $e ) => array_slice( $e, 0, 3 ), $GLOBALS['op_scheduled'] );
$assert( null === ec_get_owner_projection( 'events-artist-activity', array( 'term_slug' => 'test-artist' ) ), 'A cold consumer read returns null.' );
$assert(
	array(
		$events_key => array(
			'name'  => 'events-artist-activity',
			'input' => $events_input,
		),
	) === $GLOBALS['op_cache'][7]['ec_owner_projection_pending'],
	'A cold read adds the key to the events blog pending set.'
);
$assert( array( array( 7, 'ec_drain_owner_projections', array() ) ) === $drain_events(), 'A cold read queues one argument-less drain on the events blog.' );
$assert( 1 === get_current_blog_id() && empty( $GLOBALS['op_stack'] ), 'Queueing restores the blog.' );
$assert( array() === $GLOBALS['op_transport'], 'A cold read never uses transport.' );

// A repeated miss on the same slug is a no-op.
$GLOBALS['op_ttls'] = array();
$assert( null === ec_get_owner_projection( 'events-artist-activity', array( 'term_slug' => 'test-artist' ) ), 'A repeated cold read returns null.' );
$assert( 1 === count( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] ), 'A repeated miss adds nothing to the pending set.' );
$assert( empty( $GLOBALS['op_ttls'][7]['ec_owner_projection_pending'] ), 'A repeated miss does not rewrite the pending set.' );
$assert( 1 === count( $GLOBALS['op_scheduled'] ), 'A repeated miss queues no second event.' );

// A crawler sweep: the set caps at 200 and the cron holds one drain entry.
for ( $i = 0; $i < 260; $i++ ) {
	ec_get_owner_projection( 'events-artist-activity', array( 'term_slug' => 'sweep-' . $i ) );
}
$pending = $GLOBALS['op_cache'][7]['ec_owner_projection_pending'];
$assert( 200 === count( $pending ), 'The pending set holds at most 200 keys.' );
$assert( isset( $pending[ $events_key ] ) && 'sweep-198' === end( $pending )['input']['term_slug'], 'A full set drops new keys and keeps the queued ones.' );
$assert( false === ec_schedule_owner_projection_refresh( 'events-artist-activity', array( 'term_slug' => 'one-more' ) ), 'Queueing into a full set reports nothing pending.' );
$assert( array( array( 7, 'ec_drain_owner_projections', array() ) ) === $drain_events(), 'However many keys are pending, the events cron holds one drain event.' );
$assert( false === ec_schedule_owner_projection_refresh( 'events-artist-activity', array( 'term_slug' => 'Not Valid!' ) ), 'Invalid input is never queued.' );

// The owner refresh only builds on the owner blog.
$GLOBALS['op_abilities']['data-machine-events/events-by-term'] = static function ( $input ) {
	return array(
		'taxonomy'  => 'artist',
		'term_slug' => $input['term_slug'],
		'found'     => true,
		'upcoming'  => array( array( 'title' => 'Next show' ) ),
		'past'      => array( array( 'title' => 'Last show' ) ),
	);
};
$assert( null === ec_build_owner_projection( 'events-artist-activity', $events_input ), 'A non-owner blog never builds.' );
$assert( array() === $GLOBALS['op_executions'], 'A non-owner blog never executes the owner ability.' );

// The drain only builds on the owner blog: elsewhere it finds nothing pending.
$assert( 0 === ec_drain_owner_projections(), 'A blog with no pending set drains nothing.' );
$assert( array() === $GLOBALS['op_executions'], 'A non-owner drain never executes the owner ability.' );

// Owner runtime: the events blog drains 50 keys per run and requeues itself.
$GLOBALS['op_blog']      = 7;
$GLOBALS['op_scheduled'] = array(); // WP-Cron unschedules an event before running it.
$assert( 50 === ec_drain_owner_projections(), 'One drain run builds 50 pending keys.' );
$assert( 50 === count( $GLOBALS['op_executions'] ) && $events_input === $GLOBALS['op_executions'][0][2], 'The drain builds the oldest pending keys first.' );
$assert( 150 === count( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] ), 'The drain writes the remainder back.' );
$assert( array( array( 7, 'ec_drain_owner_projections', array() ) ) === $drain_events(), 'The drain requeues itself while keys remain.' );
for ( $run = 0; $run < 3; $run++ ) {
	$GLOBALS['op_scheduled'] = array();
	ec_drain_owner_projections();
}
$assert( 200 === count( $GLOBALS['op_executions'] ), 'Four runs build the whole set.' );
$assert( ! isset( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] ), 'An empty set is deleted.' );
$assert( array() === $GLOBALS['op_scheduled'], 'The drain stops requeueing once the set is empty.' );
$GLOBALS['op_cache']      = array();
$GLOBALS['op_options']    = array();
$GLOBALS['op_executions'] = array();

// Owner build on the events blog.
$built              = ec_build_owner_projection( 'events-artist-activity', $events_input );
$assert(
	array(
		'schema_version' => '1',
		'items'          => array( array( 'title' => 'Next show' ), array( 'title' => 'Last show' ) ),
	) === $built,
	'The events projection wraps upcoming then past rows in the version-one envelope.'
);
$assert( array( array( 7, 'data-machine-events/events-by-term', $events_input ) ) === $GLOBALS['op_executions'], 'The owner ability runs on the events blog with taxonomy=artist, scope=all, limit=4.' );
$assert( $built === $GLOBALS['op_cache'][7][ $events_key ], 'The owner writes the projection into its own blog cache.' );
$assert( 10800 === $GLOBALS['op_ttls'][7][ $events_key ], 'Projections outlive the hourly backstop.' );
$assert( isset( $GLOBALS['op_options'][7]['ec_owner_projection_registry'][ $events_key ] ), 'The built key joins the active registry.' );

// Consumers on another blog now read it in-process.
$GLOBALS['op_blog']      = 1;
$GLOBALS['op_scheduled'] = array();
$assert( $built === ec_get_owner_projection( 'events-artist-activity', array( 'term_slug' => 'test-artist' ) ), 'A consumer reads the owner projection.' );
$assert( array() === $GLOBALS['op_scheduled'], 'A warm read schedules nothing.' );

// A failing owner ability stores an empty projection briefly.
$GLOBALS['op_blog']                                            = 7;
$GLOBALS['op_abilities']['data-machine-events/events-by-term'] = static function () {
	return new WP_Error();
};
$failed_input = ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => 'broken' ) );
$failed       = ec_build_owner_projection( 'events-artist-activity', $failed_input );
$assert( array() === $failed['items'], 'A failed build stores an empty envelope.' );
$assert( 600 === $GLOBALS['op_ttls'][7][ ec_owner_projection_key( 'events-artist-activity', $failed_input ) ], 'A failed build is stored briefly.' );

// Events change hooks: saving an event queues each artist on it.
$pending_slugs             = static fn() => array_map( static fn( $e ) => $e['input']['term_slug'], array_values( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] ?? array() ) );
unset( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] );
$GLOBALS['op_scheduled']   = array();
$GLOBALS['op_terms'][501]  = array( 'artist-one', 'artist-two' );
$GLOBALS['op_post_types']  = array(
	501 => 'data_machine_events',
	502 => 'post',
);
$event_post                = (object) array( 'post_type' => 'data_machine_events' );
$before                    = count( $GLOBALS['op_executions'] );
ec_owner_projection_event_saved( 501, $event_post );
$assert( array( 'artist-one', 'artist-two' ) === $pending_slugs(), 'Saving an event adds each artist to the pending set.' );
$assert( array( array( 7, 'ec_drain_owner_projections', array() ) ) === $drain_events(), 'Event changes share the single drain event.' );
$assert( count( $GLOBALS['op_executions'] ) === $before, 'The change request itself builds nothing.' );
ec_owner_projection_event_saved( 502, (object) array( 'post_type' => 'post' ) );
$assert( 2 === count( $pending_slugs() ), 'Other post types are ignored.' );
unset( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] );
ec_owner_projection_event_terms_set( 501, array(), array( 32, 33 ), 'artist', false, array( 31, 32 ) );
$assert( array( 'new-artist', 'old-artist' ) === $pending_slugs(), 'Adding or removing an artist queues both sides of the change.' );
$assert( 1 === count( $GLOBALS['op_scheduled'] ), 'Change hooks never add a second drain event.' );
unset( $GLOBALS['op_cache'][7]['ec_owner_projection_pending'] );
$GLOBALS['op_scheduled'] = array();
$GLOBALS['op_blog']      = 1;
ec_owner_projection_event_saved( 501, $event_post );
$assert( array() === $GLOBALS['op_scheduled'] && array() === $pending_slugs(), 'Event hooks only run on the events blog.' );
$assert( count( $GLOBALS['op_executions'] ) === $before, 'Change hooks never execute the owner ability inline.' );

// Community change hooks: a published forum post or approved comment rebuilds.
$GLOBALS['op_blog'] = 2;
ec_owner_projection_forum_post_transition( 'publish', 'draft', (object) array( 'post_type' => 'topic' ) );
$assert( array( array( 2, 'ec_rebuild_owner_projection', array( 'community-recent-activity' ) ) ) === array_map( static fn( $e ) => array_slice( $e, 0, 3 ), $GLOBALS['op_scheduled'] ), 'Publishing a topic schedules a community rebuild.' );
$assert( $GLOBALS['op_scheduled'][0][3] > time(), 'The rebuild is delayed to coalesce bursts.' );
$GLOBALS['op_scheduled'] = array();
ec_owner_projection_forum_post_transition( 'draft', 'pending', (object) array( 'post_type' => 'reply' ) );
$assert( array() === $GLOBALS['op_scheduled'], 'Non-public forum changes are ignored.' );
$GLOBALS['op_blog'] = 1;
ec_owner_projection_comment_inserted( 9, (object) array( 'comment_approved' => '0' ) );
$assert( array() === $GLOBALS['op_scheduled'], 'Unapproved comments are ignored.' );
ec_owner_projection_comment_transition( 'approved', 'unapproved' );
$assert( 2 === $GLOBALS['op_scheduled'][0][0] && 'ec_rebuild_owner_projection' === $GLOBALS['op_scheduled'][0][1], 'Approving a comment on another site schedules the rebuild on the community blog.' );
$assert( 1 === get_current_blog_id(), 'Comment hooks restore the blog.' );

// Community owner runtime: rebuild covers seeds and active artist keys.
$GLOBALS['op_executions']                                            = array();
$GLOBALS['op_abilities']['extrachill/community-recent-public-activity'] = static function ( $input ) {
	return array(
		'schema_version' => '1',
		'items'          => array( array( 'title' => 'Feed ' . wp_json_encode( $input ) ) ),
	);
};
$GLOBALS['op_blog'] = 2;
$artist_input       = ec_owner_projection_normalize_community_input(
	array(
		'artist_slug' => 'test-artist',
		'limit'       => 4,
	)
);
ec_build_owner_projection( 'community-recent-activity', $artist_input );
$GLOBALS['op_executions'] = array();
$assert( 3 === ec_rebuild_owner_projection( 'community-recent-activity' ), 'The rebuild covers both seeds and the active artist key.' );
$assert(
	array(
		array( 'limit' => 5 ),
		array( 'limit' => 3 ),
		$artist_input,
	) === array_column( $GLOBALS['op_executions'], 2 ),
	'The widget (limit 5), homepage (limit 3), and artist-scoped feeds are rebuilt.'
);
$assert( isset( $GLOBALS['op_cache'][2][ ec_owner_projection_key( 'community-recent-activity', array( 'limit' => 5 ) ) ] ), 'The unscoped widget feed is stored on the community blog.' );
$assert( 0 === ec_rebuild_owner_projection( 'events-artist-activity' ), 'A blog never rebuilds projections it does not own.' );

// Backstop: hourly, only on owner blogs; it rebuilds what the blog owns.
$GLOBALS['op_recurring'] = array();
$GLOBALS['op_blog']      = 1;
ec_owner_projection_register_backstop();
$assert( array() === $GLOBALS['op_recurring'], 'Non-owner blogs get no backstop.' );
foreach ( array( 2, 7 ) as $owner_blog ) {
	$GLOBALS['op_blog'] = $owner_blog;
	ec_owner_projection_register_backstop();
	ec_owner_projection_register_backstop();
}
$assert(
	array(
		array( 2, 'ec_owner_projection_backstop', 'hourly' ),
		array( 7, 'ec_owner_projection_backstop', 'hourly' ),
	) === $GLOBALS['op_recurring'],
	'Each owner blog schedules one hourly backstop.'
);
$GLOBALS['op_blog']       = 7;
$GLOBALS['op_executions'] = array();
$GLOBALS['op_abilities']['data-machine-events/events-by-term'] = static function () {
	return array(
		'upcoming' => array(),
		'past'     => array(),
	);
};
$assert( 2 === ec_owner_projection_backstop(), 'The events backstop rebuilds every active artist key.' );
$assert( array( 'data-machine-events/events-by-term' ) === array_values( array_unique( array_column( $GLOBALS['op_executions'], 1 ) ) ), 'The events backstop only runs the events ability.' );

// The registry is bounded.
$GLOBALS['op_options'][7] = array();
for ( $i = 0; $i < 505; $i++ ) {
	ec_owner_projection_register( 'events-artist-activity', ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => 'artist-' . $i ) ) );
}
$registry = $GLOBALS['op_options'][7]['ec_owner_projection_registry'];
$assert( 500 === count( $registry ), 'The registry keeps at most 500 keys.' );
$assert( 'artist-504' === end( $registry )['input']['term_slug'] && 'artist-5' === reset( $registry )['input']['term_slug'], 'The registry drops the least recently requested keys.' );

$assert( array() === $GLOBALS['op_transport'], 'Nothing in the projection lifecycle uses transport.' );

echo "Owner projection checks passed.\n";
