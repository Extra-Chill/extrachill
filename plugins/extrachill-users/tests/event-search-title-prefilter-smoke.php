<?php
/**
 * Smoke test: event marking search uses a bounded FULLTEXT title prefilter.
 *
 * Run with: php tests/event-search-title-prefilter-smoke.php
 *
 * @package ExtraChillUsers
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['etp_cache']   = array();
$GLOBALS['etp_indexes'] = array( 'post_title', 'post_excerpt', 'post_content' );
$GLOBALS['etp_show']    = 0;

function wp_cache_get( $key, $group = '' ) {
	return $GLOBALS['etp_cache'][ $group . $key ] ?? false;
}
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
	$GLOBALS['etp_cache'][ $group . $key ] = $value;
	return true;
}
function esc_sql( $value ) {
	return addslashes( $value );
}
function apply_filters( $hook, $value ) {
	return $GLOBALS['etp_filters'][ $hook ] ?? $value;
}

/* Fake wpdb answering only SHOW INDEX. */
class ETP_WPDB {
	public function get_col( $sql, $column = 0 ) {
		++$GLOBALS['etp_show'];
		return 0 === strpos( $sql, 'SHOW INDEX FROM' ) ? $GLOBALS['etp_indexes'] : array();
	}
}
$GLOBALS['wpdb'] = new ETP_WPDB();

