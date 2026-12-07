<?php
/**
 * Bulk guest list adds (extrachill#1246).
 *
 * The host door view takes a pasted list or a CSV/TXT upload, one name per
 * line. Parsing happens here, server-side; each surviving name goes through
 * extrachill_events_add_guest_list_name(), the same path as a single host
 * add, so capacity, the lock, and the door list behave the same.
 *
 * Exposed as the extrachill/add-guest-list-names ability (host-only).
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Name folding and door list names.
require_once __DIR__ . '/guest-list-sort.php';

/** Most names one paste or upload may add. */
const EXTRACHILL_EVENTS_GUEST_LIST_BULK_MAX = 500;

/** Largest upload the door view accepts, in bytes. */
const EXTRACHILL_EVENTS_GUEST_LIST_BULK_MAX_BYTES = 1048576;

/**
 * Split pasted or uploaded text into guest names.
 *
 * One name per line. Blank lines and surrounding whitespace are dropped,
 * and a UTF-8 byte-order mark is stripped. In CSV format each line's first
 * cell is the name (quoted cells may hold commas), and a leading "Name"
 * header row is skipped. Plain text keeps the whole line, so "Smith, Jane"
 * stays one name.
 *
 * @param string $text   Raw text.
 * @param string $format 'csv' or 'text'.
 * @return string[] Names in input order (not yet deduplicated).
 */
function extrachill_events_parse_guest_list_names( string $text, string $format = 'text' ): array {
	$text  = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
	$lines = preg_split( '/\r\n|\r|\n/', $text );
	$names = array();

	foreach ( (array) $lines as $index => $line ) {
		$line = (string) $line;
		if ( 'csv' === $format ) {
			$cells = str_getcsv( $line, ',', '"', '\\' );
			$line  = (string) ( $cells[0] ?? '' );
		}

		$name = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
		if ( '' === $name ) {
			continue;
		}

		if ( 'csv' === $format && 0 === $index && in_array( strtolower( $name ), array( 'name', 'names', 'guest', 'guest name', 'full name' ), true ) ) {
			continue;
		}

		$names[] = $name;
	}

	return $names;
}

/**
 * Comparison key for deduplicating names.
 *
 * @param string $name Guest name.
 * @return string
 */
function extrachill_events_guest_list_name_key( string $name ): string {
	if ( function_exists( 'extrachill_events_normalize_guest_name' ) ) {
		return extrachill_events_normalize_guest_name( $name );
	}

	$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
}

/**
 * Put many names on the guest list at once.
 *
 * Duplicates within the batch, and names already on the list (an active
 * or checked-in account-less pass with the same name, compared case- and
 * accent-insensitively), are skipped. Once the list fills, the rest are
 * reported as not added.
 *
 * A "Name +N" line (extrachill#2221) is one guest bringing N people: it
 * adds "Name" with N plus-ones ("Name +1" … "Name +N"), N + 1 tickets
 * grouped under Name for partial check-in, the same as picking N in the
 * plus-ones dropdown (extrachill_events_add_guest_list_name_with_plus_ones(),
 * extrachill#2191). The party goes on whole or not at all. A "+N" line whose
 * primary is already on the list or elsewhere in the batch ("Jake" then
 * "Jake +1", typed by hand) stays that one companion pass, as before. Lines
 * without a trailing "+N" are untouched.
 *
 * A host can put the batch on a named door list (extrachill#1143), such as
 * "Wholly Ticket" for another ticketing app's buyers. The door screen shows
 * each named list in its own section. A name already on any of the event's
 * lists still counts as already listed, so nobody is on the door twice.
 *
 * @param int    $event_id     Event post ID.
 * @param string $text         Pasted or uploaded text.
 * @param string $format       'csv' or 'text'.
 * @param int    $host_user_id Host adding the names.
 * @param string $door_list    Named door list; '' (or "Guest list") for the guest list.
 * @param string $source       'photo' when the names were read from a photo and checked by the host (extrachill#2231): the door's source line then reads "Photo import". '' for typed or uploaded names.
 * @return array|WP_Error `{ added, already_listed, not_added, names, list }` or an error before any add.
 */
