<?php
/**
 * Event management authorization: door list, perk config, and redemption
 * all share this one "can this user manage this event?" decision.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

final class EventManagementAuthorityTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;
	private int $promoter;
	private int $venue;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->promoter = $this->create_promoter( 'Real South' );
		$this->venue    = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->event    = $this->create_event(
			array(),
			'+3 days',
			array(
				'promoter' => $this->promoter,
				'venue'    => $this->venue,
			)
		);
	}

	/** Create a user on this event's venue team. */
	private function venue_member( string $status = 'active' ): int {
		$user_id = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $user_id, false, $status );
		return $user_id;
	}

	public function test_network_admin_is_always_authorized(): void {
		$admin = $this->create_user();
		grant_super_admin( $admin );

		$this->assertTrue( extrachill_events_user_can_manage_event( $admin, $this->event ) );
	}

	public function test_a_stranger_with_no_membership_is_denied(): void {
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->create_user(), $this->event ) );
	}

	public function test_an_active_promoter_member_is_authorized(): void {
		$this->assertTrue( extrachill_events_user_can_manage_event( $this->create_promoter_member( $this->promoter ), $this->event ) );
	}

	public function test_a_revoked_promoter_member_is_denied(): void {
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->create_promoter_member( $this->promoter, false, 'revoked' ), $this->event ) );
	}

	public function test_an_active_venue_member_is_authorized(): void {
		$this->assertTrue( extrachill_events_user_can_manage_event( $this->venue_member(), $this->event ) );
	}

	/**
	 * A plain edit_post capability on the event is enough (#879), so a team
	 * member with no promoter or venue membership who can already edit the
	 * event in wp-admin is not locked out of perks, door list or redemption.
	 */
	public function test_edit_post_capability_alone_is_sufficient(): void {
		$author = $this->create_user( 'author' );
		$event  = $this->create_event( array( 'post_author' => $author ) );

		$this->assertTrue( extrachill_events_user_can_manage_event( $author, $event ) );
	}

	public function test_edit_post_on_a_different_post_does_not_grant_this_event(): void {
		$author = $this->create_user( 'author' );
		$other  = $this->create_event( array( 'post_author' => $author ) );

		$this->assertTrue( user_can( $author, 'edit_post', $other ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $author, $this->event ) );
	}

	/**
	 * Pins the privacy boundary: the door list shows private attendees, and
	 * sharing this check opens it to anyone with edit_post on the event. A
	 * contributor can only edit posts they wrote, so one who did not write
	 * this event must still be denied.
	 */
	public function test_a_contributor_who_did_not_author_the_event_cannot_see_its_door_list(): void {
		$contributor = $this->create_user( 'contributor' );
		$draft       = $this->create_event(
			array(
				'post_author' => $contributor,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( user_can( $contributor, 'edit_post', $draft ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $contributor, $this->event ) );
	}

	public function test_a_nonexistent_event_is_denied(): void {
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->venue_member(), 999999 ) );
	}

	/**
	 * extrachill_events_user_can_manage_event_door_list() is kept as a thin
	 * back-compat alias for the function's original, narrower name.
	 */
	public function test_the_door_list_named_alias_delegates_to_the_general_check(): void {
		$this->assertTrue( extrachill_events_user_can_manage_event_door_list( $this->venue_member(), $this->event ) );
		$this->assertFalse( extrachill_events_user_can_manage_event_door_list( $this->create_user(), $this->event ) );
	}

	public function test_filter_grants_when_the_events_authority_check_passes(): void {
		$this->assertTrue( apply_filters( 'extrachill_users_can_manage_event_attendance', false, $this->venue_member(), $this->event, get_current_blog_id() ) );
	}

	public function test_filter_does_not_reason_about_a_different_blog(): void {
		$this->assertFalse( apply_filters( 'extrachill_users_can_manage_event_attendance', false, $this->venue_member(), $this->event, get_main_site_id() ) );
	}

	public function test_filter_never_revokes_an_existing_grant(): void {
		$this->assertTrue( apply_filters( 'extrachill_users_can_manage_event_attendance', true, $this->create_user(), $this->event, get_current_blog_id() ) );
	}
}
