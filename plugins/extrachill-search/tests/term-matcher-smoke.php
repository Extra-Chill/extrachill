<?php
/**
 * Smoke test: typo-tolerant term matcher (extrachill#2101).
 *
 * Pure TermMatcher rules on production-shaped rows: Emancipater, Pour Hose,
 * Lotus exact-first, short/nonsense queries, the shared search plan, the
 * candidate-anchor pre-filter, and bounded edit-distance work on a large
 * synthetic term set.
 *
 * Run with: php tests/term-matcher-smoke.php
 *
 * @package ExtraChillSearch
 */

define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__ ) . '/inc/core/TermMatcher.php';

use ExtraChill\Search\TermMatcher;

$failures = 0;
$checks   = 0;
function tm_check( $label, $cond ) {
	global $failures, $checks;
	++$checks;
	if ( $cond ) {
		echo "ok   - {$label}\n";
	} else {
		++$failures;
		echo "FAIL - {$label}\n";
	}
}
function tm_names( array $rows ) {
	return array_map( static fn( $row ) => $row['name'] . '/' . $row['taxonomy'], $rows );
}

$rows = require __DIR__ . '/fixtures/term-suggestion-rows.php';

// Normalization mirrors data-machine-events venue matching.
tm_check( 'normalize: case, the, punctuation, ampersand', 'pour house music hall and record shop' === TermMatcher::normalize( 'The Pour House Music Hall &amp; Record Shop' ) );
tm_check( 'normalize: accents and spacing', 'beyonce live' === TermMatcher::normalize( "  Beyonc\u{e9}   LIVE! " ) || 'beyonc live' === TermMatcher::normalize( "  Beyonc\u{e9}   LIVE! " ) );

// Emancipater -> Emancipator.
$emancipater = TermMatcher::score( 'Emancipater', $rows, 5 );
tm_check( 'Emancipater: top suggestion is Emancipator', 'Emancipator' === ( $emancipater[0]['name'] ?? '' ) );
tm_check( 'Emancipater: fuzzy, one edit', 'fuzzy' === $emancipater[0]['match'] && 1 === $emancipater[0]['distance'] );
tm_check( 'Emancipater: count breaks a distance tie but zero-count terms remain eligible', array_search( 'Emancipatr/artist', tm_names( $emancipater ), true ) === 2 );
$plan = TermMatcher::plan( $emancipater, 0 );
tm_check( 'Emancipater: plan falls back to Emancipator', 'Emancipator' === ( $plan['fallback']['name'] ?? '' ) && 32089 === $plan['fallback']['term_taxonomy_id'] );
tm_check( 'Emancipater: no entity row', null === $plan['entity'] );

// Pour Hose -> Charleston Pour House (word-run match inside a longer name).
$pour = TermMatcher::score( 'Pour Hose', $rows, 5 );
tm_check( 'Pour Hose: top is the venue Charleston Pour House', 'Charleston Pour House/venue' === ( tm_names( $pour )[0] ?? '' ) );
tm_check( 'Pour Hose: matched on a word run with one edit', 'fuzzy' === $pour[0]['match'] && 1 === $pour[0]['distance'] );
$plan = TermMatcher::plan( $pour, 0 );
tm_check( 'Pour Hose: plan falls back to the 702-event venue', 1536 === ( $plan['fallback']['term_id'] ?? 0 ) );
tm_check( 'Pour Hose: did-you-mean lists other close names, not the fallback twice', ! in_array( 'Charleston Pour House', array_column( $plan['did_you_mean'], 'name' ), true ) && count( $plan['did_you_mean'] ) <= TermMatcher::DID_YOU_MEAN_LIMIT );

// Lotus: exact artist first.
$lotus = TermMatcher::score( 'Lotus', $rows, 10 );
tm_check( 'Lotus: exact artist Lotus ranks first', 'Lotus/artist' === ( tm_names( $lotus )[0] ?? '' ) && 'exact' === $lotus[0]['match'] );
$lotus_rank = array_flip( tm_names( $lotus ) );
foreach ( array( 'Flying Lotus', 'Lotus Juice', 'Black Lotus Band', 'Blue Lotus', 'DJ Greenie of Lotus' ) as $other ) {
	tm_check( "Lotus: ahead of {$other}", isset( $lotus_rank[ $other . '/artist' ] ) && $lotus_rank['Lotus/artist'] < $lotus_rank[ $other . '/artist' ] );
}
tm_check( 'Lotus: Flotussin is not a match', ! isset( $lotus_rank['Flotussin/artist'] ) );
$plan = TermMatcher::plan( $lotus, 28 );
tm_check( 'Lotus: plan shows the entity row', 'Lotus' === ( $plan['entity']['name'] ?? '' ) );
tm_check( 'Lotus: no fallback when results exist', null === $plan['fallback'] );
tm_check( 'Lotus: no did-you-mean when results are plentiful', array() === $plan['did_you_mean'] );
tm_check( 'Lotus: an exact entity never triggers fallback', null === TermMatcher::plan( $lotus, 0 )['fallback'] );