/* Load only the helper functions from service.php. */
$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/concert-tracking/service.php' );
$start  = strrpos( substr( $source, 0, strpos( $source, 'function ec_users_build_title_prefilter' ) ), '/**' );
$end    = strrpos( substr( $source, 0, strpos( $source, 'function ec_users_search_events_for_marking' ) ), '/**' );
eval( substr( $source, $start, $end - $start ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only loader.

$failures = 0;
function etp_check( $cond, $msg ) {
	global $failures;
	if ( ! $cond ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$msg}\n" );
	}
}

etp_check( array( 'pils' ) === ec_users_fulltext_prefix_words( 'Pils' ), 'single word' );
etp_check( array( 'tang' ) === ec_users_fulltext_prefix_words( 'Wu-Tang' ), 'short tokens dropped, hyphen splits' );
etp_check( array( 'rage', 'against', 'machine' ) === ec_users_fulltext_prefix_words( 'Rage Against the Machine' ), 'stopwords dropped' );
etp_check( array() === ec_users_fulltext_prefix_words( 'Wu' ), 'too-short query has no words' );
etp_check( array( 'blind', 'tiger', 'various' ) === ec_users_fulltext_prefix_words( 'Blind Tiger (various*' ), 'boolean operators cannot leak through' );
etp_check( array( 'pils' ) === ec_users_fulltext_prefix_words( 'pils PILS' ), 'duplicates collapse' );

$clause = ec_users_build_title_prefilter( 'Rage Against the Machine', 'c8c_7_posts' );
etp_check( "MATCH(ft.post_title, ft.post_excerpt, ft.post_content) AGAINST('+rage* +against* +machine*' IN BOOLEAN MODE)" === $clause, 'prefilter clause requires each word as a prefix' );
etp_check( '' === ec_users_build_title_prefilter( 'Wu', 'c8c_7_posts' ), 'no prefilter for too-short query (falls back to LIKE)' );

ec_users_build_title_prefilter( 'Pils', 'c8c_7_posts' );
etp_check( 1 === $GLOBALS['etp_show'], 'FULLTEXT index check is cached per table' );

$GLOBALS['etp_indexes'] = array();
etp_check( '' === ec_users_build_title_prefilter( 'Pils', 'c8c_9_posts' ), 'no prefilter when the table lacks the FULLTEXT index' );

$GLOBALS['etp_indexes'] = array( 'post_title' );
etp_check( '' === ec_users_build_title_prefilter( 'Pils', 'c8c_10_posts' ), 'no prefilter when the index columns differ' );

/* Space/punctuation-insensitive title match. */
$GLOBALS['etp_indexes'] = array( 'post_title', 'post_excerpt', 'post_content' );
etp_check( 'stoplight' === ec_users_compact_search_text( 'Stop-Light!' ), 'compact form drops spaces and punctuation' );
$compact = ec_users_build_compact_title_match( 'stoplight', 'c8c_7_posts' );
etp_check( is_array( $compact ) && array( '+sto*', 's[^a-z0-9]*t[^a-z0-9]*o[^a-z0-9]*p[^a-z0-9]*l[^a-z0-9]*i[^a-z0-9]*g[^a-z0-9]*h[^a-z0-9]*t' ) === $compact['prepare'], 'compact match anchors FULLTEXT on the first three letters' );
etp_check( is_array( $compact ) && false !== strpos( $compact['sql'], 'MATCH(fc.post_title' ) && 2 === substr_count( $compact['sql'], '%s' ), 'compact match is FULLTEXT-bounded with two placeholders' );
if ( is_array( $compact ) ) {
	$regex = '/' . $compact['prepare'][1] . '/';
	etp_check( 1 === preg_match( $regex, strtolower( 'Stop Light Observations at the Pour House' ) ), 'stoplight matches a Stop Light title' );
	etp_check( 0 === preg_match( $regex, strtolower( 'Stop Lite Observations' ) ), 'compact match is exact letters, not fuzzy' );
}
etp_check( null === ec_users_build_compact_title_match( 'Wu-T', 'c8c_7_posts' ), 'no compact match under four letters' );
etp_check( null === ec_users_build_compact_title_match( 'thebeatles', 'c8c_7_posts' ), 'no compact match when the anchor is a FULLTEXT stopword' );
etp_check( null === ec_users_build_compact_title_match( 'stoplight', 'c8c_9_posts' ), 'no compact match (no full scan) without the FULLTEXT index' );

/* Term matching degrades to LIKE (null) without extrachill-search. */
etp_check( null === ec_users_marking_matched_term_ids( 'stoplight observations', 7 ), 'no matcher means LIKE fallback' );

if ( true ) {
	function extrachill_search_term_suggestions( $query, $args = array() ) {
		$GLOBALS['etp_matcher_args'] = $args;
		return $GLOBALS['etp_suggestions'] instanceof Closure ? ( $GLOBALS['etp_suggestions'] )( $query ) : $GLOBALS['etp_suggestions'];
	}
}
$GLOBALS['etp_suggestions'] = array(
	array( 'term_taxonomy_id' => 11, 'taxonomy' => 'artist', 'match' => 'collapsed' ),
	array( 'term_taxonomy_id' => 12, 'taxonomy' => 'venue', 'match' => 'prefix' ),
	array( 'term_taxonomy_id' => 13, 'taxonomy' => 'artist', 'match' => 'fuzzy' ),
	array( 'term_taxonomy_id' => 14, 'taxonomy' => 'location', 'match' => 'exact' ),
);
etp_check( array( 11, 12 ) === ec_users_marking_matched_term_ids( 'stoplight observations', 7 ), 'closer tiers win; fuzzy and non artist/venue terms dropped' );
etp_check( 7 === $GLOBALS['etp_matcher_args']['blog_id'] && array( 'artist', 'venue' ) === $GLOBALS['etp_matcher_args']['taxonomies'], 'matcher scoped to events blog artist/venue' );
$GLOBALS['etp_suggestions'] = array( array( 'term_taxonomy_id' => 13, 'taxonomy' => 'artist', 'match' => 'fuzzy' ) );
etp_check( array( 13 ) === ec_users_marking_matched_term_ids( 'stop lite observations', 7 ), 'typo resolves through fuzzy tier' );
$GLOBALS['etp_suggestions'] = array();
etp_check( array() === ec_users_marking_matched_term_ids( 'zzzzqqq', 7 ), 'no matches means no term clause' );
etp_check( null === ec_users_marking_matched_term_ids( 'Wu', 7 ), 'too-short queries keep LIKE' );
$GLOBALS['etp_suggestions'] = static function ( $query ) {
	$slo   = array( 'term_taxonomy_id' => 21, 'taxonomy' => 'artist', 'match' => 'prefix' );
	$other = array( 'term_taxonomy_id' => 22, 'taxonomy' => 'artist', 'match' => 'prefix' );
	$map   = array(
		'stop'         => array( $slo, $other ),
		'observations' => array( $slo ),
	);
	return $map[ $query ] ?? array();
};
etp_check( array( 21 ) === ec_users_marking_matched_term_ids( 'stop lite observations', 7 ), 'beyond-budget typo falls back to terms reached by all words but one' );
etp_check( array() === ec_users_marking_matched_term_ids( 'lite observashuns', 7 ), 'word fallback with no word hits matches nothing' );
$GLOBALS['etp_filters']['extrachill_users_marking_use_term_matcher'] = false;
etp_check( null === ec_users_marking_matched_term_ids( 'stoplight observations', 7 ), 'filter disables the matcher' );

/* The search query itself must not use a per-row correlated EXISTS any more. */
$search_fn = substr( $source, strpos( $source, 'function ec_users_search_events_for_marking' ) );
$search_fn = substr( $search_fn, 0, strpos( $search_fn, "\n}\n" ) );
etp_check( false === strpos( $search_fn, 'EXISTS' ), 'term match is an uncorrelated IN, not EXISTS per row' );
etp_check( false !== strpos( $search_fn, 'ec_users_build_title_prefilter(' ), 'search uses the title prefilter' );
etp_check( false !== strpos( $search_fn, 'ec_users_marking_matched_term_ids(' ), 'search resolves terms through extrachill-search' );
etp_check( false !== strpos( $search_fn, 'ec_users_build_compact_title_match(' ), 'search uses the compact title match' );

if ( $failures ) {
	exit( 1 );
}
echo "Event search title prefilter smoke passed.\n";
