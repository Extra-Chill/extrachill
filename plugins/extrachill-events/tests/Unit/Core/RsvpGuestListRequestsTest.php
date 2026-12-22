<?php
/**
 * Band spot requests and submitted lists, decided by the venue (extrachill#1129).
 *
 * Covers: a pending (submitted) name never redeems and holds no spot;
 * approving a list activates it under the capacity lock; denying keeps
 * it dead; only event managers decide; approving a "more spots" ask grows
 * the allotment; an uninvited request is inert until the venue accepts it
 * (then it is a normal party with a mailed link); and the public form's
 * guards (required email, one open request per email, rate limits).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpGuestListRequestsTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private const REQUESTER_IP = '203.0.113.9';

	private bool $had_object_cache = false;
	private int $stranger;
	private int $event;
	private int $host;

	public function set_up(): void {
		$this->set_up_events_site();
		// The request limiter refuses everyone without a persistent cache; count in the test's own cache.
		$this->had_object_cache = (bool) wp_using_ext_object_cache( true );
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
		extrachill_events_set_perk_capacity( $this->event, 10 );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'Extra Chill guest list' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$this->stranger = $this->create_user();
	}

	public function tear_down(): void {
		wp_using_ext_object_cache( $this->had_object_cache );
		$this->tear_down_events_site();
	}

	/**
	 * Invite a party and return its raw token.
	 *
	 * @param int|null $allotment Allotment.
	 * @return string
	 */
	private function invite( ?int $allotment = null ): string {
		$result = extrachill_events_create_guest_list_party( $this->event, 'Slim S.O.U.L.', 'mgmt@example.com', $allotment, $this->host );
		$this->assertIsArray( $result );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $result['invite_url'], $m ) );
		$this->queued_mail = array();
		return $m[1];
	}

	/** @return string[] */
	private function sent_to(): array {
		return $this->mail_recipients();
	}

	private function claimed(): int {
		return (int) RsvpPassesTable::count_for_event( $this->event )['claimed'];
	}

	public function test_a_submitted_name_is_pending_holds_no_spot_and_does_not_redeem(): void {
		$token  = $this->invite();
		$result = extrachill_events_party_submit_guest_list( $token, "Jake\nAmy\n\nJake" );

		$this->assertSame( 2, $result['submitted'], 'Blank lines and repeats are dropped.' );
		$this->assertSame( array( 'pending', 'pending' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertSame( 0, $this->claimed(), 'Pending names hold no spot.' );
		$this->assertSame( array(), extrachill_events_door_list_guest_rows( $this->event ), 'Pending names are not on the door list.' );

		$redeem = RsvpPassesTable::redeem_by_code( $this->event, $this->pass_rows( $this->event )[0]['code'], $this->host );
		$this->assertInstanceOf( WP_Error::class, $redeem );
		$this->assertSame( 'rsvp_pass_not_approved', $redeem->get_error_code() );
		$this->assertStringStartsWith( 'Not on the list', $redeem->get_error_message() );
		$this->assertSame( 'pending', $this->pass_rows( $this->event )[0]['status'] );

		// The venue's managers hear about it.
		$this->assertSame( array( 'host@example.com' ), $this->sent_to() );
	}

	public function test_approving_a_list_activates_it(): void {
		extrachill_events_set_guest_list_allotments( $this->event, true );
		$token = $this->invite( 1 );
		extrachill_events_party_submit_guest_list( $token, array( 'Jake', 'Amy', 'Rae' ) );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$requests = extrachill_events_list_guest_list_requests( $this->event )['requests'];
		$this->assertCount( 1, $requests );
		$this->assertSame( 'list', $requests[0]['kind'] );
		$this->assertSame( array( 'Jake', 'Amy', 'Rae' ), $requests[0]['names'] );

		$this->queued_mail = array();
		$this->record_locks();
		$approved = extrachill_events_approve_guest_list_request( $this->event, $party_id, '', null, $this->host );

		$this->assertTrue( $approved['approved'] );
		$this->assertSame( 'list', $approved['kind'] );
		$this->assertSame( 3, $approved['activated'] );
		$this->assertSame( array( 'active', 'active', 'active' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertSame( array( 'get', 'release' ), $this->locks, 'Activation runs under the capacity lock.' );
		$this->assertSame( 3, $approved['party']['allotment'], 'The allotment grows to cover the approved names.' );
		$this->assertSame( array( 'mgmt@example.com' ), $this->sent_to(), 'The band hears back.' );

		$this->assertIsArray( RsvpPassesTable::redeem_by_code( $this->event, $this->pass_rows( $this->event )[0]['code'], $this->host ) );
		$this->assertSame( 'redeemed', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertSame( array(), extrachill_events_list_guest_list_requests( $this->event )['requests'] );
	}

	public function test_a_list_that_does_not_fit_the_event_stays_pending(): void {
		extrachill_events_set_perk_capacity( $this->event, 2 );
		$token = $this->invite();
		extrachill_events_party_submit_guest_list( $token, array( 'Jake', 'Amy', 'Rae' ) );

		$result = extrachill_events_approve_guest_list_request( $this->event, (int) $this->party_rows( $this->event )[0]['id'], 'list', null, $this->host );

		$this->assertSame( 'guest_list_full', $result->get_error_code() );
		$this->assertSame( array( 'pending', 'pending', 'pending' ), array_column( $this->pass_rows( $this->event ), 'status' ), 'All or nothing.' );
	}

	public function test_denying_a_list_keeps_it_dead(): void {
		$token = $this->invite();
		extrachill_events_party_submit_guest_list( $token, array( 'Jake', 'Amy' ) );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$this->queued_mail = array();
		$denied = extrachill_events_deny_guest_list_request( $this->event, $party_id, 'list', $this->host );

		$this->assertTrue( $denied['denied'] );
		$this->assertSame( 2, $denied['denied_names'] );
		$this->assertTrue( $denied['emailed'] );
		$this->assertSame( array( 'mgmt@example.com' ), $this->sent_to() );
		$this->assertSame( array( 'denied', 'denied' ), array_column( $this->pass_rows( $this->event ), 'status' ) );

		$redeem = RsvpPassesTable::redeem_by_code( $this->event, $this->pass_rows( $this->event )[0]['code'], $this->host );
		$this->assertSame( 'rsvp_pass_not_approved', $redeem->get_error_code() );
		$this->assertSame( 'guest_list_request_not_found', extrachill_events_approve_guest_list_request( $this->event, $party_id, 'list', null, $this->host )->get_error_code(), 'A denied list cannot be approved later.' );
		$this->assertSame( array( 'denied', 'denied' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertSame( 0, $this->claimed() );
	}

	public function test_only_event_managers_approve_or_deny(): void {
		extrachill_events_set_guest_list_allotments( $this->event, true );
		$token = $this->invite( 2 );
		extrachill_events_party_submit_guest_list( $token, array( 'Jake' ) );
		extrachill_events_party_request_more_spots( $token, 3 );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		foreach ( array( 0, $this->stranger ) as $user_id ) {
			$this->assertSame( 'event_door_list_forbidden', extrachill_events_approve_guest_list_request( $this->event, $party_id, 'list', null, $user_id )->get_error_code() );
			$this->assertSame( 'event_door_list_forbidden', extrachill_events_approve_guest_list_request( $this->event, $party_id, 'spots', null, $user_id )->get_error_code() );
			$this->assertSame( 'event_door_list_forbidden', extrachill_events_deny_guest_list_request( $this->event, $party_id, 'list', $user_id )->get_error_code() );
		}

		$this->assertSame( 'pending', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertSame( 2, (int) $this->party_rows( $this->event )[0]['allotment'] );
		$this->assertSame( 3, (int) $this->party_rows( $this->event )[0]['requested_spots'] );

		// Two requests waiting: the host must say which.
		$this->assertSame( 'guest_list_request_kind_required', extrachill_events_approve_guest_list_request( $this->event, $party_id, '', null, $this->host )->get_error_code() );
		// Another event's manager cannot reach this party.
		$this->assertSame( 'event_door_list_forbidden', extrachill_events_approve_guest_list_request( PHP_INT_MAX, $party_id, 'list', null, $this->host )->get_error_code() );
	}

	public function test_approving_a_more_spots_ask_increases_the_allotment(): void {
		$token = $this->invite( 2 );
		$this->assertSame( 'allotments_off', extrachill_events_party_request_more_spots( $token, 3 )->get_error_code(), 'No per-band limit, nothing to ask for.' );

		extrachill_events_set_guest_list_allotments( $this->event, true );
		$this->assertSame( 'invalid_spots', extrachill_events_party_request_more_spots( $token, 0 )->get_error_code() );
		$this->assertSame( 3, extrachill_events_party_request_more_spots( $token, 3, 'Horn section' )['requested_spots'] );
		$this->assertSame( array( 'host@example.com' ), $this->sent_to() );

		$party_id = (int) $this->party_rows( $this->event )[0]['id'];
		$requests = extrachill_events_list_guest_list_requests( $this->event )['requests'];
		$this->assertSame( 'spots', $requests[0]['kind'] );
		$this->assertSame( 3, $requests[0]['requested_spots'] );
		$this->assertSame( 'Horn section', $requests[0]['note'] );

		$approved = extrachill_events_approve_guest_list_request( $this->event, $party_id, 'spots', null, $this->host );
		$this->assertSame( 5, $approved['party']['allotment'], 'Allotment grows by the requested amount.' );
		$this->assertNull( $approved['party']['requested_spots'] );
		$this->assertSame( $this->host, $this->party_rows( $this->event )[0]['decided_by_user_id'] );

		// A host can grant fewer than asked.
		extrachill_events_party_request_more_spots( $token, 4 );
		$this->assertSame( 6, extrachill_events_approve_guest_list_request( $this->event, $party_id, 'spots', 1, $this->host )['party']['allotment'] );

		// Denying leaves the allotment as it was.
		extrachill_events_party_request_more_spots( $token, 4 );
		$this->assertTrue( extrachill_events_deny_guest_list_request( $this->event, $party_id, 'spots', $this->host )['denied'] );
		$this->assertSame( 6, (int) $this->party_rows( $this->event )[0]['allotment'] );
		$this->assertNull( $this->party_rows( $this->event )[0]['requested_spots'] );
		$this->assertSame( 'guest_list_request_not_found', extrachill_events_approve_guest_list_request( $this->event, $party_id, 'spots', null, $this->host )->get_error_code() );

		// The new spots are usable right away.
		foreach ( range( 1, 6 ) as $n ) {
			$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Guest ' . $n ) );
		}
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Guest 7' )->get_error_code() );
	}

	public function test_an_uninvited_request_is_inert_until_accepted(): void {
		$result = extrachill_events_request_guest_list_party( $this->event, 'Druzin Mgmt', 'druzin@example.com', 2, "Sam\nLee", 'Opening act', self::REQUESTER_IP );

		$this->assertTrue( $result['requested'] );
		$this->assertSame( 2, $result['requested_spots'] );
		$party = $this->party_rows( $this->event )[0];
		$this->assertSame( 'pending', $party['status'] );
		$this->assertSame( 'request', $party['origin'] );
		$this->assertSame( array( 'pending', 'pending' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertSame( 0, $this->claimed() );
		$this->assertSame( array( 'host@example.com' ), $this->sent_to(), 'Only the venue is emailed; no link goes to the requester.' );
		$this->assertSame( 'rsvp_pass_not_approved', RsvpPassesTable::redeem_by_code( $this->event, $this->pass_rows( $this->event )[0]['code'], $this->host )->get_error_code() );
		$this->assertSame( 'party_not_revocable', extrachill_events_revoke_guest_list_party( $this->event, (int) $party['id'] )->get_error_code(), 'Not a party yet.' );

		$requests = extrachill_events_list_guest_list_requests( $this->event )['requests'];
		$this->assertCount( 1, $requests );
		$this->assertSame( 'party', $requests[0]['kind'] );
		$this->assertSame( array( 'Sam', 'Lee' ), $requests[0]['names'] );

		$this->assertSame( 'event_door_list_forbidden', extrachill_events_approve_guest_list_request( $this->event, (int) $party['id'], 'party', null, $this->stranger )->get_error_code() );
		$this->assertSame( 'pending', $this->party_rows( $this->event )[0]['status'] );

		$this->queued_mail = array();
		$accepted = extrachill_events_approve_guest_list_request( $this->event, (int) $party['id'], 'party', null, $this->host );

		$this->assertSame( 'party', $accepted['kind'] );
		$this->assertSame( 2, $accepted['activated'] );
		$this->assertTrue( $accepted['emailed'] );
		$this->assertSame( 'active', $this->party_rows( $this->event )[0]['status'] );
		$this->assertSame( array( 'active', 'active' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertNotSame( $party['token_hash'], $this->party_rows( $this->event )[0]['token_hash'], 'A fresh link is minted on accept.' );

		$sent = $this->queued_mail;
		$this->assertSame( array( 'druzin@example.com' ), array_column( $sent, 'to' ) );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $accepted['invite_url'], $m ) );
		$this->assertStringContainsString( $m[1], $sent[0]['context']['cta_url'] );

		// Now it is an ordinary party: the link works.
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $m[1], 'Kim' ) );
		$this->assertCount( 3, extrachill_events_door_list_guest_rows( $this->event ) );
	}

	public function test_denying_an_uninvited_request_emails_the_requester(): void {
		extrachill_events_request_guest_list_party( $this->event, 'Druzin Mgmt', 'druzin@example.com', 2, 'Sam', '', self::REQUESTER_IP );
		$party_id = (int) $this->party_rows( $this->event )[0]['id'];

		$this->queued_mail = array();
		$denied = extrachill_events_deny_guest_list_request( $this->event, $party_id, '', $this->host );

		$this->assertSame( 'party', $denied['kind'] );
		$this->assertSame( 1, $denied['denied_names'] );
		$this->assertSame( array( 'druzin@example.com' ), $this->sent_to() );
		$this->assertSame( 'denied', $this->party_rows( $this->event )[0]['status'] );
		$this->assertSame( 'denied', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertSame( 'guest_list_request_not_found', extrachill_events_approve_guest_list_request( $this->event, $party_id, 'party', null, $this->host )->get_error_code() );
		$this->assertSame( array(), extrachill_events_list_guest_list_requests( $this->event )['requests'] );
	}

	public function test_public_request_guards(): void {
		$this->assertSame( 'invalid_email', extrachill_events_request_guest_list_party( $this->event, 'Band', '', 2 )->get_error_code(), 'Email is required.' );
		$this->assertSame( 'party_name_required', extrachill_events_request_guest_list_party( $this->event, ' ', 'a@example.com', 2 )->get_error_code() );
		$this->assertSame( 'invalid_spots', extrachill_events_request_guest_list_party( $this->event, 'Band', 'a@example.com', 0 )->get_error_code() );

		$this->assertIsArray( extrachill_events_request_guest_list_party( $this->event, 'Band', 'a@example.com', 2, '', '', self::REQUESTER_IP ) );
		$this->assertSame( 'guest_list_request_exists', extrachill_events_request_guest_list_party( $this->event, 'Band', 'A@example.com', 2, '', '', self::REQUESTER_IP )->get_error_code(), 'One open request per email.' );

		// Per-IP limit.
		foreach ( range( 2, EXTRACHILL_EVENTS_GUEST_LIST_REQUEST_IP_LIMIT ) as $n ) {
			$this->assertIsArray( extrachill_events_request_guest_list_party( $this->event, 'Band ' . $n, "b{$n}@example.com", 2, '', '', self::REQUESTER_IP ) );
		}
		$this->assertSame( 'guest_list_request_rate_limited', extrachill_events_request_guest_list_party( $this->event, 'Band X', 'x@example.com', 2, '', '', self::REQUESTER_IP )->get_error_code() );
		$this->assertCount( EXTRACHILL_EVENTS_GUEST_LIST_REQUEST_IP_LIMIT, $this->party_rows( $this->event ) );

		// No guest list, no requests.
		extrachill_events_set_perk_password( $this->event, '' );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_request_guest_list_party( $this->event, 'Band Y', 'y@example.com', 2, '', '', '198.51.100.1' )->get_error_code() );
	}

	public function test_revoking_a_party_kills_its_waiting_names(): void {
		$token = $this->invite();
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_party_submit_guest_list( $token, array( 'Amy' ) );

		$this->assertTrue( extrachill_events_revoke_guest_list_party( $this->event, (int) $this->party_rows( $this->event )[0]['id'] )['revoked'] );
		$this->assertSame( array( 'active', 'denied' ), array_column( $this->pass_rows( $this->event ), 'status' ), 'Names already on the list stay; waiting ones die.' );
	}

	public function test_a_band_can_withdraw_a_waiting_name(): void {
		$token = $this->invite();
		extrachill_events_party_submit_guest_list( $token, array( 'Amy' ) );

		$this->assertTrue( extrachill_events_party_remove_guest_list_name( $token, $this->pass_rows( $this->event )[0]['code'] )['removed'] );
		$this->assertSame( 'revoked', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertSame( array(), extrachill_events_list_guest_list_requests( $this->event )['requests'] );
	}

	public function test_templates_wire_the_request_forms(): void {
		$root   = dirname( __DIR__, 3 );
		$panel  = (string) file_get_contents( $root . '/templates/guest-list-management.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.
		$public = (string) file_get_contents( $root . '/inc/templates/guest-list.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.
		$verify = (string) file_get_contents( $root . '/inc/templates/rsvp-verify.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.

		$this->assertStringContainsString( 'Pending requests', $panel );
		$this->assertStringContainsString( 'ec_guest_request_approve', $panel );
		$this->assertStringContainsString( 'ec_guest_request_deny', $panel );
		$this->assertStringContainsString( 'ec_guest_party_request', $public );
		$this->assertStringContainsString( "wp_nonce_field( 'ec_guest_party_request_'", $public );
		$this->assertStringContainsString( 'name="website"', $public, 'Honeypot field.' );
		$this->assertStringContainsString( "'pending' === \$pass_status", $verify );
	}
}
