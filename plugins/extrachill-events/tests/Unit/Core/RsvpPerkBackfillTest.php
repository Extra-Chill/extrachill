<?php
/**
 * Turning a perk on issues and emails passes to everyone already marked Going.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpPerkBackfillTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;

	/** @var int[] Users marked Going before the perk is turned on, in order. */
	private array $going = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		$this->event = $this->create_event( array( 'post_title' => 'Extra Chill Meetup' ), '+3 days' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'First beer is on Extra Chill.' );
		$this->going = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$user_id = $this->create_user();
			$this->assertNotWPError( ec_users_mark_event( $user_id, $this->event, get_current_blog_id() ) );
			$this->going[] = $user_id;
		}
	}

	private function email( int $user_id ): string {
		return get_userdata( $user_id )->user_email;
	}

	private function pass_for( int $user_id ): ?array {
		return RsvpPassesTable::find_for_user_event( $this->event, $user_id );
	}

	/** Turn the perk on without the hook that runs the backfill. */
	private function enable_quietly(): void {
		remove_action( 'added_post_meta', 'extrachill_events_rsvp_perk_meta_written', 10 );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
	}

	public function test_enabling_the_perk_issues_and_emails_every_going_attendee(): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );

		foreach ( $this->going as $user_id ) {
			$pass = $this->pass_for( $user_id );
			$this->assertNotNull( $pass, "user {$user_id} has a pass" );
			$this->assertSame( RsvpPassesTable::STATUS_ACTIVE, $pass['status'] );
		}

		$this->assertSame(
			array_map( array( $this, 'email' ), array_reverse( $this->going ) ),
			$this->mail_recipients(),
			'Latest to be marked Going first.'
		);
	}

	public function test_backfill_returns_the_issued_count(): void {
		$this->enable_quietly();
		$this->assertSame( 4, extrachill_events_backfill_rsvp_passes( $this->event ) );
		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( $this->event ) );
	}

	public function test_existing_active_pass_keeps_its_code_and_gets_no_second_email(): void {
		$this->enable_quietly();
		$existing = RsvpPassesTable::issue_or_reactivate( $this->event, $this->going[0] );

		extrachill_events_backfill_rsvp_passes( $this->event );

		$this->assertSame( $existing['code'], $this->pass_for( $this->going[0] )['code'] );
		$this->assertNotContains( $this->email( $this->going[0] ), $this->mail_recipients() );
		$this->assertCount( 3, $this->mail_recipients() );
	}

	public function test_redeemed_pass_is_left_alone(): void {
		$this->enable_quietly();
		$pass = RsvpPassesTable::issue_or_reactivate( $this->event, $this->going[2] );
		$this->update_pass( $pass['code'], array( 'status' => RsvpPassesTable::STATUS_REDEEMED ) );

		extrachill_events_backfill_rsvp_passes( $this->event );

		$this->assertSame( RsvpPassesTable::STATUS_REDEEMED, $this->pass_for( $this->going[2] )['status'] );
		$this->assertNotContains( $this->email( $this->going[2] ), $this->mail_recipients() );
	}

	public function test_revoked_pass_for_a_going_attendee_is_reactivated(): void {
		$this->enable_quietly();
		$pass = RsvpPassesTable::issue_or_reactivate( $this->event, $this->going[3] );
		$this->update_pass( $pass['code'], array( 'status' => RsvpPassesTable::STATUS_REVOKED ) );

		extrachill_events_backfill_rsvp_passes( $this->event );

		$this->assertSame( RsvpPassesTable::STATUS_ACTIVE, $this->pass_for( $this->going[3] )['status'] );
		$this->assertNotSame( $pass['code'], $this->pass_for( $this->going[3] )['code'] );
		$this->assertContains( $this->email( $this->going[3] ), $this->mail_recipients() );
	}

	public function test_re_saving_an_enabled_perk_is_a_no_op(): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$codes = array_map( fn( $id ) => $this->pass_for( $id )['code'], $this->going );
		$this->capture_queued_mail();

		do_action( 'updated_post_meta', 1, $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );

		$this->assertSame( array(), $this->mail_recipients() );
		$this->assertSame( $codes, array_map( fn( $id ) => $this->pass_for( $id )['code'], $this->going ) );
	}

	public function test_disabled_perk_issues_nothing(): void {
		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( $this->event ) );
		$this->assertSame( array(), RsvpPassesTable::list_for_event( $this->event ) );
	}

	public function test_other_meta_keys_and_falsy_values_do_not_trigger(): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'text' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '' );

		$this->assertSame( array(), RsvpPassesTable::list_for_event( $this->event ) );
		$this->assertSame( array(), $this->mail_recipients() );
	}
}
