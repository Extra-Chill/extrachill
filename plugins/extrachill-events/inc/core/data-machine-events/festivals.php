<?php
/**
 * Festival rules for Data Machine Events.
 *
 * Data Machine Events knows nothing about festivals beyond the default
 * callbacks it still ships (data-machine#4556). This replaces those callbacks
 * through its public filters. See docs/integration/festival-rules.md.
 *
 * @package ExtraChillEvents
 */

use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\EventTermCheck;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Venue_Taxonomy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes over the festival callbacks and splits festivals out of venue names.
 */
final class ExtraChill_Events_Festivals {

	/** Data Machine Events class whose callbacks this replaces. It may not exist. */
	private const DEFAULTS = 'DataMachineEvents\Core\FestivalTermDefaults';

	/**
	 * Take over once every plugin has loaded, so the load order does not matter.
	 */
	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'take_over' ) );
	}

	/**
	 * Replace the default callbacks whose extension points exist.
	 *
	 * An older Data Machine Events keeps its own callbacks for the rest.
	 */
	public static function take_over(): void {
		if ( self::supports_contributions() ) {
			remove_filter( 'data_machine_events_parse_venue_name', array( self::DEFAULTS, 'parseVenueName' ) );
			remove_filter( 'data_machine_events_multi_valued_taxonomies', array( self::DEFAULTS, 'multiValuedTaxonomies' ) );
			add_filter( 'datamachine_duplicate_strategies', array( ExtraChill_Events_Festival_Duplicate_Strategy::class, 'add_strategy' ) );
			add_filter( 'data_machine_events_parse_venue_name', array( self::class, 'parse_venue_name' ), 10, 3 );
			add_filter( 'data_machine_events_multi_valued_taxonomies', array( self::class, 'multi_valued_taxonomies' ) );
		}

		if ( interface_exists( EventTermCheck::class ) ) {
			require_once __DIR__ . '/festival-term-check.php';
			remove_filter( 'data_machine_events_term_checks', array( self::DEFAULTS, 'termChecks' ) );
			add_filter( 'data_machine_events_term_checks', array( self::class, 'term_checks' ) );
		}
	}

	/** Whether other plugins can match events and contribute terms. */
	private static function supports_contributions(): bool {
		return class_exists( EventTermContributions::class )
			&& defined( EventIdentity::class . '::MERGE_APPEND_TERMS' )
			&& self::has_public_method( EventDuplicateStrategy::class, 'venueContext' )
			&& self::has_public_method( EventDuplicateStrategy::class, 'candidatePagesByDate' )
			&& self::has_public_method( EventDuplicateStrategy::class, 'duplicateResult' );
	}

	/**
	 * Whether the installed version offers a method that older ones keep private or lack.
	 *
	 * @param string $class_name Class name.
	 * @param string $method     Static method name.
	 */
	private static function has_public_method( string $class_name, string $method ): bool {
		return is_callable( array( $class_name, $method ) );
	}

	/**
	 * Read "Festival @ Venue" as a venue plus a festival term.
	 *
	 * @param mixed  $parsed     Parsed venue name.
	 * @param string $name       Original venue name.
	 * @param array  $venue_data Venue data.
	 * @return mixed Parsed venue name; a malformed value is passed through.
	 */
	public static function parse_venue_name( $parsed, string $name, array $venue_data ) {
		unset( $name );
		if ( ! is_array( $parsed ) || ! is_string( $parsed['venue'] ?? null ) || ! is_array( $parsed['terms'] ?? null ) ) {
			return $parsed;
		}

		$split = self::split_venue_name( $parsed['venue'], $venue_data );
		if ( '' !== $split['festival'] ) {
			$parsed['venue']             = $split['venue'];
			$parsed['terms']['festival'] = array_merge( (array) ( $parsed['terms']['festival'] ?? array() ), array( $split['festival'] ) );
		}

		return $parsed;
	}

	/**
	 * Festivals accumulate across imports.
	 *
	 * @param mixed $taxonomies Extra multi-valued taxonomies.
	 * @return mixed Taxonomies; a malformed value is passed through.
	 */
	public static function multi_valued_taxonomies( $taxonomies ) {
		if ( is_array( $taxonomies ) ) {
			$taxonomies[] = 'festival';
		}

		return $taxonomies;
	}

	/**
	 * Check festival terms in the daily lineup check and the lineup repair.
	 *
	 * @param mixed $checks Registered term checks.
	 * @return mixed Checks; a malformed value is passed through.
	 */
	public static function term_checks( $checks ) {
		if ( is_array( $checks ) ) {
			$checks[] = new ExtraChill_Events_Festival_Term_Check();
		}

		return $checks;
	}

	/**
	 * Split festival context only when the suffix identifies an existing venue.
	 * Unknown suffixes and ordinary artist/venue strings remain untouched.
	 *
	 * A name that is itself an existing venue is never split, and "at" or a dash
	 * only splits after a distinctive or acronym festival name: "Jazz at Lincoln
	 * Center" is a venue even when a "Jazz" festival term exists (data-machine#4527).
	 *
	 * @param string $name Incoming venue name.
	 * @param array  $data Venue data (address, city, state, country).
	 * @return array{venue: string, festival: string} Festival is '' when the name was not split.
	 */
	public static function split_venue_name( string $name, array $data = array() ): array {
		// An explicit "@" is the festival/venue separator, so venue names may
		// themselves contain "at" or dashes ("Spa Beach Park at St. Pete Pier").
		// Without one, try split points left to right so the venue keeps any
		// separator words after the first qualifying festival prefix.
		$explicit = 1 === preg_match( '/\s@\s/u', $name );
		$pattern  = $explicit ? '/\s+@\s+/u' : '/\s+(?:@|at|-|—)\s+/iu';
		if ( preg_match_all( $pattern, $name, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $match ) {
				$festival = trim( substr( $name, 0, $match[1] ) );
				$venue    = trim( substr( $name, $match[1] + strlen( $match[0] ) ) );
				if ( '' === $festival || '' === $venue ) {
					continue;
				}
				$known_festival = taxonomy_exists( 'festival' ) ? get_term_by( 'name', $festival, 'festival' ) : false;
				if ( ! $known_festival && ! preg_match( '/\b(?:festival|fest)\b/iu', $festival ) ) {
					continue;
				}
				$is_acronym = $known_festival instanceof WP_Term && $known_festival->name === $festival && ExtraChill_Events_Festival_Names::is_acronym( $festival );
				if ( ! $explicit && ! $is_acronym && ! ExtraChill_Events_Festival_Names::is_distinctive( $festival ) ) {
					continue;
				}
				if ( self::is_venue_name( $name ) ) {
					break;
				}
				$identity = Venue_Taxonomy::resolve_venue_identity( $venue, $data );
				if ( ! empty( $identity['term_id'] ) && 'matched' === $identity['match_status'] ) {
					return array(
						'venue'    => $identity['term']->name,
						'festival' => $festival,
					);
				}
			}
		}
		return array(
			'venue'    => $name,
			'festival' => '',
		);
	}

	/**
	 * Whether a complete name, separators included, belongs to a venue.
	 *
	 * @param string $name Incoming venue name.
	 * @return bool
	 */
	private static function is_venue_name( string $name ): bool {
		return get_term_by( 'name', $name, 'venue' ) instanceof WP_Term
			|| null !== Venue_Taxonomy::find_venue_by_normalized_name_public( (string) preg_replace( '/\s@\s/u', ' at ', $name ) );
	}
}
