<?php
/**
 * Guest RSVP: an email address alone gets an account, a mark, a pass and one email (#923).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpGuestRsvpTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		$this->record_ability( 'extrachill/resolve-account-by-email' );
		$this->event = $this->create_event( array( 'post_title' => 'WordPress Meetup Charleston' ), '+3 days' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'First beer is on Extra Chill.' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
	}

	private function rsvp( string $email = 'guest@example.com', array $attribution = array() ) {
		return extrachill_events_guest_rsvp( $this->event, $email, $attribution );
	}

	public function test_new_guest_gets_one_email_with_pass_and_claim_link(): void {
		$result = $this->rsvp( 'guest@example.com', array( 'referrer' => 'https://instagram.com/' ) );

		$this->assertSame( array( 'status' => 'rsvped' ), $result );
		$this->assertSame( 'guest@example.com', $this->ability_inputs[0]['email'] );
		$this->assertSame( 'event_rsvp', $this->ability_inputs[0]['registration_source'] );
		$this->assertSame( 'https://instagram.com/', $this->ability_inputs[0]['referrer'] );
		$user = get_user_by( 'email', 'guest@example.com' );
		$this->assertTrue( ec_users_is_event_marked( $user->ID, $this->event, get_current_blog_id() ) );

		$sent = $this->queued_mail;
		$this->assertCount( 1, $sent );
		$body = $sent[0]['context']['body_html'];
		$this->assertStringContainsString( $this->pass_rows( $this->event )[0]['code'], $body );
		$this->assertStringContainsString( '/reset-password?action=reset', $body );
		$this->assertStringContainsString( 'Set my password', $body );
	}

	public function test_response_never_reveals_account_or_pass(): void {
		self::factory()->user->create( array( 'user_email' => 'guest@example.com' ) );

		$result = $this->rsvp();

		$this->assertSame( array( 'status' => 'rsvped' ), $result );
	}

	public function test_claimed_account_email_has_no_claim_link(): void {
		self::factory()->user->create( array( 'user_email' => 'guest@example.com' ) );

		$this->rsvp();

		$body = $this->queued_mail[0]['context']['body_html'];
		$this->assertStringContainsString( $this->pass_rows( $this->event )[0]['code'], $body );
		$this->assertStringNotContainsString( 'Set my password', $body );
	}

	public function test_claim_link_is_scoped_to_the_guest_request(): void {
		$claim_urls = array();
		add_action(
			'ec_users_event_marked',
			static function ( $user_id ) use ( &$claim_urls ) {
				$claim_urls[ $user_id ] = extrachill_events_rsvp_claim_url_handoff( $user_id );
			},
			1
		);

		$this->rsvp();

		$user_id = get_user_by( 'email', 'guest@example.com' )->ID;
		$this->assertStringContainsString( '/reset-password?action=reset&key=', $claim_urls[ $user_id ] );
		$this->assertSame( '', extrachill_events_rsvp_claim_url_handoff( $user_id ) );
	}

	public function test_logged_in_mark_email_has_no_claim_link(): void {
		ec_users_mark_event( $this->create_user(), $this->event, get_current_blog_id() );

		$body = $this->queued_mail[0]['context']['body_html'];
		$this->assertStringNotContainsString( 'Set my password', $body );
	}

	public function test_repeat_rsvp_resends_once_per_window(): void {
		$this->rsvp();
		$this->assertCount( 1, $this->queued_mail );

		// Already marked, inside the window: no extra mail.
		$this->assertSame( array( 'status' => 'rsvped' ), $this->rsvp() );
		$this->assertCount( 1, $this->queued_mail );

		// Window elapsed: the lost-email path re-sends the pass.
		delete_transient( extrachill_events_guest_rsvp_resend_key( $this->event, get_user_by( 'email', 'guest@example.com' )->ID ) );
		$this->rsvp();
		$this->assertCount( 2, $this->queued_mail );
		$this->assertStringContainsString( $this->pass_rows( $this->event )[0]['code'], $this->queued_mail[1]['context']['body_html'] );
	}

	public function test_invalid_email_is_rejected_before_any_account_work(): void {
		$result = $this->rsvp( 'not-an-email' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
		$this->assertSame( array(), $this->ability_inputs );
	}

	public function test_event_without_perk_is_unavailable(): void {
		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );

		$result = $this->rsvp();

		$this->assertSame( 'guest_rsvp_unavailable', $result->get_error_code() );
		$this->assertSame( array(), $this->ability_inputs );
	}

	public function test_unpublished_event_is_not_found(): void {
		wp_update_post( array( 'ID' => $this->event, 'post_status' => 'draft' ) );

		$this->assertSame( 'event_not_found', $this->rsvp()->get_error_code() );
	}

	public function test_account_failure_is_generic(): void {
		add_filter(
			'wp_pre_execute_ability',
			static fn( $pre, $name ) => 'extrachill/create-user' === $name ? new WP_Error( 'user_creation_failed', 'db exploded for guest@example.com' ) : $pre,
			10,
			2
		);

		$result = $this->rsvp();

		$this->assertSame( 'guest_rsvp_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'guest@example.com', $result->get_error_message() );
		$this->assertFalse( get_user_by( 'email', 'guest@example.com' ) );
		$this->assertSame( array(), ec_users_get_event_attendees_full( $this->event, get_current_blog_id() ) );
	}
}