// Space-insensitive matching (extrachill#2300): "hedhi"/"headhi" -> Hed Hi Studio.
$hedhi = TermMatcher::score( 'hedhi', $rows, 5 );
tm_check( 'hedhi: top is the venue Hed Hi Studio', 'Hed Hi Studio/venue' === ( tm_names( $hedhi )[0] ?? '' ) );
tm_check( 'hedhi: collapsed match, no missing letters', 'collapsed' === $hedhi[0]['match'] && 0 === $hedhi[0]['distance'] );
tm_check( 'hedhi: plan falls back to Hed Hi Studio', 1495 === ( TermMatcher::plan( $hedhi, 0 )['fallback']['term_id'] ?? 0 ) );
$headhi = TermMatcher::score( 'headhi', $rows, 5 );
tm_check( 'headhi: Hed Hi Studio (one edit) beats HEADHIGH (two letters short)', 'Hed Hi Studio/venue' === ( tm_names( $headhi )[0] ?? '' ) && 'HEADHIGH/artist' === ( tm_names( $headhi )[1] ?? '' ) );
tm_check( 'headhi: fuzzy, one edit', 'fuzzy' === $headhi[0]['match'] && 1 === $headhi[0]['distance'] );
tm_check( 'headhi: plan falls back to Hed Hi Studio', 1495 === ( TermMatcher::plan( $headhi, 0 )['fallback']['term_id'] ?? 0 ) );
$hed_hi = TermMatcher::score( 'hed hi', $rows, 5 );
tm_check( 'hed hi: unchanged word prefix of Hed Hi Studio', 'Hed Hi Studio/venue' === ( tm_names( $hed_hi )[0] ?? '' ) && 'prefix' === $hed_hi[0]['match'] && 0 === $hed_hi[0]['distance'] );
tm_check( 'collapsed: query must start at a word ("dhist" is not a match)', null === TermMatcher::match_name( 'dhist', 'Hed Hi Studio' ) );
tm_check( 'collapsed tier ranks between prefix and fuzzy', TermMatcher::tier_rank( 'prefix' ) < TermMatcher::tier_rank( 'collapsed' ) && TermMatcher::tier_rank( 'collapsed' ) < TermMatcher::tier_rank( 'fuzzy' ) );
tm_check( 'anchors: hedhi reaches hed-hi-studio', TermMatcher::slug_has_anchor( 'hed-hi-studio', TermMatcher::anchors( 'hedhi' ) ) );
tm_check( 'anchors: headhi reaches hed-hi-studio', TermMatcher::slug_has_anchor( 'hed-hi-studio', TermMatcher::anchors( 'headhi' ) ) );
$headhigh_space = TermMatcher::score( 'head high', $rows, 5 );
tm_check( 'head high: normalized match for HEADHIGH', 'HEADHIGH/artist' === ( tm_names( $headhigh_space )[0] ?? '' ) && 'normalized' === $headhigh_space[0]['match'] );
tm_check( 'head high: zero results re-run with the term spelling', 90008 === ( TermMatcher::plan( $headhigh_space, 0 )['fallback']['term_id'] ?? 0 ) );
tm_check( 'head high: no correction when results exist', null === TermMatcher::plan( $headhigh_space, 4 )['fallback'] );

// Production stoplight: retry at zero, suggest alongside sparse results, stay quiet at three or more.
foreach ( array( 'kruangbin', 'khruangbinn', 'kikagaku moya' ) as $typo ) {
	$name  = 'kikagaku moya' === $typo ? 'Kikagaku Moyo' : 'Khruangbin';
	$slug  = strtolower( str_replace( ' ', '-', $name ) );
	$rank  = TermMatcher::score( $typo, $rows );
	$empty = TermMatcher::plan( $rank, 0 );
	$thin  = TermMatcher::plan( $rank, 1 );
	$full  = TermMatcher::plan( $rank, 3 );
	tm_check( "{$typo}: candidate survives SQL anchors", TermMatcher::slug_has_anchor( $slug, TermMatcher::anchors( $typo ) ) );
	tm_check( "{$typo}: zero results correct to {$name}", $name === ( $empty['fallback']['name'] ?? null ) );
	tm_check( "{$typo}: preserve sparse results and suggest {$name}", null === $thin['fallback'] && array( $name ) === array_column( $thin['did_you_mean'], 'name' ) );
	tm_check( "{$typo}: no suggestion with enough results", null === $full['fallback'] && array() === $full['did_you_mean'] );
}
$ambiguous = TermMatcher::score( 'kikagaku moya', array( array( 'name' => 'Kikagaku Moyo', 'count' => 1 ), array( 'name' => 'Kikagaku Moya', 'count' => 0 ) ) );
tm_check( 'exact zero-count spelling beats a tagged fuzzy match and suppresses correction', 'exact' === $ambiguous[0]['match'] && array() === TermMatcher::plan( $ambiguous, 1 )['did_you_mean'] );
$ambiguous = TermMatcher::score( 'kikagaku moya', array( array( 'name' => 'Kikagaku Moyo', 'count' => 1 ), array( 'name' => 'Kikagaku Moye', 'count' => 1 ) ) );
tm_check( 'ambiguous spelling does not interrupt sparse results', array() === TermMatcher::plan( $ambiguous, 1 )['did_you_mean'] );

