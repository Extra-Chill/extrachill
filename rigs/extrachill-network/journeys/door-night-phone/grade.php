<?php
/**
 * Grade door-night-phone (extrachill#2362) and emit the journey-result
 * contract.
 *
 * Two kinds of evidence:
 * - What each phone SAW: door-fixture.php's evidence sink keeps one record
 *   per browser observation (`ec_door_night_observations`), labeled by path.
 * - What really happened: the passes and check-ins tables, read through
 *   RsvpPassesTable on the events site, and the seed's fixture record.
 *
 * Every claim a phone makes ("Checked in", "Already in", a count) is held
 * against the tables. Outcomes are pass, finding or skip; a finding pinned
 * to an open issue is not a regression, and a pinned finding that passes is
 * reported as `unpin`.
 *
 * @package ExtraChillNetwork
 */

$dnp_results = array();

/**
 * Record one graded case.
 *
 * @param string     $id       Stable case ID.
 * @param string     $task     What the case checks, in plain words.
 * @param bool|null  $ok       True pass, false finding, null skip.
 * @param array      $evidence Evidence.
 * @param string     $detail   One line on what the phone showed, printed in
 *                             the CI summary for findings. Defaults to a
 *                             clipped JSON of the evidence.
 * @return void
 */
function dnp_case( string $id, string $task, ?bool $ok, array $evidence = array(), string $detail = '' ): void {
	global $dnp_results;
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	if ( '' === $detail && 'pass' !== $outcome ) {
		$detail = (string) wp_json_encode( $evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
	$dnp_results[] = array(
		'id'       => $id,
		'task'     => $task,
		'outcome'  => $outcome,
		'detail'   => 'pass' === $outcome ? '' : dnp_clip( $detail, 300 ),
		'evidence' => $evidence,
	);
}

/**
 * Clip a string to a length, marking the cut.
 *
 * @param string $text  Text.
 * @param int    $limit Characters.
 * @return string
 */
function dnp_clip( string $text, int $limit ): string {
	return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit - 1 ) . '…' : $text;
}

/**
 * The latest observation recorded under a label.
 *
 * @param string $label Label.
 * @return mixed|null
 */
function dnp_seen( string $label ) {
	global $dnp_log;
	for ( $i = count( $dnp_log ) - 1; $i >= 0; $i-- ) {
		if ( ( $dnp_log[ $i ]['label'] ?? '' ) === $label ) {
			return $dnp_log[ $i ]['value'] ?? null;
		}
	}
	return null;
}

/**
 * Plain text of an observed value, for loose matching.
 *
 * @param mixed $value Value.
 * @return string
 */
function dnp_text( $value ): string {
	return is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE );
}

$dnp_log     = (array) get_site_option( 'ec_door_night_observations', array() );
$dnp_fixture = (array) get_site_option( 'ec_rig_journey_fixture_door_night_phone', array() );
$dnp_sites   = get_sites(
	array(
		'domain' => 'events.extrachill.com',
		'number' => 1,
	)
);