function extrachill_events_add_guest_list_names( int $event_id, string $text, string $format, int $host_user_id, string $door_list = '', string $source = '' ) {
	$door_list = extrachill_events_normalize_door_list_name( $door_list );
	$names     = extrachill_events_parse_guest_list_names( $text, 'csv' === $format ? 'csv' : 'text' );
	if ( ! $names ) {
		return new WP_Error( 'guest_names_required', __( 'Add at least one name, one per line.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	if ( count( $names ) > EXTRACHILL_EVENTS_GUEST_LIST_BULK_MAX ) {
		/* translators: %d: most names per upload. */
		return new WP_Error( 'guest_names_too_many', sprintf( __( 'Add up to %d names at a time.', 'extrachill-events' ), EXTRACHILL_EVENTS_GUEST_LIST_BULK_MAX ), array( 'status' => 400 ) );
	}

	$seen = array();
	if ( class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		foreach ( \ExtraChillEvents\Core\RsvpPassesTable::list_guest_passes( $event_id, 1000 ) as $pass ) {
			if ( in_array( $pass['status'] ?? '', array( 'active', 'redeemed' ), true ) && '' !== (string) ( $pass['guest_name'] ?? '' ) ) {
				$seen[ extrachill_events_guest_list_name_key( (string) $pass['guest_name'] ) ] = true;
			}
		}
	}

	// Primaries typed on their own lines, so "Jake +1" next to "Jake" stays
	// Jake's companion instead of becoming a second party.
	$batch_primaries = array();
	foreach ( $names as $name ) {
		if ( null === extrachill_events_split_plus_one_name( $name ) ) {
			$batch_primaries[ extrachill_events_guest_list_name_key( $name ) ] = true;
		}
	}
	$max_plus_ones = null;

	$added          = array();
	$codes          = array();
	$already_listed = 0;
	$not_added      = 0;
	foreach ( $names as $name ) {
		$key = extrachill_events_guest_list_name_key( $name );
		if ( isset( $seen[ $key ] ) ) {
			++$already_listed;
			continue;
		}

		$party = extrachill_events_bulk_plus_one_party( $name, $seen, $batch_primaries );
		if ( null !== $party ) {
			$max_plus_ones = $max_plus_ones ?? extrachill_events_guest_list_max_plus_ones( $event_id );
			if ( $party[1] > $max_plus_ones ) {
				++$not_added;
				continue;
			}
			$pass = extrachill_events_add_guest_list_name_with_plus_ones( $event_id, $party[0], $party[1], '', $host_user_id, $door_list );
		} else {
			$pass = extrachill_events_add_guest_list_name( $event_id, $name, '', $host_user_id, 0, 0, $door_list );
		}
		if ( is_wp_error( $pass ) ) {
			// The first add surfaces a setup problem (perk off, past show)
			// instead of a silent zero.
			if ( ! $added && ! $not_added && 'guest_list_full' !== $pass->get_error_code() ) {
				return $pass;
			}
			++$not_added;
			continue;
		}

		$seen[ $key ] = true;
		$added[]      = (string) $pass['name'];
		$codes[]      = (string) ( $pass['code'] ?? '' );
		if ( null !== $party ) {
			$seen[ extrachill_events_guest_list_name_key( (string) $pass['name'] ) ] = true;
			foreach ( (array) ( $pass['plus_ones'] ?? array() ) as $companion ) {
				$seen[ extrachill_events_guest_list_name_key( (string) $companion['name'] ) ] = true;
				$added[] = (string) $companion['name'];
				$codes[] = (string) ( $companion['code'] ?? '' );
			}
		}
	}

	if ( 'photo' === $source && $codes && class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		\ExtraChillEvents\Core\RsvpPassesTable::mark_photo_import( $event_id, $codes );
	}

	return array(
		'added'          => count( $added ),
		'already_listed' => $already_listed,
		'not_added'      => $not_added,
		'names'          => $added,
		'list'           => $door_list,
	);
}

/**
 * Whether a bulk-add line is one guest bringing N people (extrachill#2221).
 *
 * "Aaron Blake +2" is Aaron Blake with 2 plus-ones, unless Aaron Blake is
 * already on the list or on another line of the batch: then the line is
 * that one companion pass, typed by hand. A primary that itself ends in
 * "+N" is left as typed.
 *
 * @param string              $name            One parsed line.
 * @param array<string, bool> $listed          Name keys already on the event's lists.
 * @param array<string, bool> $batch_primaries Name keys of the batch's lines without "+N".
 * @return array{0: string, 1: int}|null [ primary name, plus-ones ], or null to add the line as typed.
 */
function extrachill_events_bulk_plus_one_party( string $name, array $listed, array $batch_primaries ): ?array {
	$split = extrachill_events_split_plus_one_name( $name );
	if ( null === $split || $split[1] < 1 || null !== extrachill_events_split_plus_one_name( $split[0] ) ) {
		return null;
	}
	$primary_key = extrachill_events_guest_list_name_key( $split[0] );
	if ( isset( $listed[ $primary_key ] ) || isset( $batch_primaries[ $primary_key ] ) ) {
		return null;
	}

	return $split;
}
