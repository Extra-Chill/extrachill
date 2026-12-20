<?php
/**
 * Seed the door-night-phone journey (extrachill#2362).
 *
 * A Royal-American-like venue on the events site with an owner, a manager,
 * two door staff (one switched off) and one more person the owner adds by
 * email during the run. Tonight's show has the guest list on in host_list
 * mode and about 150 people on its door list:
 *
 * - names the owner typed in, including "Name +2" entries;
 * - a Wholly Ticket buyer spreadsheet with multi-ticket buyers (one buyer
 *   holds 4 tickets);
 * - a band party ("Door Test Band", 4 members x 2 spots) whose 8 guests
 *   are all already in, and a second band with one spot left;
 * - names on the venue's standing owner's list;
 * - same and near-same names ("Sam Rivera" typed in and bought on Wholly
 *   Ticket, "Sam Riviera"), O'Brien, José, and one very long name.
 *
 * A few people are checked in before the doors open on the phones, so the
 * Already in path has real data. Every write goes through the plugin's
 * abilities, as the person who would make it, never through SQL.
 *
 * Browser steps are written before this runs, so users have fixed IDs and
 * the links that carry tokens (band invite, pass verify) are stored in
 * `ec_door_night_links`, which door-fixture.php's `?ec_door_go=` reads.
 *
 * @package ExtraChillNetwork
 */

const DOOR_NIGHT_OWNER_ID   = 2361;
const DOOR_NIGHT_MANAGER_ID = 2362;
const DOOR_NIGHT_STAFF_ID   = 2363;
const DOOR_NIGHT_OFF_ID     = 2364;
const DOOR_NIGHT_NEW_ID     = 2365;

/**
 * Resolve a rig site by domain, never by blog ID.
 *
 * @param string $domain Topology domain.
 * @return int
 */
function door_night_site_id( string $domain ): int {
	$sites = get_sites(
		array(
			'domain' => $domain,
			'number' => 1,
		)
	);
	if ( empty( $sites ) ) {
		throw new RuntimeException( esc_html( 'Journey seed could not resolve site by domain: ' . $domain ) );
	}
	return (int) $sites[0]->blog_id;
}

/**
 * Load the events site's plugins in this primary-site request (see
 * gardner-event-rsvp/seed.php for why).
 *
 * @return void
 */
function door_night_bootstrap(): void {
	require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
	if ( ! post_type_exists( 'data_machine_events' ) && class_exists( '\\DataMachineEvents\\Core\\Event_Post_Type' ) ) {
		\DataMachineEvents\Core\Event_Post_Type::register();
	}
	foreach ( array( 'Venue_Taxonomy', 'Promoter_Taxonomy', 'Event_Type_Taxonomy' ) as $taxonomy_class ) {
		$fqcn = "\\DataMachineEvents\\Core\\{$taxonomy_class}";
		if ( class_exists( $fqcn ) ) {
			$fqcn::register();
		}
	}
	require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
	if ( function_exists( 'extrachill_events_register_taxonomies' ) ) {
		extrachill_events_register_taxonomies();
	}
	if ( class_exists( '\\ExtraChillEvents\\Providers\\AbilitiesProvider' ) ) {
		\ExtraChillEvents\Providers\AbilitiesProvider::initialize();
	}
	if ( defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-bulk-add.php';
	}
}

/**
 * Force-create (or reuse) a user at a fixed ID.
 *
 * @param int    $user_id ID.
 * @param string $login   Login.
 * @param string $name    Display name.
 * @return WP_User
 */
