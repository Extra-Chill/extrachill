<?php
/**
 * Date-only event signal helpers.
 *
 * data-machine-events stores a date-only event (start date known, start time
 * unknown) as midnight, which is indistinguishable from a real midnight show.
 * The canonical signal is the explicit date-only flag owned by
 * data-machine-events: `dateOnly` on parsed event data, backed by
 * `\DataMachineEvents\Core\EventDateOnly::is_date_only()`. Every surface here
 * that prints a start time asks these helpers instead of formatting the
 * stored midnight.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'extrachill_events_is_date_only' ) ) {
	/**
	 * Whether an event is date-only (no known start time).
	 *
	 * An explicit `00:00` start time without the flag is a real midnight show
	 * and is NOT date-only.
	 *
	 * @param array $event_data Parsed event data (data_machine_events_parse_event_data()).
	 * @param int   $post_id    Optional event post ID for the canonical meta check.
	 * @return bool
	 */
	function extrachill_events_is_date_only( array $event_data, int $post_id = 0 ): bool {
		if ( ! empty( $event_data['dateOnly'] ) ) {
			return true;
		}

		if ( $post_id > 0 && class_exists( '\DataMachineEvents\Core\EventDateOnly' ) ) {
			return (bool) \DataMachineEvents\Core\EventDateOnly::is_date_only( $post_id );
		}

		return false;
	}
}

if ( ! function_exists( 'extrachill_events_format_start_time' ) ) {
	/**
	 * Format an event start time for display ("7:30 PM").
	 *
	 * Returns an empty string for date-only events and for events without a
	 * parseable start time, so callers print the date with no time instead of
	 * a fabricated 12:00 AM.
	 *
	 * @param array  $event_data Parsed event data.
	 * @param int    $post_id    Optional event post ID for the canonical meta check.
	 * @param string $format     PHP date format for the time.
	 * @return string
	 */
	function extrachill_events_format_start_time( array $event_data, int $post_id = 0, string $format = 'g:i A' ): string {
		if ( extrachill_events_is_date_only( $event_data, $post_id ) ) {
			return '';
		}

		$start_time = trim( (string) ( $event_data['startTime'] ?? '' ) );
		if ( '' === $start_time ) {
			return '';
		}

		foreach ( array( 'H:i:s', 'H:i' ) as $input_format ) {
			$time_obj = \DateTime::createFromFormat( '!' . $input_format, $start_time );
			if ( $time_obj && $time_obj->format( $input_format ) === $start_time ) {
				return $time_obj->format( $format );
			}
		}

		return '';
	}
}
