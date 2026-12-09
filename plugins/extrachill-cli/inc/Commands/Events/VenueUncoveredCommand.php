<?php
/**
 * `wp extrachill venues uncovered`
 *
 * Thin adapter over the extrachill/uncovered-venues ability (extrachill-events,
 * extrachill#2429): venues with upcoming events but no active automatic import.
 *
 * @package ExtraChill\CLI\Commands\Events
 */

namespace ExtraChill\CLI\Commands\Events;

use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp extrachill venues uncovered` adapter.
 */
class VenueUncoveredCommand {

	public const ABILITY = 'extrachill/uncovered-venues';

	/** Table columns. */
	public const FIELDS = array( 'term_id', 'name', 'city', 'state', 'upcoming', 'manual_upcoming', 'status', 'flow_ids', 'latest_import', 'instagram', 'website' );

	/**
	 * List venues with upcoming events but no active automatic import.
	 *
	 * A venue is covered when an enabled, scheduled Data Machine flow produced
	 * an event there in the lookback window (or upcoming), or is bound to it
	 * (venue scraper flow or venue-bound event source). Manual events never
	 * count. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--location=<location>]
	 * : Location term ID, slug or name. Descendant locations are included. Omit for network-wide.
	 *
	 * [--state=<state>]
	 * : Venue state filter, e.g. SC or "South Carolina".
	 *
	 * [--country=<country>]
	 * : Venue country filter, e.g. US.
	 *
	 * [--lookback-days=<days>]
	 * : Days of past events that count as recent automatic imports.
	 * ---
	 * default: 90
	 * ---
	 *
	 * [--min-upcoming=<n>]
	 * : Only venues with at least this many upcoming events.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--limit=<n>]
	 * : Maximum venues to return (max 500).
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--offset=<n>]
	 * : Venues to skip.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill venues uncovered --location=charleston --url=events.extrachill.com
	 *     wp extrachill venues uncovered --state=SC --format=json --url=events.extrachill.com
	 *     wp extrachill venues uncovered --limit=100 --url=events.extrachill.com
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		$ability = OwnerSiteAbility::get( 'events', 'Events', self::ABILITY );
		$result  = $ability->execute( self::build_input( $assoc_args ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$venues = (array) ( $result['venues'] ?? array() );
		if ( empty( $venues ) ) {
			WP_CLI::log( 'No uncovered venues.' );
		} else {
			Utils\format_items( $format, self::rows( $venues ), self::FIELDS );
		}

		$totals = (array) ( $result['totals'] ?? array() );
		WP_CLI::success(
			sprintf(
				'%d venues with upcoming events, %d uncovered.',
				(int) ( $totals['venues_with_upcoming'] ?? 0 ),
				(int) ( $totals['uncovered'] ?? 0 )
			)
		);
	}

	/**
	 * Map CLI flags onto the ability input.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array
	 */
	public static function build_input( array $assoc_args ): array {
		$input = array(
			'lookback_days' => max( 1, (int) ( $assoc_args['lookback-days'] ?? 90 ) ),
			'min_upcoming'  => max( 1, (int) ( $assoc_args['min-upcoming'] ?? 1 ) ),
			'limit'         => max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 50 ) ) ),
			'offset'        => max( 0, (int) ( $assoc_args['offset'] ?? 0 ) ),
		);
		foreach ( array( 'location', 'state', 'country' ) as $key ) {
			$value = trim( (string) ( $assoc_args[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$input[ $key ] = $value;
			}
		}
		return $input;
	}

	/**
	 * Flatten venues for tabular output.
	 *
	 * @param array[] $venues Ability venues.
	 * @return array
	 */
	public static function rows( array $venues ): array {
		$rows = array();
		foreach ( $venues as $venue ) {
			$rows[] = array(
				'term_id'         => (int) ( $venue['term_id'] ?? 0 ),
				'name'            => (string) ( $venue['name'] ?? '' ),
				'city'            => (string) ( $venue['city'] ?? '' ),
				'state'           => (string) ( $venue['state'] ?? '' ),
				'upcoming'        => (int) ( $venue['upcoming_count'] ?? 0 ),
				'manual_upcoming' => (int) ( $venue['manual_upcoming_count'] ?? 0 ),
				'status'          => (string) ( $venue['status'] ?? '' ),
				'flow_ids'        => implode( ',', array_map( 'intval', (array) ( $venue['flow_ids'] ?? array() ) ) ),
				'latest_import'   => (string) ( $venue['latest_automated_import'] ?? '' ),
				'instagram'       => (string) ( $venue['instagram'] ?? '' ),
				'website'         => (string) ( $venue['website'] ?? '' ),
			);
		}
		return $rows;
	}
}