function door_night_force_user( int $user_id, string $login, string $name ): WP_User {
	global $wpdb;
	if ( ! get_user_by( 'id', $user_id ) ) {
		$inserted = $wpdb->insert(
			$wpdb->users,
			array(
				'ID'              => $user_id,
				'user_login'      => $login,
				'user_pass'       => wp_hash_password( wp_generate_password( 32, true, true ) ),
				'user_nicename'   => $login,
				'user_email'      => $login . '@example.invalid',
				'user_registered' => current_time( 'mysql', true ),
				'display_name'    => $name,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false === $inserted ) {
			throw new RuntimeException( esc_html( 'Unable to force-create fixture user ' . $login ) );
		}
		clean_user_cache( $user_id );
	}
	return new WP_User( $user_id );
}

/**
 * Run an ability as a given user and record the outcome.
 *
 * @param string $name    Ability.
 * @param array  $input   Input.
 * @param int    $user_id Acting user.
 * @return mixed
 */
function door_night_run( string $name, array $input, int $user_id ) {
	global $door_night_evidence;
	$previous = get_current_user_id();
	wp_set_current_user( $user_id );
	$ability = wp_get_ability( $name );
	$result  = $ability ? $ability->execute( $input ) : new WP_Error( 'ability_missing', $name );
	wp_set_current_user( $previous );
	$door_night_evidence['abilities'][] = array(
		'ability' => $name,
		'as'      => $user_id,
		'ok'      => ! is_wp_error( $result ),
		'error'   => is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : null,
	);
	return $result;
}

/**
 * Create an event on the events site.
 *
 * @param string $slug  Slug.
 * @param string $title Title.
 * @param string $date  Y-m-d.
 * @param int    $venue Venue term.
 * @return int
 */
function door_night_event( string $slug, string $title, string $date, int $venue ): int {
	$existing = get_page_by_path( $slug, OBJECT, 'data_machine_events' );
	if ( $existing instanceof WP_Post ) {
		return (int) $existing->ID;
	}
	$attrs    = wp_json_encode(
		array(
			'startDate' => $date,
			'endDate'   => $date,
			'startTime' => '20:00',
			'endTime'   => '23:59',
			'venue'     => 'Royal Door Test Hall',
		)
	);
	$event_id = wp_insert_post(
		array(
			'post_type'    => 'data_machine_events',
			'post_status'  => 'publish',
			'post_author'  => 1,
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><!-- wp:paragraph -->\n<p>Door night test show.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:data-machine-events/event-details -->",
		),
		true
	);
	if ( is_wp_error( $event_id ) ) {
		throw new RuntimeException( esc_html( 'Could not seed event ' . $slug . ': ' . $event_id->get_error_message() ) );
	}
	if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
		data_machine_events_sync_datetime_meta( (int) $event_id, get_post( (int) $event_id ), false );
	}
	wp_set_object_terms( (int) $event_id, array( $venue ), 'venue', false );
	return (int) $event_id;
}

/**
 * Current membership version for one venue member.
 *
 * @param int $venue   Venue term.
 * @param int $user_id Member.
 * @return int
 */
function door_night_member_version( int $venue, int $user_id ): int {
	$rows = door_night_run(
		'extrachill/list-venue-memberships',
		array(
			'venue_term_id' => $venue,
			'limit'         => 100,
		),
		DOOR_NIGHT_OWNER_ID
	);
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		if ( (int) ( $row['user_id'] ?? 0 ) === $user_id ) {
			return (int) ( $row['version'] ?? 1 );
		}
	}
	return 1;
}

$door_night_evidence = array(
	'schema'    => 'extrachill-network/journey-fixture/door-night-phone/v1',
	'abilities' => array(),
);

$events_blog_id = door_night_site_id( 'events.extrachill.com' );

/*
 * People. The owner and manager hold the team role every venue-owner
 * fixture in this rig needs (venue membership management sits behind the
 * `team` rollout rung); door staff are plain subscribers, as real door
 * staff would be.
 */
if ( function_exists( 'ec_users_register_team_role' ) ) {
	ec_users_register_team_role();
}
$people = array(
	DOOR_NIGHT_OWNER_ID   => array( 'door_night_owner', 'Rae Owner (Royal)', 'team' ),
	DOOR_NIGHT_MANAGER_ID => array( 'door_night_manager', 'Max Manager (Royal)', 'team' ),
	DOOR_NIGHT_STAFF_ID   => array( 'door_night_staff', 'Dee Door (Royal)', 'subscriber' ),
	DOOR_NIGHT_OFF_ID     => array( 'door_night_off', 'Otto Off (Royal)', 'subscriber' ),
	DOOR_NIGHT_NEW_ID     => array( 'door_night_new', 'Nia New (Royal)', 'subscriber' ),
);
foreach ( $people as $user_id => $person ) {
	$user = door_night_force_user( $user_id, $person[0], $person[2] === 'team' ? $person[1] : $person[1] );
	$role = 'team' === $person[2] && get_role( 'extra_chill_team' ) ? 'extra_chill_team' : 'subscriber';
	if ( ! is_user_member_of_blog( $user_id, $events_blog_id ) ) {
		add_user_to_blog( $events_blog_id, $user_id, $role );
	}
	switch_to_blog( $events_blog_id );
	$user = new WP_User( $user_id );
	$user->set_role( $role );
	if ( 'team' === $person[2] ) {
		$user->add_cap( 'access_events_admin' );
	}
	restore_current_blog();
}

wp_set_current_user( 1 );
switch_to_blog( $events_blog_id );
/*
 * Run the Events site on the venue's clock, as production does. Event timing
 * (upcoming / ongoing / past) uses the site timezone while "tonight" uses the
 * venue's, so a UTC rig seeds tonight's show on the wrong day from 00:00 to
 * 05:00 UTC, or closes it as already happened.
 */
