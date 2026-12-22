<?php
/**
 * Door ability contract tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Door rows, permissions and check-in over one real pass of every kind. */
final class DoorListAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures;

	public function test_door_contract(): void {
		$this->capture_queued_mail();
		$venue    = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$promoter = $this->create_promoter( 'Real South' );
		$event = $this->create_event(
			array(),
			'+3 days',
			array(
				'venue'    => $venue,
				'promoter' => $promoter,
			)
		);
		update_post_meta( $event, '_extrachill_event_perk_enabled', '1' );
		$manager = $this->create_user( 'editor' );
		$staff   = $this->create_promoter_member( $promoter );

		$ability    = wp_get_ability( 'extrachill/get-event-door-list' );
		$redeem     = wp_get_ability( 'extrachill/redeem-event-pass' );
		$event_only = array( 'event_id' => $event );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		wp_set_current_user( $manager );
		$this->assertTrue( $ability->check_permissions( $event_only ), 'Manager.' );
		wp_set_current_user( $this->create_user() );
		$this->assertSame( 403, $ability->check_permissions( $event_only )->get_error_data()['status'], 'Stranger.' );
		wp_set_current_user( $staff );
		$this->assertTrue( $ability->check_permissions( $event_only ), 'Door staff.' );

		$this->assertNotWPError( ec_users_mark_event( $this->create_user(), $event, get_current_blog_id() ) );
		$no_pass = $this->create_user();
		$this->assertNotWPError( ec_users_mark_event( $no_pass, $event, get_current_blog_id() ) );
		RsvpPassesTable::revoke( $event, $no_pass );
		RsvpPassesTable::issue_tickets( $event, 1, 0, 0, 'TICKET', 'key', 'cs_1', 'pi_1' );
		RsvpPassesTable::issue_anonymous( $event, 0, 'HOST', $manager );
		$party = GuestListPartiesTable::create( $event, 'The Rips', 'rips@example.com', null, $manager )['party'];
		RsvpPassesTable::issue_anonymous( $event, 0, 'BAND', 0, (int) $party['id'] );
		$this->assertSame( 'added', RsvpPassesTable::import_external_pass( $event, 'EVENTBRITE', 'eventbrite:1', $manager ) );
		RsvpPassesTable::issue_owner_pass( 'venue', $venue, 'VENUE', '', $manager );
		RsvpPassesTable::issue_owner_pass( 'promoter', $promoter, 'PROMOTER', '', $manager );

		$result = $ability->execute( $event_only );
		$web    = extrachill_events_guest_list_door_rows( extrachill_events_get_door_list_rows( $event )['door_rows'] );
		$this->assertSame( $web, $result['rows'], 'Web and API show the same door.' );
		$this->assertSame( array( 7, 0 ), array( $result['total'], $result['checked_in'] ) );
		$this->assertEqualsCanonicalizing( array( 'attendee', 'guest', 'owner_list' ), array_values( array_unique( array_column( $web, 'kind' ) ) ) );
		foreach ( $result['rows'] as $row ) {
			foreach ( array( 'pass_id', 'kind', 'label', 'source', 'source_kind', 'ticket_type', 'status', 'checked_in', 'checked_in_at', 'code' ) as $key ) {
				$this->assertArrayHasKey( $key, $row );
			}
			$input  = $event_only + array( 'code' => strtolower( $row['code'] ) );
			$first  = $redeem->execute( $input );
			$second = $redeem->execute( $input );
			$this->assertFalse( $first['already_redeemed'], $row['kind'] );
			$this->assertTrue( $second['already_redeemed'], 'Double tap ' . $row['kind'] );
			$this->assertSame( $first['redeemed_at'], $second['redeemed_at'] );
		}
		$this->assertSame( 7, $ability->execute( $event_only )['checked_in'] );

		// Guest list off mid-night (extrachill#2386): every row, the account
		// RSVP's pass included, stays on the door with its check-in.
		update_post_meta( $event, '_extrachill_event_perk_enabled', '' );
		$off = $ability->execute( $event_only );
		$this->assertSame( array( 7, 7 ), array( $off['total'], $off['checked_in'] ) );
		$this->assertContains( 'attendee', array_column( $off['rows'], 'kind' ) );
	}
}
