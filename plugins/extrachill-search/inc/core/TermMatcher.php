<?php
/**
 * Typo-tolerant term name matcher.
 *
 * Pure scoring for "did you mean" suggestions over artist, venue and location
 * names. Nothing in this class touches the database: callers fetch candidate
 * rows (see extrachill_search_term_suggestions()) and hand them to
 * match_rows() / rank(), so the rules can be tested without WordPress.
 *
 * Normalization mirrors data-machine-events'
 * Venue_Taxonomy::normalize_venue_name_for_matching() (entity decode, accents,
 * case, & and + to "and", leading the/a/an, punctuation, whitespace). It is
 * copied rather than called because extrachill-search must not depend on
 * data-machine-events classes.
 *
 * Tiers, best first:
 * - exact:      the decoded name equals the query, ignoring case and spacing.
 * - normalized: the normalized name equals the normalized query.
 * - prefix:     the query starts a word of the name ("lotus" in "Flying Lotus",
 *               "pour hou" in "Charleston Pour House").
 * - collapsed:  with all spaces removed, the query starts a run of the name's
 *               words ("hedhi" in "Hed Hi Studio").
 * - fuzzy:      the full name, or a run of the name's words as long as the
 *               query, is within the edit budget ("pour hose" vs the
 *               "pour house" run of "Charleston Pour House"), or the
 *               space-collapsed query is within the budget of a collapsed
 *               run of name words ("headhi" vs "hedhi" from "Hed Hi Studio").
 *
 * Ranking: tier, then distance, then event count (desc), then shorter names
 * (see sort_key() for part-word prefixes).
 *
 * @package ExtraChill\Search
 */

namespace ExtraChill\Search;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure term-name matcher.
 */
final class TermMatcher {

	/** Shortest normalized query that may match anything. */
	public const MIN_QUERY_LENGTH = 3;

	/** Shortest normalized query that may match with edits. */
	public const FUZZY_MIN_LENGTH = 4;

	/** Normalized queries up to this length tolerate one edit; longer, two. */
	public const ONE_EDIT_MAX_LENGTH = 6;

	/** Hard ceiling on edit-distance computations for one query. */
	public const MAX_DISTANCE_CALLS = 20000;

	/** Most query words used to build candidate anchors. */
	public const MAX_ANCHOR_TOKENS = 4;

	/** Below this many results, searches offer "Did you mean" names. */
	public const DID_YOU_MEAN_THRESHOLD = 3;

	/** Most "Did you mean" names shown. */
	public const DID_YOU_MEAN_LIMIT = 3;

	/** Taxonomies whose exact names get an entity row above results. */
	public const ENTITY_TAXONOMIES = array( 'artist', 'venue' );

	/** Words too common to anchor a candidate search on their own. */
	private const STOPWORDS = array( 'and', 'the', 'for', 'with', 'from', 'band', 'live', 'music' );

	private const TIER_ORDER = array(
		'exact'      => 0,
		'normalized' => 1,
		'prefix'     => 2,
		'collapsed'  => 3,
		'fuzzy'      => 4,
	);

	/** Most name words joined into one collapsed run. */
	private const MAX_COLLAPSED_RUN_WORDS = 4;

	/**
	 * Edit-distance computations since the last reset (test instrumentation).
	 *
	 * @var int
	 */
	public static $distance_calls = 0;

	/**
	 * Reset instrumentation counters.
	 */
	public static function reset_counters(): void {
		self::$distance_calls = 0;
	}