update_option( 'timezone_string', 'America/New_York' );
door_night_bootstrap();

if ( ! class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) || ! \ExtraChillEvents\Core\RsvpPassesTable::table_exists() ) {
	throw new RuntimeException( 'The RSVP pass table does not exist on the events site; the rig activation step failed.' );
}

/* The venue. */
$venue = wp_insert_term( 'Royal Door Test Hall', 'venue', array( 'slug' => 'royal-door-test-hall' ) );
if ( is_wp_error( $venue ) ) {
	$venue_term = get_term_by( 'slug', 'royal-door-test-hall', 'venue' );
	if ( ! $venue_term ) {
		throw new RuntimeException( esc_html( 'Could not create the venue: ' . $venue->get_error_message() ) );
	}
	$venue_id = (int) $venue_term->term_id;
} else {
	$venue_id = (int) $venue['term_id'];
}
update_term_meta( $venue_id, '_venue_address', '970 Morrison Drive' );
update_term_meta( $venue_id, '_venue_city', 'Charleston' );
update_term_meta( $venue_id, '_venue_state', 'SC' );
update_term_meta( $venue_id, '_venue_country', 'US' );
update_term_meta( $venue_id, '_venue_timezone', 'America/New_York' );

/* Memberships: owner and manager own the venue; two door staff. */
$memberships = array(
	DOOR_NIGHT_OWNER_ID   => true,
	DOOR_NIGHT_MANAGER_ID => true,
	DOOR_NIGHT_STAFF_ID   => false,
	DOOR_NIGHT_OFF_ID     => false,
);
foreach ( $memberships as $user_id => $is_owner ) {
	$created = door_night_run(
		'extrachill/create-venue-membership',
		array(
			'venue_term_id' => $venue_id,
			'user_id'       => $user_id,
			'is_owner'      => $is_owner,
		),
		1
	);
	if ( is_wp_error( $created ) && 'exists' !== substr( $created->get_error_code(), -6 ) && class_exists( '\\ExtraChillEvents\\Core\\VenueMembershipRepository' ) ) {
		( new \ExtraChillEvents\Core\VenueMembershipRepository() )->create(
			array(
				'venue_term_id'      => $venue_id,
				'user_id'            => $user_id,
				'is_owner'           => $is_owner,
				'status'             => 'active',
				'created_by_user_id' => 1,
			)
		);
	}
}
// The second door staffer is switched off with the Team switch's own ability.
door_night_run(
	'extrachill/set-venue-membership-access',
	array(
		'venue_term_id'    => $venue_id,
		'user_id'          => DOOR_NIGHT_OFF_ID,
		'enabled'          => false,
		'expected_version' => door_night_member_version( $venue_id, DOOR_NIGHT_OFF_ID ),
	),
	DOOR_NIGHT_OWNER_ID
);

/* Tonight's show and tomorrow's, so the Door tab has a choice to make. */
$today    = wp_date( 'Y-m-d' );
$tomorrow = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
$event_id = door_night_event( 'door-night-little-stranger-damn-skippy', 'Little Stranger + Damn Skippy (Door Test)', $today, $venue_id );
$next_id  = door_night_event( 'door-night-susto', 'SUSTO (Door Test)', $tomorrow, $venue_id );

/* Guest list on, host_list mode, with band allotments. */
door_night_run(
	'extrachill/set-event-perk',
	array(
		'event'              => (string) $event_id,
		'enabled'            => true,
		'mode'               => 'host_list',
		'capacity'           => 400,
		'allotments_enabled' => true,
	),
	DOOR_NIGHT_OWNER_ID
);

/*
 * Names the owner typed in. Same-name and near-name pairs, accents,
 * apostrophes and a very long name sit among ordinary names.
 */