// Short and nonsense queries.
tm_check( 'ab: no suggestions', array() === TermMatcher::score( 'ab', $rows ) );
tm_check( 'ab: no anchors (no candidate query)', array() === TermMatcher::anchors( 'ab' )['prefix'] );
tm_check( 'zzzzqqq: no suggestions', array() === TermMatcher::score( 'zzzzqqq', $rows ) );
tm_check( 'Fis: three letters allow no edits', array() === TermMatcher::score( 'Fis', array( array( 'name' => 'Fish', 'count' => 1, 'taxonomy' => 'artist' ) ) ) || 'prefix' === TermMatcher::score( 'Fis', array( array( 'name' => 'Fish', 'count' => 1, 'taxonomy' => 'artist' ) ) )[0]['match'] );
tm_check( 'edit budget: 3 chars none, 6 chars one, 7+ two', 0 === TermMatcher::edit_budget( 3 ) && 1 === TermMatcher::edit_budget( 6 ) && 2 === TermMatcher::edit_budget( 7 ) );

// Candidate anchors cover the typo cases (mirror of the candidate SQL).
tm_check( 'anchors: Emancipater reaches emancipator', TermMatcher::slug_has_anchor( 'emancipator', TermMatcher::anchors( 'Emancipater' ) ) );
tm_check( 'anchors: Pour Hose reaches charleston-pour-house', TermMatcher::slug_has_anchor( 'charleston-pour-house', TermMatcher::anchors( 'Pour Hose' ) ) );
tm_check( 'anchors: Lotus reaches flying-lotus', TermMatcher::slug_has_anchor( 'flying-lotus', TermMatcher::anchors( 'Lotus' ) ) );
tm_check( 'anchors: Lotus skips billy-strings', ! TermMatcher::slug_has_anchor( 'billy-strings', TermMatcher::anchors( 'Lotus' ) ) );

// Bounded work on a large synthetic set (~120k names, events-blog scale).
mt_srand( 2101 );
$letters = 'abcdefghijklmnopqrstuvwxyz';
$big     = array();
for ( $i = 0; $i < 120000; $i++ ) {
	$words = array();
	$n     = 1 + ( $i % 3 );
	for ( $w = 0; $w < $n; $w++ ) {
		$len  = 3 + mt_rand( 0, 7 );
		$word = '';
		for ( $c = 0; $c < $len; $c++ ) {
			$word .= $letters[ mt_rand( 0, 25 ) ];
		}
		$words[] = $word;
	}
	$big[] = array(
		'name'     => ucwords( implode( ' ', $words ) ),
		'slug'     => implode( '-', $words ),
		'count'    => 1 + ( $i % 50 ),
		'taxonomy' => 'artist',
	);
}
$big[] = array( 'name' => 'Emancipator', 'slug' => 'emancipator', 'count' => 12, 'taxonomy' => 'artist' );

// Pre-filter exactly as the candidate SQL does, then match.
$anchors    = TermMatcher::anchors( 'Emancipater' );
$candidates = array_values( array_filter( $big, static fn( $row ) => TermMatcher::slug_has_anchor( $row['slug'], $anchors ) ) );
TermMatcher::reset_counters();
$started = microtime( true );
$result  = TermMatcher::score( 'Emancipater', $candidates, 5 );
$elapsed = ( microtime( true ) - $started ) * 1000;
tm_check( 'large set: anchor pre-filter keeps well under 10% of 120k names (' . count( $candidates ) . ')', count( $candidates ) < 12000 );
tm_check( 'large set: Emancipator still found', 'Emancipator' === ( $result[0]['name'] ?? '' ) );
tm_check( 'large set: edit-distance calls bounded (' . TermMatcher::$distance_calls . ')', TermMatcher::$distance_calls < count( $candidates ) && TermMatcher::$distance_calls <= TermMatcher::MAX_DISTANCE_CALLS );
printf( "     (matched %d candidates in %.1f ms)\n", count( $candidates ), $elapsed );

// Without the pre-filter, the length window still skips most levenshtein() calls.
TermMatcher::reset_counters();
TermMatcher::score( 'Emancipater', $big, 5 );
tm_check( 'large set unfiltered: length window skips most distance calls (' . TermMatcher::$distance_calls . ')', TermMatcher::$distance_calls < count( $big ) / 2 );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
