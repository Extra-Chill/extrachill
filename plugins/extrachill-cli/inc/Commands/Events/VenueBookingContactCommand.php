<?php
/**
 * `wp extrachill venues booking-contact`
 *
 * Thin adapter over the extrachill-events venue booking-contact abilities
 * (extrachill#2420): discover a venue's own public booking email or booking
 * page from its website, for one venue or a bounded backfill.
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
 * `wp extrachill venues booking-contact` adapter.
 */
class VenueBookingContactCommand {

	public const DISCOVER_ABILITY = 'extrachill/venue-booking-contact-discover';
	public const BACKFILL_ABILITY = 'extrachill/venue-booking-contact-backfill';

	/** Table columns. */
	public const FIELDS = array( 'venue_id', 'venue', 'status', 'email', 'url', 'requests', 'message' );

	/**
	 * Discover public booking contacts from venue websites.
	 *
	 * Fetches the venue home page plus at most two same-site booking/contact
	 * links and stores a public booking email or booking page URL. Nothing is
	 * guessed: generic inboxes without booking context are ignored.
	 *
	 * ## OPTIONS
	 *
	 * [<venue>]
	 * : Venue term ID or slug. Omit with --backfill.
	 *
	 * [--backfill]
	 * : Check venues with a website, oldest check first.
	 *
	 * [--limit=<count>]
	 * : Venues to check in a backfill (max 500).
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--city=<slug>]
	 * : Backfill only venues in this location term (and its children).
	 *
	 * [--force]
	 * : Recheck venues checked in the last 90 days.
	 *
	 * [--dry-run]
	 * : Fetch and parse, but store nothing.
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
	 *     wp extrachill venues booking-contact the-pour-house --url=events.extrachill.com
	 *     wp extrachill venues booking-contact --backfill --limit=50 --city=philadelphia --url=events.extrachill.com
	 *     wp extrachill venues booking-contact --backfill --city=charleston --dry-run --url=events.extrachill.com
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		$venue    = trim( (string) ( $args[0] ?? '' ) );
		$backfill = ! empty( $assoc_args['backfill'] );
		if ( '' === $venue && ! $backfill ) {
			WP_CLI::error( 'Pass a venue (ID or slug) or --backfill. Example: wp extrachill venues booking-contact --backfill --limit=25 --city=philadelphia' );
		}
		if ( '' !== $venue && $backfill ) {
			WP_CLI::error( 'Pass either a venue or --backfill, not both.' );
		}

		$name    = $backfill ? self::BACKFILL_ABILITY : self::DISCOVER_ABILITY;
		$ability = OwnerSiteAbility::get( 'events', 'Events site', $name );
		$input   = $backfill ? self::backfill_input( $assoc_args ) : self::discover_input( $venue, $assoc_args );
		$result  = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$results = $backfill ? (array) ( $result['results'] ?? array() ) : array( $result );
		$summary = $backfill && isset( $result['summary'] ) ? (array) $result['summary'] : self::summarize( $results );
		$format  = (string) ( $assoc_args['format'] ?? 'table' );

		if ( 'json' === $format ) {
			WP_CLI::log(
				(string) wp_json_encode(
					array(
						'results' => $results,
						'summary' => $summary,
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				)
			);
			return;
		}

		if ( empty( $results ) ) {
			WP_CLI::log( 'No venues due a check.' );
		} else {
			Utils\format_items( $format, self::rows( $results ), self::FIELDS );
		}

		WP_CLI::success( self::summary_line( $summary, ! empty( $assoc_args['dry-run'] ) ) );
	}

	/**
	 * Ability input for one venue. A named venue is always rechecked.
	 *
	 * @param string $venue      Venue ID or slug.
	 * @param array  $assoc_args Named arguments.
	 * @return array
	 */
	public static function discover_input( string $venue, array $assoc_args ): array {
		return array(
			'venue'   => $venue,
			'force'   => true,
			'dry_run' => ! empty( $assoc_args['dry-run'] ),
		);
	}

	/**
	 * Ability input for a backfill.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array
	 */
	public static function backfill_input( array $assoc_args ): array {
		$input = array(
			'limit'   => max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 25 ) ) ),
			'force'   => ! empty( $assoc_args['force'] ),
			'dry_run' => ! empty( $assoc_args['dry-run'] ),
		);
		$city  = trim( (string) ( $assoc_args['city'] ?? '' ) );
		if ( '' !== $city ) {
			$input['city'] = $city;
		}
		return $input;
	}

	/**
	 * Flatten results for tabular output.
	 *
	 * @param array[] $results Ability results.
	 * @return array
	 */
	public static function rows( array $results ): array {
		$rows = array();
		foreach ( $results as $result ) {
			$rows[] = array(
				'venue_id' => (int) ( $result['venue_id'] ?? 0 ),
				'venue'    => (string) ( $result['name'] ?? '' ),
				'status'   => (string) ( $result['status'] ?? '' ),
				'email'    => (string) ( $result['email'] ?? '' ),
				'url'      => (string) ( $result['url'] ?? '' ),
				'requests' => (int) ( $result['requests'] ?? 0 ),
				'message'  => (string) ( $result['message'] ?? '' ),
			);
		}
		return $rows;
	}

	/**
	 * Count results by outcome.
	 *
	 * @param array[] $results Ability results.
	 * @return array{checked:int,found_email:int,found_url:int,none:int,error:int}
	 */
	public static function summarize( array $results ): array {
		$summary = array(
			'checked'     => count( $results ),
			'found_email' => 0,
			'found_url'   => 0,
			'none'        => 0,
			'error'       => 0,
		);
		foreach ( $results as $result ) {
			$status = (string) ( $result['status'] ?? '' );
			if ( isset( $summary[ $status ] ) && 'checked' !== $status ) {
				++$summary[ $status ];
			} elseif ( 'no_website' === $status ) {
				++$summary['none'];
			}
		}
		return $summary;
	}

	/**
	 * One-line summary.
	 *
	 * @param array $summary Counts.
	 * @param bool  $dry_run Whether nothing was stored.
	 * @return string
	 */
	public static function summary_line( array $summary, bool $dry_run ): string {
		return sprintf(
			'%1$d checked: %2$d found email, %3$d found url, %4$d none, %5$d error%6$s.',
			(int) ( $summary['checked'] ?? 0 ),
			(int) ( $summary['found_email'] ?? 0 ),
			(int) ( $summary['found_url'] ?? 0 ),
			(int) ( $summary['none'] ?? 0 ),
			(int) ( $summary['error'] ?? 0 ),
			$dry_run ? ' (dry run, nothing stored)' : ''
		);
	}
}
