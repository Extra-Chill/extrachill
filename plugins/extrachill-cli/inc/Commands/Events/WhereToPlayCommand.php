<?php
/**
 * `wp extrachill events where-to-play`
 *
 * Thin adapter over the extrachill/booking-intel-query ability
 * (extrachill-events): rooms in a city that book acts like a reference
 * artist, plus acts to share a bill with.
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
 * `wp extrachill events where-to-play` adapter over extrachill/booking-intel-query.
 */
class WhereToPlayCommand {

	public const ABILITY = 'extrachill/booking-intel-query';

	/**
	 * Show the rooms in a city that book acts like a reference artist.
	 *
	 * Rooms are ranked by fit (co-bills, then shared venues, then genre),
	 * with small rooms weighted up. The server caps both lists at 10.
	 *
	 * ## OPTIONS
	 *
	 * <artist>
	 * : Reference artist slug on the events calendar.
	 *
	 * <city>
	 * : City location slug.
	 *
	 * [--venues=<count>]
	 * : Rooms to return (max 10).
	 * ---
	 * default: 8
	 * ---
	 *
	 * [--acts=<count>]
	 * : Acts to return (max 10).
	 * ---
	 * default: 8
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
	 *     wp extrachill events where-to-play sturgill-simpson nashville --url=events.extrachill.com
	 *     wp extrachill events where-to-play khruangbin austin --venues=5 --format=json --url=events.extrachill.com
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		$artist = trim( (string) ( $args[0] ?? '' ) );
		$city   = trim( (string) ( $args[1] ?? '' ) );
		if ( '' === $artist || '' === $city ) {
			WP_CLI::error( 'Artist and city are required. Example: wp extrachill events where-to-play sturgill-simpson nashville' );
		}

		$ability = OwnerSiteAbility::get( 'events', 'Events site', self::ABILITY );
		$result  = $ability->execute( self::build_input( $artist, $city, $assoc_args ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::log( sprintf( 'Rooms in %s that book acts like %s:', $result['city']['name'], $result['reference']['name'] ) );
		if ( empty( $result['venues'] ) ) {
			WP_CLI::log( 'No comparable bills in the last 12 months.' );
		} else {
			Utils\format_items( $format, self::venue_rows( $result['venues'] ), array( 'rank', 'venue', 'tier', 'comparable_bills', 'action', 'url' ) );
		}

		if ( ! empty( $result['acts'] ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( 'Acts to share a bill with:' );
			Utils\format_items( $format, self::act_rows( $result['acts'] ), array( 'act', 'shared_bills', 'shared_rooms', 'local_support' ) );
		}
	}

	/**
	 * Map CLI arguments onto the ability input.
	 *
	 * @param string $artist     Artist slug.
	 * @param string $city       City slug.
	 * @param array  $assoc_args Named arguments.
	 * @return array
	 */
	public static function build_input( string $artist, string $city, array $assoc_args ): array {
		return array(
			'artist'      => $artist,
			'city'        => $city,
			'venue_limit' => max( 1, min( 10, (int) ( $assoc_args['venues'] ?? 8 ) ) ),
			'act_limit'   => max( 1, min( 10, (int) ( $assoc_args['acts'] ?? 8 ) ) ),
		);
	}

	/**
	 * Flatten venues for tabular output.
	 *
	 * @param array $venues Ability venues.
	 * @return array
	 */
	public static function venue_rows( array $venues ): array {
		$rows = array();
		foreach ( array_values( $venues ) as $index => $venue ) {
			$rows[] = array(
				'rank'             => $index + 1,
				'venue'            => (string) $venue['name'],
				'tier'             => '' !== (string) $venue['tier'] ? (string) $venue['tier'] : '-',
				'comparable_bills' => (int) $venue['comparable_bills'],
				'action'           => (string) ( $venue['action']['type'] ?? 'claim' ),
				'url'              => (string) ( $venue['action']['url'] ?? $venue['url'] ),
			);
		}
		return $rows;
	}

	/**
	 * Flatten acts for tabular output.
	 *
	 * @param array $acts Ability acts.
	 * @return array
	 */
	public static function act_rows( array $acts ): array {
		$rows = array();
		foreach ( $acts as $act ) {
			$rows[] = array(
				'act'           => (string) $act['name'],
				'shared_bills'  => (int) $act['shared_bills'],
				'shared_rooms'  => (int) $act['shared_rooms'],
				'local_support' => ! empty( $act['local_support'] ) ? 'yes' : 'no',
			);
		}
		return $rows;
	}
}
