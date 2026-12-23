<?php
/**
 * RSVP pass email: subject, body, artwork, and visible failures (#897).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpPassEmailTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;
	private int $user;

	/** @var array<int,array> Data Machine log calls: level, message, context. */
	private array $logs = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		$this->event = $this->create_event( array( 'post_title' => 'Extra Chill &amp; WordPress Meetup: Building Your Online Presence' ) );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'First beer is on Extra Chill.' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$this->user = self::factory()->user->create( array( 'user_email' => 'attendee@example.com' ) );
		$this->logs = array();
		add_action(
			'datamachine_log',
			function ( ...$log ) {
				if ( 'RSVP pass email was not queued' === $log[1] ) {
					$this->logs[] = $log;
				}
			},
			10,
			3
		);
	}

	private function send(): void {
		extrachill_events_send_rsvp_pass_email( $this->event, $this->user, array( 'code' => 'DL4QD-754DX-UMMEH' ) );
	}

	/** @return array<int, array> */
	private function logged_errors(): array {
		return $this->logs;
	}

	public function test_subject_uses_the_decoded_title(): void {
		$this->send();

		$sent = $this->queued_mail;
		$this->assertCount( 1, $sent );
		$this->assertSame( 'Your RSVP pass for Extra Chill & WordPress Meetup: Building Your Online Presence', $sent[0]['subject'] );
		$this->assertStringNotContainsString( '&amp;', $sent[0]['subject'] );
	}

	public function test_body_escapes_the_title_exactly_once(): void {
		$this->send();

		$body = $this->queued_mail[0]['context']['body_html'];
		$this->assertStringContainsString( 'Extra Chill &amp; WordPress Meetup', $body );
		$this->assertStringNotContainsString( '&amp;amp;', $body );
		$this->assertStringContainsString( 'DL4QD-754DX-UMMEH', $body );
		$this->assertStringContainsString( 'First beer is on Extra Chill.', $body );
	}

	public function test_body_shows_pass_art_above_the_qr(): void {
		$image = $this->create_image();
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_IMAGE_META, $image );

		$this->send();

		$body = $this->queued_mail[0]['context']['body_html'];
		$art  = strpos( $body, wp_get_attachment_url( $image ) );
		$this->assertNotFalse( $art );
		$this->assertLessThan( strpos( $body, 'DL4QD-754DX-UMMEH' ), $art );
	}

	public function test_body_has_no_art_without_an_image(): void {
		$this->send();

		$body = $this->queued_mail[0]['context']['body_html'];
		$this->assertStringNotContainsString( '/uploads/', $body );
	}

	public function test_successful_send_logs_nothing(): void {
		$this->send();

		$this->assertSame( array(), $this->logged_errors() );
	}

	public function test_refused_send_is_logged_without_the_address(): void {
		$refusal = array(
			'success'    => false,
			'error'      => 'An authorized mailbox ref is required to queue email.',
			'error_code' => 'email_queue_mailbox_required',
		);
		$this->capture_queued_mail( $refusal );

		$this->send();

		$logs = $this->logged_errors();
		$this->assertCount( 1, $logs );
		$this->assertSame( 'error', $logs[0][0] );
		$this->assertSame( $this->event, $logs[0][2]['event_id'] );
		$this->assertSame( $this->user, $logs[0][2]['user_id'] );
		$this->assertSame( 'email_queue_mailbox_required', $logs[0][2]['error_code'] );
		$this->assertStringNotContainsString( 'attendee@example.com', (string) wp_json_encode( $logs ) );
	}

	public function test_result_success_detection(): void {
		$this->assertTrue( extrachill_events_rsvp_pass_email_queued( array( 'success' => true ) ) );
		$this->assertFalse( extrachill_events_rsvp_pass_email_queued( array( 'success' => false ) ) );
		$this->assertFalse( extrachill_events_rsvp_pass_email_queued( array() ) );
		$this->assertFalse( extrachill_events_rsvp_pass_email_queued( null ) );
		$this->assertFalse( extrachill_events_rsvp_pass_email_queued( new WP_Error( 'x', 'y' ) ) );
	}

	public function test_title_helper_decodes_quotes_and_ampersands(): void {
		$post = get_post( $this->create_event( array( 'post_title' => 'Rock &#8217;n&#8217; Roll &amp; &quot;More&quot;' ) ) );

		$this->assertSame( "Rock \u{2019}n\u{2019} Roll & \"More\"", extrachill_events_rsvp_pass_event_title( $post ) );
	}
}
