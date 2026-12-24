<?php
/**
 * Matches imports to festival events.
 *
 * @package ExtraChillEvents
 */

use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Duplicate strategy for festival listings and the sets that belong to them.
 */
final class ExtraChill_Events_Festival_Duplicate_Strategy {

	public const ID = 'extrachill_festival';

	/** The built-in event strategy, which matches shared ticket URLs, has priority 5. */
	public const PRIORITY = 1;

	/**
	 * Register the strategy for events.
	 *
	 * @param mixed $strategies Registered strategies.
	 * @return mixed Strategies; a malformed value is passed through.
	 */
	public static function add_strategy( $strategies ) {
		if ( is_array( $strategies ) ) {
			$strategies[] = array(
				'id'        => self::ID,
				'post_type' => Event_Post_Type::POST_TYPE,
				'callback'  => array( self::class, 'check' ),
				'priority'  => self::PRIORITY,
			);
		}

		return $strategies;
	}

	/**
	 * Match an import to a festival event.
	 *
	 * @param array $input Duplicate-check input: `title` and `context`.
	 * @return array|null Duplicate result, or null to let later strategies decide.
	 */
	public static function check( array $input ): ?array {
		$title   = $input['title'] ?? '';
		$context = $input['context'] ?? array();
		$start   = $context['startDate'] ?? '';
		if ( empty( $title ) || empty( $start ) ) {
			return null;
		}

		$venue = EventDuplicateStrategy::venueContext( $context );
		if ( in_array( $venue['match_status'], array( 'ambiguous', 'conflict' ), true ) ) {
			return null;
		}

		$date = preg_match( '/^\d{4}-\d{2}-\d{2}/', $start, $matches ) ? $matches[0] : $start;
		return self::find_match( $title, $date, $context, $venue['term'] );
	}

	/**
	 * Extract conservative festival phrases from canonical and artist titles.
	 *
	 * @param string $title Event title.
	 * @return string[]
	 */
	private static function names_from_title( string $title ): array {
		$names = array();
		$parts = preg_split( '/\s+(?:at|@)\s+/iu', $title );
		foreach ( false === $parts ? array( $title ) : $parts as $part ) {
			if ( preg_match( '/^(?:\d+(?:st|nd|rd|th)\s+)?(?:annual\s+)?(.+?\b(?:festival|fest)\b)/iu', $part, $match ) ) {
				$names[] = $match[1];
			}
		}
		return $names;
	}

	/**
	 * Match a festival listing or lineup contribution, independent of set time.
	 *
	 * A distinctive festival name matches wherever both events mention it. An
	 * ordinary single word ("Jazz") matches only when the incoming event names
	 * it as its festival and the candidate is tagged with, or titled as, that
	 * festival; the word in a title or venue name is not evidence (data-machine#4527).
	 *
	 * @param string       $title   Event title.
	 * @param string       $date    Date (YYYY-MM-DD).
	 * @param array        $context Duplicate-check context.
	 * @param WP_Term|null $venue   Resolved venue.
	 * @return array|null Duplicate result, or null unless exactly one event matches.
	 */
	private static function find_match( string $title, string $date, array $context, ?WP_Term $venue ): ?array {
		if ( ! $venue ) {
			return null;
		}
		// A title that leads with a festival name is the festival listing itself
		// (including a retitled re-import of it), not an artist's set. Match it
		// without a time window, but keep it on the ordinary update path.
		$leading       = preg_split( '/\s+(?:at|@)\s+/iu', $title, 2 );
		$listing_names = self::names_from_title( false === $leading ? $title : (string) $leading[0] );
		$is_listing    = array() !== $listing_names;
		$location      = $context;
		foreach ( array( 'address', 'city', 'state', 'country' ) as $field ) {
			$stored             = (string) get_term_meta( $venue->term_id, '_venue_' . $field, true );
			$location[ $field ] = '' !== $stored ? $stored : ( $context[ $field ] ?? '' );
		}
		$parsed         = EventTermContributions::parseVenueName( (string) ( $context['venue'] ?? '' ), $location );
		$incoming_names = array_merge( (array) ( $context['festival'] ?? array() ), $parsed['terms']['festival'] ?? array() );
		$named_keys     = array_filter( array_map( array( ExtraChill_Events_Festival_Names::class, 'key' ), array_filter( $incoming_names, 'is_string' ) ) );
		$incoming_names = array_merge( $incoming_names, self::names_from_title( $title ) );
		$incoming       = $is_listing ? implode( ' ', $listing_names ) : $title . ' ' . ( $context['venue'] ?? '' ) . ' ' . implode( ' ', $incoming_names );
		$contains       = static function ( string $text, string $name ): bool {
			$text = EventIdentifierGenerator::normalizeBasic( $text );
			$name = EventIdentifierGenerator::normalizeBasic( $name );
			return '' !== $name && str_contains( ' ' . $text . ' ', ' ' . $name . ' ' );
		};
		$matches        = array();
		foreach ( EventDuplicateStrategy::candidatePagesByDate( $date ) as $candidates ) {
			foreach ( $candidates as $candidate ) {
				$id = (int) $candidate->ID;
				if ( $is_listing && 'publish' !== get_post_status( $id ) ) {
					continue;
				}
				$terms = wp_get_post_terms( $id, 'festival', array( 'fields' => 'names' ) );
				$names = is_wp_error( $terms ) ? array() : $terms;
				// What the candidate is, as opposed to words it mentions.
				$candidate_keys = array_map( array( ExtraChill_Events_Festival_Names::class, 'key' ), array_merge( $names, array( $candidate->post_title ) ) );
				// A title-only festival need not have been tagged yet.
				$names = array_merge( $names, self::names_from_title( $candidate->post_title ) );
				$other = $candidate->post_title . ' ' . implode( ' ', $names );
				foreach ( array_unique( array_merge( $names, $incoming_names ) ) as $name ) {
					if ( ! $contains( $incoming, $name ) ) {
						continue;
					}
					$key         = ExtraChill_Events_Festival_Names::key( $name );
					$distinctive = ExtraChill_Events_Festival_Names::is_distinctive( $name );
					if ( $distinctive
						? ! $contains( $other, $name )
						: ! in_array( $key, $named_keys, true ) || ! in_array( $key, $candidate_keys, true ) ) {
						continue;
					}
					$venues = wp_get_post_terms( $id, 'venue' );
					foreach ( is_wp_error( $venues ) ? array() : $venues as $term ) {
						if ( (int) $term->term_id === (int) $venue->term_id || Venue_Taxonomy::is_same_event_location( (int) $term->term_id, $location ) ) {
							// "SXSW 2027" must not replace the event's own "SXSW" term.
							$matches[ $id ] = $distinctive ? $name : ( $matches[ $id ] ?? $name );
						}
					}
				}
			}
		}
		if ( 1 !== count( $matches ) ) {
			return null;
		}
		$id = (int) array_key_first( $matches );
		if ( $is_listing ) {
			return EventDuplicateStrategy::duplicateResult( $id, 'festival_listing' );
		}
		$result                          = EventDuplicateStrategy::duplicateResult( $id, 'festival_lineup' );
		$result['match']['merge_mode']   = EventIdentity::MERGE_APPEND_TERMS;
		$result['match']['append_terms'] = array( 'festival' => array( $matches[ $id ] ) );
		return $result;
	}
}