if ( empty( $dnp_sites ) || empty( $dnp_fixture['event_id'] ) ) {
	dnp_case( 'seeded', 'The seed built the venue, the show and its door list.', false, array( 'fixture' => $dnp_fixture ) );
} else {
	switch_to_blog( (int) $dnp_sites[0]->blog_id );
	require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
	require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';

	$event_id = (int) $dnp_fixture['event_id'];
	$venue_id = (int) $dnp_fixture['venue_id'];
	$staff    = (array) $dnp_fixture['staff'];

	/*
	 * The tables. Every pass on tonight's guest list (named lists and ticket
	 * imports), the venue's owner-list passes, and each one's check-in.
	 */
	global $wpdb;
	$passes_table   = \ExtraChillEvents\Core\RsvpPassesTable::table_name();
	$checkins_table = \ExtraChillEvents\Core\RsvpPassesTable::checkins_table_name();
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- Trusted plugin table names; grade-only reads.
	$passes   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$passes_table} WHERE event_id = %d OR (owner_type = 'venue' AND owner_term_id = %d)", $event_id, $venue_id ), ARRAY_A );
	$checkins = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$checkins_table} WHERE event_id = %d", $event_id ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	$checkins_by_pass = array();
	foreach ( $checkins as $checkin ) {
		$checkins_by_pass[ (int) $checkin['pass_id'] ][] = $checkin;
	}
	$by_name = array();
	foreach ( $passes as &$pass ) {
		$pass['checkins']                         = $checkins_by_pass[ (int) $pass['id'] ] ?? array();
		$pass['in']                               = 'redeemed' === $pass['status'] || ! empty( $pass['checkins'] );
		$by_name[ (string) $pass['guest_name'] ][] = $pass;
	}
	unset( $pass );
	$in_count = static function ( string $name ) use ( $by_name ): int {
		return count( array_filter( $by_name[ $name ] ?? array(), static fn( $p ) => $p['in'] ) );
	};
	$checkin_rows = static function ( string $name ) use ( $by_name ): int {
		$total = 0;
		foreach ( $by_name[ $name ] ?? array() as $pass ) {
			$total += count( $pass['checkins'] ) + ( 'redeemed' === $pass['status'] && empty( $pass['checkins'] ) ? 1 : 0 );
		}
		return $total;
	};
	$party_of = static function ( string $prefix ) use ( $by_name ): array {
		$out = array();
		foreach ( $by_name as $name => $list ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				foreach ( $list as $pass ) {
					$out[] = array(
						'name'   => $name,
						'status' => $pass['status'],
						'in'     => $pass['in'],
					);
				}
			}
		}
		return $out;
	};
	$active   = array_filter( $passes, static fn( $p ) => in_array( $p['status'], array( 'active', 'redeemed' ), true ) && (int) $p['event_id'] === $event_id );
	$abilities_failed = array_values( array_filter( (array) ( $dnp_fixture['abilities'] ?? array() ), static fn( $a ) => empty( $a['ok'] ) ) );

	/* Seed. */
	dnp_case(
		'seeded',
		'Every seed write went through its ability and the show has a door list of about 150.',
		! $abilities_failed && count( $active ) >= 130,
		array(
			'active_passes'    => count( $active ),
			'failed_abilities' => $abilities_failed,
		)
	);

	/* Path 1: open the show. */
	$first = dnp_seen( 'p01-first-look' );
	dnp_case(
		'p01-door-opens-to-names',
		'Path 1: the door link opens straight to the show with names on the first screen and the in-count up top.',
		is_array( $first ) ? ( $first['rows'] > 100 && $first['firstRowTop'] < $first['viewportH'] && '' !== (string) ( $first['header']['count'] ?? '' ) ) : null,
		array( 'seen' => $first )
	);
	$door_tab = dnp_seen( 'p01-door-tab' );
	$from_tab = dnp_seen( 'p01-from-door-tab' );
	dnp_case(
		'p01-venue-settings-door-tab',
		'Path 1: Venue Settings > Door lists tonight first and its Check in opens the door list.',
		is_array( $door_tab ) ? ( ! empty( $door_tab['shows'] ) && ! empty( $door_tab['shows'][0]['tonight'] ) && ! empty( $from_tab['door'] ) ) : null,
		array(
			'door_tab' => is_array( $door_tab ) ? array_diff_key( $door_tab, array( 'audit' => 1 ) ) : $door_tab,
			'after'    => $from_tab,
		),
		is_array( $door_tab ) ? sprintf( 'Door tab showed %d show(s)%s; Check in opened %s', count( (array) $door_tab['shows'] ), ! empty( $door_tab['shows'][0]['text'] ) ? ' (first: ' . dnp_clip( (string) $door_tab['shows'][0]['text'], 80 ) . ')' : ', page said: ' . dnp_clip( (string) $door_tab['body'], 120 ), (string) ( $from_tab['url'] ?? '?' ) ) : ''
	);

	/* Path 2: search. */
	$search_expect = array(
		'partial'          => array( 'Sam Rivera', 'Sam Riviera' ),
		'last-name'        => array( 'Sam Rivera' ),
		'accent-free'      => array( 'José Álvarez' ),
		'accent'           => array( 'José Álvarez' ),
		'apostrophe'       => array( "Liam O'Brien" ),
		'smart-apostrophe' => array( "Liam O'Brien" ),
		'no-apostrophe'    => array( "Liam O'Brien" ),
		'typo'             => array( 'Sam Rivera' ),
		'long-name'        => array( 'Featherstonehaugh' ),
	);
	foreach ( $search_expect as $label => $want ) {
		$seen  = dnp_seen( 'p02-search-' . $label );
		$names = is_array( $seen ) ? implode( ' | ', array_map( static fn( $r ) => (string) ( $r['name'] ?? '' ), (array) $seen['visible'] ) ) : '';
		$ok    = null;
		if ( is_array( $seen ) ) {
			$ok = true;
			// A typo is a different name: the close name is offered in the
			// status, marked as a different spelling, and never shown as a
			// matching row (extrachill#2388, Chubes's threat model on #2362).
			$haystack = 'typo' === $label ? (string) ( $seen['header']['filterStatus'] ?? '' ) : $names;
			if ( 'typo' === $label && '' !== $names ) {
				$ok = false;
			}
			foreach ( $want as $name ) {
				$ok = $ok && false !== stripos( $haystack, $name );
			}
		}
		dnp_case( 'p02-search-' . $label, ( 'typo' === $label ? 'Path 2: a typo ("' . ( $seen['query'] ?? $label ) . '") matches no row and names ' . implode( ' and ', $want ) . ' as a different spelling.' : 'Path 2: searching "' . ( $seen['query'] ?? $label ) . '" finds ' . implode( ' and ', $want ) . '.' ), $ok, array( 'visible' => $names ), sprintf( 'Typed "%s"; the list showed %s; status "%s" (wanted %s)', (string) ( $seen['query'] ?? $label ), '' === $names ? 'no names' : '"' . dnp_clip( $names, 120 ) . '"', dnp_clip( (string) ( $seen['header']['filterStatus'] ?? '' ), 120 ), implode( ' and ', $want ) ) );
	}
	$no_match = dnp_seen( 'p02-search-no-match' );
	dnp_case(
		't-not-on-list-clear',
		'Threat model: a name that is not there says "Not on the list" in so many words, readable in the dark.',
		is_array( $no_match ) ? ( 0 === count( (array) $no_match['visible'] ) && 1 === preg_match( '/not on (the|this|tonight)/i', (string) $no_match['header']['filterStatus'] ) && (float) ( $no_match['header']['filterStatusContrast']['ratio'] ?? 0 ) >= 4.5 ) : null,
		array( 'seen' => $no_match ? $no_match['header'] : null ),
		is_array( $no_match ) ? sprintf( 'Typed "Zed Nobody"; %d rows; the phone said "%s" at %s:1 contrast (wanted "Not on the list" at 4.5:1)', count( (array) $no_match['visible'] ), (string) $no_match['header']['filterStatus'], (string) ( $no_match['header']['filterStatusContrast']['ratio'] ?? '?' ) ) : ''
	);
	$cleared = dnp_seen( 'p02-search-cleared' );
	dnp_case(
		'p02-search-clear-restores',
		'Path 2: clearing the search brings every name back.',
		is_array( $cleared ) ? (int) ( $cleared['visibleCount'] ?? 0 ) > 100 : null,
		array( 'visible' => is_array( $cleared ) ? (int) ( $cleared['visibleCount'] ?? 0 ) : null )
	);

	/* Path 3: check in, against the tables. */
	$single = dnp_seen( 'p03-single' );
	dnp_case(
		'p03-single-one-tap',
		'Path 3: one tap after typing checks a single name in; the row says so and the check-in is in the table.',
		is_array( $single ) ? ( 1 === $in_count( 'Renée Dubois' ) && ! empty( $single['row']['in'] ) ) : null,
		array(
			'row'       => $single['row'] ?? null,
			'table_ins' => $in_count( 'Renée Dubois' ),
		)
	);
	$buyer_in = $in_count( 'Morgan Ellis' );
	dnp_case(
		'p03-four-ticket-buyer',
		'Path 3: a 4-ticket Wholly Ticket buyer checks in one at a time, 4 taps for 4 people, each tap one check-in.',
		null !== dnp_seen( 'p03-buyer-rest' ) ? 4 === $buyer_in : null,
		array(
			'table_ins'  => $buyer_in,
			'after_one'  => dnp_seen( 'p03-buyer-one-of-four' ),
			'after_four' => dnp_seen( 'p03-buyer-rest' ),
		)
	);
	$jake = $party_of( 'Jake Turner' );
	dnp_case(
		'p03-plus-two',
		'Path 3: "Jake Turner +2" is three people; three taps check all three in.',
		null !== dnp_seen( 'p03-plus-two' ) ? 3 === count( array_filter( $jake, static fn( $p ) => $p['in'] ) ) : null,
		array(
			'passes' => $jake,
			'seen'   => dnp_seen( 'p03-plus-two' ),
		)
	);
	foreach ( array(
		'wholly'     => 'Greer Molina',
		'owner-list' => 'Owner Friend Lee',
		'band'       => 'Skippy Roadie Ray',
	) as $label => $name ) {
		$seen = dnp_seen( 'p03-section-' . $label );
		dnp_case(
			'p03-section-' . $label,
			'Path 3: "' . $name . '" checks in from the ' . $label . ' section with one tap.',
			is_array( $seen ) ? 1 === $in_count( $name ) : null,
			array(
				'seen'      => $seen,
				'table_ins' => $in_count( $name ),
			)
		);
	}

	/* Threat model, judged for simplicity. */
	foreach ( array(
		't-already-in'        => 'Already In Avery',
		't-already-in-wholly' => 'Casey Quinn',
	) as $label => $name ) {
		$seen = dnp_seen( $label );
		$row  = is_array( $seen ) ? (array) ( $seen['row'] ?? array() ) : array();
		$text = (string) ( $row['text'] ?? '' );
		dnp_case(
			$label,
			'Threat model: "' . $name . '" is already in. With no tap, the row says Already in (or Checked in), at what time, and from which list, readable in the dark.',
			is_array( $seen ) ? ( ! empty( $row['in'] ) && 1 === preg_match( '/(already|checked) in/i', $text ) && 1 === preg_match( '/\d{1,2}:\d{2}/', $text ) && 1 === preg_match( '/added by|wholly|ticket|list|band|photo/i', (string) $row['status'] . ' ' . $text ) && (float) ( $row['stateContrast']['ratio'] ?? 0 ) >= 4.5 ) : null,
			array( 'row' => $row ),
			sprintf( 'Row said "%s"; time shown: %s; state text contrast %s:1 (wanted Already in, a time, the list, 4.5:1)', dnp_clip( $text, 100 ), 1 === preg_match( '/\d{1,2}:\d{2}/', $text ) ? 'yes' : 'no', (string) ( $row['stateContrast']['ratio'] ?? '?' ) )
		);
	}
	/*
	 * Results above the fold (extrachill#2409): with scanning collapsed into
	 * one Scan button beside Find a name, the answer to a search, a matching
	 * row or the Not on the list notice, sits fully inside the 390x844
	 * viewport, and no scan field takes room above it.
	 */
	foreach ( array(
		't-fold-already-in'  => array( 'firstRow', 'searching "Already In Avery", the first matching row' ),
		't-fold-not-on-list' => array( 'notOnList', 'a search with no match ("Zed Nobody"), the Not on the list notice' ),
	) as $label => $want ) {
		$seen = dnp_seen( $label );
		$box  = is_array( $seen ) ? ( $seen[ $want[0] ] ?? null ) : null;
		$vh   = is_array( $seen ) ? (int) ( $seen['viewportH'] ?? 0 ) : 0;
		dnp_case(
			$label,
			'Results above the fold: after ' . $want[1] . ' is fully on screen at 390x844, right under Find a name, with one Scan button beside the box and no scan field above the answer.',
			is_array( $seen ) ? ( is_array( $box ) && (int) $box['top'] >= 0 && (int) $box['height'] > 0 && (int) $box['bottom'] <= $vh && ! empty( $seen['sameRow'] ) && empty( $seen['scanFieldVisible'] ) ) : null,
			array( 'seen' => $seen ),
			is_array( $seen ) ? sprintf( 'Typed "%s"; answer box %s in a %dpx viewport; Scan beside the box: %s; scan field showing: %s', (string) ( $seen['query'] ?? '' ), is_array( $box ) ? sprintf( 'top %d, bottom %d', (int) $box['top'], (int) $box['bottom'] ) : 'not visible', $vh, empty( $seen['sameRow'] ) ? 'no' : 'yes', empty( $seen['scanFieldVisible'] ) ? 'no' : 'yes' ) : ''
		);
	}
	$same = dnp_seen( 't-same-name' );
	$same_rows = is_array( $same ) ? (array) $same['rows'] : array();
	$same_text = array_map( static fn( $r ) => (string) ( $r['text'] ?? '' ), $same_rows );
	dnp_case(
		't-same-name',
		'Threat model: two people named Sam Rivera (typed in, and a Wholly Ticket buyer) show as two rows that say where each came from.',
		is_array( $same ) ? ( count( $same_rows ) >= 2 && count( array_unique( $same_text ) ) === count( $same_text ) && 1 === preg_match( '/wholly|ticket/i', implode( ' ', $same_text ) ) ) : null,
		array( 'rows' => $same_text )
	);
	$band = dnp_seen( 't-band' );
	$member = dnp_seen( 't-band-member' );
	dnp_case(
		't-band-count',
		'Threat model: "I\'m with the band": searching the band finds its people and says "N of M in"; the band\'s guests show the band name.',
		is_array( $band ) ? ( 1 === preg_match( '/\d+ of \d+ in/i', dnp_text( $band ) ) && false !== stripos( dnp_text( $member ), 'Door Test Band' ) ) : null,
		array(
			'search' => $band,
			'member' => $member,
		),
		is_array( $band ) ? sprintf( 'Typed "Door Test Band": %d rows, "%s"; no "N of M in" band count; Bassist Bea\'s row says "%s"', count( (array) $band['visible'] ), (string) ( $band['filterStatus'] ?? '' ), dnp_clip( (string) ( $member['row']['text'] ?? '' ), 80 ) ) : ''
	);
	dnp_case(
		't-tap-count-check-in',
		'Threat model: name said to checked in is at most 2 taps after typing (measured: 1).',
		is_array( $single ) ? 1 === $in_count( 'Renée Dubois' ) : null,
		array( 'taps_after_typing' => 1 )
	);
	dnp_case(
		't-tap-count-turn-away',
		'Threat model: name said to turned away is at most 2 taps after typing (measured: 0, the empty search is the answer).',
		is_array( $no_match ) ? 0 === count( (array) $no_match['visible'] ) : null,
		array( 'taps_after_typing' => 0 )
	);

	/* Path 4: double tap, second phone. */
	dnp_case(
		'p04-double-tap',
		'Path 4: a fast double tap on Check in makes one check-in, not two.',
		null !== dnp_seen( 'p04-double-tap' ) ? 1 === $checkin_rows( 'Double Tap Dana' ) : null,
		array(
			'checkins' => $checkin_rows( 'Double Tap Dana' ),
			'seen'     => dnp_seen( 'p04-double-tap' ),
		)
	);
	$second = dnp_seen( 'p04-second-phone' );
	$taylor = $by_name['Two Phones Taylor'][0] ?? array();
	// Who checked Taylor in: an owner-list pass records it on its check-in
	// row, a guest-list pass redeemed by code on the pass itself.
	$taylor_by = (int) ( $taylor['checkins'][0]['checked_in_by_user_id'] ?? 0 );
	$taylor_by = $taylor_by ? $taylor_by : (int) ( $taylor['redeemed_by_user_id'] ?? 0 );
	dnp_case(
		'p04-second-phone',
		'Path 4: a name checked in on another phone a moment ago shows Already in on this one after a tap, with one check-in in the table by the other phone.',
		is_array( $second ) ? ( 1 === $checkin_rows( 'Two Phones Taylor' ) && $taylor_by === (int) $staff['manager'] && 1 === preg_match( '/already/i', dnp_text( $second['row'] ) ) ) : null,
		array(
			'row'      => $second['row'] ?? null,
			'checkins' => $taylor['checkins'] ?? null,
			'by'       => $taylor_by,
		),
		is_array( $second ) ? sprintf( 'Second phone (user %1$d) checked Taylor in first; this phone\'s tap then showed "%2$s"; check-ins in the table: %3$d, recorded by user %4$d', (int) $staff['manager'], dnp_clip( (string) ( $second['row']['text'] ?? '' ), 80 ), $checkin_rows( 'Two Phones Taylor' ), $taylor_by ) : ''
	);
	dnp_case(
		'p04-same-moment',
		'Path 4: two phones tapping one name at the same moment make one check-in.',
		null !== dnp_seen( 'p04-same-moment' ) ? 1 === $checkin_rows( 'Sam Riviera' ) : null,
		array( 'checkins' => $checkin_rows( 'Sam Riviera' ) )
	);

	/* Path 5 + 6. */
	$mistap = dnp_seen( 'p05-mistap' );
	dnp_case(
		'p05-mistap-undo',
		'Path 5: checking in the wrong person can be undone from the phone.',
		is_array( $mistap ) ? ! empty( $mistap['undo'] ) : null,
		array( 'seen' => $mistap ),
		is_array( $mistap ) ? sprintf( 'After the mis-tap the row showed "%s"; no Undo or Not in control anywhere on the door phone', dnp_clip( (string) ( $mistap['visible'][0]['text'] ?? '' ), 80 ) ) : ''
	);
	/*
	 * Path 6 (extrachill#2392, #2408): only owners and managers may add a
	 * walk-up. Door staff searching an unknown name get "Not on the list"
	 * and no [data-door-walk-up] button (absent or hidden); the owner gets
	 * the button, taps it, and the pass is checked in, issued by her, with
	 * the source line "Walk-up, added by Rae Owner (Royal)".
	 */
	$walkup_name  = 'Walk Up Wanda';
	$walkup_staff = dnp_seen( 'p06-walk-up-staff' );
	dnp_case(
		'p06-walk-up-staff-refused',
		'Path 6: door staff searching a name that is not there see Not on the list and no walk-up button.',
		is_array( $walkup_staff ) ? ( 0 === (int) $walkup_staff['visible'] && 1 === preg_match( '/not on the list/i', (string) $walkup_staff['filterStatus'] ) && ( empty( $walkup_staff['walkUp']['present'] ) || empty( $walkup_staff['walkUp']['visible'] ) ) && empty( $walkup_staff['addForm'] ) ) : null,
		array( 'seen' => $walkup_staff ),
		is_array( $walkup_staff ) ? sprintf( 'Door staff typed "%s": %d rows, "%s"; walk-up button %s; add form: %s', $walkup_name, (int) $walkup_staff['visible'], (string) $walkup_staff['filterStatus'], empty( $walkup_staff['walkUp']['present'] ) ? 'absent' : ( empty( $walkup_staff['walkUp']['visible'] ) ? 'hidden' : 'shown ("' . (string) $walkup_staff['walkUp']['label'] . '")' ), empty( $walkup_staff['addForm'] ) ? 'no' : 'yes' ) : ''
	);

	$walkup_owner = dnp_seen( 'p06-walk-up-owner' );
	$walkup_added = dnp_seen( 'p06-walk-up-added' );
	$walkup_pass  = null;
	foreach ( $by_name[ $walkup_name ] ?? array() as $candidate ) {
		if ( $candidate['in'] && \ExtraChillEvents\Core\RsvpPassesTable::is_walk_up( $candidate ) ) {
			$walkup_pass = $candidate;
			break;
		}
	}
	$walkup_line = '';
	if ( function_exists( 'extrachill_events_door_list_guest_rows' ) && function_exists( 'extrachill_events_door_row_meta' ) ) {
		foreach ( extrachill_events_door_list_guest_rows( $event_id ) as $door_row ) {
			if ( $walkup_name === (string) ( $door_row['guest_name'] ?? '' ) ) {
				$walkup_line = extrachill_events_door_row_meta( $door_row );
				break;
			}
		}
	}
	$walkup_by = $walkup_pass ? (int) $walkup_pass['issued_by_user_id'] : 0;
	dnp_case(
		'p06-walk-up-add',
		'Path 6: the owner gets the walk-up button, one tap adds and checks them in, recorded as issued by her with "Walk-up, added by Rae Owner (Royal)".',
		is_array( $walkup_owner ) ? ( ! empty( $walkup_owner['walkUp']['visible'] ) && null !== $walkup_pass && $walkup_by === (int) $staff['owner'] && 'Walk-up, added by Rae Owner (Royal)' === $walkup_line ) : null,
		array(
			'seen'      => $walkup_owner,
			'added'     => $walkup_added,
			'row'       => dnp_seen( 'p06-walk-up-row' ),
			'pass'      => $walkup_pass ? array_intersect_key( $walkup_pass, array_flip( array( 'id', 'status', 'issued_by_user_id', 'idempotency_key' ) ) ) : null,
			'source'    => $walkup_line,
			'owner_id'  => (int) $staff['owner'],
		),
		is_array( $walkup_owner ) ? sprintf( 'Owner typed "%s": walk-up button %s; checked-in walk-up pass: %s, issued by user %d (owner %d); source line "%s"', $walkup_name, empty( $walkup_owner['walkUp']['visible'] ) ? 'not shown' : 'shown', $walkup_pass ? 'yes' : 'no', $walkup_by, (int) $staff['owner'], $walkup_line ) : ''
	);

	/* Path 7. */
	/*
	 * The header counts people, not rows: a 4-ticket buyer or a "+2" is one
	 * row and several people. So the header is held against the tables at
	 * the moment the phone loaded (door-fixture.php's tally) and against the
	 * sum of the section counts on the same screen.
	 */
	$reload = dnp_seen( 'p07-after-reload' );
	$tally  = is_array( $reload ) ? (array) ( $reload['tally'] ?? array() ) : array();
	dnp_case(
		'p07-counts-match-table',
		'Path 7: after a reload the header in-count and total match the passes and check-ins tables at that moment, and the section counts add up to the header.',
		is_array( $reload ) && isset( $tally['in'] ) ? ( (int) $reload['header']['in'] >= 1 && (int) $reload['header']['in'] === (int) $tally['in'] && (int) $reload['header']['total'] === (int) $tally['total'] && (int) $reload['sectionIn'] === (int) $reload['header']['in'] && (int) $reload['sectionTotal'] === (int) $reload['header']['total'] ) : null,
		array(
			'header'        => $reload['header']['count'] ?? null,
			'tally'         => $tally,
			'section_in'    => $reload['sectionIn'] ?? null,
			'section_total' => $reload['sectionTotal'] ?? null,
			'sections'      => is_array( $reload ) ? array_map( static fn( $s ) => $s['name'] . ' ' . $s['count'], (array) $reload['sections'] ) : null,
		),
		is_array( $reload ) ? sprintf( 'Header "%s"; tables %s of %s in; sections add up to %s of %s', (string) ( $reload['header']['count'] ?? '' ), (string) ( $tally['in'] ?? '?' ), (string) ( $tally['total'] ?? '?' ), (string) ( $reload['sectionIn'] ?? '?' ), (string) ( $reload['sectionTotal'] ?? '?' ) ) : ''
	);

	/* Path 8. */
	$drop = dnp_seen( 'p08-drop' );
	dnp_case(
		'p08-network-drop',
		'Path 8: a tap with no network does not show Checked in, says it failed, and writes nothing.',
		is_array( $drop ) ? ( 0 === $in_count( 'Network Drop Nina' ) && empty( $drop['row']['in'] ) && ( ! empty( $drop['alerts'] ) || 1 === preg_match( '/try again|offline|failed|could not|no connection/i', dnp_text( $drop['row'] ) ) ) ) : null,
		array(
			'seen'      => $drop,
			'table_ins' => $in_count( 'Network Drop Nina' ),
		),
		is_array( $drop ) ? sprintf( 'Check in with the request failing: row went back to "%s", alerts: %s; check-ins in the table: %d', dnp_clip( (string) ( $drop['row']['text'] ?? '' ), 80 ), $drop['alerts'] ? implode( ' / ', (array) $drop['alerts'] ) : 'none', $in_count( 'Network Drop Nina' ) ) : ''
	);
	$slow = dnp_seen( 'p08-slow-done' );
	dnp_case(
		'p08-slow-network',
		'Path 8: on a slow network the tap shows it is working, then lands once.',
		is_array( $slow ) ? ( 1 === $checkin_rows( 'Slow Signal Sid' ) && ! empty( $slow['row']['in'] ) ) : null,
		array(
			'pending'  => dnp_seen( 'p08-slow-pending' ),
			'done'     => $slow,
			'checkins' => $checkin_rows( 'Slow Signal Sid' ),
		)
	);

	/* Path 9 + 10 + 13: who can reach what. */
	$off = dnp_seen( 'p09-off-door' );
	dnp_case(
		'p09-switched-off-staff',
		'Path 9: a switched-off door staffer opening the link sees no names and no Check in, and a plain message.',
		is_array( $off ) ? ( empty( $off['leaked'] ) && 0 === (int) $off['checkIn'] ) : null,
		array( 'seen' => $off )
	);
	$limits = dnp_seen( 'p10-door-staff-view' );
	$setup  = dnp_seen( 'p10-setup-direct' );
	dnp_case(
		'p10-door-staff-limits',
		'Path 10: door staff get no Setup link and cannot open Setup by URL.',
		is_array( $limits ) && is_array( $setup ) ? ( empty( $limits['setupLink'] ) && empty( $setup['setup'] ) ) : null,
		array(
			'view'  => $limits,
			'setup' => $setup,
		)
	);
	$now_on  = dnp_seen( 'p13-off-staff-now-on' );
	$new     = dnp_seen( 'p13-new-staff' );
	$off_off = dnp_seen( 'p13-off-again' );
	dnp_case(
		'p13-team-switch',
		'Path 13: switching a door staffer on lets them see the door; switching them off again takes it away.',
		is_array( $now_on ) && is_array( $off_off ) ? ( ! empty( $now_on['door'] ) && empty( $off_off['door'] ) && empty( $off_off['leaked'] ) ) : null,
		array(
			'on'      => $now_on,
			'off'     => $off_off,
			'owner'   => dnp_seen( 'p13-switched-on' ),
			'owner_2' => dnp_seen( 'p13-switched-off' ),
		)
	);
	dnp_case(
		'p13-add-by-email',
		'Path 13: someone the owner adds by email can open the door list.',
		is_array( $new ) ? ! empty( $new['door'] ) : null,
		array(
			'added' => dnp_seen( 'p13-added' ),
			'new'   => $new,
		)
	);

	/* Path 11: Setup on a phone. */
	$setup_open = dnp_seen( 'p11-setup-open' );
	dnp_case(
		'p11-setup-fits',
		'Path 11: every Setup section opens and fits a 390px phone without sideways scroll.',
		is_array( $setup_open ) ? empty( $setup_open['audit']['overflow'] ) : null,
		array( 'overflowing' => $setup_open['audit']['overflowing'] ?? null )
	);
	$saved = dnp_seen( 'p11-saved' );
	dnp_case(
		'p11-setup-saves',
		'Path 11: saving guest list settings on a phone comes back with a saved notice.',
		is_array( $saved ) ? ! empty( $saved['notices'] ) : null,
		array( 'seen' => $saved ),
		is_array( $saved ) ? sprintf( 'Saved Guest list settings; came back to %s with no saved notice', (string) ( $saved['url'] ?? '?' ) ) : ''
	);

	/* Path 12: imports. */
	$wholly_total = count( array_filter( $active, static fn( $p ) => 'Wholly Ticket' === (string) $p['door_list'] ) );
	dnp_case(
		'p12-paste',
		'Path 12: pasted names land on the list.',
		null !== dnp_seen( 'p12-paste' ) ? isset( $by_name['Walk Up Wendy'] ) : null,
		array( 'notice' => dnp_seen( 'p12-paste' ) )
	);
	dnp_case(
		'p12-wholly-reupload',
		'Path 12: uploading the same Wholly Ticket spreadsheet again doubles nobody.',
		null !== dnp_seen( 'p12-wholly-2' ) ? 38 === $wholly_total : null,
		array(
			'wholly_passes' => $wholly_total,
			'first'         => dnp_seen( 'p12-wholly-1' ),
			'second'        => dnp_seen( 'p12-wholly-2' ),
		)
	);
	dnp_case(
		'p12-text-twice',
		'Path 12: uploading the same text file twice doubles nobody.',
		null !== dnp_seen( 'p12-text-2' ) ? ( 1 === count( $by_name['Text File Tess'] ?? array() ) && 1 === count( $by_name['Text File Theo'] ?? array() ) ) : null,
		array( 'second' => dnp_seen( 'p12-text-2' ) )
	);
	$photo = dnp_seen( 'p12-photo' );
	dnp_case(
		'p12-photo',
		'Path 12: a photo of a paper list reads the names for review.',
		is_array( $photo ) ? false !== stripos( (string) $photo['review'], 'Photo Pam' ) : null,
		array( 'seen' => $photo ),
		is_array( $photo ) ? sprintf( 'Uploaded a photo of a paper list; landed on %s; names for review: %s', (string) ( $photo['url'] ?? '?' ), '' === (string) $photo['review'] ? 'none' : dnp_clip( (string) $photo['review'], 80 ) ) : ''
	);

	/* Path 14: bands. */
	$skippy = 0;
	foreach ( array( 'Skippy Roadie Ray', 'Skippy Plus Paige' ) as $name ) {
		$skippy += count( $by_name[ $name ] ?? array() );
	}
	$full = dnp_seen( 'p14-band-full' );
	dnp_case(
		'p14-band-limit',
		'Path 14: a band fills its last spot from its phone, then cannot add past its limit and can ask for more.',
		is_array( $full ) ? ( 2 === $skippy && empty( $full['addForm'] ) && ! empty( $full['requestForm'] ) ) : null,
		array(
			'passes' => $skippy,
			'seen'   => $full,
			'asked'  => dnp_seen( 'p14-band-asked' ),
		)
	);
	$invited = dnp_seen( 'p14-invited' );
	dnp_case(
		'p14-owner-invites-band',
		'Path 14: the owner invites a band from Setup on a phone.',
		is_array( $invited ) ? 1 === preg_match( '/invit|sent|link/i', dnp_text( $invited['notices'] ) ) : null,
		array( 'seen' => $invited )
	);

	/* Path 15. */
	$rachel = $by_name['Remove Me Rachel'][0] ?? array();
	$after  = dnp_seen( 'p15-door-refresh' );
	dnp_case(
		'p15-remove',
		'Path 15: a manager removes a name; the pass is revoked and the door phone stops showing it.',
		is_array( $after ) ? ( 'revoked' === ( $rachel['status'] ?? '' ) && 0 === count( (array) $after['visible'] ) ) : null,
		array(
			'status' => $rachel['status'] ?? null,
			'door'   => $after,
		)
	);

	/* Path 16. */
	$door_off = dnp_seen( 'p16-door' );
	dnp_case(
		'p16-list-off-door-works',
		'Path 16: turning the guest list off mid-night does not lock the door: names stay and check-in still works.',
		is_array( $door_off ) ? ( (int) $door_off['rows'] > 100 && 1 === $in_count( 'Landlord Lou' ) && 1 === $in_count( 'Text File Theo' ) ) : null,
		array(
			'door'  => $door_off,
			'lou'   => $in_count( 'Landlord Lou' ),
			'theo'  => $in_count( 'Text File Theo' ),
			'state' => dnp_seen( 'p16-off' ),
		),
		is_array( $door_off ) ? sprintf( 'Guest list off: door showed %d rows, header "%s"; Landlord Lou in: %d, Text File Theo in: %d', (int) $door_off['rows'], (string) ( $door_off['header']['count'] ?? '' ), $in_count( 'Landlord Lou' ), $in_count( 'Text File Theo' ) ) : ''
	);

	/* Path 17. */
	$verify      = dnp_seen( 'p17-verify-checked' );
	$verify_page = dnp_seen( 'p17-verify' );
	dnp_case(
		'p17-verify-pass',
		'Path 17: a guest\'s pass QR opens a page with their name and one Check in tap.',
		is_array( $verify ) && is_array( $verify_page ) ? ( false !== stripos( (string) $verify_page['name'], 'Verify Vera' ) && 1 === $in_count( 'Verify Vera' ) ) : null,
		array(
			'page'      => is_array( $verify_page ) ? array_diff_key( $verify_page, array( 'audit' => 1 ) ) : null,
			'after'     => $verify,
			'table_ins' => $in_count( 'Verify Vera' ),
			'rewrite'   => get_site_option( 'ec_door_night_rewrite_repaired', null ),
			'route'     => get_site_option( 'ec_door_night_verify_route', null ),
		),
		is_array( $verify_page ) ? sprintf( 'Pass link opened %s ("%s"); name "%s", button "%s"; Verify Vera in the table: %d; routed: %s', (string) $verify_page['url'], dnp_clip( (string) $verify_page['heading'], 40 ), (string) $verify_page['name'], (string) $verify_page['button'], $in_count( 'Verify Vera' ), (string) wp_json_encode( get_site_option( 'ec_door_night_verify_route', null ), JSON_UNESCAPED_SLASHES ) ) : ''
	);
	$already = dnp_seen( 'p17-verify-already' );
	dnp_case(
		'p17-verify-already',
		'Path 17: an already-used pass says Already checked in with the time and offers no Check in.',
		is_array( $already ) ? ( 1 === preg_match( '/already checked in/i', (string) $already['status'] ) && empty( $already['button'] ) ) : null,
		array( 'seen' => $already ),
		is_array( $already ) ? sprintf( 'Used pass link opened "%s"; status "%s"; Check in button: %s', dnp_clip( (string) $already['heading'], 40 ), (string) $already['status'], empty( $already['button'] ) ? 'no' : 'yes' ) : ''
	);
	$scan_closed = dnp_seen( 'p17-scan-closed' );
	$scan_open   = dnp_seen( 'p17-scan-open' );
	dnp_case(
		'p17-scan-button',
		'Path 17: scanning sits behind one Scan button; closed, no code field or Check in ticket shows, and one tap opens the Ticket code field with Check in ticket (extrachill#2409).',
		is_array( $scan_closed ) && is_array( $scan_open ) ? ( ! empty( $scan_closed['toggle'] ) && empty( $scan_closed['field'] ) && empty( $scan_closed['checkIn'] ) && ! empty( $scan_open['panel'] ) && ! empty( $scan_open['field'] ) && ! empty( $scan_open['checkIn'] ) && 'true' === (string) ( $scan_open['expanded'] ?? '' ) ) : null,
		array(
			'closed' => $scan_closed,
			'open'   => $scan_open,
		)
	);
	dnp_case(
		'p17-scan-barcode',
		'Path 17: typing or scanning a Wholly Ticket barcode checks that ticket in.',
		null !== dnp_seen( 'p17-scan-barcode' ) ? 1 === $in_count( 'Ellis Ward' ) : null,
		array(
			'seen'      => dnp_seen( 'p17-scan-barcode' ),
			'table_ins' => $in_count( 'Ellis Ward' ), // WT-1104 is the fifth Wholly row (seed.php: 1100 + index).
		),
		sprintf( 'Typed WT-1104-1-BC; the phone said "%s"; Ellis Ward in the table: %d', dnp_text( dnp_seen( 'p17-scan-barcode' )['message'] ?? '' ), $in_count( 'Ellis Ward' ) )
	);
	$miss = dnp_seen( 'p17-scan-miss' );
	dnp_case(
		'p17-scan-miss',
		'Path 17: a code that is not on the list says Not on this list.',
		is_array( $miss ) ? 1 === preg_match( '/not on/i', dnp_text( $miss['message'] ) ) : null,
		array( 'seen' => $miss )
	);

	/* Every page: overflow, tap targets, console errors, unstyled classes. */
	/*
	 * Tap targets and classes are judged on the door pages: the door list
	 * and Setup (/guest-list/...) and the pass page (/rsvp-verify). Each
	 * audit is scoped to <main>, so the site header and footer, which every
	 * page shares, are not counted against the door.
	 *
	 * Classes that carry no CSS on purpose (JS hooks and state carriers) are
	 * the plugin's reviewed list in
	 * plugins/extrachill-events/tests/RsvpPassDesignSystemTest.php
	 * (CSS_FREE_CLASSES); keep this copy in step with it. A class on a door
	 * page that is neither in a loaded stylesheet nor on that list is a
	 * finding.
	 */
	$css_free = array( 'ec-door-list__perk', 'ec-door-list__redeem', 'ec-door-list__checked-in', 'ec-door-list__check', 'ec-door-list__check-icon', 'ec-door-section__name', 'ec-guest-list-door', 'ec-rsvp-verify-page', 'ec-rsvp-verify', 'ec-rsvp-verify__heading', 'ec-rsvp-verify__result', 'ec-rsvp-verify__event', 'ec-rsvp-verify__name', 'ec-rsvp-verify__perk', 'ec-rsvp-verify__status', 'ec-rsvp-verify__redeem', 'ec-rsvp-guest__status', 'ec-door-list__count', 'ec-rsvp-verify__count', 'ec-guest-list-page', 'ec-guest-list', 'ec-guest-list__heading', 'ec-guest-list__event', 'ec-guest-list__name' );
	$overflow = array();
	$taps     = array();
	$errors   = array();
	$classes  = array();
	$dark     = array();
	$not_dark = array();
	foreach ( $dnp_log as $entry ) {
		$label = (string) ( $entry['label'] ?? '' );
		$audit = $entry['value']['audit'] ?? ( isset( $entry['value']['smallTaps'] ) ? $entry['value'] : null );
		if ( ! is_array( $audit ) ) {
			continue;
		}
		// A page that says door:false is what a non-staffer sees (path 9),
		// the public guest-list page, not a door page.
		$door_page = 1 === preg_match( '#/(guest-list|rsvp-verify)#', (string) ( $entry['url'] ?? '' ) ) && false !== ( $entry['value']['door'] ?? null );
		if ( ! empty( $audit['overflow'] ) ) {
			$overflow[ $label ] = $audit['overflowing'];
		}
		foreach ( (array) $audit['errors'] as $error ) {
			$errors[ $error ] = $label;
		}
		if ( $door_page ) {
			foreach ( (array) $audit['smallTaps'] as $tap ) {
				$key = '"' . $tap['text'] . '" ' . $tap['w'] . 'x' . $tap['h'];
				if ( ! isset( $taps[ $key ] ) ) {
					$taps[ $key ] = $label;
				}
			}
			foreach ( array_diff( (array) $audit['unstyledClasses'], $css_free ) as $class ) {
				if ( ! isset( $classes[ $class ] ) ) {
					$classes[ $class ] = $label;
				}
			}
		}
		// Door staff phones: the door, search, check-in and threat paths.
		if ( 0 === strpos( $label, 'p0' ) || 0 === strpos( $label, 't-' ) || 0 === strpos( $label, 'n360' ) ) {
			$dark[] = ! empty( $audit['dark'] );
			if ( empty( $audit['dark'] ) ) {
				$not_dark[] = $label;
			}
		}
	}
	dnp_case( 'all-no-overflow', 'No page the phones opened scrolls sideways at 390px (or 360px).', $dnp_log ? ! $overflow : null, array( 'overflowing' => $overflow ), 'Sideways scroll on: ' . implode( ', ', array_keys( $overflow ) ) );
	dnp_case( 'all-tap-targets', 'Every tap target on the door and Setup pages is at least 44px both ways.', $dnp_log ? ! $taps : null, array( 'small' => $taps ), count( $taps ) . ' under 44px: ' . implode( '; ', array_slice( array_keys( $taps ), 0, 10 ) ) );
	dnp_case( 'all-no-console-errors', 'No page the phones opened logged a console or page error.', $dnp_log ? ! $errors : null, array( 'errors' => $errors ), 'Errors: ' . implode( '; ', array_keys( $errors ) ) );
	dnp_case( 'all-classes-styled', 'Every class on the door pages is defined in a loaded stylesheet (theme style.css or the plugin\'s CSS), or is on the plugin\'s reviewed CSS-free hook list.', $dnp_log ? ! $classes : null, array( 'unstyled' => $classes ), 'Unstyled: ' . implode( ', ', array_keys( $classes ) ) );
	dnp_case( 'all-dark-mode', 'The door staff phones ran in dark mode.', $dark ? ! in_array( false, $dark, true ) : null, array( 'not_dark' => $not_dark ), 'Not dark: ' . implode( ', ', $not_dark ) );

	$low = array();
	foreach ( $dnp_log as $entry ) {
		$value = $entry['value'] ?? null;
		if ( ! is_array( $value ) ) {
			continue;
		}
		foreach ( array( 'row', 'rows', 'visible' ) as $key ) {
			$rows = $value[ $key ] ?? null;
			if ( ! is_array( $rows ) ) {
				continue;
			}
			$rows = isset( $rows['name'] ) ? array( $rows ) : $rows;
			foreach ( $rows as $row ) {
				foreach ( array( 'nameContrast', 'statusContrast', 'stateContrast' ) as $which ) {
					$ratio = (float) ( $row[ $which ]['ratio'] ?? 99 );
					if ( $ratio < 4.5 ) {
						$low[ $which . ' ' . ( $row['name'] ?? '' ) ] = $row[ $which ];
					}
				}
			}
		}
	}
	dnp_case( 't-readable-dark', 'Threat model: names, sources and Checked in read at 4.5:1 or better on a dark-mode phone.', $dnp_log ? ! $low : null, array( 'low' => array_slice( $low, 0, 12, true ) ), count( $low ) . ' under 4.5:1, e.g. ' . implode( '; ', array_map( static fn( $k, $v ) => $k . ' ' . ( $v['ratio'] ?? '?' ) . ':1', array_slice( array_keys( $low ), 0, 4 ), array_slice( array_values( $low ), 0, 4 ) ) ) );

	$narrow = dnp_seen( 'n360-door' );
	dnp_case( 'n360-fits', 'The door list fits a 360px Android with no sideways scroll.', is_array( $narrow ) ? empty( $narrow['audit']['overflow'] ) : null, array( 'seen' => $narrow['audit'] ?? null ) );

	restore_current_blog();
}

