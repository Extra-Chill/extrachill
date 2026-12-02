<?php
/**
 * Smoke test: block-markup noise words are dropped from FULLTEXT queries.
 *
 * Run with: php tests/markup-noise-words-smoke.php
 *
 * @package ExtraChillSearch
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['mnw_cache']     = array();
$GLOBALS['mnw_transient'] = array();
$GLOBALS['mnw_queries']   = 0;

$GLOBALS['mnw_blog_id'] = 7;

function get_current_blog_id() {
	return $GLOBALS['mnw_blog_id'];
}
function ec_get_blog_id( $key ) {
	return array( 'main' => 1, 'community' => 2, 'events' => 7 )[ $key ];
}
function wp_cache_get( $key, $group = '' ) {
	return $GLOBALS['mnw_cache'][ $group . $key ] ?? false;
}
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
	$GLOBALS['mnw_cache'][ $group . $key ] = $value;
	return true;
}
function get_transient( $key ) {
	return $GLOBALS['mnw_transient'][ $key ] ?? false;
}
function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['mnw_transient'][ $key ] = $value;
	return true;
}
function apply_filters( $hook, $value ) {
	return $value;
}

/* Fake wpdb: returns event-style block posts for the sample query. */
class MNW_WPDB {
	public $posts = 'c8c_7_posts';
	public function get_col( $sql ) {
		++$GLOBALS['mnw_queries'];
		if ( false === strpos( $sql, 'LIMIT 50' ) ) {
			throw new RuntimeException( 'Noise sampling must stay bounded.' );
		}
		$rows = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$rows[] = '<!-- wp:data-machine-events/event-details {"startDate":"2026-11-' . ( 10 + $i % 20 ) . '","venue":"Venue ' . $i . '","performerType":"PerformingGroup"} -->'
				. '<p>Band number ' . $i . ' plays Rage Against the Machine covers.</p>'
				. '<!-- /wp:data-machine-events/event-details -->';
		}
		return $rows;
	}
	public function prepare( $sql, ...$args ) {
		$args = is_array( $args[0] ) ? $args[0] : $args;
		return vsprintf( $sql, array_map( static fn ( $value ) => "'" . addslashes( $value ) . "'", $args ) );
	}
}
$GLOBALS['wpdb'] = new MNW_WPDB();

require dirname( __DIR__ ) . '/inc/core/search-functions.php';
require dirname( __DIR__ ) . '/inc/core/search-algorithm.php';

$failures = 0;
function mnw_check( $cond, $msg ) {
	global $failures;
	if ( ! $cond ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$msg}\n" );
	}
}

// Tokenizer follows InnoDB: hyphen splits, underscore joins, min length 3.
mnw_check( array( 'wu', 'tang' ) !== extrachill_fulltext_tokenize( 'Wu-Tang' ) && array( 'tang' ) === extrachill_fulltext_tokenize( 'Wu-Tang' ), 'tokenizer drops short tokens and splits on hyphen' );
mnw_check( array( 'data_machine_events' ) === extrachill_fulltext_tokenize( 'data_machine_events' ), 'tokenizer keeps underscores' );

// Too few samples says nothing.
mnw_check( array() === extrachill_compute_markup_noise_words( array( '<!-- wp:paragraph -->' ) ), 'fewer than 10 samples yields no noise words' );

$noise = extrachill_get_markup_noise_words();
foreach ( array( 'data', 'machine', 'events', 'event', 'details', 'startdate', 'venue', 'performertype', 'performinggroup' ) as $word ) {
	mnw_check( in_array( $word, $noise, true ), "'{$word}' detected as markup noise" );
}
foreach ( array( 'rage', 'against', 'band', 'covers', 'plays' ) as $word ) {
	mnw_check( ! in_array( $word, $noise, true ), "'{$word}' (body text) is not noise" );
}
mnw_check( 1 === $GLOBALS['mnw_queries'], 'noise words are sampled with one bounded query' );
extrachill_get_markup_noise_words();
mnw_check( 1 === $GLOBALS['mnw_queries'], 'noise words are cached' );

