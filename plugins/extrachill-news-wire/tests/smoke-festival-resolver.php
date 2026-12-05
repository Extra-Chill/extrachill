<?php
/**
 * Smoke test for story-based Festival Wire festival resolution.
 *
 * Run with: php tests/smoke-festival-resolver.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$terms = array(
	(object) array( 'term_id' => 3, 'name' => 'Bonnaroo', 'count' => 535 ),
	(object) array( 'term_id' => 45, 'name' => 'Riot Fest', 'count' => 120 ),
	(object) array( 'term_id' => 98, 'name' => 'Hulaween', 'count' => 80 ),
	(object) array( 'term_id' => 120, 'name' => 'Resonate Suwannee', 'count' => 4 ),
	(object) array( 'term_id' => 130, 'name' => 'Suwannee Hulaween', 'count' => 2 ),
	(object) array( 'term_id' => 140, 'name' => 'Electric Forest Festival', 'count' => 40 ),
	(object) array( 'term_id' => 356, 'name' => 'ai_decides', 'count' => 1 ),
);
$posts = array(
	501 => (object) array(
		'ID'           => 501,
		'post_title'   => 'Resonate Suwannee Announces April 15–17, 2027 Return to Live Oak, Florida',
		'post_content' => '<p>The Spirit of Suwannee Music Park will host the festival again, months after Hulaween.</p>',
	),
	502 => (object) array(
		'ID'           => 502,
		'post_title'   => 'Hulaween 2027 Lineup Drops',
		'post_content' => '<p>Big names.</p>',
	),
	503 => (object) array(
		'ID'           => 503,
		'post_title'   => 'Multi-term editorial post',
		'post_content' => '<p>Riot Fest news.</p>',
	),
);
$post_terms     = array( 501 => array( 98 ), 502 => array( 98 ), 503 => array( 3, 45 ) );
$set_calls      = array();
$editor_request = false;

function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function remove_accents( $value ) { return $value; }
function is_wp_error( $value ) { return false; }
function get_terms( $args ) { global $terms; return $terms; }
function get_term( $term_id, $taxonomy ) { return null; }
function get_post_type( $post_id ) { global $posts; return isset( $posts[ $post_id ] ) ? 'festival_wire' : 'post'; }
function get_post( $post_id ) { global $posts; return $posts[ $post_id ] ?? null; }
function get_posts( $args ) { global $posts; return 1 === $args['paged'] ? array_keys( $posts ) : array(); }
function wp_get_object_terms( $post_id ) { global $post_terms; return $post_terms[ $post_id ] ?? array(); }
function wp_set_object_terms( $post_id, $term_ids, $taxonomy ) {
	global $post_terms, $set_calls;
	$set_calls[]            = $post_id . ':' . implode( ',', $term_ids );
	$post_terms[ $post_id ] = $term_ids;
	ec_news_wire_resolve_festival_on_assign( $post_id, $term_ids, $term_ids, $taxonomy );
	return $term_ids;
}
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function is_admin() { global $editor_request; return $editor_request; }
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return false; }
function add_filter() {}
function add_action() {}
function apply_filters( $hook, $value ) { return $value; }
function do_action() {}

require dirname( __DIR__ ) . '/includes/classification.php';
require dirname( __DIR__ ) . '/includes/festival-resolver.php';

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

// Resolver behaviour.
$result = ec_news_wire_resolve_story_festival( $posts[501]->post_title, $posts[501]->post_content, 98 );
expect( 120 === $result['term_id'] && 'title' === $result['source'], 'Resonate story from r/hulaween must resolve to Resonate Suwannee.' );

$result = ec_news_wire_resolve_story_festival( 'Hulaween 2027 Lineup Drops', '', 98 );
expect( 98 === $result['term_id'] && 'hint' === $result['source'], 'Title naming the source festival keeps the hint.' );

$result = ec_news_wire_resolve_story_festival( 'Suwannee Hulaween sells out', '', 98 );
expect( 130 === $result['term_id'], 'Longer overlapping term names must win over shorter ones.' );

$result = ec_news_wire_resolve_story_festival( "Riot Fest's 2027 dates are here", '', 3 );
expect( 45 === $result['term_id'], 'Possessive mentions must still match.' );

$result = ec_news_wire_resolve_story_festival( 'Electric Forest adds a second weekend', '', 0 );
expect( 140 === $result['term_id'], 'Trailing "Festival" in term names is optional in story text.' );

$result = ec_news_wire_resolve_story_festival( 'Lineup thoughts?', '<p>Better than Bonnaroo, and Bonnaroo is great.</p>', 98 );
expect( 3 === $result['term_id'] && 'body' === $result['source'], 'A sole body festival replaces an unmentioned hint.' );

$result = ec_news_wire_resolve_story_festival( 'Lineup thoughts?', '<p>Better than Bonnaroo or Riot Fest.</p>', 98 );
expect( 98 === $result['term_id'], 'Several body festivals keep the source hint.' );

$result = ec_news_wire_resolve_story_festival( 'Tickets on sale Friday', '<p>See you there.</p>', 98 );
expect( 98 === $result['term_id'] && 'hint' === $result['source'], 'Stories naming no festival fall back to the hint.' );

$result = ec_news_wire_resolve_story_festival( 'Coachella 2027 announced', '', 98 );
expect( 98 === $result['term_id'], 'Unknown festivals never create or pick new terms.' );

$result = ec_news_wire_resolve_story_festival( 'AI decides nothing here', '', 0 );
expect( 0 === $result['term_id'], 'Placeholder terms are never matched.' );

// Publish-time hook: pre-selected Hulaween on the Resonate story is corrected.
$set_calls = array();
wp_set_object_terms( 501, array( 98 ), 'festival' );
expect( array( 120 ) === $post_terms[501], 'Publish-time assignment must be corrected to the story festival.' );
expect( array( '501:98', '501:120' ) === $set_calls, 'Correction must happen once without recursion.' );

// Interactive editor requests are trusted.
$editor_request  = true;
$post_terms[501] = array( 98 );
$set_calls       = array();
ec_news_wire_resolve_festival_on_assign( 501, array( 98 ), array(), 'festival' );
expect( array() === $set_calls, 'Editor assignments must not be overridden.' );
$editor_request = false;

// Audit: dry-run reports, apply repairs.
$post_terms[501] = array( 98 );
$set_calls       = array();
$findings        = ec_news_wire_audit_festival_assignments( false );
expect( 1 === count( $findings ) && 501 === $findings[0]['post_id'] && 'Resonate Suwannee' === $findings[0]['target'], 'Dry-run must report only the mismatched Resonate post.' );
expect( array() === $set_calls, 'Dry-run audit must not mutate relationships.' );

$findings = ec_news_wire_audit_festival_assignments( true );
expect( 'repaired' === $findings[0]['result'] && array( 120 ) === $post_terms[501], 'Apply must reassign the mismatched post.' );
expect( array( 3, 45 ) === $post_terms[503], 'Multi-festival posts must be left alone.' );

echo "Festival resolver smoke tests passed.\n";
