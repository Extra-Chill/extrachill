<?php
/**
 * `wp extrachill events repair-festival-terms`
 *
 * Thin adapter over the extrachill/repair-festival-terms ability
 * (extrachill-events, extrachill#3008), which validates the options.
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
 * Lists events tagged with a festival taken from an ordinary word.
 */
class RepairFestivalTermsCommand {

	public const ABILITY = 'extrachill/repair-festival-terms';

	/** Columns of the listing, in order. */
	public const FIELDS = array( 'event_id', 'date', 'title', 'festival_id', 'festival', 'venue', 'reason', 'action', 'artists' );

	/**
	 * List events whose festival term was derived from an ordinary word.
	 *
	 * Dry run by default. Requires an administrator user context (--user),
	 * also for a dry run. Checks single-word festival terms and reports why
	 * each event is listed:
	 *
	 * - venue_prefix: the venue is named "<festival> at <place>".
	 * - split_venue: the event is at "<place>" and a venue named
	 *   "<festival> at <place>" exists.
	 * - venue_word / title_word: the word appears in the venue name or title.
	 *
	 * --apply removes the festival term from venue_prefix rows only. Other
	 * rows, acronym festivals, and human-owned events are listed for review.
	 * Artists are listed so wrongly merged lineups can be corrected by hand;
	 * they are never changed.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Remove the festival term from removable rows.
	 *
	 * [--restore]
	 * : Put back the festival terms removed from the events in --events. The
	 * daily lineup check does not remove a restored term again.
	 *
	 * [--festival=<term-id>]
	 * : Only check this festival term.
	 *
	 * [--events=<ids>]
	 * : Comma-separated event IDs to check.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill events repair-festival-terms --user=admin --url=events.extrachill.com
	 *     wp extrachill events repair-festival-terms --festival=123 --format=csv --user=admin --url=events.extrachill.com
	 *     wp extrachill events repair-festival-terms --festival=123 --apply --user=admin --url=events.extrachill.com
	 *     wp extrachill events repair-festival-terms --events=456 --restore --user=admin --url=events.extrachill.com
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		$input  = self::build_input( $assoc_args );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$result = OwnerSiteAbility::get( 'events', 'Events', self::ABILITY )->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		if ( $input['restore'] ) {
			Utils\format_items( $format, $result['restored'], array( 'event_id', 'result' ) );
			$failed = array_keys( array_column( $result['restored'], 'result', 'event_id' ), 'failed', true );
			if ( $failed ) {
				WP_CLI::error( 'Restore failed for event(s): ' . implode( ', ', $failed ) );
			}
			return;
		}

		$rows      = $result['rows'];
		$removable = count( array_filter( array_column( $rows, 'removable' ) ) );
		$review    = count( $rows ) - $removable;
		foreach ( $rows as &$row ) {
			$row['action'] = $row['removable'] ? 'remove' : 'review';
		}
		unset( $row );
		Utils\format_items( $format, $rows, self::FIELDS );

		if ( $result['failed'] ) {
			WP_CLI::error( sprintf( 'Removed %d festival term(s); failed for event(s): %s', $result['removed'], implode( ', ', $result['failed'] ) ) );
		}
		if ( 'table' !== $format ) {
			return; // Keep machine-readable output clean.
		}
		WP_CLI::success(
			$input['apply']
				? sprintf( 'Removed %d festival term(s); %d event(s) left for review.', $result['removed'], $review )
				: sprintf( 'Dry run: %d removable, %d for review. Pass --apply to remove.', $removable, $review )
		);
	}

	/**
	 * Map CLI flags onto the ability input.
	 *
	 * A filter without an ID is passed on empty, not dropped, so the ability refuses it.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array
	 */
	private static function build_input( array $assoc_args ): array {
		$input = array(
			'apply'   => ! empty( $assoc_args['apply'] ),
			'restore' => ! empty( $assoc_args['restore'] ),
		);
		if ( isset( $assoc_args['festival'] ) ) {
			$input['festival_id'] = absint( $assoc_args['festival'] );
		}
		if ( isset( $assoc_args['events'] ) ) {
			$input['event_ids'] = wp_parse_id_list( $assoc_args['events'] );
		}
		return $input;
	}
}