$typed = array(
	'Sam Rivera',
	'Sam Riviera',
	"Liam O'Brien",
	'José Álvarez',
	'Renée Dubois',
	'Maximilian Alexander Featherstonehaugh-Montgomery the Third of Charleston',
	'Jake Turner +2',
	'Priya Patel +1',
	'Already In Avery',
	'Mistap Morgan',
	'Mistap Morgana',
	'Network Drop Nina',
	'Slow Signal Sid',
	'Double Tap Dana',
	'Two Phones Taylor',
	'Remove Me Rachel',
	'Verify Vera',
	'Scan Code Scott',
);
$first = array( 'Alex', 'Bailey', 'Cam', 'Drew', 'Eli', 'Frankie', 'Gray', 'Harper', 'Indy', 'Jules', 'Kai', 'Lane', 'Micah', 'Noor', 'Ola', 'Parker', 'Quinn', 'Reese', 'Sky', 'Tatum' );
$last  = array( 'Abbott', 'Brooks', 'Chen', 'Diaz', 'Evans', 'Foster', 'Garcia', 'Huang', 'Ibarra', 'Jensen', 'Khan', 'Lopez', 'Moore', 'Nguyen', 'Ortiz', 'Price', 'Reyes', 'Silva', 'Tran', 'Ueda' );
for ( $i = 0; count( $typed ) < 92; $i++ ) {
	$typed[] = $first[ $i % 20 ] . ' ' . $last[ ( $i + 3 * intdiv( $i, 20 ) + 5 ) % 20 ];
}
$typed_result = door_night_run(
	'extrachill/add-guest-list-names',
	array(
		'event_id' => $event_id,
		'names'    => implode( "\n", array_unique( $typed ) ),
	),
	DOOR_NIGHT_OWNER_ID
);

/*
 * The Wholly Ticket spreadsheet: one 4-ticket buyer, multi-ticket buyers,
 * and a second "Sam Rivera" who bought a ticket. The same CSV is stored for
 * the Setup re-upload check (path 12: nothing doubles).
 */
$wholly_rows = array(
	array( 'WT-1001', 'Morgan Ellis', 4 ),
	array( 'WT-1002', 'Sam Rivera', 1 ),
	array( 'WT-1003', 'Casey Quinn', 1 ),
	array( 'WT-1004', 'Dakota Shaw', 2 ),
	array( 'WT-1005', 'Emerson Lowe', 2 ),
	array( 'WT-1006', 'Finley Hart', 2 ),
	array( 'WT-1007', 'Greer Molina', 1 ),
	array( 'WT-1008', 'Hollis Grant', 3 ),
);
$wholly_names = array( 'Ari Vance', 'Bo Sterling', 'Cruz Benton', 'Devon Pike', 'Ellis Ward', 'Fern Castillo', 'Gale Romero', 'Hayden Cole', 'Ira Fuentes', 'Jo Whitaker', 'Kit Navarro', 'Lux Barrett', 'Marlowe Fox', 'Nico Stein', 'Oakley Rios', 'Pax Holden', 'Remy Saito', 'Sage Mercer', 'Toby Lund', 'Uma Rhodes', 'Val Ocampo', 'Wren Doyle' );
foreach ( $wholly_names as $index => $name ) {
	$wholly_rows[] = array( 'WT-' . ( 1100 + $index ), $name, 1 );
}
// Wholly Ticket exports one row per ticket, each with its own barcode.
$wholly_csv = "Event (Wholly Ticket),Order ID,Buyer Name,Quantity,Barcode,Status\n";
foreach ( $wholly_rows as $row ) {
	for ( $ticket = 1; $ticket <= $row[2]; $ticket++ ) {
		$wholly_csv .= sprintf( "Little Stranger + Damn Skippy,%s,%s,1,%s-%d-BC,Paid\n", $row[0], $row[1], $row[0], $ticket );
	}
}
$wholly_result = door_night_run(
	'extrachill/import-ticket-spreadsheet',
	array(
		'event_id' => $event_id,
		'csv'      => $wholly_csv,
		'vendor'   => 'wholly_ticket',
		'mode'     => 'door_list',
	),
	DOOR_NIGHT_OWNER_ID
);

/* The band party: 4 members x 2 spots, every spot used and already in. */
$band       = door_night_run(
	'extrachill/create-guest-list-party',
	array(
		'event_id'         => $event_id,
		'name'             => 'Door Test Band',
		'email'            => 'door-test-band@example.invalid',
		'member_count'     => 4,
		'spots_per_member' => 2,
	),
	DOOR_NIGHT_OWNER_ID
);
$band_token = is_array( $band ) ? rawurldecode( basename( untrailingslashit( (string) ( $band['invite_url'] ?? '' ) ) ) ) : '';
$band_names = array( 'Bassist Bea', 'Drummer Dom', 'Singer Sol', 'Guitarist Gus', 'Merch Mel', 'Tour Manager Ty', 'Sound Sasha', 'Partner Pia' );
foreach ( $band_names as $name ) {
	door_night_run(
		'extrachill/party-add-guest-list-name',
		array(
			'token' => $band_token,
			'name'  => $name,
		),
		0
	);
}

