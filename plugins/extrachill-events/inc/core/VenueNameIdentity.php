<?php
/**
 * Name evidence for venue expansion, independent of shared domains and addresses.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

defined( 'ABSPATH' ) || exit;

final class VenueNameIdentity {

	private const ARTICLES = array( 'a', 'an', 'the' );

	private const GENERIC_WORDS = array(
		...self::ARTICLES,
		'and',
		'at',
		'of',
		'on',
		'arts',
		'bar',
		'center',
		'centre',
		'club',
		'concert',
		'convention',
		'event',
		'events',
		'hall',
		'historic',
		'live',
		'music',
		'nightclub',
		'performance',
		'pub',
		'room',
		'space',
		'stage',
		'theater',
		'theatre',
		'venue',
	);

	/** Compare two names using whole words, not arbitrary substrings. */
	public static function namesAgree( string $candidate, string $term, array $location ): bool {
		$geography  = self::geographyWords( $location );
		$left       = self::words( $candidate );
		$right      = self::words( $term );
		$normalized = array_values( array_diff( $left, self::ARTICLES, $geography ) );
		if ( $normalized && array_values( array_diff( $right, self::ARTICLES, $geography ) ) === $normalized ) {
			return true;
		}

		$excluded = array_merge( self::GENERIC_WORDS, $geography );
		return (bool) array_intersect( self::fragments( $left, $excluded, 3 ), self::fragments( $right, $excluded, 3 ) );
	}

	/** Name fragments may occur inside a handle, e.g. warehouse in warehousegvl. */
	public static function matchesHandle( string $handle, string $name, array $location ): bool {
		$geography    = self::geographyWords( $location );
		$excluded     = array_merge( self::GENERIC_WORDS, $geography );
		$words        = self::words( $name );
		$handle_words = self::words( $handle );
		$compact      = implode( '', $handle_words );
		foreach ( self::fragments( $words, $excluded, 4 ) as $fragment ) {
			if ( str_contains( $compact, $fragment ) ) {
				return true;
			}
		}

		$name_words = array_values( array_diff( $words, $geography ) );
		if ( in_array( $name_words[0] ?? '', self::ARTICLES, true ) ) {
			array_shift( $name_words );
		}
		$full_name = implode( '', $name_words );
		if ( strlen( $full_name ) >= 4 && str_contains( implode( '', array_diff( $handle_words, $geography ) ), $full_name ) ) {
			return true;
		}

		// Short words alone are too easy to find inside unrelated handles.
		// Require the rest of the compact handle to be generic or geographic.
		$affix = '(?:' . implode( '|', array_unique( $excluded ) ) . ')*';
		foreach ( array_diff( $words, $excluded ) as $word ) {
			if ( 3 === strlen( $word ) && preg_match( '/\A' . $affix . $word . $affix . '\z/', $compact ) ) {
				return true;
			}
		}
		return false;
	}

	/** Distinctive words and adjacent short pairs (El Rey, Pet Shop). */
	private static function fragments( array $words, array $excluded, int $min_length ): array {
		$fragments = array();
		foreach ( $words as $index => $word ) {
			if ( in_array( $word, $excluded, true ) ) {
				continue;
			}
			if ( strlen( $word ) >= $min_length ) {
				$fragments[] = $word;
			}
			$next = $words[ $index + 1 ] ?? '';
			if ( strlen( $word ) >= 2 && strlen( $word ) <= 3 && strlen( $next ) >= 2 && strlen( $next ) <= 4
				&& ! in_array( $next, $excluded, true ) ) {
				$fragments[] = $word . $next;
			}
		}
		return $fragments;
	}

	/** City words and both forms of the state when the abbreviation is known. */
	private static function geographyWords( array $location ): array {
		$state  = (string) ( $location['state'] ?? '' );
		$states = function_exists( 'extrachill_events_get_state_abbreviation_map' ) ? extrachill_events_get_state_abbreviation_map() : array();
		return self::words( ( $location['city'] ?? '' ) . ' ' . $state . ' ' . ( $states[ strtoupper( $state ) ] ?? '' ) );
	}

	/** Normalize punctuation and possessives without losing word boundaries. */
	private static function words( string $value ): array {
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = function_exists( 'remove_accents' ) ? remove_accents( $value ) : $value;
		$value = str_replace( array( "'", '’' ), '', $value );
		$value = preg_replace( '/(?<=\d):(?=\d)/', '', $value ); // 9:30 Club and 930 Club.
		$words = preg_split( '/[^a-z0-9]+/', strtolower( $value ), -1, PREG_SPLIT_NO_EMPTY );
		return false === $words ? array() : $words;
	}
}