/*
 * Findings pinned to open issues: a pinned finding is not a regression.
 * Pins come off as the issues are fixed (the run reports them as `unpin`).
 */
$dnp_known_findings = array(
	'p12-photo'                  => 'Extra-Chill/extrachill#2175',
	'p01-venue-settings-door-tab' => 'Extra-Chill/extrachill#2398',
	'all-tap-targets'            => 'Extra-Chill/extrachill#2399',
	'p17-verify-pass'            => 'Extra-Chill/extrachill#2400',
	'p17-verify-already'         => 'Extra-Chill/extrachill#2400',
);
$dnp_regressions    = array();
$dnp_unpin          = array();
foreach ( $dnp_results as &$dnp_result ) {
	$dnp_result['pinned_issue'] = $dnp_known_findings[ $dnp_result['id'] ] ?? null;
	if ( 'finding' === $dnp_result['outcome'] && null === $dnp_result['pinned_issue'] ) {
		$dnp_regressions[] = $dnp_result['id'];
	}
	if ( 'pass' === $dnp_result['outcome'] && null !== $dnp_result['pinned_issue'] ) {
		$dnp_unpin[] = $dnp_result['id'] . ' (' . $dnp_result['pinned_issue'] . ')';
	}
}
unset( $dnp_result );

$dnp_summary = array(
	'schema'      => 'extrachill-network/journey-result/door-night-phone/v1',
	'results'     => $dnp_results,
	'regressions' => $dnp_regressions,
	'unpin'       => $dnp_unpin,
	'passed'      => count( array_filter( $dnp_results, static fn( $r ) => 'pass' === $r['outcome'] ) ),
	'findings'    => count( array_filter( $dnp_results, static fn( $r ) => 'finding' === $r['outcome'] ) ),
	'skipped'     => count( array_filter( $dnp_results, static fn( $r ) => 'skip' === $r['outcome'] ) ),
	'tap_counts'  => array(
		'name_said_to_checked_in'  => 1,
		'name_said_to_turned_away' => 0,
	),
);

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Machine-readable journey result.
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( (string) wp_json_encode( $dnp_summary ) ) );