/* A second band with one spot left, for the band's own phone (path 14). */
$second      = door_night_run(
	'extrachill/create-guest-list-party',
	array(
		'event_id'  => $event_id,
		'name'      => 'Damn Skippy',
		'email'     => 'damn-skippy@example.invalid',
		'allotment' => 2,
	),
	DOOR_NIGHT_OWNER_ID
);
$second_url  = is_array( $second ) ? (string) ( $second['invite_url'] ?? '' ) : '';
$second_tok  = rawurldecode( basename( untrailingslashit( $second_url ) ) );
door_night_run(
	'extrachill/party-add-guest-list-name',
	array(
		'token' => $second_tok,
		'name'  => 'Skippy Roadie Ray',
	),
	0
);

/* The venue's standing owner's list. */
foreach ( array( 'Venue Regular Pat', 'Owner Friend Lee', 'Sound Tech Jordan', 'Bartender Plus Kim', 'Landlord Lou' ) as $name ) {
	door_night_run(
		'extrachill/add-owner-guest-list-name',
		array(
			'owner_type' => 'venue',
			'owner_id'   => $venue_id,
			'name'       => $name,
		),
		DOOR_NIGHT_OWNER_ID
	);
}

/* Codes by name. */
$codes = array();
foreach ( \ExtraChillEvents\Core\RsvpPassesTable::list_guest_passes( $event_id, 1000 ) as $pass ) {
	$codes[ (string) $pass['guest_name'] ][] = (string) $pass['code'];
}

/*
 * Checked in before the phones arrive, by the door staffer: one typed name,
 * one Wholly Ticket buyer, and every Door Test Band guest.
 */
$prechecked = array_merge( array( 'Already In Avery', 'Casey Quinn' ), $band_names );
foreach ( $prechecked as $name ) {
	foreach ( $codes[ $name ] ?? array() as $code ) {
		door_night_run(
			'extrachill/redeem-event-pass',
			array(
				'event_id' => $event_id,
				'code'     => $code,
			),
			DOOR_NIGHT_STAFF_ID
		);
	}
}

/* The pages the phones open. */
if ( ! ( get_page_by_path( 'venue-settings' ) instanceof WP_Post ) ) {
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Venue Settings',
			'post_name'    => 'venue-settings',
			'post_content' => '<!-- wp:extrachill/venue-settings /-->',
		)
	);
}

$verify = static function ( string $name ) use ( $codes ): string {
	$code = $codes[ $name ][0] ?? '';
	return '' !== $code && function_exists( 'extrachill_events_rsvp_verify_url' ) ? extrachill_events_rsvp_verify_url( $code ) : '';
};
update_site_option(
	'ec_door_night_links',
	array(
		'band'          => $second_url,
		'verifyvera'    => $verify( 'Verify Vera' ),
		'verifyavery'   => $verify( 'Already In Avery' ),
		'door'          => function_exists( 'extrachill_events_guest_list_url' ) ? extrachill_events_guest_list_url( $event_id ) : '',
		'setup'         => function_exists( 'extrachill_events_guest_list_setup_url' ) ? extrachill_events_guest_list_setup_url( $event_id ) : '',
		'venuesettings' => function_exists( 'ec_events_get_venue_settings_url' ) ? ec_events_get_venue_settings_url( $venue_id ) : '',
	)
);
update_site_option( 'ec_door_night_observations', array() );
update_site_option( 'ec_door_night_wholly_csv', $wholly_csv );

$door_night_evidence += array(
	'events_blog_id' => $events_blog_id,
	'venue_id'       => $venue_id,
	'event_id'       => $event_id,
	'next_event_id'  => $next_id,
	'event_url'      => get_permalink( $event_id ),
	'typed'          => is_wp_error( $typed_result ) ? $typed_result->get_error_message() : $typed_result,
	'wholly'         => is_wp_error( $wholly_result ) ? $wholly_result->get_error_message() : $wholly_result,
	'band_party'     => is_array( $band ) ? (int) ( $band['party_id'] ?? 0 ) : 0,
	'second_party'   => is_array( $second ) ? (int) ( $second['party_id'] ?? 0 ) : 0,
	'codes'          => $codes,
	'pass_total'     => array_sum( array_map( 'count', $codes ) ),
	'prechecked'     => $prechecked,
	'staff'          => array(
		'owner'   => DOOR_NIGHT_OWNER_ID,
		'manager' => DOOR_NIGHT_MANAGER_ID,
		'door'    => DOOR_NIGHT_STAFF_ID,
		'off'     => DOOR_NIGHT_OFF_ID,
		'new'     => DOOR_NIGHT_NEW_ID,
	),
);
update_site_option( 'ec_rig_journey_fixture_door_night_phone', $door_night_evidence );

restore_current_blog();

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Machine-readable fixture evidence.
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( (string) wp_json_encode( $door_night_evidence ) ) );
