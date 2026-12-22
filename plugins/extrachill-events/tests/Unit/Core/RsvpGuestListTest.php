<?php
/**
 * Guest lists: password claims, capacity, host adds, plus-ones, bulk adds, removal and renames (#1034).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpGuestListTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private const PASSWORD = 'boogieman';

	private int $event;

	/** @var array<int,int> Account IDs, from 1. */
	private array $users = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		$this->record_ability( 'extrachill/resolve-account-by-email' );
		$this->users = array( 1 => $this->create_user(), 2 => $this->create_user(), 3 => $this->create_user(), 7 => $this->create_user() );
		$this->event = $this->create_event( array( 'post_title' => 'DRUZIN (Official Boogieman Fest After Party)' ), '+3 days' );
		extrachill_events_set_perk_password( $this->event, self::PASSWORD );
		extrachill_events_set_perk_capacity( $this->event, 2 );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'Extra Chill guest list' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$this->record_locks();
	}

	private function guest( string $email, string $password = self::PASSWORD ) {
		return extrachill_events_guest_rsvp( $this->event, $email, array(), $password );
	}

	/** The display name must not occupy WordPress's post-slug query arg. */
	public function test_named_pass_link_uses_a_non_reserved_query_arg(): void {
		$url = extrachill_events_guest_list_pass_link( $this->event, 'ABCDE-FGH2J-K3LMN', 'Sam' );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );
		unset( $args['data_machine_events'] ); // The event itself, under plain permalinks.

		$this->assertSame(
			array(
				'pass'  => 'ABCDE-FGH2J-K3LMN',
				'guest' => 'Sam',
			),
			$args
		);
	}

	public function test_password_is_stored_hashed_never_plaintext(): void {
		$stored = get_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_PASSWORD_META, true );

		$this->assertNotSame( self::PASSWORD, $stored );
		$this->assertTrue( extrachill_events_perk_password_required( $this->event ) );
		$this->assertTrue( extrachill_events_perk_check_password( $this->event, self::PASSWORD ) );
		$this->assertFalse( extrachill_events_perk_check_password( $this->event, 'wrong' ) );
		$this->assertFalse( extrachill_events_perk_check_password( $this->event, '' ) );
	}

	public function test_clearing_password_opens_the_list(): void {
		extrachill_events_set_perk_password( $this->event, '' );

		$this->assertFalse( extrachill_events_perk_password_required( $this->event ) );
		$this->assertTrue( extrachill_events_perk_check_password( $this->event, '' ) );
	}

	public function test_table_stops_issuing_at_capacity(): void {
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[1], 2 ) );
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[2], 2 ) );
		$this->assertNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[3], 2 ) );

		// A holder still gets their pass back on a full list.
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[1], 2 ) );
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->locks );
	}

	public function test_redeemed_counts_and_revoked_frees_a_spot(): void {
		$this->seed_pass( $this->event, $this->users[1], 'redeemed' );
		$this->seed_pass( $this->event, $this->users[2], 'revoked' );

		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[3], 2 ) );
		$this->assertNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[2], 2 ) );
		$this->assertSame(
			array(
				'claimed'    => 2,
				'checked_in' => 1,
			),
			RsvpPassesTable::count_for_event( $this->event )
		);
	}

	public function test_no_lock_means_no_pass(): void {
		$this->record_locks( 0 );

		$this->assertNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[1], 2 ) );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_unlimited_capacity_skips_the_lock(): void {
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( $this->event, $this->users[1] ) );
		$this->assertSame( array(), $this->locks );
	}

	public function test_guest_with_password_gets_a_pass(): void {
		$this->assertSame( array( 'status' => 'rsvped' ), $this->guest( 'a@example.com' ) );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
		$this->assertCount( 1, $this->queued_mail );
	}

	public function test_wrong_or_missing_password_is_rejected_before_any_account_work(): void {
		$this->assertSame( 'invalid_password', $this->guest( 'a@example.com', 'nope' )->get_error_code() );
		$this->assertSame( 'invalid_password', $this->guest( 'a@example.com', '' )->get_error_code() );
		$this->assertSame( array(), $this->ability_inputs );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_full_list_rejects_before_any_account_work(): void {
		$this->guest( 'a@example.com' );
		$this->guest( 'b@example.com' );
		$calls = count( $this->ability_inputs );

		$this->assertSame( 'guest_list_full', $this->guest( 'c@example.com' )->get_error_code() );
		$this->assertCount( $calls, $this->ability_inputs );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
	}

	public function test_bare_going_mark_never_issues_on_a_gated_event(): void {
		$this->assertTrue( ec_users_mark_event( $this->users[1], $this->event, get_current_blog_id() ) );

		$this->assertSame( array(), $this->pass_rows( $this->event ) );
		$this->assertSame( array(), $this->queued_mail );
	}

	public function test_backfill_skips_gated_events(): void {
		$this->assertTrue( ec_users_mark_event( $this->users[1], $this->event, get_current_blog_id() ) );
		$this->assertCount( 1, ec_users_get_event_attendees_full( $this->event, get_current_blog_id() ) );

		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( $this->event ) );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_logged_in_claim_returns_the_pass(): void {
		$result = extrachill_events_claim_guest_list_pass( $this->event, $this->users[1], self::PASSWORD );

		$this->assertTrue( $result['issued'] );
		$this->assertSame( 'active', $result['status'] );
		$this->assertSame( $this->pass_rows( $this->event )[0]['code'], $result['code'] );
		$this->assertSame( 'Extra Chill guest list', $result['perk_text'] );
	}

	public function test_already_going_user_can_claim_with_the_password(): void {
		$this->assertTrue( ec_users_mark_event( $this->users[1], $this->event, get_current_blog_id() ) );

		$result = extrachill_events_claim_guest_list_pass( $this->event, $this->users[1], self::PASSWORD );

		$this->assertTrue( $result['issued'] );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
		$this->assertCount( 1, $this->queued_mail );
	}

	public function test_logged_in_claim_needs_the_password_and_a_spot(): void {
		$this->assertSame( 'invalid_password', extrachill_events_claim_guest_list_pass( $this->event, $this->users[1], 'nope' )->get_error_code() );

		extrachill_events_claim_guest_list_pass( $this->event, $this->users[1], self::PASSWORD );
		extrachill_events_claim_guest_list_pass( $this->event, $this->users[2], self::PASSWORD );

		$this->assertSame( 'guest_list_full', extrachill_events_claim_guest_list_pass( $this->event, $this->users[3], self::PASSWORD )->get_error_code() );
		// The holder can still pull their pass up on a full list.
		$this->assertTrue( extrachill_events_claim_guest_list_pass( $this->event, $this->users[1], self::PASSWORD )['issued'] );
	}

	public function test_counts_and_door_summary(): void {
		$this->seed_pass( $this->event, $this->users[1], 'redeemed' );

		$counts = extrachill_events_get_guest_list_counts( $this->event );

		$this->assertSame( 2, $counts['capacity'] );
		$this->assertSame( 1, $counts['spots_left'] );
		$this->assertFalse( $counts['full'] );
		$this->assertSame( '1 of 2 checked in. 1 spot left.', extrachill_events_format_guest_list_count( $counts ) );

		extrachill_events_set_perk_capacity( $this->event, 0 );
		$this->assertNull( extrachill_events_get_guest_list_counts( $this->event )['spots_left'] );
	}

	public function test_guest_list_pass_needs_name_and_password_only(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, '  ' )->get_error_code() );
		$this->assertSame( 'invalid_password', extrachill_events_issue_guest_list_pass( $this->event, 'nope', 'Sarah' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ), 'Rejected requests leave no trace.' );

		$pass = extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' );

		$this->assertSame( 'Sarah', $pass['name'] );
		$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}-[A-Z2-9]{5}-[A-Z2-9]{5}$/', $pass['code'] );
		$this->assertFalse( $pass['emailed'] );
		$this->assertSame( 1, $pass['spots_left'] );
		$this->assertNull( $this->pass_rows( $this->event )[0]['user_id'], 'No account is attached.' );
		$this->assertSame( 'Sarah', $this->pass_rows( $this->event )[0]['guest_name'] );
		$this->assertSame( array(), $this->ability_inputs, 'No account is resolved or created.' );
		$this->assertSame( array(), $this->queued_mail );
	}

	public function test_guest_list_passes_stop_at_capacity_under_the_lock(): void {
		extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'A' );
		extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'B' );

		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'C' )->get_error_code() );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->locks );

		extrachill_events_set_perk_capacity( $this->event, 3 );
		$this->record_locks( 0 );
		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'D' )->get_error_code(), 'Fails closed without the lock.' );
	}

	public function test_guest_list_pass_requires_a_gated_list(): void {
		extrachill_events_set_perk_password( $this->event, '' );

		$this->assertSame( 'guest_list_unavailable', extrachill_events_issue_guest_list_pass( $this->event, '', 'Sarah' )->get_error_code() );
	}

	public function test_guest_list_pass_rejects_a_bad_optional_email(): void {
		$this->assertSame( 'invalid_email', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah', 'not-an-email' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_guest_list_pass_redeems_once_by_code_on_its_own_event(): void {
		$pass = extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' );

		$this->assertSame( 'rsvp_pass_not_found', RsvpPassesTable::redeem_by_code( 999, $pass['code'], 38 )->get_error_code() );

		$first = RsvpPassesTable::redeem_by_code( $this->event, $pass['code'], 38 );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( 38, $first['redeemed_by_user_id'] );

		$this->assertTrue( RsvpPassesTable::redeem_by_code( $this->event, $pass['code'], 38 )['already_redeemed'] );
		$this->assertSame( 1, extrachill_events_get_guest_list_counts( $this->event )['checked_in'] );

		$guests = RsvpPassesTable::list_guest_passes( $this->event );
		$this->assertCount( 1, $guests );
		$this->assertSame( 'redeemed', $guests[0]['status'] );
	}

	public function test_host_adds_a_guest_by_name_without_the_password(): void {
		$pass = extrachill_events_add_guest_list_name( $this->event, '  Jake +1 ', '', 38 );

		$this->assertSame( 'Jake +1', $pass['name'] );
		$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}-[A-Z2-9]{5}-[A-Z2-9]{5}$/', $pass['code'] );
		$this->assertStringContainsString( 'pass=' . rawurlencode( $pass['code'] ), $pass['pass_url'] );
		$this->assertFalse( $pass['emailed'] );
		$this->assertSame( 1, $pass['spots_left'] );
		$this->assertNull( $this->pass_rows( $this->event )[0]['user_id'], 'No account is attached.' );
		$this->assertSame( 38, $this->pass_rows( $this->event )[0]['issued_by_user_id'], 'The door can see who comped the guest.' );
		$this->assertSame( array(), $this->ability_inputs, 'No account is resolved or created.' );
	}

	public function test_password_claims_record_no_host(): void {
		extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' );

		$this->assertNull( $this->pass_rows( $this->event )[0]['issued_by_user_id'] );
	}

	public function test_host_added_guests_share_the_spots_with_password_claims(): void {
		extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' );
		extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );

		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( $this->event, 'Late add', '', 38 )->get_error_code() );
		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Walk-up' )->get_error_code() );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
	}

	public function test_adding_a_guest_needs_a_name_and_a_guest_list(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_add_guest_list_name( $this->event, '  ', '', 38 )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_events_add_guest_list_name( $this->event, 'Jake', 'nope', 38 )->get_error_code() );
		$this->assertSame( 'event_not_found', extrachill_events_add_guest_list_name( 999, 'Jake', '', 38 )->get_error_code() );

		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ), 'Rejected adds leave no trace.' );
	}

	/**
	 * Hosts add names in every mode (extrachill#1246), with no password
	 * involved: host_list, password, and going (no password at all).
	 *
	 * @dataProvider every_mode
	 */
	public function test_adding_a_guest_works_in_every_mode( string $mode, bool $keep_password ): void {
		if ( ! $keep_password ) {
			extrachill_events_set_perk_password( $this->event, '' );
		}
		extrachill_events_set_perk_mode( $this->event, $mode );

		$pass = extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );

		$this->assertIsArray( $pass );
		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function every_mode(): array {
		return array(
			'host_list, no password'  => array( 'host_list', false ),
			'host_list, old password' => array( 'host_list', true ),
			'password'                => array( 'password', true ),
			'going, no password'      => array( 'going', false ),
		);
	}

	public function test_plus_ones_add_the_primary_and_companion_passes_the_typed_form_would(): void {
		extrachill_events_set_perk_capacity( $this->event, 10 );

		$pass = extrachill_events_add_guest_list_name_with_plus_ones( $this->event, '  Jake ', 3, '', 38 );

		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertSame( array( 'Jake +1', 'Jake +2', 'Jake +3' ), array_column( $pass['plus_ones'], 'name' ) );
		$this->assertSame( array( 'Jake', 'Jake +1', 'Jake +2', 'Jake +3' ), array_column( $this->pass_rows( $this->event ), 'guest_name' ) );
		$this->assertSame( array( 38, 38, 38, 38 ), array_map( 'intval', array_column( $this->pass_rows( $this->event ), 'issued_by_user_id' ) ) );
		$this->assertSame( 6, $pass['spots_left'], 'Each plus-one uses a spot.' );
		$this->assertSame( 6, extrachill_events_get_guest_list_counts( $this->event )['spots_left'] );
		foreach ( $pass['plus_ones'] as $companion ) {
			$this->assertStringContainsString( 'pass=' . rawurlencode( $companion['code'] ), $companion['pass_url'] );
		}

		// The door groups the companions under the primary, same as typed names.
		$sorted = extrachill_events_sort_guest_rows(
			array_merge(
				$this->pass_rows( $this->event ),
				array(
					array(
						'guest_name' => 'Jake Adams',
						'pass_id'    => 99,
					),
				)
			)
		);
		$this->assertSame( array( 'Jake', 'Jake +1', 'Jake +2', 'Jake +3', 'Jake Adams' ), array_column( $sorted, 'guest_name' ) );
		$this->assertSame( array( 0, 0, 0, 0, 4 ), array_column( $sorted, 'door_group' ) );
	}

	public function test_no_plus_ones_is_a_plain_add(): void {
		$pass = extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', 0, '', 38 );

		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertSame( array(), $pass['plus_ones'] );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
	}

	public function test_a_party_the_list_cannot_hold_is_refused_whole(): void {
		$error = extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', 2, '', 38 );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'guest_list_full', $error->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ), 'Nothing is issued when the party does not fit.' );
	}

	public function test_a_companion_lost_to_a_race_revokes_the_whole_party(): void {
		extrachill_events_set_perk_capacity( $this->event, 10 );
		$this->record_locks( 2 );

		$error = extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', 3, '', 38 );

		$this->assertSame( 'guest_list_full', $error->get_error_code() );
		$this->assertSame( array( 'revoked', 'revoked' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertSame( 10, extrachill_events_get_guest_list_counts( $this->event )['spots_left'] );
	}

	public function test_plus_ones_are_capped_at_ten_by_default(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );

		$this->assertSame( 10, extrachill_events_guest_list_max_plus_ones( $this->event ) );
		$this->assertSame( 'too_many_plus_ones', extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', 11, '', 38 )->get_error_code() );
		$this->assertSame( 'invalid_plus_ones', extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', -1, '', 38 )->get_error_code() );
		$this->assertCount( 10, extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake', 10, '', 38 )['plus_ones'] );
		$this->assertCount( 11, $this->pass_rows( $this->event ) );
	}

	public function test_a_venue_cap_is_read_as_a_clamped_number(): void {
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( '' ), 'No venue setting means the default.' );
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( false ) );
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( 'lots' ) );
		$this->assertSame( 4, extrachill_events_normalize_max_plus_ones( '4' ) );
		$this->assertSame( 0, extrachill_events_normalize_max_plus_ones( '0' ), 'A venue can turn plus-ones off.' );
		$this->assertSame( 0, extrachill_events_normalize_max_plus_ones( -3 ) );
		$this->assertSame( EXTRACHILL_EVENTS_PLUS_ONES_CEILING, extrachill_events_normalize_max_plus_ones( '500' ) );
	}

	public function test_plus_ones_and_a_typed_plus_one_are_not_combined(): void {
		$error = extrachill_events_add_guest_list_name_with_plus_ones( $this->event, 'Jake +1', 1, '', 38 );

		$this->assertSame( 'plus_one_in_name', $error->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_add_guest_list_name_ability_takes_plus_ones(): void {
		extrachill_events_set_perk_capacity( $this->event, 5 );

		$result = ( new \ExtraChillEvents\Abilities\RsvpPassAbilities() )->add_guest_list_name(
			array(
				'event_id'  => $this->event,
				'name'      => 'Jake',
				'plus_ones' => 2,
			)
		);

		$this->assertSame( 'Jake', $result['name'] );
		$this->assertSame( array( 'Jake +1', 'Jake +2' ), array_column( $result['plus_ones'], 'name' ) );
		$this->assertSame( 2, $result['spots_left'] );

		$plain = ( new \ExtraChillEvents\Abilities\RsvpPassAbilities() )->add_guest_list_name(
			array(
				'event_id' => $this->event,
				'name'     => 'Sam',
			)
		);
		$this->assertSame( array(), $plain['plus_ones'], 'Without plus_ones the ability adds one name, as before.' );
		$this->assertCount( 4, $this->pass_rows( $this->event ) );
	}

	public function test_bulk_add_dedupes_against_the_batch_and_the_list(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_apply_perk_access( $this->event, 'host_list', null, true );
		extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );

		$result = extrachill_events_add_guest_list_names( $this->event, "Jane Doe\n\n jane  doe \nJAKE\nSam\n", 'text', 38 );

		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 2, $result['already_listed'], 'A repeat in the batch and a name already on the list.' );
		$this->assertSame( 0, $result['not_added'] );
		$this->assertSame( array( 'Jane Doe', 'Sam' ), $result['names'] );
		$this->assertSame( array( 'Jake', 'Jane Doe', 'Sam' ), array_column( $this->pass_rows( $this->event ), 'guest_name' ) );
		$this->assertSame( 38, (int) $this->pass_rows( $this->event )[1]['issued_by_user_id'] );

		$again = extrachill_events_add_guest_list_names( $this->event, "Jane Doe\nSam", 'text', 38 );
		$this->assertSame( 0, $again['added'], 'Re-sending the same list adds nothing.' );
	}

	public function test_bulk_add_puts_names_on_a_named_door_list(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );

		$result = extrachill_events_add_guest_list_names( $this->event, "Amy\nJake\nZed", 'text', 38, '  WholyTickets ' );

		$this->assertSame( 'WholyTickets', $result['list'] );
		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 1, $result['already_listed'], 'A name on the guest list is not put on the door twice.' );
		$this->assertSame( '', (string) $this->pass_rows( $this->event )[0]['door_list'], 'A plain add stays on the guest list.' );
		$this->assertSame( array( 'WholyTickets', 'WholyTickets' ), array( $this->pass_rows( $this->event )[1]['door_list'], $this->pass_rows( $this->event )[2]['door_list'] ) );

		extrachill_events_add_guest_list_names( $this->event, 'Sam', 'text', 38, 'Guest list' );
		$this->assertSame( '', (string) $this->pass_rows( $this->event )[3]['door_list'], '"Guest list" is the guest list, not a new list.' );
	}

	/**
	 * A typed or pasted "Name +N" is Name with N + 1 tickets, the same as
	 * the plus-ones dropdown, so partial check-in applies (extrachill#2221).
	 */
	public function test_bulk_add_reads_name_plus_n_as_a_party(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );

		$result = extrachill_events_add_guest_list_names( $this->event, "Aaron Blake +2\nSam\nJo + 1", 'text', 38, 'Wholly Ticket' );

		$this->assertSame( 0, $result['not_added'] );
		$this->assertSame( 0, $result['already_listed'] );
		$this->assertSame( 6, $result['added'], 'Aaron Blake and 2 plus-ones, Sam, Jo and 1 plus-one.' );
		$this->assertSame( array( 'Aaron Blake', 'Aaron Blake +1', 'Aaron Blake +2', 'Sam', 'Jo', 'Jo +1' ), array_column( $this->pass_rows( $this->event ), 'guest_name' ) );
		$this->assertSame( array_fill( 0, 6, 'Wholly Ticket' ), array_column( $this->pass_rows( $this->event ), 'door_list' ), 'The party stays on the chosen list.' );

		// One party at the door: the plus-ones group under the primary.
		$sorted = extrachill_events_sort_guest_rows( array_slice( $this->pass_rows( $this->event ), 0, 3 ) );
		$this->assertSame( array( 0, 0, 0 ), array_column( $sorted, 'door_group' ) );

		// Pasting the same list again adds nothing.
		$again = extrachill_events_add_guest_list_names( $this->event, "Aaron Blake +2\nSam", 'text', 38 );
		$this->assertSame( 0, $again['added'] );
		$this->assertSame( 2, $again['already_listed'] );
		$this->assertCount( 6, $this->pass_rows( $this->event ) );
	}

	public function test_bulk_add_keeps_a_hand_typed_companion_and_plain_names_as_typed(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		extrachill_events_add_guest_list_name( $this->event, 'Mike', '', 38 );

		// "Jake" and "Jake +1" typed by hand, and "Mike +1" for Mike already
		// on the list, stay single companion passes; plain names are untouched.
		$result = extrachill_events_add_guest_list_names( $this->event, "Jake +1\nJake\nMike +1\nBlink 182\nTom+Jerry", 'text', 38 );

		$this->assertSame( 5, $result['added'] );
		$this->assertSame( array( 'Mike', 'Jake +1', 'Jake', 'Mike +1', 'Blink 182', 'Tom+Jerry' ), array_column( $this->pass_rows( $this->event ), 'guest_name' ) );
	}

	public function test_bulk_add_party_over_the_plus_one_cap_or_the_list_is_not_added(): void {
		// Capacity 2 by default: "Aaron +2" needs 3 spots.
		$result = extrachill_events_add_guest_list_names( $this->event, "Sam\nAaron +2\nZed", 'text', 38 );
		$this->assertSame( array( 'Sam', 'Zed' ), $result['names'] );
		$this->assertSame( 1, $result['not_added'] );
		$this->assertSame( array( 'Sam', 'Zed' ), array_column( array_filter( $this->pass_rows( $this->event ), static fn( $row ) => 'active' === $row['status'] ), 'guest_name' ) );

		extrachill_events_set_perk_capacity( $this->event, 0 );
		$over = extrachill_events_add_guest_list_names( $this->event, "Lee +11\nKim", 'text', 38 );
		$this->assertSame( array( 'Kim' ), $over['names'], 'More plus-ones than the venue allows is not added.' );
		$this->assertSame( 1, $over['not_added'] );
	}

	public function test_bulk_add_reads_a_csv_upload(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );

		$result = extrachill_events_add_guest_list_names( $this->event, "Name,Email\n\"Doe, Jane\",jane@example.com\nSam,\n", 'csv', 38 );

		$this->assertSame( array( 'Doe, Jane', 'Sam' ), $result['names'] );
	}

	public function test_bulk_add_stops_at_capacity_and_reports_the_rest(): void {
		$result = extrachill_events_add_guest_list_names( $this->event, "A\nB\nC\nD", 'text', 38 );

		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 2, $result['not_added'] );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
	}

	public function test_bulk_add_needs_names_and_a_guest_list(): void {
		$this->assertSame( 'guest_names_required', extrachill_events_add_guest_list_names( $this->event, "\n  \n", 'text', 38 )->get_error_code() );

		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_names( $this->event, 'Jake', 'text', 38 )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_host_list_refuses_every_self_serve_claim(): void {
		extrachill_events_apply_perk_access( $this->event, 'host_list', null, true );

		$claim = extrachill_events_issue_guest_list_pass( $this->event, '', 'Sarah' );
		$this->assertInstanceOf( WP_Error::class, $claim );
		$this->assertSame( 'guest_list_host_managed', $claim->get_error_code() );

		// Even the old password, had one been kept, claims nothing.
		extrachill_events_set_perk_password( $this->event, self::PASSWORD );
		$this->assertSame( 'guest_list_host_managed', extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_host_list_going_grants_nothing(): void {
		extrachill_events_apply_perk_access( $this->event, 'host_list', null, true );

		$this->assertFalse( extrachill_events_rsvp_pass_may_issue( $this->event, $this->users[7] ) );
		$this->assertTrue( ec_users_mark_event( $this->users[7], $this->event, get_current_blog_id() ) );
		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( $this->event ) );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
		$this->assertSame( array(), $this->queued_mail );
	}

	public function test_password_mode_still_claims_with_the_password(): void {
		$this->assertSame( 'password', extrachill_events_get_perk_mode( $this->event ), 'A legacy password list reads as password mode.' );
		$this->assertSame( 'invalid_password', extrachill_events_issue_guest_list_pass( $this->event, 'nope', 'Sarah' )->get_error_code() );
		$this->assertIsArray( extrachill_events_issue_guest_list_pass( $this->event, self::PASSWORD, 'Sarah' ) );
		$this->assertFalse( extrachill_events_rsvp_pass_may_issue( $this->event, $this->users[7] ), 'Going alone grants no spot on a password list.' );
	}

	public function test_going_mode_still_issues_on_going(): void {
		extrachill_events_apply_perk_access( $this->event, null, null, true );

		$this->assertSame( 'going', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertTrue( extrachill_events_rsvp_pass_may_issue( $this->event, $this->users[7] ) );
		$this->assertTrue( ec_users_mark_event( $this->users[7], $this->event, get_current_blog_id() ) );
		$this->assertCount( 1, $this->pass_rows( $this->event ) );
	}

	public function test_adding_a_guest_with_an_email_sends_the_pass(): void {
		$pass = extrachill_events_add_guest_list_name( $this->event, 'Jake', 'jake@example.com', 38 );

		$this->assertTrue( $pass['emailed'] );
		$this->assertCount( 1, $this->queued_mail );
		$this->assertSame( 'jake@example.com', $this->queued_mail[0]['to'] );
		$this->assertSame( $pass['pass_url'], $this->queued_mail[0]['context']['cta_url'] );
	}

	public function test_removing_a_guest_frees_the_spot(): void {
		$pass = extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );
		extrachill_events_add_guest_list_name( $this->event, 'Amy', '', 38 );

		$result = extrachill_events_remove_guest_list_name( $this->event, strtolower( $pass['code'] ) );

		$this->assertTrue( $result['removed'] );
		$this->assertSame( 1, $result['spots_left'] );
		$this->assertSame( 'revoked', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertSame( 1, extrachill_events_get_guest_list_counts( $this->event )['claimed'] );
		$door = RsvpPassesTable::redeem_by_code( $this->event, $pass['code'], 38 );
		$this->assertSame( 'rsvp_pass_revoked', $door->get_error_code(), 'A removed guest does not get in.' );
		$this->assertStringContainsString( 'Not on the list', $door->get_error_message() );
	}

	public function test_removing_a_paid_pass_requires_a_refund_and_leaves_it_active(): void {
		$this->assertNotWPError( RsvpPassesTable::issue_tickets( $this->event, 1, 0, 0, 'Pat Buyer', 'key-1', 'order-1', 'payment-1' ) );
		$original = $this->pass_rows( $this->event )[0];
		$this->assertSame( array( 'order-1', 'active' ), array( $original['order_reference'], $original['status'] ) );

		$result = extrachill_events_remove_guest_list_name( $this->event, ' ' . strtolower( $original['code'] ) . ' ' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'paid_ticket_not_removable', $result->get_error_code() );
		$this->assertStringContainsString( 'refund', $result->get_error_message() );
		$this->assertSame( $original, $this->pass_rows( $this->event )[0] );

		// The write itself must reject paid passes, even without the service check.
		$this->assertFalse( RsvpPassesTable::revoke_by_code( $this->event, $original['code'] ) );
		$this->assertSame( $original, $this->pass_rows( $this->event )[0] );
	}

	public function test_removing_never_undoes_a_check_in_or_touches_other_events_or_accounts(): void {
		$pass = extrachill_events_add_guest_list_name( $this->event, 'Jake', '', 38 );
		RsvpPassesTable::redeem_by_code( $this->event, $pass['code'], 38 );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( $this->event, $pass['code'] )->get_error_code() );
		$this->assertSame( 'redeemed', $this->pass_rows( $this->event )[0]['status'] );

		$other = extrachill_events_add_guest_list_name( $this->event, 'Amy', '', 38 );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( 999, $other['code'] )->get_error_code() );

		$account_code = $this->seed_pass( $this->event, $this->users[7] );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( $this->event, $account_code )->get_error_code(), 'Account passes are revoked by un-RSVPing, not here.' );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( $this->event, '' )->get_error_code() );
	}
	public function test_naming_the_rest_renames_passes_still_out_and_keeps_their_codes(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		$mike  = extrachill_events_add_guest_list_name( $this->event, 'Mike', '', 38 );
		$plus1 = extrachill_events_add_guest_list_name( $this->event, 'Mike +1', '', 38 );
		$plus2 = extrachill_events_add_guest_list_name( $this->event, 'Mike +2', '', 38 );
		RsvpPassesTable::redeem_by_code( $this->event, $mike['code'], 38 );

		$result = extrachill_events_rename_guest_list_passes(
			$this->event,
			array(
				array(
					'code' => strtolower( $plus1['code'] ),
					'name' => '  Sarah   Jones ',
				),
				array(
					'code' => $plus2['code'],
					'name' => '',
				),
			)
		);

		$this->assertSame( 1, $result['renamed'] );
		$this->assertSame( 1, $result['skipped'], 'A blank name leaves the pass as it was.' );
		$this->assertSame( array( $plus1['code'] => 'Sarah Jones' ), $result['names'] );
		$this->assertSame( 'Sarah Jones', $this->pass_rows( $this->event )[1]['guest_name'] );
		$this->assertSame( 'Mike +2', $this->pass_rows( $this->event )[2]['guest_name'] );
		$this->assertSame( 'active', $this->pass_rows( $this->event )[1]['status'], 'Renaming never checks anyone in.' );
		$this->assertSame( 3, extrachill_events_get_guest_list_counts( $this->event )['claimed'], 'Same spots held.' );

		$door = RsvpPassesTable::redeem_by_code( $this->event, $plus1['code'], 38 );
		$this->assertFalse( $door['already_redeemed'], 'The named guest checks in on their own with the same code.' );
	}

	public function test_naming_the_rest_skips_checked_in_account_and_other_event_passes(): void {
		extrachill_events_set_perk_capacity( $this->event, 0 );
		$mike = extrachill_events_add_guest_list_name( $this->event, 'Mike', '', 38 );
		RsvpPassesTable::redeem_by_code( $this->event, $mike['code'], 38 );
		$account_code = $this->seed_pass( $this->event, $this->users[7] );

		$result = extrachill_events_rename_guest_list_passes(
			999,
			array()
		);
		$this->assertSame( 0, $result['renamed'] );

		$result = extrachill_events_rename_guest_list_passes(
			$this->event,
			array(
				array(
					'code' => $mike['code'],
					'name' => 'Someone Else',
				),
				array(
					'code' => $account_code,
					'name' => 'Someone Else',
				),
				array(
					'code' => 'NOPE',
					'name' => 'Someone Else',
				),
			)
		);

		$this->assertSame( 0, $result['renamed'] );
		$this->assertSame( 3, $result['skipped'] );
		$this->assertSame( 'Mike', $this->pass_rows( $this->event )[0]['guest_name'], 'A checked-in name stays as it was.' );
		$this->assertNull( $this->pass_rows( $this->event )[1]['guest_name'], 'Account passes are never renamed.' );

		$other = extrachill_events_add_guest_list_name( $this->event, 'Amy', '', 38 );
		$this->assertSame(
			0,
			extrachill_events_rename_guest_list_passes(
				999,
				array(
					array(
						'code' => $other['code'],
						'name' => 'Hijack',
					),
				)
			)['renamed'],
			'A code from another event is not renamed.'
		);
		$this->assertSame( 'Amy', $this->pass_rows( $this->event )[2]['guest_name'] );
	}
}
