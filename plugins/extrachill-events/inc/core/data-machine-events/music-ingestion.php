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
	add_filter( 'datamachine_events_performer_maintenance_modes', 'extrachill_events_performer_maintenance_modes' );
	add_filter( 'datamachine_events_performer_maintenance_limits', 'extrachill_events_performer_maintenance_limits' );
}

/**
 * Enable the daily repair steps on Events only.
 *
 * @param array $modes Existing maintenance modes.
 * @return array
 */
function extrachill_events_performer_maintenance_modes( array $modes ): array {
	if ( get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) ) {
		return $modes;
	}

	return array_replace( $modes, extrachill_events_performer_maintenance_overrides()['modes'] );
}

/**
 * Bound the daily repair workload on Events.
 *
 * @param array $limits Existing maintenance limits.
 * @return array
 */
function extrachill_events_performer_maintenance_limits( array $limits ): array {
	if ( get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) ) {
		return $limits;
	}

	return array_replace( $limits, extrachill_events_performer_maintenance_overrides()['limits'] );
}

/**
 * Overrides for the nightly cleanup on Events; leak cleanup uses upstream defaults.
 *
 * @return array{modes: array<string, string>, limits: array<string, int>}
 */
function extrachill_events_performer_maintenance_overrides(): array {
	return array(
		'modes'  => array_fill_keys( array( 'changed', 'archive', 'merge', 'unused', 'fragments' ), 'apply' ),
		'limits' => array(
			'archive_limit'  => 500,
			'merge_limit'    => 50,
			'unused_limit'   => 1000,
			'scan_limit'     => 50000,
			'fragment_limit' => 25000,
		),
	);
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

	$annotation = '(?<annotation>\((?:[^()]++|(?&annotation))*\))(*SKIP)(*F)';
	// Split semicolons first so even a parenthesized featuring credit cannot expose an inner semicolon.
	$bills  = preg_split( '~' . $annotation . '|;~u', $lineup );
	$tokens = array();
	foreach ( false === $bills ? array( $lineup ) : $bills as $bill ) {
		// Keep original delimiters to look up exact name spans. As before, expose the names in (feat. X).
		$parts = preg_split(
			'~(
				(?:\s+|\s*\()(?:feat\.?|ft\.|featuring)\s+
				| ' . $annotation . '
				| (?!(?<=[0-9]),[0-9]{3}(?![0-9])) ,
				  (?!\s*(?:Jr|Sr|II|III|IV|PhD|MD)\b\.?(?=\s*(?:$|[,|;(])|\s+(?:[+/]|w/|feat\.?|ft\.|featuring)\s))
				| \| | \s+/\s+ | \s+w/\s* | \s+\+\s+(?!the\b)
			)~iux',
			$bill,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);
		if ( $tokens ) {
			$tokens[] = ';';
		}
		array_push( $tokens, ...( false === $parts ? array( $bill ) : $parts ) );
	}

	$performers = array();
	$billing    = extrachill_events_join_established_performers( $tokens );
	foreach ( $billing['parts'] as $index => $part ) {
		$part = trim( $part );
		// Remove a closing parenthesis left over from "(feat. X)".
		if ( str_ends_with( $part, ')' ) && ! str_contains( $part, '(' ) ) {
			$part = rtrim( $part, ') ' );
		}
		// Only later acts can carry a list conjunction; keep restored names intact.
		if ( $performers && ! isset( $billing['restored'][ $index ] ) ) {
			$part = trim( preg_replace( '/^(?:and|&) /', '', $part ) ?? $part );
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
 * Restore established names, longest span first (leftmost on ties).
 *
 * @param string[] $tokens Alternating performer parts and their original delimiters.
 * @return array{parts: string[], restored: array<int, true>} Parts and the indices of restored names.
 */
function extrachill_events_join_established_performers( array $tokens ): array {
	$parts = array_filter( $tokens, static fn( $index ) => 0 === $index % 2, ARRAY_FILTER_USE_KEY );
	// Long festival bills still split normally, without an unbounded candidate lookup.
	if ( count( $parts ) > 32 || count( $parts ) < 2 || ! taxonomy_exists( 'artist' ) ) {
		return array(
			'parts'    => $parts,
			'restored' => array(),
		);
	}

	$spans = array();
	$names = array();
	foreach ( $parts as $start => $part ) {
		if ( '' === trim( $part ) ) {
			continue;
		}
		$span = $part;
		for ( $width = 2; $width <= 8; ++$width ) {
			$end       = $start + 2 * ( $width - 1 );
			$separator = $tokens[ $end - 1 ] ?? '';
			if ( ! isset( $parts[ $end ] ) || '' === trim( $parts[ $end ] ) || preg_match( '~[;|(]|^\s*w/\s*$~i', $separator ) ) {
				break;
			}
			$span                     .= $separator . $parts[ $end ];
			$name                      = trim( $span );
			$spans[ $width ][ $start ] = $name;
			$names[]                   = $name;
		}
	}
	if ( ! $names ) {
		return array(
			'parts'    => $parts,
			'restored' => array(),
		);
	}

	$counts   = extrachill_events_published_artist_show_counts( array_merge( $names, array_map( 'trim', $parts ) ) );
	$occupied = array();
	krsort( $spans );
	foreach ( $spans as $width => $candidates ) {
		foreach ( $candidates as $start => $name ) {
			$shows = $counts[ extrachill_events_performer_name_key( $name ) ] ?? 0;
			if ( $shows < 2 ) {
				continue;
			}
			$indices = range( $start, $start + 2 * ( $width - 1 ), 2 );
			if ( array_intersect_key( $occupied, array_flip( $indices ) ) ) {
				continue;
			}
			$stronger_parts = array_filter( $indices, static fn( $index ) => ( $counts[ extrachill_events_performer_name_key( $parts[ $index ] ) ] ?? 0 ) > $shows );
			if ( count( $stronger_parts ) === $width ) {
				continue;
			}
			$occupied       += array_fill_keys( $indices, true );
			$parts[ $start ] = $name;
			foreach ( array_slice( $indices, 1 ) as $index ) {
				unset( $parts[ $index ] );
			}
		}
	}

	return array(
		'parts'    => $parts,
		'restored' => $occupied,
	);
}

/**
 * Reduce a name to a key that ignores letter case, repeated spaces, and "&" versus "and".
 *
 * Venues bill the same act as "EARTH, WIND & FIRE" and "Earth, Wind and Fire".
 *
 * @param string $name Performer name.
 * @return string Comparison key.
 */
function extrachill_events_performer_name_key( string $name ): string {
	$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$name = preg_replace( '/\s+/u', ' ', trim( $name ) ) ?? $name;
	return mb_strtolower( preg_replace( '/ and /iu', ' & ', $name ) ?? $name, 'UTF-8' );
}

/**
 * Fetch artist names and their published event counts in one query.
 *
 * @param string[] $names Candidate names from the bounded billing scan.
 * @return array<string,int> Show counts keyed by extrachill_events_performer_name_key().
 */
function extrachill_events_published_artist_show_counts( array $names ): array {
	global $wpdb;

	// The column collation ignores case. Terms can store "&" as a character, an entity, or the word "and".
	$keys         = array_unique( array_map( 'extrachill_events_performer_name_key', $names ) );
	$lookup       = array_unique( array_merge( $keys, str_replace( '&', '&amp;', $keys ), str_replace( ' & ', ' and ', $keys ) ) );
	$placeholders = implode( ', ', array_fill( 0, count( $lookup ), '%s' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One grouped lookup; only table identifiers and generated placeholders are interpolated, and counts reflect current relationships.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT t.name, COUNT(p.ID) AS shows
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'artist'
			 INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
			 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'data_machine_events' AND p.post_status = 'publish'
			 WHERE t.name IN ($placeholders)
			 GROUP BY t.term_id, t.name",
			array_values( $lookup )
		)
	);
	// phpcs:enable

	$counts = array();
	foreach ( $rows ?? array() as $row ) {
		// Compare keys because the collation also ignores accents, which can separate two acts.
		$key            = extrachill_events_performer_name_key( $row->name );
		$counts[ $key ] = max( $counts[ $key ] ?? 0, (int) $row->shows );
	}
	return $counts;
}

/**
 * Drop placeholder names and resolve suffix aliases to existing artists.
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
	// Data Machine Events resolves recorded aliases before calling this filter.
	// Allow a prefix only for the placeholder check, not for suffix alias lookup.
	$placeholder_pattern = '/\A(?:(?:and|&|with)\x20)?(?:
		tbd|tba|tbc|lineup\x20tba|unknown\x20artist
		|various(?:\x20(?:artists|djs|performers|comedians))?
		|special\x20guests?|guests|guest\x20comedians|(?:special\x20)?guest\x20djs?
		|local\x20(?:djs|bands|musicians)|open\x20mic(?:\x20(?:night|performers|participants))?
		|support|more!*|lineup\x20subject\x20to\x20change|friends
		|(?:more|other|additional)\x20(?:artists|bands|acts|performers|djs)
		|additional\x20(?:(?:performers|act)\x20tba|dj\x20to\x20be\x20announced)
		|(?:[0-9]+|zero|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve
			|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen
			|(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)(?:[-\x20](?:one|two|three|four|five|six|seven|eight|nine))?
		)\x20additional\x20(?:acts|artists|bands|performers|djs)
	)\z/ix';
	if ( preg_match( $placeholder_pattern, $clean ) ) {
		return '';
	}

	$base = trim( preg_replace( '/\s+(?:&|and)\s+(?:friends|(?:his|her|the)\s+band)\s*$/iu', '', $clean ) ?? $clean );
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
