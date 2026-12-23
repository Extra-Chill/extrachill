<?php
/**
 * A venue's or promoter's permanent owner's guest list (extrachill#1130).
 *
 * Covers: only the venue's team, the promoter's members, and admins manage
 * a list (outsiders and the other owner's team are refused); one durable
 * pass checks in once per event and again at the next event; it works at
 * any published show tagged with the owner and nowhere else ("Not on the
 * list"); removing someone kills the pass at once; owner check-ins never
 * touch the event's guest list spots; the door list carries the people
 * labelled "Venue list" / "Promoter list"; and the /rsvp-verify/ scan view
 * stays non-enumerating.
 *
 * Since extrachill#1521 each person is an owner pass in the shared passes
 * table (event_id 0 + owner_type/owner_term_id) with per-show check-ins in
 * the pass check-ins table: one code namespace with per-event passes,
 * which must keep working exactly as before.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\OwnerGuestListAbilities;
use ExtraChillEvents\Abilities\RsvpPassAbilities;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class OwnerGuestListTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;
	private int $other_venue;
	private int $promoter;

	/** Lo-Fi Brewing, no promoter. */
	private int $venue_show;

	/** Lo-Fi Brewing, next week. */
	private int $venue_show_2;

	/** Promoter show at the other venue. */
	private int $promoter_show;

	/** Other venue, no promoter. */
	private int $other_show;

	/** Lo-Fi Brewing, unpublished. */
	private int $draft_show;

	private int $admin;
	private int $venue_member;
	private int $promoter_member;
	private int $other_venue_team;
	private int $outsider;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();

		$this->venue       = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->other_venue = $this->create_term( 'venue', 'The Royal American' );
		$this->promoter    = $this->create_promoter( 'Holy City Shows' );

		$this->admin = $this->create_user( 'administrator' );
		grant_super_admin( $this->admin );
		$this->venue_member     = $this->create_user();
		$this->other_venue_team = $this->create_user();
		$this->outsider         = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->venue_member, false );
		$this->add_team_member( 'venue', $this->other_venue, $this->other_venue_team, false );
		$this->promoter_member = $this->create_promoter_member( $this->promoter );

		$by_admin            = array( 'post_author' => $this->admin );
		$at_venue            = array( 'venue' => $this->venue );
		$this->venue_show    = $this->create_event( $by_admin, '+0 days', $at_venue );
		$this->venue_show_2  = $this->create_event( $by_admin, '+7 days', $at_venue );
		$this->draft_show    = $this->create_event( $by_admin + array( 'post_status' => 'draft' ), '+0 days', $at_venue );
		$this->other_show    = $this->create_event( $by_admin, '+0 days', array( 'venue' => $this->other_venue ) );
		$this->promoter_show = $this->create_event(
			$by_admin,
			'+0 days',
			array(
				'venue'    => $this->other_venue,
				'promoter' => $this->promoter,
			)
		);
	}

	/** Every stored per-show check-in. */
	private function checkins(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', RsvpPassesTable::checkins_table_name() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads back stored state.
	}

	/** Tonight's shows per owner, as the door-window query would find them. */
	private function tonight( array $by_owner ): void {
		add_filter(
			'extrachill_events_owner_list_door_event_ids',
			static function ( $pre, $owner_type, $term_id ) use ( $by_owner ) {
				unset( $pre );
				return $by_owner[ $owner_type . ':' . $term_id ] ?? array();
			},
			10,
			3
		);
	}

	private function add_to_venue_list( string $name = 'Sam the Engineer', string $email = '' ): array {
		$result = extrachill_events_add_owner_list_name( 'venue', $this->venue, $name, $email, $this->venue_member );
		$this->assertIsArray( $result );
		return $result;
	}

	private function redeem( int $event_id, string $code ) {
		return ( new RsvpPassAbilities() )->redeem_event_pass(
			array(
				'event_id' => $event_id,
				'code'     => $code,
			)
		);
	}

	public function test_only_the_owning_team_and_admins_manage_a_list(): void {
		$abilities = new OwnerGuestListAbilities();
		$venue     = array(
			'owner_type' => 'venue',
			'owner_id'   => $this->venue,
		);
		$promoter  = array(
			'owner_type' => 'promoter',
			'owner_id'   => $this->promoter,
		);

		wp_set_current_user( $this->venue_member );
		$this->assertTrue( $abilities->can_manage_owner_list( $venue ), 'Venue team manages the venue list.' );
		$this->assertInstanceOf( WP_Error::class, $abilities->can_manage_owner_list( $promoter ), 'Venue team cannot touch a promoter list.' );

		wp_set_current_user( $this->promoter_member );
		$this->assertTrue( $abilities->can_manage_owner_list( $promoter ), 'Promoter members manage the promoter list.' );
		$this->assertInstanceOf( WP_Error::class, $abilities->can_manage_owner_list( $venue ), 'Promoter members cannot touch a venue list.' );

		wp_set_current_user( $this->other_venue_team );
		$this->assertInstanceOf( WP_Error::class, $abilities->can_manage_owner_list( $venue ), 'Another venue\'s team is refused.' );

		wp_set_current_user( $this->outsider );
		$denied = $abilities->can_manage_owner_list( $venue );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'owner_list_forbidden', $denied->get_error_code() );

		wp_set_current_user( 0 );
		$this->assertInstanceOf( WP_Error::class, $abilities->can_manage_owner_list( $venue ), 'Logged out is refused.' );

		wp_set_current_user( $this->admin );
		$this->assertTrue( $abilities->can_manage_owner_list( $venue ) );
		$this->assertTrue( $abilities->can_manage_owner_list( $promoter ) );
	}

	public function test_add_lists_and_remove_through_the_abilities(): void {
		wp_set_current_user( $this->venue_member );
		$abilities = new OwnerGuestListAbilities();

		$added = $abilities->add_member(
			array(
				'owner_type' => 'venue',
				'owner_id'   => $this->venue,
				'name'       => '  Sam the Engineer ',
				'email'      => 'sam@example.com',
			)
		);
		$this->assertSame( 'Sam the Engineer', $added['name'] );
		$this->assertSame( 'Lo-Fi Brewing', $added['owner_name'] );
		$this->assertSame( 'Venue list', $added['label'] );
		$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}(-[A-Z2-9]{5}){2}$/', $added['code'] );
		$this->assertStringContainsString( '/owner-pass?code=' . $added['code'], $added['pass_url'] );
		$this->assertTrue( $added['emailed'] );
		$this->assertSame( array( 'sam@example.com' ), array_column( $this->queued_mail, 'to' ) );
		$this->assertStringContainsString( $added['code'], $this->queued_mail[0]['context']['body_html'] );
		$this->assertSame( $added['pass_url'], $this->queued_mail[0]['context']['cta_url'] );

		$abilities->add_member(
			array(
				'owner_type' => 'venue',
				'owner_id'   => $this->venue,
				'name'       => 'Rae',
			)
		);
		$this->assertCount( 1, $this->queued_mail, 'No email given, no email sent.' );

		$listed = $abilities->list_members(
			array(
				'owner_type' => 'venue',
				'owner_id'   => $this->venue,
			)
		);
		$this->assertSame( array( 'Sam the Engineer', 'Rae' ), array_column( $listed['members'], 'name' ) );

		$removed = $abilities->remove_member(
			array(
				'owner_type' => 'venue',
				'owner_id'   => $this->venue,
				'member_id'  => $added['member_id'],
			)
		);
		$this->assertTrue( $removed['removed'] );
		$listed = extrachill_events_list_owner_list( 'venue', $this->venue );
		$this->assertSame( array( 'Rae' ), array_column( $listed['members'], 'name' ) );

		// The id must belong to the list named: a promoter cannot remove a venue's guest by id.
		$rae = $listed['members'][0]['member_id'];
		$this->assertInstanceOf( WP_Error::class, extrachill_events_remove_owner_list_name( 'promoter', $this->promoter, $rae ) );
		$this->assertCount( 1, extrachill_events_list_owner_list( 'venue', $this->venue )['members'] );
	}

	public function test_add_rejects_bad_input(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_add_owner_list_name( 'venue', $this->venue, '  ' )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_events_add_owner_list_name( 'venue', $this->venue, 'Sam', 'not-an-email' )->get_error_code() );
		$this->assertSame( 'owner_list_invalid_owner', extrachill_events_add_owner_list_name( 'artist', $this->venue, 'Sam' )->get_error_code() );
		$this->assertSame( 'owner_list_owner_not_found', extrachill_events_add_owner_list_name( 'venue', 424242, 'Sam' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( 0 ) );
	}

	public function test_one_pass_checks_in_once_per_event_across_events(): void {
		$code = $this->add_to_venue_list()['code'];
		wp_set_current_user( $this->venue_member );

		$first = $this->redeem( $this->venue_show, $code );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( 'Sam the Engineer', $first['name'] );
		$this->assertSame( 'Venue list', $first['label'] );

		$again = $this->redeem( $this->venue_show, $code );
		$this->assertTrue( $again['already_redeemed'], 'A second scan at the same show is the existing check-in.' );

		$next_week = $this->redeem( $this->venue_show_2, $code );
		$this->assertFalse( $next_week['already_redeemed'], 'The same pass checks in fresh at the next show.' );

		$this->assertCount( 2, $this->checkins() );
	}

	public function test_lost_race_reports_the_winner(): void {
		$member = RsvpPassesTable::find_by_code( $this->add_to_venue_list()['code'] );
		$this->assertFalse( RsvpPassesTable::check_in( (int) $member['id'], $this->venue_show, $this->admin )['already_redeemed'] );
		$winner = $this->checkins()[0]['checked_in_at'];

		$result = RsvpPassesTable::check_in( (int) $member['id'], $this->venue_show, $this->venue_member );
		$this->assertTrue( $result['already_redeemed'] );
		$this->assertSame( $winner, $result['redeemed_at'] );
		$this->assertCount( 1, $this->checkins() );
		$this->assertSame( $this->admin, $result['redeemed_by_user_id'] );
	}

	public function test_works_only_at_published_shows_tagged_with_the_owner(): void {
		$venue_code    = $this->add_to_venue_list()['code'];
		$promoter_code = extrachill_events_add_owner_list_name( 'promoter', $this->promoter, 'Dee', '', $this->promoter_member )['code'];

		foreach ( array( $this->other_show, $this->promoter_show, $this->draft_show ) as $not_theirs ) {
			$denied = $this->redeem( $not_theirs, $venue_code );
			$this->assertInstanceOf( WP_Error::class, $denied );
			$this->assertSame( 'owner_list_not_eligible', $denied->get_error_code() );
			$this->assertStringStartsWith( 'Not on the list', $denied->get_error_message() );
		}

		$this->assertIsArray( $this->redeem( $this->promoter_show, $promoter_code ), 'Promoter list works at the promoter\'s show at any venue.' );
		$this->assertSame( 'owner_list_not_eligible', $this->redeem( $this->venue_show, $promoter_code )->get_error_code() );

		$unknown = $this->redeem( $this->venue_show, 'ZZZZZ-ZZZZZ-ZZZZZ' );
		$this->assertSame( 'rsvp_pass_not_found', $unknown->get_error_code() );
		$this->assertCount( 1, $this->checkins() );
	}

	public function test_removed_pass_is_rejected_immediately(): void {
		$added = $this->add_to_venue_list();
		$this->assertIsArray( $this->redeem( $this->venue_show, $added['code'] ) );

		extrachill_events_remove_owner_list_name( 'venue', $this->venue, $added['member_id'], $this->venue_member );

		$denied = $this->redeem( $this->venue_show_2, $added['code'] );
		$this->assertSame( 'owner_list_removed', $denied->get_error_code() );
		$this->assertStringStartsWith( 'Not on the list', $denied->get_error_message() );
		$this->assertSame( array(), $this->owner_door_rows( $this->venue_show_2 ), 'Gone from the door list too.' );
		$this->assertSame( 'revoked', RsvpPassesTable::find_by_code( $added['code'] )['status'], 'Removal is the pass revocation.' );

		$this->assertInstanceOf( WP_Error::class, extrachill_events_remove_owner_list_name( 'venue', $this->venue, $added['member_id'] ), 'Removing twice is a miss.' );
	}

	public function test_owner_check_ins_never_use_the_event_guest_list_spots(): void {
		update_post_meta( $this->venue_show, EXTRACHILL_EVENTS_PERK_TEXT_META, 'Extra Chill guest list' );
		update_post_meta( $this->venue_show, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		extrachill_events_set_perk_password( $this->venue_show, 'boogieman' );
		extrachill_events_set_perk_capacity( $this->venue_show, 1 );
		$before = extrachill_events_get_guest_list_counts( $this->venue_show );

		foreach ( array( 'Sam', 'Rae', 'Dee' ) as $name ) {
			$this->assertIsArray( $this->redeem( $this->venue_show, $this->add_to_venue_list( $name )['code'] ) );
		}

		$after = extrachill_events_get_guest_list_counts( $this->venue_show );
		$this->assertSame( $before, $after, 'Claimed, checked in, and spots left are unchanged.' );
		$this->assertSame( 1, (int) $after['spots_left'] );
		$this->assertCount( 3, $this->pass_rows( 0 ) );
		$this->assertSame( array(), $this->pass_rows( $this->venue_show ), 'Only owner passes, no per-event pass rows.' );
	}

	public function test_door_list_rows_are_labelled_per_owner_with_check_in_state(): void {
		$sam = $this->add_to_venue_list( 'Sam' );
		extrachill_events_add_owner_list_name( 'promoter', $this->promoter, 'Dee', '', $this->promoter_member );
		$this->redeem( $this->venue_show, $sam['code'] );

		$rows = $this->owner_door_rows( $this->venue_show );
		$this->assertCount( 1, $rows, 'A venue show lists the venue list only.' );
		$this->assertSame( 'Sam (Venue list)', $rows[0]['label'] );
		$this->assertSame( 'Venue list', $rows[0]['source'] );
		$this->assertSame( 'redeemed', $rows[0]['status'] );
		$this->assertTrue( $rows[0]['owner_list'] );
		$this->assertSame( $sam['code'], $rows[0]['code'] );

		$next_week = $this->owner_door_rows( $this->venue_show_2 );
		$this->assertSame( 'active', $next_week[0]['status'], 'Check-in is per event.' );

		$promoter_show = $this->owner_door_rows( $this->promoter_show );
		$this->assertSame( array( 'Dee (Promoter list)' ), array_column( $promoter_show, 'label' ) );

		$this->assertSame( array(), $this->owner_door_rows( $this->draft_show ) );
		$this->assertSame( array(), $this->owner_door_rows( $this->other_show ) );
	}

	public function test_door_list_template_labels_and_never_offers_permanent_removal(): void {
		// The host screen's check-in list (extrachill#1702) is the door list now.
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.
		$this->assertStringContainsString( "empty( \$door_row['owner_list'] )", $source, 'Owner\'s-list rows never get Remove at the door.' );
		$this->assertStringContainsString( 'ec_guest_list_remove', $source );
		$this->assertFileDoesNotExist( dirname( __DIR__, 3 ) . '/templates/door-list.php', 'The event-page door list is gone (extrachill#1702).' );

		$integration = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/core/rsvp-pass-integration.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
		// The guest list switch never hides names already on the list (extrachill#2386).
		$this->assertStringContainsString( 'extrachill_events_door_list_guest_rows( $event_id )', $integration );
		$this->assertStringNotContainsString( '$perk_enabled && class_exists', $integration, 'Account passes stay on the door with the guest list off.' );
	}

	public function test_scan_view_for_tonight_show(): void {
		$sam = $this->add_to_venue_list( 'Sam' );
		$this->tonight( array( 'venue:' . $this->venue => array( $this->venue_show ) ) );

		$view = $this->verify_view( strtolower( $sam['code'] ), $this->venue_member );
		$this->assertSame( 'eligible', $view['state'] );
		$this->assertSame( 'Sam', $view['name'] );
		$this->assertSame( 'Venue list', $view['owner']['label'] );
		$this->assertSame( array( $this->venue_show ), array_column( $view['events'], 'event_id' ) );
		$this->assertSame( '', $view['events'][0]['checked_in_at'] );

		$this->redeem( $this->venue_show, $sam['code'] );
		$view = $this->verify_view( $sam['code'], $this->venue_member );
		$this->assertNotSame( '', $view['events'][0]['checked_in_at'], 'Shows the existing check-in.' );

		$this->assertNull( $this->verify_view( $sam['code'], $this->outsider ), 'Outsiders get the generic message.' );
		$this->assertNull( $this->verify_view( $sam['code'], 0 ), 'Logged out gets the generic message.' );
		$this->assertNull( $this->verify_view( 'ZZZZZ-ZZZZZ-ZZZZZ', $this->venue_member ) );
	}

	public function test_scan_view_at_a_show_that_is_not_theirs_says_not_on_the_list(): void {
		$sam = $this->add_to_venue_list( 'Sam' );
		// The other venue's door staff scans Sam at their own show tonight.
		$this->tonight( array( 'venue:' . $this->other_venue => array( $this->other_show ) ) );

		$view = $this->verify_view( $sam['code'], $this->other_venue_team );
		$this->assertSame( 'not_eligible', $view['state'] );
		$this->assertArrayNotHasKey( 'name', $view, 'No name for a pass that is not for this show.' );

		$pinned = $this->verify_view( $sam['code'], $this->other_venue_team, $this->other_show );
		$this->assertSame( 'not_eligible', $pinned['state'] );

		$this->assertNull( $this->verify_view( $sam['code'], $this->outsider, $this->other_show ), 'Pinning a show you do not run reveals nothing.' );
	}

	public function test_scan_view_after_removal(): void {
		$sam = $this->add_to_venue_list( 'Sam' );
		extrachill_events_remove_owner_list_name( 'venue', $this->venue, $sam['member_id'] );

		$view = $this->verify_view( $sam['code'], $this->venue_member );
		$this->assertSame( 'removed', $view['state'] );
		$this->assertArrayNotHasKey( 'name', $view );
		$this->assertNull( $this->verify_view( $sam['code'], $this->outsider ) );
	}

	public function test_codes_resolve_across_both_scopes_and_per_event_passes_are_unaffected(): void {
		wp_set_current_user( $this->venue_member );
		$sam   = $this->add_to_venue_list( 'Sam' );
		$guest = RsvpPassesTable::issue_anonymous( $this->venue_show, 0, 'Jo', $this->venue_member );
		$this->assertIsArray( $guest );
		$this->assertFalse( RsvpPassesTable::is_owner_pass( $guest ) );
		$this->assertTrue( RsvpPassesTable::is_owner_pass( RsvpPassesTable::find_by_code( $sam['code'] ) ) );

		// A per-event pass redeems once, at its own event only, on the row.
		$this->assertSame( 'rsvp_pass_not_found', $this->redeem( $this->venue_show_2, $guest['code'] )->get_error_code() );
		$first = $this->redeem( $this->venue_show, $guest['code'] );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertArrayNotHasKey( 'label', $first, 'Per-event redemption is not an owner check-in.' );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_by_code( $guest['code'] )['status'] );
		$this->assertTrue( $this->redeem( $this->venue_show, $guest['code'] )['already_redeemed'] );
		$this->assertSame( array(), $this->checkins(), 'Per-event passes never write check-ins.' );

		// An owner pass never redeems through the per-event path, and is never `redeemed`.
		$this->assertSame( 'rsvp_pass_not_found', RsvpPassesTable::redeem_by_code( $this->venue_show, $sam['code'], $this->venue_member )->get_error_code() );
		$this->assertFalse( $this->redeem( $this->venue_show, strtolower( $sam['code'] ) )['already_redeemed'], 'The door may type the code in lower case.' );
		$this->assertSame( 'active', RsvpPassesTable::find_by_code( $sam['code'] )['status'] );

		// One door query: the event's guest and the venue's standing list, labelled.
		$rows = extrachill_events_door_list_guest_rows( $this->venue_show );
		$rows = array_column( $rows, null, 'label' );
		$this->assertEqualsCanonicalizing( array( 'Jo', 'Sam (Venue list)' ), array_keys( $rows ) );
		$this->assertSame( array( 'redeemed', 'redeemed' ), array_column( $rows, 'status' ) );
		$this->assertArrayNotHasKey( 'owner_list', $rows['Jo'] );
		$this->assertTrue( $rows['Sam (Venue list)']['owner_list'] );

		// Guest list off mid-night (extrachill#2386): Jo, added while it was
		// on, stays next to the standing list and keeps the check-in.
		delete_post_meta( $this->venue_show, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertEqualsCanonicalizing( array( 'Jo', 'Sam (Venue list)' ), array_column( extrachill_events_door_list_guest_rows( $this->venue_show ), 'label' ), 'Turning the guest list off never drops existing names.' );
	}

	private function undo( int $event_id, string $code = '', int $user_id = 0 ) {
		return ( new RsvpPassAbilities() )->redeem_event_pass(
			array(
				'event_id' => $event_id,
				'code'     => $code,
				'user_id'  => $user_id,
				'undo'     => true,
			)
		);
	}

	/** Set a per-event pass's check-in time and who made it. */
	private function backdate_redeem( string $code, int $seconds_ago, int $by_user_id ): void {
		$this->update_pass(
			$code,
			array(
				'redeemed_at'         => gmdate( 'Y-m-d H:i:s', time() - $seconds_ago ),
				'redeemed_by_user_id' => $by_user_id,
			)
		);
	}

	public function test_door_staff_undo_a_mistapped_check_in_and_the_right_guest_checks_in(): void {
		wp_set_current_user( $this->venue_member );
		$morgan  = RsvpPassesTable::issue_anonymous( $this->venue_show, 0, 'Mistap Morgan', $this->venue_member );
		$morgana = RsvpPassesTable::issue_anonymous( $this->venue_show, 0, 'Mistap Morgana', $this->venue_member );

		$this->assertFalse( $this->redeem( $this->venue_show, $morgan['code'] )['already_redeemed'], 'The mis-tap.' );
		$this->assertSame( 1, RsvpPassesTable::count_for_event( $this->venue_show )['checked_in'] );

		$undone = $this->undo( $this->venue_show, $morgan['code'] );
		$this->assertIsArray( $undone );
		$this->assertTrue( $undone['undone'] );
		$this->assertSame( 'Mistap Morgan', $undone['name'] );
		$this->assertSame( $morgan['code'], $undone['code'] );
		$pass = RsvpPassesTable::find_by_code( $morgan['code'] );
		$this->assertSame( 'active', $pass['status'], 'Morgan is not in any more.' );
		$this->assertNull( $pass['redeemed_at'] );
		$this->assertNull( $pass['redeemed_by_user_id'] );
		$this->assertSame( 0, RsvpPassesTable::count_for_event( $this->venue_show )['checked_in'], 'The counts are restored.' );

		$this->assertFalse( $this->undo( $this->venue_show, $morgan['code'] )['undone'], 'A second Undo tap changes nothing.' );

		$this->assertFalse( $this->redeem( $this->venue_show, $morgana['code'] )['already_redeemed'], 'The right guest checks in.' );
		$this->assertFalse( $this->redeem( $this->venue_show, $morgan['code'] )['already_redeemed'], 'When the real Morgan arrives, they are not already in.' );
		$this->assertSame( 2, RsvpPassesTable::count_for_event( $this->venue_show )['checked_in'] );
	}

	public function test_undo_is_scoped_to_the_staffer_the_window_and_managers(): void {
		$other_staff = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $other_staff, false );
		$guest = RsvpPassesTable::issue_anonymous( $this->venue_show, 0, 'Jo', $this->admin );
		wp_set_current_user( $this->venue_member );
		$this->redeem( $this->venue_show, $guest['code'] );

		// Another door staffer, past the window: refused, nothing changes.
		$this->backdate_redeem( $guest['code'], 600, $this->venue_member );
		wp_set_current_user( $other_staff );
		$denied = $this->undo( $this->venue_show, $guest['code'] );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'check_in_undo_forbidden', $denied->get_error_code() );
		$this->assertSame( 403, $denied->get_error_data()['status'] );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_by_code( $guest['code'] )['status'] );

		// Inside the window anyone at the door may undo it.
		$this->backdate_redeem( $guest['code'], 30, $this->venue_member );
		$this->assertTrue( extrachill_events_user_can_undo_check_in( $other_staff, $this->venue_show, gmdate( 'Y-m-d H:i:s', time() - 30 ), $this->venue_member ) );
		$this->assertTrue( $this->undo( $this->venue_show, $guest['code'] )['undone'] );

		// The staffer who made the check-in may undo it any time.
		wp_set_current_user( $this->venue_member );
		$this->redeem( $this->venue_show, $guest['code'] );
		$this->backdate_redeem( $guest['code'], 3600, $this->venue_member );
		$this->assertTrue( $this->undo( $this->venue_show, $guest['code'] )['undone'] );

		// Owners and managers may undo any check-in.
		$this->redeem( $this->venue_show, $guest['code'] );
		$this->backdate_redeem( $guest['code'], 3600, $other_staff );
		wp_set_current_user( $this->admin );
		$this->assertTrue( $this->undo( $this->venue_show, $guest['code'] )['undone'] );

		// Never past the redeem-event-pass gate.
		$this->assertFalse( extrachill_events_user_can_undo_check_in( $this->outsider, $this->venue_show, gmdate( 'Y-m-d H:i:s' ), $this->outsider ) );
		wp_set_current_user( $this->outsider );
		$this->assertInstanceOf( WP_Error::class, ( new RsvpPassAbilities() )->can_manage_door_list( array( 'event_id' => $this->venue_show ) ) );
	}

	public function test_undo_finds_only_this_shows_pass(): void {
		wp_set_current_user( $this->venue_member );
		$guest = RsvpPassesTable::issue_anonymous( $this->venue_show, 0, 'Jo', $this->venue_member );
		$this->redeem( $this->venue_show, $guest['code'] );

		$this->assertSame( 'rsvp_pass_not_found', $this->undo( $this->venue_show_2, $guest['code'] )->get_error_code() );
		$this->assertSame( 'rsvp_pass_not_found', $this->undo( $this->venue_show, 'ZZZZZ-ZZZZZ-ZZZZZ' )->get_error_code() );
		$this->assertSame( 'rsvp_pass_not_found', $this->undo( $this->venue_show )->get_error_code() );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_by_code( $guest['code'] )['status'] );

		// An account's pass undoes by user ID.
		$account = $this->create_user();
		$this->seed_pass( $this->venue_show, $account );
		RsvpPassesTable::redeem( $this->venue_show, $account, $this->venue_member );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_for_user_event( $this->venue_show, $account )['status'] );
		$this->assertTrue( $this->undo( $this->venue_show, '', $account )['undone'] );
		$this->assertSame( 'active', RsvpPassesTable::find_for_user_event( $this->venue_show, $account )['status'] );
	}

	public function test_undo_removes_a_standing_list_check_in_at_this_show_only(): void {
		$sam = $this->add_to_venue_list( 'Sam' );
		wp_set_current_user( $this->venue_member );
		$this->redeem( $this->venue_show, $sam['code'] );
		$this->redeem( $this->venue_show_2, $sam['code'] );

		$undone = $this->undo( $this->venue_show, $sam['code'] );
		$this->assertTrue( $undone['undone'] );
		$this->assertSame( 'Sam', $undone['name'] );
		$this->assertNull( RsvpPassesTable::find_checkin( (int) $sam['member_id'], $this->venue_show ), 'The check-in record is gone.' );
		$this->assertNotNull( RsvpPassesTable::find_checkin( (int) $sam['member_id'], $this->venue_show_2 ), 'Other shows keep theirs.' );
		$this->assertSame( 'active', RsvpPassesTable::find_by_code( $sam['code'] )['status'], 'Still on the standing list.' );
		$this->assertSame( 'active', $this->owner_door_rows( $this->venue_show )[0]['status'] );

		$this->assertFalse( $this->undo( $this->venue_show, $sam['code'] )['undone'] );
		$this->assertFalse( $this->redeem( $this->venue_show, $sam['code'] )['already_redeemed'], 'Checks in fresh.' );
	}

	public function test_owner_pass_storage_shape(): void {
		$sam  = $this->add_to_venue_list( 'Sam', 'sam@example.com' );
		$pass = RsvpPassesTable::find_by_code( $sam['code'] );
		$this->assertSame( 0, (int) $pass['event_id'] );
		$this->assertSame( 'venue', $pass['owner_type'] );
		$this->assertSame( $this->venue, (int) $pass['owner_term_id'] );
		$this->assertSame( 'sam@example.com', $pass['email'] );
		$this->assertSame( $this->venue_member, (int) $pass['issued_by_user_id'] );
		$this->assertSame( (int) $pass['id'], $sam['member_id'], 'member_id is the pass ID.' );
		$this->assertSame( 'active', $sam['status'] );
		$this->assertSame( 'removed', extrachill_events_owner_list_member_summary( array( 'status' => 'revoked' ) + $pass )['status'], 'A revoked pass still reads `removed` in the ability contract.' );
		$this->assertSame( '13', RsvpPassesTable::SCHEMA_VERSION );
	}

	/** The scan view, fed the one code lookup the verify page does. */
	private function verify_view( string $code, int $user_id, int $event_id = 0 ): ?array {
		return extrachill_events_owner_list_verify_view( RsvpPassesTable::find_by_code( strtoupper( $code ) ), $user_id, $event_id );
	}

	/** Door rows for an event with no guest list page: the standing lists only. */
	private function owner_door_rows( int $event_id ): array {
		return extrachill_events_door_list_guest_rows( $event_id, false );
	}
}
