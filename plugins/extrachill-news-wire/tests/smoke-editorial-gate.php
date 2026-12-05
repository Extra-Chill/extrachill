<?php
/**
 * Smoke test for the Festival Wire editorial gate.
 *
 * Run with: php tests/smoke-editorial-gate.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$hooks         = array();
$meta          = array();
$logs          = array();
$posts         = array();
$hold_override = null;

function add_filter( $hook, $callback ) { global $hooks; $hooks[ $hook ] = $callback; }
function add_action( $hook, $callback ) { global $hooks; $hooks[ $hook ] = $callback; }
function apply_filters( $hook, $value ) { global $hold_override; return 'ec_news_wire_editorial_gate_hold' === $hook && null !== $hold_override ? $hold_override : $value; }
function do_action( $hook, ...$args ) { global $logs; if ( 'datamachine_log' === $hook ) { $logs[] = $args; } }
function wp_strip_all_tags( $text ) { return trim( strip_tags( $text ) ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_is_post_revision( $post_id ) { return false; }
function get_post_meta( $post_id, $key ) { global $meta; return $meta[ $post_id ][ $key ] ?? ''; }
function update_post_meta( $post_id, $key, $value ) { global $meta; $meta[ $post_id ][ $key ] = $value; return true; }
function get_post( $post_id ) { global $posts; return $posts[ $post_id ] ?? null; }
function get_posts( $args ) { global $posts; return 1 === $args['paged'] ? array_keys( $posts ) : array(); }

require dirname( __DIR__ ) . '/includes/editorial-gate.php';

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

// Classifier contract: concrete developments get a typed, publishable result.
$news = array(
	'Mad Cool 2027 Lineup Leak Names Three Headliners'          => 'lineup',
	'Bonnaroo Presale Tickets Sell Out in Minutes'             => 'tickets',
	'EDC Founder Faces Backlash Over Insomniac Comments'       => 'business',
	'Lollapalooza 2026 Rumors Point to Surprise Headliner'     => 'lineup',
	'Electric Forest Bans Totems Under New Policy'             => 'policy',
	'Fan Injured After Stage Collapse at Rolling Loud'         => 'incident',
	'Festival Organizers Sued Over Refund Delays'              => 'incident',
	'Shaky Knees Moves to New Dates in October'                => 'dates',
	'Coachella Adds Shuttle Routes and Parking Changes'        => 'logistics',
	'Primavera Sound Cancels Its Los Angeles Edition'          => 'announcement',
	'Fans React as Coachella Announces Lineup'                 => 'lineup',
);
foreach ( $news as $title => $type ) {
	$result = ec_news_wire_classify_story( $title, '' );
	expect( $type === $result['type'], "'{$title}' must classify as {$type}, got {$result['type']}." );
	expect( true === $result['publishable'], "'{$title}' must be publishable." );
	expect( in_array( $result['type'], ec_news_wire_story_types(), true ), 'Types must come from the declared vocabulary.' );
}

// Classifier contract: community chatter is not publishable.
$chatter = array(
	"Fans Debate a Coachella '99 Reunion Concept",
	'Electric Forest Campers Swear by Merino Wool Socks',
	'Coachella 2010 Photos Spark Nostalgia',
	'Reddit Spotlight: Best Bonnaroo Moments',
	'Dream Lineup Thread for Lollapalooza 2027',
	'Fans Reminisce About Their First Festival',
	'A Quiet Sunday at the Campground',
);
foreach ( $chatter as $title ) {
	$result = ec_news_wire_classify_story( $title, '<p>Users on the subreddit shared stories.</p>' );
	expect( 'chatter' === $result['type'], "'{$title}' must classify as chatter, got {$result['type']}." );
	expect( false === $result['publishable'], "'{$title}' must not be publishable." );
	expect( '' !== $result['reason'], 'Chatter decisions must explain themselves.' );
}

// Body-only evidence needs more than one incidental signal.
expect( 'chatter' === ec_news_wire_classify_story( 'Weekend Notes', '<p>Somebody mentioned tickets.</p>' )['type'], 'One incidental body signal must not count as a development.' );
expect( 'tickets' === ec_news_wire_classify_story( 'Weekend Notes', '<p>Presale tickets go on sale Friday; VIP passes follow.</p>' )['type'], 'Strong body evidence must classify the story.' );

// Skip path: a new machine-published chatter story is held as a draft.
$gate = $hooks['wp_insert_post_data'];
$data = array( 'post_type' => 'festival_wire', 'post_status' => 'publish', 'post_title' => 'Coachella 2010 Photos Spark Nostalgia', 'post_content' => '<p>Fans shared photos.</p>' );
$out  = $gate( $data, array() );
expect( 'draft' === $out['post_status'], 'Chatter must be held as draft before publish.' );
expect( 1 === count( $logs ) && 'info' === $logs[0][0], 'Holding a story must log through Data Machine.' );

$posts[101] = (object) array( 'ID' => 101, 'post_type' => 'festival_wire', 'post_status' => 'draft', 'post_title' => $data['post_title'], 'post_content' => $data['post_content'] );
$hooks['wp_after_insert_post']( 101, $posts[101] );
expect( 'chatter' === $meta[101][ EC_NEWS_WIRE_STORY_TYPE_META ], 'The held story must store its story type.' );

// Publish path: concrete news passes untouched and stores its type.
$news_data = array( 'post_type' => 'festival_wire', 'post_status' => 'publish', 'post_title' => 'Bonnaroo Presale Tickets Sell Out in Minutes', 'post_content' => '<p>Presale ended.</p>' );
expect( $news_data === $gate( $news_data, array() ), 'Concrete news must publish unchanged.' );
$posts[102] = (object) array( 'ID' => 102, 'post_type' => 'festival_wire', 'post_status' => 'publish', 'post_title' => $news_data['post_title'], 'post_content' => $news_data['post_content'] );
$hooks['wp_after_insert_post']( 102, $posts[102] );
expect( 'tickets' === $meta[102][ EC_NEWS_WIRE_STORY_TYPE_META ], 'Published news must store its story type.' );

// Scope: editor updates, other post types, and drafts are not gated.
expect( 'publish' === $gate( $data, array( 'ID' => 55 ) )['post_status'], 'Editor updates to existing posts must not be gated.' );
expect( 'publish' === $gate( array_merge( $data, array( 'post_type' => 'post' ) ), array() )['post_status'], 'Other post types must not be gated.' );
$hold_override = false;
expect( 'publish' === $gate( $data, array() )['post_status'], 'The hold filter must be able to release a story.' );
$hold_override = null;

// Editors keep an overridden type.
$meta[102][ EC_NEWS_WIRE_STORY_TYPE_META ] = 'announcement';
$hooks['wp_after_insert_post']( 102, $posts[102] );
expect( 'announcement' === $meta[102][ EC_NEWS_WIRE_STORY_TYPE_META ], 'Existing story types must not be overwritten on save.' );

// Audit: dry-run reports without writing; --store writes meta only.
$posts[103] = (object) array( 'ID' => 103, 'post_type' => 'festival_wire', 'post_status' => 'publish', 'post_title' => 'Fans Reminisce About Their First Festival', 'post_content' => '' );
$before     = $meta;
$report     = ec_news_wire_audit_story_types();
expect( $before === $meta, 'Dry-run audit must not write meta.' );
expect( 3 === count( $report['rows'] ), 'Audit must report every scanned post.' );
expect( 2 === $report['counts']['chatter'] && 1 === $report['counts']['tickets'], 'Audit must count posts by story type.' );
expect( 1 === count( ec_news_wire_audit_story_types( array( 'limit' => 1 ) )['rows'] ), 'Audit must honor --limit.' );

$report = ec_news_wire_audit_story_types( array( 'store' => true ) );
expect( 'chatter' === $meta[103][ EC_NEWS_WIRE_STORY_TYPE_META ], 'Store mode must persist computed types.' );
expect( isset( $posts[103] ), 'Audit must never delete posts.' );

echo "Editorial gate smoke tests passed.\n";
