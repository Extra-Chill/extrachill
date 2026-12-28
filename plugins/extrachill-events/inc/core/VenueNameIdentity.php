<?php
/**
 * Name evidence for venue expansion, independent of shared domains and addresses.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

defined( 'ABSPATH' ) || exit;

final class VenueNameIdentity {

	private const GENERIC_WORDS = array(
		'a',
		'an',
		'and',
		'at',
		'of',
		'on',
		'the',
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
		$left  = self::words( $candidate );
		$right = self::words( $term );
		return ( $left && $left === $right ) || (bool) array_intersect(
			self::fragments( $candidate, $location ),
			self::fragments( $term, $location )
		);
	}

	/** Name fragments may occur inside a handle, e.g. warehouse in warehousegvl. */
	public static function matchesHandle( string $handle, string $name, array $location ): bool {
		$compact = implode( '', self::words( $handle ) );
		foreach ( self::fragments( $name, $location ) as $fragment ) {
			if ( str_contains( $compact, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/** Distinctive words and adjacent short pairs (El Rey, Pet Shop). */
	private static function fragments( string $name, array $location ): array {
		$state     = (string) ( $location['state'] ?? '' );
		$states    = function_exists( 'extrachill_events_get_state_abbreviation_map' ) ? extrachill_events_get_state_abbreviation_map() : array();
		$geography = self::words( ( $location['city'] ?? '' ) . ' ' . $state . ' ' . ( $states[ strtoupper( $state ) ] ?? '' ) );
		$words     = self::words( $name );
		$fragments = array();
		foreach ( $words as $index => $word ) {
			if ( in_array( $word, self::GENERIC_WORDS, true ) || in_array( $word, $geography, true ) ) {
				continue;
			}
			if ( strlen( $word ) >= 4 ) {
				$fragments[] = $word;
			}
			$next = $words[ $index + 1 ] ?? '';
			if ( strlen( $word ) >= 2 && strlen( $word ) <= 3 && strlen( $next ) >= 2 && strlen( $next ) <= 4
				&& ! in_array( $next, self::GENERIC_WORDS, true ) && ! in_array( $next, $geography, true ) ) {
				$fragments[] = $word . $next;
			}
		}
		return $fragments;
	}

	/** Normalize punctuation and possessives without losing word boundaries. */
	private static function words( string $value ): array {
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = function_exists( 'remove_accents' ) ? remove_accents( $value ) : $value;
		$value = str_replace( array( "'", '’' ), '', $value );
		$words = preg_split( '/[^a-z0-9]+/', strtolower( $value ), -1, PREG_SPLIT_NO_EMPTY );
		return false === $words ? array() : $words;
	}
}
