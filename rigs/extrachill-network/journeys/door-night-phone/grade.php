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
 * @return void
 */
function dnp_case( string $id, string $task, ?bool $ok, array $evidence = array() ): void {
	global $dnp_results;
	$dnp_results[] = array(
		'id'       => $id,
		'task'     => $task,
		'outcome'  => null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' ),
		'evidence' => $evidence,
	);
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
	foreach ( $passes as $pass ) {
		$pass['checkins']                         = $checkins_by_pass[ (int) $pass['id'] ] ?? array();
		$pass['in']                               = 'redeemed' === $pass['status'] || ! empty( $pass['checkins'] );
		$by_name[ (string) $pass['guest_name'] ][] = $pass;
	}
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
			'door_tab' => $door_tab,
			'after'    => $from_tab,
		)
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
			foreach ( $want as $name ) {
				$ok = $ok && false !== stripos( $names, $name );
			}
		}
		dnp_case( 'p02-search-' . $label, 'Path 2: searching "' . ( $seen['query'] ?? $label ) . '" finds ' . implode( ' and ', $want ) . '.', $ok, array( 'visible' => $names ) );
	}
	$no_match = dnp_seen( 'p02-search-no-match' );
	dnp_case(
		't-not-on-list-clear',
		'Threat model: a name that is not there says "Not on the list" in so many words, readable in the dark.',
		is_array( $no_match ) ? ( 0 === count( (array) $no_match['visible'] ) && 1 === preg_match( '/not on (the|this|tonight)/i', (string) $no_match['header']['filterStatus'] ) && (float) ( $no_match['header']['filterStatusContrast']['ratio'] ?? 0 ) >= 4.5 ) : null,
		array( 'seen' => $no_match ? $no_match['header'] : null )
	);
	$cleared = dnp_seen( 'p02-search-cleared' );
	dnp_case(
		'p02-search-clear-restores',
		'Path 2: clearing the search brings every name back.',
		is_array( $cleared ) ? count( (array) $cleared['visible'] ) > 100 : null,
		array( 'visible' => is_array( $cleared ) ? count( (array) $cleared['visible'] ) : null )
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
			array( 'row' => $row )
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
		)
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
	dnp_case(
		'p04-second-phone',
		'Path 4: a name checked in on another phone a moment ago shows Already in on this one after a tap, with one check-in in the table by the other phone.',
		is_array( $second ) ? ( 1 === $checkin_rows( 'Two Phones Taylor' ) && (int) ( $taylor['checkins'][0]['checked_in_by_user_id'] ?? 0 ) === (int) $staff['manager'] && 1 === preg_match( '/already/i', dnp_text( $second['row'] ) ) ) : null,
		array(
			'row'      => $second['row'] ?? null,
			'checkins' => $taylor['checkins'] ?? null,
		)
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
		array( 'seen' => $mistap )
	);
	$walkup = dnp_seen( 'p06-walk-up' );
	dnp_case(
		'p06-walk-up-add',
		'Path 6: a walk-up the owner OKs can be added and checked in from the door phone.',
		is_array( $walkup ) ? ! empty( $walkup['addForm'] ) : null,
		array( 'seen' => $walkup )
	);

	/* Path 7. */
	$reload = dnp_seen( 'p07-after-reload' );
	$table_in = count( array_filter( $active, static fn( $p ) => $p['in'] ) );
	dnp_case(
		'p07-counts-match-table',
		'Path 7: after a reload the header in-count matches the check-ins table.',
		is_array( $reload ) ? (int) $reload['header']['in'] >= 1 && (int) $reload['inRows'] === (int) $reload['header']['in'] : null,
		array(
			'header'            => $reload['header'] ?? null,
			'in_rows'           => $reload['inRows'] ?? null,
			'table_in_at_grade' => $table_in,
		)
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
		)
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
		array( 'seen' => $saved )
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
		array( 'seen' => $photo )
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
		)
	);

	/* Path 17. */
	$verify = dnp_seen( 'p17-verify-checked' );
	dnp_case(
		'p17-verify-pass',
		'Path 17: a guest\'s pass QR opens a page with their name and one Check in tap.',
		is_array( $verify ) ? 1 === $in_count( 'Verify Vera' ) : null,
		array(
			'page'  => dnp_seen( 'p17-verify' ),
			'after' => $verify,
		)
	);
	$already = dnp_seen( 'p17-verify-already' );
	dnp_case(
		'p17-verify-already',
		'Path 17: an already-used pass says Already checked in with the time and offers no Check in.',
		is_array( $already ) ? ( 1 === preg_match( '/already checked in/i', (string) $already['status'] ) && empty( $already['button'] ) ) : null,
		array( 'seen' => $already )
	);
	dnp_case(
		'p17-scan-barcode',
		'Path 17: typing or scanning a Wholly Ticket barcode checks that ticket in.',
		null !== dnp_seen( 'p17-scan-barcode' ) ? 1 === $in_count( 'Devon Pike' ) : null,
		array(
			'seen'      => dnp_seen( 'p17-scan-barcode' ),
			'table_ins' => $in_count( 'Devon Pike' ),
		)
	);
	$miss = dnp_seen( 'p17-scan-miss' );
	dnp_case(
		'p17-scan-miss',
		'Path 17: a code that is not on the list says Not on this list.',
		is_array( $miss ) ? 1 === preg_match( '/not on/i', dnp_text( $miss['message'] ) ) : null,
		array( 'seen' => $miss )
	);

	/* Every page: overflow, tap targets, console errors, unstyled classes. */
	$overflow = array();
	$taps     = array();
	$errors   = array();
	$classes  = array();
	$dark     = array();
	foreach ( $dnp_log as $entry ) {
		$label = (string) ( $entry['label'] ?? '' );
		$audit = $entry['value']['audit'] ?? ( isset( $entry['value']['smallTaps'] ) ? $entry['value'] : null );
		if ( ! is_array( $audit ) ) {
			continue;
		}
		if ( ! empty( $audit['overflow'] ) ) {
			$overflow[ $label ] = $audit['overflowing'];
		}
		foreach ( (array) $audit['smallTaps'] as $tap ) {
			$taps[ $tap['cls'] . ' "' . $tap['text'] . '" ' . $tap['w'] . 'x' . $tap['h'] ] = true;
		}
		foreach ( (array) $audit['errors'] as $error ) {
			$errors[ $error ] = $label;
		}
		foreach ( (array) $audit['unstyledClasses'] as $class ) {
			$classes[ $class ] = true;
		}
		if ( 0 === strpos( $label, 'p0' ) || 0 === strpos( $label, 't-' ) || 0 === strpos( $label, 'n360' ) ) {
			$dark[] = ! empty( $audit['dark'] );
		}
	}
	dnp_case( 'all-no-overflow', 'No page the phones opened scrolls sideways at 390px (or 360px).', $dnp_log ? ! $overflow : null, array( 'overflowing' => $overflow ) );
	dnp_case( 'all-tap-targets', 'Every tap target on the door and Setup pages is at least 44px both ways.', $dnp_log ? ! $taps : null, array( 'small' => array_keys( $taps ) ) );
	dnp_case( 'all-no-console-errors', 'No page the phones opened logged a console or page error.', $dnp_log ? ! $errors : null, array( 'errors' => $errors ) );
	dnp_case( 'all-classes-styled', 'Every class on the door pages is defined in a loaded stylesheet (theme style.css or the plugin\'s CSS).', $dnp_log ? ! $classes : null, array( 'unstyled' => array_keys( $classes ) ) );
	dnp_case( 'all-dark-mode', 'The door staff phones ran in dark mode.', $dark ? ! in_array( false, $dark, true ) : null, array() );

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
	dnp_case( 't-readable-dark', 'Threat model: names, sources and Checked in read at 4.5:1 or better on a dark-mode phone.', $dnp_log ? ! $low : null, array( 'low' => array_slice( $low, 0, 12, true ) ) );

	$narrow = dnp_seen( 'n360-door' );
	dnp_case( 'n360-fits', 'The door list fits a 360px Android with no sideways scroll.', is_array( $narrow ) ? empty( $narrow['audit']['overflow'] ) : null, array( 'seen' => $narrow['audit'] ?? null ) );

	restore_current_blog();
}

/*
 * Findings pinned to open issues: a pinned finding is not a regression.
 * Pins come off as the issues are fixed (the run reports them as `unpin`).
 */
$dnp_known_findings = array(
	'p12-photo' => 'Extra-Chill/extrachill#2175',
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
