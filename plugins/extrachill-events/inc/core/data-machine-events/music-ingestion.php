<?php
/**
 * Music-specific performer and schema policies for Data Machine Events.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the music ingestion filters.
 */
function extrachill_events_init_music_ingestion(): void {
	add_filter( 'data_machine_events_performer_taxonomy', 'extrachill_events_performer_taxonomy' );
	add_filter( 'data_machine_events_split_performers', 'extrachill_events_split_performers', 10, 2 );
	add_filter( 'data_machine_events_normalize_performer_name', 'extrachill_events_normalize_performer_name', 10, 2 );
	add_filter( 'data_machine_events_schema_fields', 'extrachill_events_music_schema_fields' );
}

/**
 * Use the artist taxonomy for event performers.
 *
 * @param string $taxonomy Default performer taxonomy.
 * @return string
 */
function extrachill_events_performer_taxonomy( string $taxonomy ): string {
	unset( $taxonomy );
	return 'artist';
}

/**
 * Split a billed lineup in order without splitting band names on & or "and".
 *
 * @param string[] $names Default split from Data Machine Events.
 * @param string   $raw   Original billed lineup.
 * @return string[]
 */
function extrachill_events_split_performers( array $names, string $raw ): array {
	unset( $names );
	$lineup = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	// Match featuring credits first, then skip balanced annotations (including nested ones).
	$parts = preg_split(
		'~(?:\s+|\s*\()(?:feat\.?|ft\.|featuring)\s+|(?<annotation>\((?:[^()]++|(?&annotation))*\))(*SKIP)(*F)|\s*[,|]\s*|\s+/\s+|\s+w/\s*|\s+\+\s+(?!the\b)~iu',
		$lineup
	);

	$performers = array();
	foreach ( false === $parts ? array( $lineup ) : $parts as $part ) {
		$part = trim( $part );
		// Remove a closing parenthesis left over from "(feat. X)".
		if ( str_ends_with( $part, ')' ) && ! str_contains( $part, '(' ) ) {
			$part = rtrim( $part, ') ' );
		}
		if ( '' === $part ) {
			continue;
		}
		$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $part ) : strtolower( $part );
		if ( ! isset( $performers[ $key ] ) ) {
			$performers[ $key ] = $part;
		}
	}

	return array_values( $performers );
}

/**
 * Alias billing suffixes only when the base artist already exists by name.
 *
 * @param string $name     Billed performer name.
 * @param string $taxonomy Performer taxonomy.
 * @return string
 */
function extrachill_events_normalize_performer_name( string $name, string $taxonomy ): string {
	if ( 'artist' !== $taxonomy ) {
		return $name;
	}

	$clean = sanitize_text_field( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$base  = trim( preg_replace( '/\s+(?:&|and)\s+(?:friends|(?:his|her|the)\s+band)\s*$/iu', '', $clean ) ?? $clean );
	if ( '' === $base || $base === $clean ) {
		return $name;
	}

	$term = get_term_by( 'name', $base, 'artist' );
	return $term instanceof WP_Term && $base === $term->name ? $base : $name;
}

/**
 * Restore music guidance without changing field types, requirements or enums.
 *
 * @param array $fields Event schema field definitions, keyed by field name.
 * @return array
 */
function extrachill_events_music_schema_fields( array $fields ): array {
	$descriptions = array(
		'endDate'       => 'End date of THIS single event occurrence (YYYY-MM-DD format). For a genuine multi-day festival or run that continuously spans days, set this to that occurrence\'s final day. For a recurring series, weekly residency, tour with many dates, or a source page listing several shows: NEVER use the series/tour final date here — leave endDate empty and provide the specific date of the show being imported via startDate, or the concrete occurrence dates via occurrenceDates.',
		'startTime'     => 'Event start time (HH:MM 24-hour format). REQUIRED. If not provided in structured data, extract from the event title or description (e.g., "6-9pm" → "18:00", "doors at 7" → "19:00", "starts 8pm" → "20:00"). If no start time can be determined from any source, reject this item via the rejection disposition tool instead — do not publish events without a start time. When both doors and show times are given, the show time is the start.',
		'endTime'       => 'Event end time (HH:MM 24-hour format). If not provided in structured data but a time range is mentioned (e.g., "6-9pm"), extract the end time ("21:00"). If only a start time is found, leave this empty. A doors/show time pair is two start times, not a start/end range — the show time is the start and endTime stays empty unless the source gives an explicit end time.',
		'performerType' => 'Type of performer: Person for solo artists, PerformingGroup for bands',
	);

	foreach ( $descriptions as $field => $description ) {
		if ( isset( $fields[ $field ] ) ) {
			$fields[ $field ]['description'] = $description;
		}
	}

	return $fields;
}