// Stripping.
mnw_check( array( 'Wu-Tang', 'Rage', 'Against', 'the' ) === extrachill_strip_search_noise_words( array( 'Wu-Tang', 'Rage', 'Against', 'the', 'Machine' ), $noise ), 'noise word removed from multi-word query' );
mnw_check( array( 'Head' ) === extrachill_strip_search_noise_words( array( 'Machine', 'Head' ), $noise ), 'Machine Head keeps Head' );
mnw_check( array() === extrachill_strip_search_noise_words( array( 'Data', 'Machine' ), $noise ), 'all-noise query leaves nothing' );
mnw_check( array( 'x', 'y' ) === extrachill_strip_search_noise_words( array( 'x', 'y' ), array() ), 'no noise list leaves words untouched' );

// Boolean clause.
$clause = extrachill_build_fulltext_clause( 'Rage Against the Machine' );
mnw_check( false !== strpos( $clause, "AGAINST('+rage +against +the' IN BOOLEAN MODE)" ), 'boolean clause omits the noise word' );
mnw_check( false === strpos( $clause, 'REGEXP' ), 'indexed-only queries never use REGEXP' );
mnw_check( '1=0' === extrachill_build_fulltext_clause( 'Data Machine' ), 'all-noise boolean clause matches nothing instead of the whole table' );
mnw_check( false === extrachill_build_fulltext_clause( '   ' ), 'empty term still returns false' );

// Repro from Extra-Chill/extrachill#1874: short tokens are required, not indexed.
mnw_check( 'ai' === extrachill_normalize_search_term( 'A.I.' ), 'dotted AI collapses' );
mnw_check( 'dj' === extrachill_normalize_search_term( 'D.J.' ), 'dotted DJ collapses' );
mnw_check( array( 'indexed' => array( 'music' ), 'short' => array( 'ai' ) ) === extrachill_split_search_tokens( 'ai music' ), 'mixed tokens use different paths' );
mnw_check( array( 'indexed' => array(), 'short' => array( 'dj' ) ) === extrachill_split_search_tokens( 'DJ' ), 'short tokens are case normalized' );
mnw_check( array( 'indexed' => array(), 'short' => array() ) === extrachill_split_search_tokens( 'x' ), 'a single character is not searchable' );
mnw_check( '1=0' === extrachill_build_fulltext_clause( 'ai music' ), 'mixed queries never scan the events site' );
mnw_check( '1=0' === extrachill_build_fulltext_clause( 'EP' ), 'short-only queries never scan the events site' );

$GLOBALS['mnw_blog_id'] = 2;
$short_clause = extrachill_build_fulltext_clause( 'A.I.' );
mnw_check( false !== strpos( $short_clause, "post_type IN ('topic', 'reply')" ), 'community REGEXP is scoped to topics and replies' );
mnw_check( false === strpos( $short_clause, 'MATCH(' ), 'short-only queries do not require an index' );
$ai_pattern_sql = addslashes( '(?i)\b(ai|a[.]i)\b' );
mnw_check( false !== strpos( $short_clause, "post_title REGEXP '$ai_pattern_sql' OR c8c_7_posts.post_content REGEXP '$ai_pattern_sql'" ), 'both columns use whole-word matching including dotted spellings' );

$GLOBALS['mnw_blog_id'] = 1;
$mixed_clause = extrachill_build_fulltext_clause( 'ai music' );
mnw_check( false !== strpos( $mixed_clause, "AGAINST('+music' IN BOOLEAN MODE) AND c8c_7_posts.post_type IN ('post') AND (" ), 'mixed query ANDs FULLTEXT with the short condition and limits main to posts' );
mnw_check( false !== strpos( $mixed_clause, $ai_pattern_sql ), 'mixed query retains the required short word' );
mnw_check( '1=0' === extrachill_build_fulltext_clause( 'x' ), 'one character cannot fall back to a scan' );

$title_hit = array( 'post_title' => 'A.I. in Music', 'post_content' => '', 'post_date' => '2020-01-01' );
$body_hit  = array( 'post_title' => 'Said it before', 'post_content' => 'AI AI AI AI', 'post_date' => gmdate( 'Y-m-d' ) );
mnw_check( extrachill_calculate_search_score( $title_hit, 'ai' ) > extrachill_calculate_search_score( $body_hit, 'ai' ), 'whole-word title hits outrank even recent, repeated content hits' );
mnw_check( extrachill_calculate_search_score( $body_hit, 'ai' ) === extrachill_calculate_search_score( array_merge( $body_hit, array( 'post_title' => 'No title hit' ) ), 'ai' ), 'a substring is not a title hit' );

if ( $failures ) {
	exit( 1 );
}
echo "Markup noise words smoke passed.\n";
