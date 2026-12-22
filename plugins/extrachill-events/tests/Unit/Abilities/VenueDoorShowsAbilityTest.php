<?php
/**
 * extrachill/list-venue-door-shows (extrachill#2174): the Venue Settings
 * Door tab ability. Authorization, the venue-time date window, and counts.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** The Door tab ability on real shows, venue teams and passes. */
final class VenueDoorShowsAbilityTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;
	private int $other_venue;

	/** Works the door at the venue. */
	private int $member;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue       = $this->create_term( 'venue', 'The Royal American' );
		$this->other_venue = $this->create_term( 'venue', 'Elsewhere' );
		$this->member      = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->member, false );
		update_term_meta( $this->venue, '_venue_timezone', 'America/New_York' );
		update_option( 'timezone_string', 'UTC' );
		wp_set_current_user( $this->member );
	}

	private function ability(): WP_Ability {
		return wp_get_ability( 'extrachill/list-venue-door-shows' );
	}

	/**
	 * Create a show and return its event ID.
	 *
	 * @param string      $start  Wall-clock start.
	 * @param string|null $end    Wall-clock end.
	 * @param array       $fields Post fields.
	 * @param bool        $perk   Whether the guest list is on.
	 * @param int         $venue  Venue term ID; defaults to the venue under test.
	 */
	private function show( string $start, ?string $end = null, array $fields = array(), bool $perk = true, int $venue = 0 ): int {
		$event = $this->create_event( $fields, '', array( 'venue' => $venue ? $venue : $this->venue ) );
		$this->assertTrue( EventDatesTable::upsert( $event, $start, $end ) );
		if ( $perk ) {
			update_post_meta( $event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		}
		return $event;
	}

	/** Put guests on a show's list, one per pass status. */
	private function add_guests( int $event, array $statuses ): void {
		foreach ( $statuses as $index => $status ) {
			$this->assertSame( 'added', RsvpPassesTable::import_external_pass( $event, "Guest $index", "guest:$event:$index", $this->member ) );
			$this->update_pass( $this->pass_rows( $event )[ $index ]['code'], array( 'status' => $status ) );
		}
	}

	/** Run the ability at a moment in New York. */
	private function run_at( string $local_now ): array {
		$now = ( new DateTimeImmutable( $local_now, new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
		add_filter( 'extrachill_events_venue_door_now', static fn() => $now );
		$result = $this->ability()->execute( array( 'venue_id' => $this->venue ) );
		$this->assertIsArray( $result );
		return $result;
	}

	/** @return int[] */
	private function ids( array $result ): array {
		return array_column( $result['shows'], 'event_id' );
	}

	public function test_registered_beside_door_abilities_for_rest(): void {
		$this->assertTrue( $this->ability()->get_meta()['show_in_rest'] );
		$this->assertTrue( $this->ability()->get_meta()['annotations']['readonly'] );
		$this->assertSame( array( 'venue_id' ), $this->ability()->get_input_schema()['required'] );
	}

	public function test_venue_member_and_admin_allowed(): void {
		$this->assertTrue( $this->ability()->check_permissions( array( 'venue_id' => $this->venue ) ) );
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->assertTrue( $this->ability()->check_permissions( array( 'venue_id' => $this->venue ) ) );
	}

	/** Require a permission error for the signed-in user. */
	private function assert_denied( string $code, int $status, int $venue ): void {
		$result = $this->ability()->check_permissions( array( 'venue_id' => $venue ) );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}

	public function test_non_member_denied(): void {
		// A member of one venue cannot read another venue's door.
		$this->assert_denied( 'venue_door_forbidden', 403, $this->other_venue );
		foreach ( array( $this->create_user(), 0 ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assert_denied( 'venue_door_forbidden', 403, $this->venue );
		}
	}

	public function test_unknown_venue_not_found(): void {
		$this->assert_denied( 'venue_not_found', 404, PHP_INT_MAX );
	}

	public function test_window_is_today_through_fourteen_days_in_venue_time(): void {
		$this->show( '2027-01-13 20:00:00' ); // Yesterday.
		$show_11 = $this->show( '2027-01-14 20:00:00' ); // Tonight.
		$show_12 = $this->show( '2027-01-28 21:00:00' ); // Today + 14.
		$this->show( '2027-01-29 19:00:00' ); // Today + 15.
		$show_14 = $this->show( '2027-01-20 20:00:00' );
		$this->show( '2027-01-16 20:00:00', null, array( 'post_status' => 'draft' ) );
		$this->show( '2027-01-16 20:00:00', null, array(), true, $this->other_venue );

		// 11:30 PM in New York is already Jan 15 in UTC (the site
		// timezone here): tonight's show must still count as today.
		$result = $this->run_at( '2027-01-14 23:30:00' );

		$this->assertSame( array( $show_11, $show_14, $show_12 ), $this->ids( $result ) );
		$this->assertSame( '2027-01-14', $result['today'] );
		$this->assertSame( 'America/New_York', $result['timezone'] );
		$this->assertTrue( $result['shows'][0]['is_today'] );
		$this->assertFalse( $result['shows'][1]['is_today'] );
		$this->assertSame( '2027-01-14', $result['shows'][0]['start_date'] );
		$this->assertSame( '20:00', $result['shows'][0]['start_time'] );
	}

	public function test_falls_back_to_site_timezone(): void {
		delete_term_meta( $this->venue, '_venue_timezone' );
		$this->show( '2027-01-14 20:00:00' );
		$show_12 = $this->show( '2027-01-15 20:00:00' );

		// 2027-01-14 23:30 New York is 2027-01-15 04:30 UTC.
		$result = $this->run_at( '2027-01-14 23:30:00' );

		$this->assertSame( 'UTC', $result['timezone'] );
		$this->assertSame( '2027-01-15', $result['today'] );
		$this->assertSame( array( $show_12 ), $this->ids( $result ) );
	}

	public function test_show_that_started_before_midnight_stays_listed(): void {
		$show_20 = $this->show( '2027-01-14 22:00:00', '2027-01-15 02:00:00' ); // Running past midnight.
		$show_21 = $this->show( '2027-01-14 21:00:00' ); // No end stored, started 4 hours ago.
		$this->show( '2027-01-14 13:00:00' ); // Matinee, long over.
		$this->show( '2027-01-14 18:00:00', '2027-01-14 23:00:00' ); // Ended before midnight.
		$show_24 = $this->show( '2027-01-15 20:00:00' ); // Tonight.

		$result = $this->run_at( '2027-01-15 01:00:00' );

		$this->assertSame( array( $show_21, $show_20, $show_24 ), $this->ids( $result ) );
		foreach ( $result['shows'] as $show ) {
			$this->assertTrue( $show['is_today'], 'Show ' . $show['event_id'] . ' is tonight' );
		}
	}

	public function test_rows_carry_counts_and_host_screen_link(): void {
		$event   = $this->show( '2027-01-14 20:00:00', null, array( 'post_title' => 'SUSTO &amp; Friends' ) );
		$no_list = $this->show( '2027-01-15 20:00:00', null, array(), false );
		$this->add_guests( $event, array( 'active', 'redeemed', 'redeemed', 'revoked' ) );

		$result = $this->run_at( '2027-01-14 19:00:00' );
		$susto  = $result['shows'][0];
		$off    = $result['shows'][1];

		$this->assertSame( $event, $susto['event_id'] );
		$this->assertSame( 'SUSTO & Friends', $susto['title'] );
		$this->assertSame( 3, $susto['on_list'] );
		$this->assertSame( 2, $susto['checked_in'] );
		$this->assertTrue( $susto['guest_list_enabled'] );
		$this->assertSame( '', $susto['door_time'] );
		$this->assertSame( trailingslashit( get_permalink( $event ) ) . 'guest-list/', $susto['door_url'] );

		// Guest list off: still listed, still links to the host screen.
		$this->assertFalse( $off['guest_list_enabled'] );
		$this->assertSame( 0, $off['on_list'] );
		$this->assertSame( 0, $off['checked_in'] );
		$this->assertSame( trailingslashit( get_permalink( $no_list ) ) . 'guest-list/', $off['door_url'] );
	}

	public function test_counts_match_the_door_list_ability(): void {
		$event = $this->show( '2027-01-14 20:00:00' );
		$this->add_guests( $event, array( 'active', 'redeemed' ) );
		get_userdata( $this->member )->set_role( 'editor' );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->member );
		$result = $this->run_at( '2027-01-14 19:00:00' );
		$door   = wp_get_ability( 'extrachill/get-event-door-list' )->execute( array( 'event_id' => $event ) );

		$this->assertSame( $door['total'], $result['shows'][0]['on_list'] );
		$this->assertSame( $door['checked_in'], $result['shows'][0]['checked_in'] );
	}

	public function test_owner_list_door_lookup_uses_shared_window_helper(): void {
		$shows = array();
		for ( $minutes = 1; $minutes <= 11; $minutes++ ) {
			$shows[] = $this->show( current_datetime()->modify( "+{$minutes} minutes" )->format( 'Y-m-d H:i:s' ) );
		}
		$this->show( current_datetime()->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( array_slice( $shows, 0, 10 ), extrachill_events_owner_list_door_event_ids( 'venue', $this->venue ), 'Soonest first, ten at most.' );
	}
}
