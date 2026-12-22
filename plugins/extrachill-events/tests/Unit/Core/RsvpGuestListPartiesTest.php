<?php
/**
 * Guest list parties: bands and labels adding names by private link, allotments, door rows and walk-ups (extrachill#1127).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpGuestListPartiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;
	private int $host;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		// The host may set the show up, so may add a walk-up (extrachill#2408).
		$this->host  = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_email'   => 'host@example.com',
				'display_name' => 'Lo-Fi Host',
			)
		);
		$this->event = $this->create_event(
			array(
				'post_title'  => 'Boogie Man After Party',
				'post_author' => $this->host,
			),
			'+3 days'
		);
		extrachill_events_set_perk_password( $this->event, 'boogieman' );
		extrachill_events_set_perk_capacity( $this->event, 3 );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'Extra Chill guest list' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$this->record_locks();
	}

	/**
	 * Invite a party and return its raw token.
	 *
	 * @param string   $name      Party name.
	 * @param int|null $allotment Allotment.
	 * @return string
	 */
	private function invite( string $name = 'Slim S.O.U.L.', ?int $allotment = null ): string {
		$result = extrachill_events_create_guest_list_party( $this->event, $name, 'mgmt@example.com', $allotment, $this->host );
		$this->assertIsArray( $result );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $result['invite_url'], $m ) );
		return $m[1];
	}

	public function test_allotments_are_off_by_default(): void {
		$this->assertFalse( extrachill_events_guest_list_allotments_enabled( $this->event ) );

		extrachill_events_set_guest_list_allotments( $this->event, true );
		$this->assertTrue( extrachill_events_guest_list_allotments_enabled( $this->event ) );
		extrachill_events_set_guest_list_allotments( $this->event, false );
		$this->assertFalse( extrachill_events_guest_list_allotments_enabled( $this->event ) );
	}

	public function test_invite_emails_a_private_link_and_stores_only_its_hash(): void {
		$token = $this->invite();

		$this->assertCount( 1, $this->party_rows( $this->event ) );
		$party = $this->party_rows( $this->event )[0];
		$this->assertSame( 'Slim S.O.U.L.', $party['name'] );
		$this->assertSame( $this->host, $party['created_by_user_id'] );
		$this->assertNull( $party['allotment'], 'No allotment unless the host gives one.' );
		$this->assertSame( GuestListPartiesTable::hash_token( $token ), $party['token_hash'] );
		$this->assertStringNotContainsString( $token, serialize( $this->party_rows( $this->event ) ), 'The raw token is never stored.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test-only flattening.

		$sent = $this->queued_mail;
		$this->assertCount( 1, $sent );
		$this->assertSame( 'mgmt@example.com', $sent[0]['to'] );
		$this->assertStringContainsString( $token, $sent[0]['context']['cta_url'] );
	}

	public function test_invite_needs_a_name_an_email_and_a_guest_list(): void {
		$this->assertSame( 'party_name_required', extrachill_events_create_guest_list_party( $this->event, '  ', 'a@example.com' )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_events_create_guest_list_party( $this->event, 'Band', '' )->get_error_code() );

		extrachill_events_set_perk_password( $this->event, '' );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_create_guest_list_party( $this->event, 'Band', 'a@example.com' )->get_error_code() );
		$this->assertSame( array(), $this->party_rows( $this->event ) );
	}

	public function test_allotments_off_uses_overall_capacity_only(): void {
		// An allotment stored while allotments are off is ignored.
		$token = $this->invite( 'Slim S.O.U.L.', 1 );

		$first = extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		$this->assertSame( 'Jake', $first['name'] );
		$this->assertNull( $first['party_spots_left'] );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Amy' ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Rae' ) );

		$this->assertSame( 'guest_list_full', extrachill_events_party_add_guest_list_name( $token, 'Late' )->get_error_code(), 'The event capacity (3) is the only bound.' );
		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( $this->event, 'Host comp', '', $this->host )->get_error_code(), 'Band names share the spots with host comps.' );
		$this->assertCount( 3, $this->pass_rows( $this->event ) );
	}

	public function test_allotments_off_with_unlimited_capacity_never_caps_a_band(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		$token = $this->invite();

		foreach ( range( 1, 6 ) as $n ) {
			$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Guest ' . $n ) );
		}
		$this->assertSame( array(), $this->locks, 'Nothing to count, so no lock.' );
	}

	public function test_allotment_cap_is_enforced_when_on(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_set_guest_list_allotments( $this->event, true );

		$this->assertSame( 'allotment_required', extrachill_events_create_guest_list_party( $this->event, 'Band', 'a@example.com' )->get_error_code() );

		$slim  = $this->invite( 'Slim S.O.U.L.', 2 );
		$other = $this->invite( 'Druzin Mgmt', 1 );

		$this->assertSame( 1, extrachill_events_party_add_guest_list_name( $slim, 'Jake' )['party_spots_left'] );
		$this->assertSame( 0, extrachill_events_party_add_guest_list_name( $slim, 'Amy' )['party_spots_left'] );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $slim, 'Rae' )->get_error_code() );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $other, 'Sam' ), 'Each party has its own cap.' );
		$this->assertCount( 3, $this->pass_rows( $this->event ) );

		// Locked count-and-issue for every capped add.
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->locks );

		// Raising the allotment opens a spot; removing a name gives one back.
		$slim_id = (int) $this->party_rows( $this->event )[0]['id'];
		$this->assertSame( 1, extrachill_events_set_guest_list_party_allotment( $this->event, $slim_id, 3 )['spots_left'] );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $slim, 'Rae' ) );
		$jake = $this->pass_rows( $this->event )[0]['code'];
		$this->assertTrue( extrachill_events_party_remove_guest_list_name( $slim, $jake )['removed'] );
		$this->assertSame( 1, extrachill_events_list_guest_list_parties( $this->event )['parties'][0]['spots_left'] );

		// The door reads each band's spots for "N of M in" (extrachill#2389).
		$spots = array();
		foreach ( extrachill_events_door_list_guest_rows( $this->event ) as $row ) {
			$spots[ $row['source'] ] = $row['party_spots'];
		}
		$this->assertSame( 3, $spots['Slim S.O.U.L.'] );
		$this->assertSame( 1, $spots['Druzin Mgmt'] );
	}

	public function test_effective_allotment_math(): void {
		$this->assertNull( GuestListPartiesTable::effective_allotment( array() ), 'No allotment of any kind.' );
		$this->assertSame( 8, GuestListPartiesTable::effective_allotment( array( 'member_count' => 4, 'spots_per_member' => 2 ) ), '4 members x 2 spots.' );
		$this->assertSame( 8, GuestListPartiesTable::effective_allotment( array( 'member_count' => '4', 'spots_per_member' => '2' ) ), 'Database strings count the same.' );
		$this->assertSame( 3, GuestListPartiesTable::effective_allotment( array( 'allotment' => 3, 'member_count' => 4, 'spots_per_member' => 2 ) ), 'An explicit allotment overrides the per-member math.' );
		$this->assertSame( 0, GuestListPartiesTable::effective_allotment( array( 'allotment' => 0, 'member_count' => 4, 'spots_per_member' => 2 ) ), 'An explicit 0 still overrides.' );
		$this->assertNull( GuestListPartiesTable::effective_allotment( array( 'member_count' => 4 ) ), 'Members alone give no allotment.' );
		$this->assertNull( GuestListPartiesTable::effective_allotment( array( 'member_count' => 4, 'spots_per_member' => null ) ) );
		$this->assertSame( 0, GuestListPartiesTable::effective_allotment( array( 'member_count' => 0, 'spots_per_member' => 2 ) ) );
	}

	public function test_spots_per_member_caps_the_band(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_set_guest_list_allotments( $this->event, true );

		// Members x spots per member stands in for the required allotment.
		$this->assertSame( 'allotment_required', extrachill_events_create_guest_list_party( $this->event, 'Band', 'a@example.com', null, $this->host, array( 'member_count' => 3 ) )->get_error_code() );
		$this->assertSame( 'invalid_per_member', extrachill_events_create_guest_list_party( $this->event, 'Band', 'a@example.com', null, $this->host, array( 'member_count' => -1, 'spots_per_member' => 2 ) )->get_error_code() );
		$this->assertSame( array(), $this->party_rows( $this->event ) );

		$created = extrachill_events_create_guest_list_party( $this->event, 'SUSTO', 'band@example.com', null, $this->host, array( 'member_count' => 2, 'spots_per_member' => 2 ) );
		$this->assertSame( 4, $created['allotment'] );
		$this->assertSame( 2, $created['member_count'] );
		$this->assertSame( 2, $created['spots_per_member'] );
		$this->assertNull( $this->party_rows( $this->event )[0]['allotment'], 'No explicit allotment is stored.' );
		$this->assertStringContainsString( 'You have 4 spots.', $this->queued_mail[0]['context']['body_html'] );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $created['invite_url'], $m ) );
		$token = $m[1];

		foreach ( array( 3, 2, 1, 0 ) as $left ) {
			$this->assertSame( $left, extrachill_events_party_add_guest_list_name( $token, 'Guest ' . $left )['party_spots_left'] );
		}
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Fifth' )->get_error_code() );
		$this->assertCount( 4, $this->pass_rows( $this->event ) );

		$party_id = (int) $this->party_rows( $this->event )[0]['id'];
		$summary  = extrachill_events_list_guest_list_parties( $this->event )['parties'][0];
		$this->assertSame( array( 4, null, 2, 2, 0 ), array( $summary['allotment'], $summary['set_allotment'], $summary['member_count'], $summary['spots_per_member'], $summary['spots_left'] ) );

		// One more member opens two spots.
		$summary = extrachill_events_set_guest_list_party_limits( $this->event, $party_id, array( 'member_count' => 3 ) );
		$this->assertSame( array( 6, 2 ), array( $summary['allotment'], $summary['spots_left'] ) );

		// An explicit allotment overrides; clearing it falls back to the per-member math.
		$summary = extrachill_events_set_guest_list_party_limits( $this->event, $party_id, array( 'allotment' => 5 ) );
		$this->assertSame( array( 5, 5, 3, 1 ), array( $summary['allotment'], $summary['set_allotment'], $summary['member_count'], $summary['spots_left'] ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Fifth' ) );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Sixth' )->get_error_code() );

		$summary = extrachill_events_set_guest_list_party_limits( $this->event, $party_id, array( 'allotment' => null ) );
		$this->assertSame( array( 6, null, 1 ), array( $summary['allotment'], $summary['set_allotment'], $summary['spots_left'] ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Sixth' ) );

		// Clearing spots per member with no allotment fails closed.
		extrachill_events_set_guest_list_party_limits( $this->event, $party_id, array( 'spots_per_member' => null ) );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Seventh' )->get_error_code() );
		$this->assertSame( 'invalid_per_member', extrachill_events_set_guest_list_party_limits( $this->event, $party_id, array( 'spots_per_member' => -2 ) )->get_error_code() );
	}

	public function test_per_member_allotment_is_enforced_under_the_lock_and_grows_on_approval(): void {
		extrachill_events_set_guest_list_allotments( $this->event, true );
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_create_guest_list_party( $this->event, 'Little Stranger', 'band@example.com', null, $this->host, array( 'member_count' => 1, 'spots_per_member' => 1 ) );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];
		$cap      = extrachill_events_guest_list_party_cap( $this->event, $this->party_rows( $this->event )[0] );
		$this->assertSame( 1, $cap );

		$this->assertNotNull( RsvpPassesTable::issue_anonymous( $this->event, 0, 'Jake', 0, $party_id, $cap ) );
		$this->assertNull( RsvpPassesTable::issue_anonymous( $this->event, 0, 'Amy', 0, $party_id, $cap ), 'The per-member cap holds under the lock.' );

		// Granting more spots grows from the per-member allotment, not from zero.
		$this->assertTrue( GuestListPartiesTable::set_spot_request( $this->event, $party_id, 2, '' ) );
		$this->assertTrue( GuestListPartiesTable::close_spot_request( $this->event, $party_id, 2, $this->host ) );
		$this->assertSame( 3, (int) $this->party_rows( $this->event )[0]['allotment'] );
	}

	public function test_allotment_is_enforced_by_the_table_under_the_lock(): void {
		extrachill_events_set_guest_list_allotments( $this->event, true );
		$this->invite( 'Slim S.O.U.L.', 1 );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$this->assertNotNull( RsvpPassesTable::issue_anonymous( $this->event, 0, 'Jake', 0, $party_id, 1 ) );
		$this->assertNull( RsvpPassesTable::issue_anonymous( $this->event, 0, 'Amy', 0, $party_id, 1 ), 'A racing add past the pre-check still stops at the cap.' );
		$this->assertSame( $party_id, $this->pass_rows( $this->event )[0]['party_id'] );
	}

	public function test_turning_allotments_on_fails_closed_for_parties_without_one(): void {
		$token = $this->invite();
		extrachill_events_set_guest_list_allotments( $this->event, true );

		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Jake' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_revoked_token_is_rejected_and_existing_names_stay(): void {
		$token = $this->invite();
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$revoked = extrachill_events_revoke_guest_list_party( $this->event, $party_id );
		$this->assertTrue( $revoked['revoked'] );
		$this->assertSame( 1, $revoked['kept_guests'] );

		$this->assertSame( 'invite_revoked', extrachill_events_party_add_guest_list_name( $token, 'Amy' )->get_error_code() );
		$this->assertSame( 'invite_revoked', extrachill_events_party_remove_guest_list_name( $token, $this->pass_rows( $this->event )[0]['code'] )->get_error_code() );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
		$this->assertSame( 'active', $this->pass_rows( $this->event )[0]['status'], 'Revoking keeps names already on the list.' );

		// The host still removes them one by one.
		$this->assertTrue( extrachill_events_remove_guest_list_name( $this->event, $this->pass_rows( $this->event )[0]['code'] )['removed'] );
		$this->assertSame( 'party_not_revocable', extrachill_events_revoke_guest_list_party( $this->event, $party_id )->get_error_code() );
	}

	public function test_invalid_tokens_are_rejected_without_writing(): void {
		$this->invite();

		foreach ( array( '', 'nope', str_repeat( 'a', 64 ), str_repeat( 'g', 64 ) ) as $bad ) {
			$this->assertSame( 'invalid_invite', extrachill_events_party_add_guest_list_name( $bad, 'Jake' )->get_error_code(), "Token '{$bad}' is rejected." );
		}
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_revoking_another_events_party_is_refused(): void {
		$this->invite();
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$this->assertSame( 'party_not_revocable', extrachill_events_revoke_guest_list_party( PHP_INT_MAX, $party_id )->get_error_code() );
		$this->assertSame( 'party_not_found', extrachill_events_set_guest_list_party_allotment( PHP_INT_MAX, $party_id, 4 )->get_error_code() );
		$this->assertSame( 'active', $this->party_rows( $this->event )[0]['status'] );
	}

	public function test_a_party_only_removes_its_own_guests(): void {
		$slim  = $this->invite( 'Slim S.O.U.L.' );
		$other = $this->invite( 'Druzin Mgmt' );
		extrachill_events_party_add_guest_list_name( $slim, 'Jake' );
		$host_comp = extrachill_events_add_guest_list_name( $this->event, 'Comp', '', $this->host );

		$this->assertSame( 'guest_not_removable', extrachill_events_party_remove_guest_list_name( $other, $this->pass_rows( $this->event )[0]['code'] )->get_error_code() );
		$this->assertSame( 'guest_not_removable', extrachill_events_party_remove_guest_list_name( $slim, $host_comp['code'] )->get_error_code() );
		$this->assertSame( array( 'active', 'active' ), array_column( $this->pass_rows( $this->event ), 'status' ) );

		$this->assertCount( 1, extrachill_events_guest_list_party_passes( $this->party_rows( $this->event )[0] ) );
		$this->assertCount( 0, extrachill_events_guest_list_party_passes( $this->party_rows( $this->event )[1] ) );
	}

	public function test_door_list_shows_each_guests_source(): void {
		$token = $this->invite( 'Slim S.O.U.L.' );
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_add_guest_list_name( $this->event, 'Comp', '', $this->host );
		extrachill_events_issue_guest_list_pass( $this->event, 'boogieman', 'Walk-up' );

		$rows = extrachill_events_door_list_guest_rows( $this->event );

		$this->assertSame( array( 'Jake (Slim S.O.U.L.)', 'Comp', 'Walk-up' ), array_column( $rows, 'label' ) );
		$this->assertSame( array( 'Slim S.O.U.L.', '', '' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( null, null, null ), array_column( $rows, 'party_spots' ), 'Allotments off: the door counts the band\'s names, not spots (extrachill#2389).' );
		$this->assertSame( array( '', 'Lo-Fi Host', '' ), array_column( $rows, 'added_by' ), 'Host comps keep "Added by".' );

		// The verify page resolves the same source from the pass row.
		$this->assertSame( 'Slim S.O.U.L.', extrachill_events_guest_list_pass_party_name( $this->pass_rows( $this->event )[0] ) );
		$this->assertSame( '', extrachill_events_guest_list_pass_party_name( $this->pass_rows( $this->event )[1] ) );
	}

	public function test_door_list_drops_removed_guests_but_keeps_checked_in_ones(): void {
		$token = $this->invite();
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_party_add_guest_list_name( $token, 'Amy' );
		RsvpPassesTable::redeem_by_code( $this->event, $this->pass_rows( $this->event )[0]['code'], $this->host );
		extrachill_events_party_remove_guest_list_name( $token, $this->pass_rows( $this->event )[1]['code'] );

		$rows = extrachill_events_door_list_guest_rows( $this->event );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'redeemed', $rows[0]['status'] );
		$this->assertSame( 'Jake (Slim S.O.U.L.)', $rows[0]['label'] );
	}

	public function test_ticket_buyers_are_on_the_door_even_without_a_guest_list(): void {
		// A ticket pass has no account, only the buyer's name and the order (extrachill#1702).
		$this->assertNotWPError( RsvpPassesTable::issue_tickets( $this->event, 2, 0, 0, 'Pat Buyer', 'key-1', 'order-1', 'pi_1' ) );
		extrachill_events_add_guest_list_name( $this->event, 'Comp', '', $this->host );

		$rows = extrachill_events_door_list_guest_rows( $this->event );
		$this->assertSame( array( 'Ticket · Pat Buyer', 'Ticket · Pat Buyer', 'Comp' ), array_column( $rows, 'label' ) );
		$this->assertSame( array( 'order-1', 'order-1', null ), array_column( $rows, 'order_reference' ), 'The door template distinguishes order-backed passes from comps by nullability.' );
	}

	public function test_turning_the_guest_list_off_keeps_every_name_on_the_door_and_checking_in(): void {
		// A night's list: a host comp with a plus-one, a band's guest, a
		// password claim, a Wholly Ticket import and a paid ticket.
		$token = $this->invite( 'Slim S.O.U.L.', 10 );
		extrachill_events_set_perk_capacity( $this->event, 20 );
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Comp', 1, '', $this->host );
		extrachill_events_issue_guest_list_pass( $this->event, 'boogieman', 'Walk-up' );
		$this->assertSame( 'added', RsvpPassesTable::import_external_pass( $this->event, 'Wholly Buyer', 'wholly_ticket:1', $this->host, 'Wholly Ticket' ) );
		$this->assertNotWPError( RsvpPassesTable::issue_tickets( $this->event, 1, 0, 0, 'Pat Buyer', 'key-1', 'order-1', 'pi_1' ) );
		$before = extrachill_events_door_list_guest_rows( $this->event );
		$this->assertCount( 6, $before );

		// Setup → Turn off, mid-night (extrachill#2386).
		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );

		$after = extrachill_events_door_list_guest_rows( $this->event );
		$this->assertSame( array_column( $before, 'code' ), array_column( $after, 'code' ), 'Every name stays on the door list.' );

		// Check-in keeps working for a name added before the switch.
		$comp = $after[ array_search( 'Comp', array_column( $after, 'guest_name' ), true ) ];
		$this->assertIsArray( RsvpPassesTable::redeem_by_code( $this->event, $comp['code'], $this->host ) );
		$this->assertContains( 'redeemed', array_column( extrachill_events_door_list_guest_rows( $this->event ), 'status' ), 'The check-in shows on the door.' );

		// Off only stops new names: host adds, band adds and claims.
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_name( $this->event, 'Late', '', $this->host )->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_party_add_guest_list_name( $token, 'Late Band Guest' ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_issue_guest_list_pass( $this->event, 'boogieman', 'Late Claim' ) );
		$this->assertCount( 6, extrachill_events_door_list_guest_rows( $this->event ) );
	}

	public function test_door_template_renders_the_label(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.
		$rows   = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/core/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.

		// Guest rows always carry `label`; attendee rows fall back to their
		// account display name (extrachill#1757 normalized the door row shape).
		$this->assertStringContainsString( "\$row['label']         = (string) ( \$row['label'] ?? \$row['display_name'] ?? '' );", $rows );
		// The host screen row's first line is the name alone; the source
		// (band or vendor) and Added by move to a small second line (extrachill#2221).
		$this->assertStringContainsString( "(string) ( \$row['door_name'] ?? \$row['label'] );", $rows );
		$this->assertStringContainsString( "esc_html( (string) \$door_row['name'] )", $source );
		$this->assertStringContainsString( 'extrachill_events_door_row_meta( $door_row )', $source );
		$this->assertStringContainsString( 'Added by %s', $rows );

		// One source only (extrachill#2231): the band or vendor wins over Added by.
		$this->assertSame(
			'Slim S.O.U.L.',
			extrachill_events_door_row_meta(
				array(
					'source'   => 'Slim S.O.U.L.',
					'added_by' => 'Gardner',
				)
			),
			'A band\'s guest shows the band, not who added them.'
		);
		$this->assertSame( 'Added by Gardner', extrachill_events_door_row_meta( array( 'added_by' => 'Gardner' ) ), 'Only hand-added names say who added them.' );
		$this->assertSame( '', extrachill_events_door_row_meta( array( 'source' => 'Venue list', 'owner_list' => true ) ), 'Standing-list names already carry their list.' );
		$this->assertSame( 'Wholly Ticket', extrachill_events_door_row_meta( array( 'source' => 'Wholly Ticket', 'door_list' => 'Wholly Ticket', 'added_by' => 'Gardner' ) ), 'An imported buyer shows the vendor.' );
	}

	/**
	 * An owner or manager adds a walk-up and checks them in at once
	 * (extrachill#2392, #2408): recorded as "Walk-up, added by <name>".
	 */
	public function test_door_walk_up_is_added_checked_in_and_recorded_with_the_staffer(): void {
		$result = extrachill_events_add_door_walk_up( $this->event, '  Walk   Up Wendy ', $this->host );

		$this->assertIsArray( $result );
		$this->assertSame( 'Walk Up Wendy', $result['name'] );
		$this->assertTrue( $result['walk_up'] );
		$this->assertTrue( $result['checked_in'], 'The walk-up is checked in in the same tap.' );
		$this->assertNotSame( '', $result['redeemed_at'] );

		$this->assertCount( 1, $this->pass_rows( $this->event ) );
		$pass = $this->pass_rows( $this->event )[0];
		$this->assertSame( 'redeemed', $pass['status'] );
		$this->assertSame( $this->host, $pass['issued_by_user_id'], 'The staffer who added them is recorded.' );
		$this->assertTrue( RsvpPassesTable::is_walk_up( $pass ) );
		$this->assertFalse( RsvpPassesTable::is_photo_import( $pass ) );

		$rows = extrachill_events_door_list_guest_rows( $this->event );
		$this->assertCount( 1, $rows );
		$this->assertTrue( $rows[0]['walk_up'] );
		$this->assertSame( 'Lo-Fi Host', $rows[0]['added_by'] );
		$this->assertSame( '', $rows[0]['source'], 'A walk-up is not a band guest or a vendor import.' );
		$this->assertSame( 'guest_list', $rows[0]['source_kind'], 'Walk-ups sit in the guest list section.' );
		$this->assertSame( 'Walk-up, added by Lo-Fi Host', extrachill_events_door_row_meta( $rows[0] ) );
	}

	/**
	 * Door staff may work the door but not set the show up, so a walk-up is
	 * refused with a 403 and nothing is written (extrachill#2408).
	 */
	public function test_door_staff_cannot_add_a_walk_up(): void {
		$this->assertTrue( extrachill_events_user_can_manage_event( $this->host, $this->event ), 'Still works the door.' );
		add_filter( 'extrachill_events_user_can_set_up_event', '__return_false' );

		$result = extrachill_events_add_door_walk_up( $this->event, 'Talked Their Way In', $this->host );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'walk_up_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->pass_rows( $this->event ), 'Nothing is written.' );

		// A user with no rights on the show at all is refused the same way.
		$this->assertSame( 'walk_up_forbidden', extrachill_events_add_door_walk_up( $this->event, 'Stranger', PHP_INT_MAX )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	/** The owner approved them, so neither a full list nor the guest list switch blocks a walk-up. */
	public function test_door_walk_up_works_on_a_full_list_and_with_the_guest_list_off(): void {
		extrachill_events_set_perk_capacity( $this->event, 1 );
		$this->assertIsArray( extrachill_events_add_guest_list_name( $this->event, 'Comp', '', $this->host ) );
		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( $this->event, 'Late', '', $this->host )->get_error_code() );

		$this->assertTrue( extrachill_events_add_door_walk_up( $this->event, 'Walk Up Wendy', $this->host )['checked_in'], 'The owner approved them: no spot cap.' );

		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertTrue( extrachill_events_add_door_walk_up( $this->event, 'Walk Up Will', $this->host )['checked_in'], 'Ticket-only shows take walk-ups too.' );

		$this->assertEqualsCanonicalizing(
			array( 'Comp', 'Walk Up Wendy', 'Walk Up Will' ),
			array_column( extrachill_events_door_list_guest_rows( $this->event ), 'guest_name' ),
			'With the guest list off, walk-ups and every name already added stay on the door (extrachill#2386).'
		);
	}

	/** A blank name or an unknown event adds nothing. */
	public function test_door_walk_up_needs_a_name_and_a_real_event(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_add_door_walk_up( $this->event, '   ', $this->host )->get_error_code() );
		$this->assertSame( 'event_not_found', extrachill_events_add_door_walk_up( PHP_INT_MAX, 'Walk Up Wendy', $this->host )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}
}