	/**
	 * Normalize a name or query for comparison.
	 *
	 * @param string $text Raw text.
	 * @return string Lowercase ASCII words separated by single spaces.
	 */
	public static function normalize( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}
		$text = strtolower( $text );
		$text = (string) preg_replace( '/\s*[&+]\s*/', ' and ', $text );
		$text = trim( $text );
		$text = (string) preg_replace( '/^(the|a|an)\s+/', '', $text );
		$text = (string) preg_replace( '/[^a-z0-9\s]/', '', $text );

		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * Case/space-folded display form used for the "exact" tier.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function fold( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text ) ) );
	}

	/**
	 * Sort position of a match tier (lower is better).
	 *
	 * @param string $tier Match tier.
	 * @return int
	 */
	public static function tier_rank( string $tier ): int {
		return self::TIER_ORDER[ $tier ] ?? 9;
	}

	/**
	 * Ordering key for a matched row: effective tier, then distance.
	 *
	 * A prefix that stops part-way through a word ("lotis" starting
	 * "LotisMusic") is only as good as a fuzzy match with that many edits
	 * left, so it ranks with the fuzzy tier by its missing letters rather
	 * than ahead of a one-letter typo of a whole name.
	 *
	 * @param array $row Matched row with `match` and `distance`.
	 * @return int[]
	 */
	public static function sort_key( array $row ): array {
		$tier = (string) ( $row['match'] ?? '' );
		$rank = in_array( $tier, array( 'prefix', 'collapsed' ), true ) && (int) ( $row['distance'] ?? 0 ) > 0 ? self::TIER_ORDER['fuzzy'] : self::tier_rank( $tier );

		return array( $rank, (int) ( $row['distance'] ?? 0 ) );
	}

	/**
	 * Words of a normalized string.
	 *
	 * @param string $normalized Normalized text.
	 * @return string[]
	 */
	public static function tokens( string $normalized ): array {
		return '' === $normalized ? array() : explode( ' ', $normalized );
	}

	/**
	 * Edits tolerated for a normalized query of this length.
	 *
	 * @param int $length Normalized query length in bytes.
	 * @return int 0 when fuzzy matching is off.
	 */
	public static function edit_budget( int $length ): int {
		if ( $length < self::FUZZY_MIN_LENGTH ) {
			return 0;
		}

		return $length <= self::ONE_EDIT_MAX_LENGTH ? 1 : 2;
	}

	/**
	 * Three-letter anchors that any reachable name must contain at a word edge.
	 *
	 * A name can only match when one query word is intact at its start or its
	 * end: within a 1-2 edit budget a typo almost always leaves one side alone
	 * ("emancipa-ter" keeps "ema", "pour hose" keeps "pou"). Candidate SQL
	 * looks for slugs with a word starting with a prefix anchor or ending
	 * with a suffix anchor, which an index-free scan of the slug column can
	 * answer without touching every row in PHP.
	 *
	 * @param string $query Raw query.
	 * @return array{prefix: string[], suffix: string[]}
	 */
	public static function anchors( string $query ): array {
		$anchors = array(
			'prefix' => array(),
			'suffix' => array(),
		);

		$normalized = self::normalize( $query );
		if ( strlen( $normalized ) < self::MIN_QUERY_LENGTH ) {
			return $anchors;
		}

		$tokens = array_values( array_filter( self::tokens( $normalized ), static fn( string $token ): bool => strlen( $token ) >= 3 ) );
		$useful = array_values( array_filter( $tokens, static fn( string $token ): bool => ! in_array( $token, self::STOPWORDS, true ) ) );
		if ( ! empty( $useful ) ) {
			$tokens = $useful;
		}
		if ( empty( $tokens ) ) {
			// "ab cd": no word long enough; anchor on the joined start instead.
			$compact = str_replace( ' ', '', $normalized );
			$tokens  = strlen( $compact ) >= 3 ? array( $compact ) : array();
		}

		usort( $tokens, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$tokens = array_slice( $tokens, 0, self::MAX_ANCHOR_TOKENS );

		foreach ( $tokens as $token ) {
			$anchors['prefix'][] = substr( $token, 0, 3 );
			if ( strlen( $token ) >= 4 ) {
				$anchors['suffix'][] = substr( $token, -3 );
			}
		}

		// One-word queries may be names typed without their spaces ("hedhi"
		// for "Hed Hi Studio"): also anchor on the end letters split by a
		// hyphen, so the slug "hed-hi-studio" is still reached by "headhi".
		if ( 1 === count( self::tokens( $normalized ) ) && strlen( $normalized ) >= self::FUZZY_MIN_LENGTH ) {
			$head = substr( $normalized, 0, 3 );
			$tail = substr( $normalized, -3 );
			for ( $split = 1; $split < 3; $split++ ) {
				$anchors['prefix'][] = substr( $head, 0, $split ) . '-' . substr( $head, $split );
				$anchors['suffix'][] = substr( $tail, 0, $split ) . '-' . substr( $tail, $split );
			}
		}

		$anchors['prefix'] = array_values( array_unique( $anchors['prefix'] ) );
		$anchors['suffix'] = array_values( array_unique( $anchors['suffix'] ) );

		return $anchors;
	}

	/**
	 * PHP mirror of the candidate SQL: does this slug carry an anchor at a word edge?
	 *
	 * @param string                                   $slug    Term slug (lowercase, hyphen separated).
	 * @param array{prefix: string[], suffix: string[]} $anchors Anchors from anchors().
	 * @return bool
	 */
	public static function slug_has_anchor( string $slug, array $anchors ): bool {
		$padded = '-' . $slug . '-';
		foreach ( $anchors['prefix'] as $anchor ) {
			if ( false !== strpos( $padded, '-' . $anchor ) ) {
				return true;
			}
		}
		foreach ( $anchors['suffix'] as $anchor ) {
			if ( false !== strpos( $padded, $anchor . '-' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Match one name against a query.
	 *
	 * @param string $query Raw query.
	 * @param string $name  Raw term name.
	 * @return array{match: string, distance: int}|null Null when the name does not match.
	 */
	public static function match_name( string $query, string $name ): ?array {
		$q = self::normalize( $query );
		if ( strlen( $q ) < self::MIN_QUERY_LENGTH ) {
			return null;
		}

		return self::match_normalized( $q, self::fold( $query ), $name );
	}

	/**
	 * Match with the query already normalized.
	 *
	 * @param string $q          Normalized query.
	 * @param string $q_folded   Folded raw query.
	 * @param string $name       Raw term name.
	 * @return array{match: string, distance: int}|null
	 */
	private static function match_normalized( string $q, string $q_folded, string $name ): ?array {
		$n = self::normalize( $name );
		if ( '' === $n ) {
			return null;
		}

		if ( $n === $q ) {
			return array(
				'match'    => self::fold( $name ) === $q_folded ? 'exact' : 'normalized',
				'distance' => 0,
			);
		}

		if ( str_replace( ' ', '', $n ) === str_replace( ' ', '', $q ) ) {
			return array(
				'match'    => 'normalized',
				'distance' => 0,
			);
		}

		$q_tokens = self::tokens( $q );
		$n_tokens = self::tokens( $n );
		$k        = count( $q_tokens );
		$m        = count( $n_tokens );

		// Prefix: the query starts at a word of the name. Distance counts the
		// letters still missing from a partly typed last word, so whole-word
		// runs ("lotus" in "Flying Lotus") rank before "lotu" style prefixes.
		$best_prefix = null;
		for ( $i = 0; $i < $m; $i++ ) {
			$rest = implode( ' ', array_slice( $n_tokens, $i ) );
			if ( ! str_starts_with( $rest, $q ) ) {
				continue;
			}
			$next      = strpos( $rest, ' ', strlen( $q ) );
			$word_end  = false === $next ? strlen( $rest ) : $next;
			$remaining = $word_end - strlen( $q );
			if ( null === $best_prefix || $remaining < $best_prefix ) {
				$best_prefix = $remaining;
			}
		}
		if ( null !== $best_prefix ) {
			return array(
				'match'    => 'prefix',
				'distance' => $best_prefix,
			);
		}

		// Collapsed: ignoring spaces, the query starts at a word of the name
		// and ends inside or at the end of a later word. Distance counts the
		// letters still missing from that word, as for prefix.
		$q_collapsed = str_replace( ' ', '', $q );
		$c_length    = strlen( $q_collapsed );
		$best_joined = null;
		for ( $i = 0; $i < $m; $i++ ) {
			$joined = '';
			for ( $j = $i; $j < $m; $j++ ) {
				$joined .= $n_tokens[ $j ];
				if ( strlen( $joined ) < $c_length ) {
					continue;
				}
				if ( str_starts_with( $joined, $q_collapsed ) ) {
					$remaining = strlen( $joined ) - $c_length;
					if ( null === $best_joined || $remaining < $best_joined ) {
						$best_joined = $remaining;
					}
				}
				break;
			}
		}
		if ( null !== $best_joined ) {
			return array(
				'match'    => 'collapsed',
				'distance' => $best_joined,
			);
		}

		$budget = self::edit_budget( strlen( $q ) );
		if ( $budget < 1 ) {
			return null;
		}

		// Fuzzy: the whole name, then every run of k words.
		$windows = array( $n );
		if ( $m > $k ) {
			for ( $i = 0; $i + $k <= $m; $i++ ) {
				$windows[] = implode( ' ', array_slice( $n_tokens, $i, $k ) );
			}
		}

		// Space-insensitive fuzzy: the collapsed query against collapsed runs
		// of two or more name words ("headhi" vs "hedhi" from "Hed Hi Studio").
		$pairs = array();
		foreach ( $windows as $window ) {
			$pairs[] = array( $q, $window );
		}
		for ( $i = 0; $i < $m; $i++ ) {
			$joined = $n_tokens[ $i ];
			for ( $j = $i + 1; $j < $m && $j - $i < self::MAX_COLLAPSED_RUN_WORDS; $j++ ) {
				$joined .= $n_tokens[ $j ];
				if ( strlen( $joined ) - $c_length > $budget ) {
					break;
				}
				// Like the candidate anchors, one edge of the run must be
				// intact; this skips most runs without computing distance.
				if ( substr( $joined, 0, 2 ) !== substr( $q_collapsed, 0, 2 ) && substr( $joined, -2 ) !== substr( $q_collapsed, -2 ) ) {
					continue;
				}
				$pairs[] = array( $q_collapsed, $joined );
			}
		}

		$best = null;
		foreach ( $pairs as list( $needle, $window ) ) {
			// Edit distance is at least the length difference: most windows
			// are rejected here without computing levenshtein().
			if ( abs( strlen( $window ) - strlen( $needle ) ) > $budget ) {
				continue;
			}
			if ( self::$distance_calls >= self::MAX_DISTANCE_CALLS ) {
				break;
			}
			++self::$distance_calls;
			$distance = levenshtein( $needle, $window );
			if ( $distance >= 1 && $distance <= $budget && ( null === $best || $distance < $best ) ) {
				$best = $distance;
				if ( 1 === $best ) {
					break;
				}
			}
		}

		if ( null === $best ) {
			return null;
		}

		return array(
			'match'    => 'fuzzy',
			'distance' => $best,
		);
	}

	/**
	 * Attach match data to candidate rows, dropping rows that do not match.
	 *
	 * @param string $query Raw query.
	 * @param array  $rows  Rows with at least `name`; other keys are kept.
	 * @return array Matching rows with `match` and `distance` added.
	 */
	public static function match_rows( string $query, array $rows ): array {
		$q = self::normalize( $query );
		if ( strlen( $q ) < self::MIN_QUERY_LENGTH ) {
			return array();
		}
		$q_folded = self::fold( $query );

		$matched = array();
		foreach ( $rows as $row ) {
			$row   = (array) $row;
			$match = self::match_normalized( $q, $q_folded, (string) ( $row['name'] ?? '' ) );
			if ( null === $match ) {
				continue;
			}
			$matched[] = array_merge( $row, $match );
		}

		return $matched;
	}

	/**
	 * Order matched rows best first, including terms with no tagged posts.
	 *
	 * @param array $rows  Rows from match_rows() with `count` (and ideally `taxonomy`).
	 * @param int   $limit Maximum rows to return; 0 for all.
	 * @return array
	 */
	public static function rank( array $rows, int $limit = 0 ): array {
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array_merge(
					self::sort_key( $a ),
					array( -1 * (int) ( $a['count'] ?? 0 ), strlen( (string) $a['name'] ), (string) $a['name'] )
				) <=> array_merge(
					self::sort_key( $b ),
					array( -1 * (int) ( $b['count'] ?? 0 ), strlen( (string) $b['name'] ), (string) $b['name'] )
				);
			}
		);

		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	/**
	 * Match and rank candidate rows in one call.
	 *
	 * @param string $query Raw query.
	 * @param array  $rows  Candidate rows: name, count, taxonomy, term ids, url.
	 * @param int    $limit Maximum rows.
	 * @return array Ranked suggestions.
	 */
	public static function score( string $query, array $rows, int $limit = 10 ): array {
		return self::rank( self::match_rows( $query, $rows ), $limit );
	}

	/**
	 * Whether a match tier means "this is the entity the visitor typed".
	 *
	 * @param array $suggestion Ranked suggestion.
	 * @return bool
	 */
	public static function is_exact( array $suggestion ): bool {
		return in_array( $suggestion['match'] ?? '', array( 'exact', 'normalized' ), true );
	}

	/**
	 * The one suggestion safe to act on without asking, if any.
	 *
	 * Exact names always qualify. Otherwise the top suggestion must beat the
	 * runner-up on tier/distance, or have at least three times its events.
	 *
	 * @param array $suggestions Ranked suggestions.
	 * @return array|null
	 */
	public static function confident( array $suggestions ): ?array {
		$suggestions = array_values( $suggestions );
		if ( empty( $suggestions ) ) {
			return null;
		}

		$top = $suggestions[0];
		if ( self::is_exact( $top ) || ! isset( $suggestions[1] ) ) {
			return $top;
		}

		$next = $suggestions[1];
		if ( self::sort_key( $top ) < self::sort_key( $next ) ) {
			return $top;
		}

		return (int) ( $top['count'] ?? 0 ) >= 3 * max( 1, (int) ( $next['count'] ?? 0 ) ) ? $top : null;
	}

	/**
	 * Suggestions that are not the query itself (prefix and fuzzy tiers).
	 *
	 * @param array $suggestions Ranked suggestions.
	 * @return array
	 */
	public static function close( array $suggestions ): array {
		return array_values( array_filter( $suggestions, static fn( array $suggestion ): bool => ! self::is_exact( $suggestion ) ) );
	}

	/**
	 * The first name that equals the query only after normalization.
	 *
	 * "hedhi" for "Hed Hi" or "pour house" for "The Pour House" found nothing
	 * as typed, but the term's own spelling may: such a name is safe to search
	 * instead. An "exact" name is the query itself, so re-running it is
	 * pointless.
	 *
	 * @param array $suggestions Ranked suggestions.
	 * @return array|null
	 */
	public static function normalized_correction( array $suggestions ): ?array {
		foreach ( $suggestions as $suggestion ) {
			if ( 'exact' === ( $suggestion['match'] ?? '' ) ) {
				return null;
			}
			if ( 'normalized' === ( $suggestion['match'] ?? '' ) ) {
				return $suggestion;
			}
		}

		return null;
	}

	/**
	 * Decide what a search surface shows around its results.
	 *
	 * Shared by network search and the events calendar so both behave alike:
	 *
	 * - entity: an artist/venue whose name is the query ("Artist: Lotus").
	 * - fallback: when the exact search found nothing, a name equal to the
	 *   query after normalization, or (when no term has the typed name)
	 *   the one close match safe to search instead.
	 * - did_you_mean: other close names for zero results, or one confident correction
	 *   when there are a few results for a name that differs from the typed query.
	 *
	 * @param array $suggestions Ranked suggestions.
	 * @param int   $exact_total Results for the query as typed.
	 * @return array{entity: array|null, fallback: array|null, did_you_mean: array}
	 */
	public static function plan( array $suggestions, int $exact_total ): array {
		$entity = null;
		foreach ( $suggestions as $suggestion ) {
			if ( self::is_exact( $suggestion ) && in_array( $suggestion['taxonomy'] ?? '', self::ENTITY_TAXONOMIES, true ) ) {
				$entity = $suggestion;
				break;
			}
		}

		$close       = self::close( $suggestions );
		$top         = reset( $suggestions );
		$exact_match = 'exact' === ( $top['match'] ?? '' );
		$correction  = null;
		if ( ! $exact_match && $exact_total < self::DID_YOU_MEAN_THRESHOLD ) {
			$correction = self::normalized_correction( $suggestions ) ?? self::confident( $close );
		}

		$fallback     = 0 === $exact_total ? $correction : null;
		$did_you_mean = array();
		if ( $exact_total > 0 && null !== $correction ) {
			$did_you_mean[] = $correction;
		} elseif ( 0 === $exact_total ) {
			$seen = null === $fallback ? array() : array( strtolower( (string) $fallback['name'] ) => true );
			foreach ( $close as $suggestion ) {
				$key = strtolower( (string) $suggestion['name'] );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ]   = true;
				$did_you_mean[] = $suggestion;
				if ( count( $did_you_mean ) >= self::DID_YOU_MEAN_LIMIT ) {
					break;
				}
			}
		}

		return array(
			'entity'       => $entity,
			'fallback'     => $fallback,
			'did_you_mean' => $did_you_mean,
		);
	}
}
