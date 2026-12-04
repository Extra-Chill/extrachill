<?php
/**
 * Venue door shows (extrachill#2174).
 *
 * The Door tab in Venue Settings: a venue's published shows from the start
 * of today through today + 14 days, soonest first, each with its check-in
 * counts and the /guest-list host screen link, so door staff reach
 * tonight's check-in list in one tap.
 *
 * "Today" is the venue's local day (venue timezone, falling back to the
 * site timezone). Event dates are stored as wall-clock times, so the window
 * bounds are wall-clock strings in that timezone. A show that started
 * before midnight stays listed while it is still running: until its stored
 * end, or for EXTRACHILL_EVENTS_VENUE_DOOR_LATE_HOURS after its start when
 * no end is stored.
 *
 * Authorization is the caller's job (extrachill/list-venue-door-shows).
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EXTRACHILL_EVENTS_VENUE_DOOR_DAYS' ) ) {
	define( 'EXTRACHILL_EVENTS_VENUE_DOOR_DAYS', 14 );
}
if ( ! defined( 'EXTRACHILL_EVENTS_VENUE_DOOR_LATE_HOURS' ) ) {
	define( 'EXTRACHILL_EVENTS_VENUE_DOOR_LATE_HOURS', 6 );
}
if ( ! defined( 'EXTRACHILL_EVENTS_VENUE_DOOR_LIMIT' ) ) {
	define( 'EXTRACHILL_EVENTS_VENUE_DOOR_LIMIT', 60 );
}

/**
 * The venue's timezone, falling back to the site timezone.
 *
 * @param int $venue_id Venue term ID.
 * @return DateTimeZone
 */
function extrachill_events_venue_door_timezone( int $venue_id ): DateTimeZone {
	$venue_data = function_exists( 'data_machine_events_get_venue_data' ) ? data_machine_events_get_venue_data( $venue_id ) : null;
	$name       = is_array( $venue_data ) ? trim( (string) ( $venue_data['timezone'] ?? '' ) ) : '';
	if ( '' !== $name ) {
		try {
			return new DateTimeZone( $name );
		} catch ( Exception $e ) {
			unset( $e ); // Unknown zone name: fall back to the site timezone.
		}
	}

	return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
}

/**
 * The door window for a venue at a moment.
 *
 * @param DateTimeZone $timezone Venue timezone.
 * @param int          $now      Unix timestamp.
 * @return array{today: string, from: string, until: string, running_from: string, now: string}
 */
function extrachill_events_venue_door_window( DateTimeZone $timezone, int $now ): array {
	$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $timezone );
	$today = $local->setTime( 0, 0, 0 );
	$late  = $local->modify( '-' . EXTRACHILL_EVENTS_VENUE_DOOR_LATE_HOURS . ' hours' );
	// Shows with no stored end that started in the last few hours (before
	// midnight) count as still running.
	$from = $late < $today ? $late : $today;

	return array(
		'today'        => $today->format( 'Y-m-d' ),
		'from'         => $from->format( 'Y-m-d H:i:s' ),
		'until'        => $today->modify( '+' . EXTRACHILL_EVENTS_VENUE_DOOR_DAYS . ' days' )->setTime( 23, 59, 59 )->format( 'Y-m-d H:i:s' ),
		'running_from' => $local->format( 'Y-m-d H:i:s' ),
		'now'          => $local->format( 'Y-m-d H:i:s' ),
	);
}

/**
 * Check-in counts for one show, exactly as the host screen counts them.
 *
 * @param int $event_id Event post ID.
 * @return array{on_list: int, checked_in: int}
 */
function extrachill_events_venue_door_show_counts( int $event_id ): array {
	if ( ! function_exists( 'extrachill_events_get_door_list_rows' ) || ! function_exists( 'extrachill_events_guest_list_door_rows' ) ) {
		return array(
			'on_list'    => 0,
			'checked_in' => 0,
		);
	}

	$rows = extrachill_events_guest_list_door_rows( extrachill_events_get_door_list_rows( $event_id )['door_rows'] );

	return array(
		'on_list'    => count( $rows ),
		'checked_in' => count( array_filter( $rows, static fn( array $row ): bool => ! empty( $row['checked_in'] ) ) ),
	);
}

/**
 * A venue's door shows: today (venue time) through today + 14 days.
 *
 * @param int      $venue_id Venue term ID.
 * @param int|null $now      Unix timestamp; defaults to now. Filterable for tests via extrachill_events_venue_door_now.
 * @return array{venue_id: int, timezone: string, today: string, shows: array[]}
 */
function extrachill_events_list_venue_door_shows( int $venue_id, ?int $now = null ): array {
	$now      = (int) apply_filters( 'extrachill_events_venue_door_now', null === $now ? time() : $now, $venue_id );
	$timezone = extrachill_events_venue_door_timezone( $venue_id );
	$window   = extrachill_events_venue_door_window( $timezone, $now );

	$ids = extrachill_events_owner_event_ids_in_window( 'venue', $venue_id, $window['from'], $window['until'], $window['running_from'], EXTRACHILL_EVENTS_VENUE_DOOR_LIMIT );

	$shows = array();
	foreach ( $ids as $event_id ) {
		$post = get_post( $event_id );
		if ( ! $post || 'data_machine_events' !== $post->post_type || 'publish' !== $post->post_status ) {
			continue;
		}

		$dates = class_exists( '\\DataMachineEvents\\Core\\EventDatesTable' ) ? \DataMachineEvents\Core\EventDatesTable::get( $event_id ) : null;
		$start = $dates ? (string) $dates->start_datetime : '';
		// Today's show, or last night's show still running past midnight.
		$is_today = '' !== $start && substr( $start, 0, 10 ) <= $window['today'];

		$shows[] = array(
			'event_id'           => $event_id,
			'title'              => html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'start'              => $start,
			'start_date'         => substr( $start, 0, 10 ),
			'start_time'         => strlen( $start ) >= 16 ? substr( $start, 11, 5 ) : '',
			// No door time is stored on events today; the filter lets a
			// future field supply one without changing this contract.
			'door_time'          => (string) apply_filters( 'extrachill_events_venue_door_show_door_time', '', $event_id ),
			'is_today'           => $is_today,
			'guest_list_enabled' => function_exists( 'extrachill_events_perk_enabled' ) && extrachill_events_perk_enabled( $event_id ),
			'door_url'           => extrachill_events_guest_list_url( $event_id ),
		) + extrachill_events_venue_door_show_counts( $event_id );
	}

	// Tonight first, then soonest first (ids already arrive soonest first).
	usort(
		$shows,
		static function ( array $a, array $b ): int {
			if ( $a['is_today'] !== $b['is_today'] ) {
				return $a['is_today'] ? -1 : 1;
			}
			return strcmp( $a['start'], $b['start'] );
		}
	);

	return array(
		'venue_id' => $venue_id,
		'timezone' => $timezone->getName(),
		'today'    => $window['today'],
		'shows'    => $shows,
	);
}
