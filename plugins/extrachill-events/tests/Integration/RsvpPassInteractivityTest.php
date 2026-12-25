<?php
/**
 * RSVP pass, door list and guest list management controls, all
 * `extrachill/events` store pieces (extrachill#2030).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/GuestListFixtures.php';
require_once dirname( __DIR__ ) . '/Support/RenderedPageFixtures.php';

/**
 * @covers ::extrachill_events_rsvp_pass_interactivity
 * @covers ::extrachill_events_door_row_context
 * @covers ::extrachill_events_guest_list_management_interactivity
 */
final class RsvpPassInteractivityTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use GuestListFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** Hosts the show. */
	private int $host;

	/** The venue. */
	private int $venue;

	/** A show with an open guest list. */
	private int $event;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		$this->capture_queued_mail();
		$this->host  = $this->create_user( 'administrator' );
		$this->venue = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->event = $this->create_event(
			array(
				'post_title'  => 'Boogie Man',
				'post_author' => $this->host,
			),
			'+3 days',
			array( 'venue' => $this->venue )
		);
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_TEXT_META, 'First beer free' );
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Open one of the show's private pages by its real URL. */
	private function open_event_page( string $url ): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new WP_Post_Type( 'data_machine_events', get_object_vars( get_post_type_object( 'data_machine_events' ) ) ) )->add_rewrite_rules();
		extrachill_events_guest_list_rewrite_endpoint();
		extrachill_events_guest_invite_rewrite_endpoint();
		flush_rewrite_rules( false );
		$this->use_theme_chrome();
		$this->go_to( $url );
		$this->assertSame( $this->event, get_queried_object_id() );
	}

	/** Pretty event URLs exist only once open_event_page() set them up, so build the page URL after that. */
	private function guest_list_page(): string {
		$this->open_event_page( home_url( '/events/' . get_post_field( 'post_name', $this->event ) . '/' . EXTRACHILL_EVENTS_GUEST_LIST_ENDPOINT . '/' ) );
		$this->assertTrue( extrachill_events_is_guest_list_request() );
		return $this->render_page();
	}

	/** Put an account-less guest on the list and return the pass code. */
	private function add_guest( string $name ): string {
		$pass = extrachill_events_add_guest_list_name( $this->event, $name, '', $this->host );
		$this->assertIsArray( $pass );
		return $pass['code'];
	}

	/** The one element whose attribute has a value. */
	private function element( string $html, string $attribute, string $value ): WP_HTML_Tag_Processor {
		$tags  = new WP_HTML_Tag_Processor( $html );
		$found = null;
		while ( $tags->next_tag() ) {
			if ( $value === $tags->get_attribute( $attribute ) ) {
				$this->assertNull( $found, "Only one element has {$attribute}=\"{$value}\"." );
				$found = clone $tags;
			}
		}
		$this->assertNotNull( $found, "An element has {$attribute}=\"{$value}\"." );
		return $found;
	}

	/** Assert the pass surfaces run without classic scripts of their own or wp.apiFetch. */
	private function assert_no_classic_scripts(): void {
		$scripts = clone wp_scripts();
		$scripts->all_deps( $scripts->queue );
		$this->assertNotContains( 'wp-api-fetch', $scripts->to_do );
		foreach ( $scripts->to_do as $handle ) {
			$this->assertDoesNotMatchRegularExpression( '#extrachill-events/.*(rsvp|guest-list|door)#', (string) $scripts->registered[ $handle ]->src, $handle );
		}
	}

	public function test_pass_piece_and_shared_state(): void {
		extrachill_events_rsvp_pass_interactivity(
			array(
				'eventId' => 42,
				'issued'  => true,
				'code'    => 'ABCD',
			)
		);
		extrachill_events_rsvp_pass_interactivity( array( 'eventId' => 42 ) );

		$this->assertSame( array( 'extrachill-events/rsvp-pass' ), $this->enqueued_modules() );
		$this->assert_piece_printed( 'rsvp-pass' );
		$pass = $this->events_state()['rsvpPass'];
		$this->assertSame( rest_url(), $pass['restRoot'] );
		$this->assertSame( 1, wp_verify_nonce( $pass['nonce'], 'wp_rest' ) );
		$this->assertSame( admin_url( 'admin-post.php' ) . '?action=ec_rsvp_pass_qr&code=', $pass['qrBaseUrl'] );
		$this->assertTrue( $pass['issued'], 'A second renderer does not reset the first one\'s pass.' );
		$this->assertSame( 'ABCD', $pass['code'] );
		$this->assertSame( 'Enter the guest list password.', $pass['text']['needPw'], 'Copy is server-translated.' );
	}

	public function test_attendee_door_row_before_check_in(): void {
		$row = extrachill_events_door_row_context(
			array(
				'kind'       => 'attendee',
				'user_id'    => 7,
				'checked_in' => false,
			),
			3
		);
		$this->assertSame( 'ec-door-row-3', $row['doorGroup'], 'Rows without a party get their own group.' );
		$this->assertSame( 7, $row['userId'] );
		$this->assertSame( '', $row['passCode'], 'Attendees redeem by user ID.' );
		$this->assertNull( $row['redeemDisplay'], 'Check in shows before check-in.' );
		$this->assertSame( 'none', $row['checkedDisplay'] );
		$this->assertFalse( $row['rowError'], 'No check-in error before a tap.' );
		$this->assertSame( '', $row['rowMessage'] );
	}

	public function test_guest_door_row_after_check_in(): void {
		$row = extrachill_events_door_row_context(
			array(
				'kind'       => 'guest',
				'code'       => 'GUEST',
				'door_group' => 'party-1',
				'checked_in' => true,
			),
			0
		);
		$this->assertSame( 'party-1', $row['doorGroup'] );
		$this->assertSame( 'GUEST', $row['passCode'], 'Guests redeem by code within their party.' );
		$this->assertSame( 0, $row['userId'] );
		$this->assertTrue( $row['checkedIn'] );
		$this->assertSame( 'none', $row['redeemDisplay'], 'Checked in rows hide Check in.' );
	}

	public function test_root_and_verify_attributes(): void {
		$root = extrachill_events_rsvp_pass_root_attributes( array( 'eventId' => 42 ), 'data-wp-init="callbacks.initGuestListPage"' );
		$this->assertStringStartsWith( ' data-wp-interactive="extrachill/events" data-wp-context=', $root );
		$this->assertStringEndsWith( ' data-wp-init="callbacks.initGuestListPage"', $root );
		$this->assertSame( array( 'eventId' => 42 ), $this->context_of( "<div{$root}></div>" ) );

		$verify = $this->context_of( '<div' . extrachill_events_rsvp_verify_result_attributes( 42, 0, 'OWNER' ) . '></div>' );
		$this->assertSame( 42, $verify['eventId'] );
		$this->assertSame( 'OWNER', $verify['passCode'] );
		$this->assertFalse( $verify['redeemed'] );
	}

	public function test_management_piece_and_copy_message(): void {
		extrachill_events_guest_list_management_interactivity( 'Share link copied.' );
		extrachill_events_guest_list_management_interactivity( 'Pass link copied.', true );
		$this->assertSame( array( 'extrachill-events/guest-list-management' ), $this->enqueued_modules() );
		$this->assert_piece_printed( 'guest-list-management' );
		$this->assertSame( 'Share link copied.', $this->events_state()['guestListManagement']['copied'], '$keep leaves an earlier copy message.' );

		extrachill_events_guest_list_management_interactivity( 'Pass link copied.' );
		$this->assertSame( 'Pass link copied.', $this->events_state()['guestListManagement']['copied'], 'Latest copy message wins otherwise.' );
	}

	public function test_share_and_confirm_attributes(): void {
		$share = extrachill_events_guest_list_share_attributes();
		$this->assertStringStartsWith( ' data-guest-list-share data-wp-interactive="extrachill/events"', $share );
		$this->assertSame( array( 'copyStatus' => '' ), $this->context_of( "<div{$share}></div>" ) );
		$this->assertSame(
			' data-confirm="Take &quot;Sam&quot; off?" data-wp-interactive="extrachill/events" data-wp-on--submit="actions.confirmSubmit"',
			extrachill_events_confirm_form_attributes( 'Take "Sam" off?' )
		);
	}

	public function test_event_page_pass_card(): void {
		$this->probe_directives( 'Get my pass' );
		$html = $this->capture( fn() => do_action( 'data_machine_events_action_buttons', $this->event, '', 'upcoming' ) );

		$this->assert_directives_processed( $html );
		$this->assertContains( 'extrachill-events/rsvp-pass', $this->enqueued_modules() );
		$form = $this->element( $html, 'data-wp-on--submit', 'actions.submitGuestRsvp' );
		$this->assertSame( 'ec-rsvp-guest-' . $this->event, $form->get_attribute( 'id' ) );
		$this->assertSame( 'extrachill/v1/events/' . $this->event . '/guest-rsvp', json_decode( $form->get_attribute( 'data-wp-context' ), true )['route'] );
		$teaser = $this->element( $html, 'data-wp-bind--hidden', 'state.rsvpPass.issued' );
		$this->assertSame( 'ec-rsvp-perk-teaser-' . $this->event, $teaser->get_attribute( 'id' ) );
		$this->assertNull( $teaser->get_attribute( 'hidden' ), 'Someone without a pass sees the teaser.' );
		$card = $this->element( $html, 'data-wp-init', 'callbacks.watchRsvpPass' );
		$this->assertSame( 'ec-rsvp-pass-' . $this->event, $card->get_attribute( 'id' ) );
		$this->assertTrue( $card->get_attribute( 'hidden' ) );
		$this->assertFalse( $this->events_state()['rsvpPass']['issued'] );
		$this->assert_no_classic_scripts();
	}

	public function test_event_page_shows_a_members_own_pass(): void {
		$member = $this->create_user();
		$code   = $this->seed_pass( $this->event, $member );
		wp_set_current_user( $member );
		$html = $this->capture( fn() => extrachill_events_render_rsvp_pass_card( $this->event, '', 'upcoming' ) );

		$this->assertTrue( $this->element( $html, 'data-wp-bind--hidden', 'state.rsvpPass.issued' )->get_attribute( 'hidden' ), 'A pass replaces the teaser.' );
		$this->assertNull( $this->element( $html, 'data-wp-init', 'callbacks.watchRsvpPass' )->get_attribute( 'hidden' ) );
		$this->assertSame( extrachill_events_rsvp_pass_qr_url( $code ), $this->element( $html, 'data-wp-bind--src', 'state.rsvpPass.qrSrc' )->get_attribute( 'src' ) );
		$this->assertSame( $code, $this->events_state()['rsvpPass']['code'] );
	}

	public function test_door_list(): void {
		$code = $this->add_guest( 'Sam Guest' );
		wp_set_current_user( $this->host );
		$html = $this->capture( fn() => extrachill_events_render_guest_list_door( $this->event ) );

		$this->element( $html, 'data-wp-on--input', 'actions.filterDoorList' );
		$this->element( $html, 'data-wp-on--click', 'actions.redeemDoorRow' );
		$row = json_decode( $this->element( $html, 'data-wp-style--display', 'state.doorRowDisplay' )->get_attribute( 'data-wp-context' ), true );
		$this->assertSame( $code, $row['passCode'] );
		$this->assertFalse( $row['checkedIn'] );
		$this->assertEqualsCanonicalizing(
			array( 'extrachill-events/rsvp-pass', 'extrachill-events/guest-list-management', 'extrachill-events/door-camera' ),
			$this->enqueued_modules()
		);
		$this->assert_no_classic_scripts();
	}

	public function test_guest_list_claim_page(): void {
		extrachill_events_set_perk_password( $this->event, 'boogieman' );
		$this->probe_directives( 'Get my pass' );
		$html = $this->guest_list_page();

		$this->assert_directives_processed( $html );
		$this->assertContains( 'extrachill-events/rsvp-pass', $this->enqueued_modules() );
		$root = $this->element( $html, 'data-wp-init', 'callbacks.initGuestListPage' );
		$this->assertSame(
			array(
				'eventId'      => $this->event,
				'route'        => 'extrachill/v1/events/' . $this->event . '/guest-list-pass',
				'hasPass'      => false,
				'code'         => '',
				'name'         => '',
				'qrSrc'        => null,
				'teaserHidden' => false,
				'formHidden'   => false,
				'busy'         => false,
				'message'      => '',
				'success'      => false,
				'error'        => false,
			),
			json_decode( $root->get_attribute( 'data-wp-context' ), true )
		);
		$this->assertNull( $this->element( $html, 'data-wp-on--submit', 'actions.submitGuestListClaim' )->get_attribute( 'hidden' ) );
		$this->element( $html, 'data-wp-on--error', 'actions.forgetGuestListPass' );
		$this->assert_no_classic_scripts();
	}

	public function test_verify_page_check_in(): void {
		$code = $this->add_guest( 'Sam Guest' );
		wp_set_current_user( $this->host );
		$this->use_theme_chrome();
		add_filter( 'query_vars', static fn( array $vars ) => array_merge( $vars, array( 'ec_rsvp_verify' ) ) );
		$this->go_to( home_url( '/?ec_rsvp_verify=1&code=' . $code ) );
		$this->probe_directives( 'Check in' );
		$html = $this->render_page( 'extrachill_template_page' );

		$this->assert_directives_processed( $html );
		$this->assertSame( 'button', $this->element( $html, 'data-wp-on--click', 'actions.redeemVerifyResult' )->get_attribute( 'type' ) );
		$result = json_decode( $this->element( $html, 'data-pass-code', $code )->get_attribute( 'data-wp-context' ), true );
		$this->assertSame( array( $this->event, 0, $code, false ), array( $result['eventId'], $result['userId'], $result['passCode'], $result['redeemed'] ) );
		$this->assert_no_classic_scripts();
	}

	public function test_guest_invite_page_copy_button(): void {
		extrachill_events_set_perk_password( $this->event, 'boogieman' );
		$party = extrachill_events_create_guest_list_party( $this->event, 'Slim S.O.U.L.', 'band@example.com', null, $this->host );
		$this->assertIsArray( $party );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $party['invite_url'], $match ) );
		$added = extrachill_events_party_add_guest_list_name( $match[1], 'Sam Guest' );
		$this->assertIsArray( $added );

		$this->open_event_page( home_url( '/events/' . get_post_field( 'post_name', $this->event ) . '/' . EXTRACHILL_EVENTS_GUEST_INVITE_ENDPOINT . "/{$match[1]}/?added={$added['code']}" ) );
		$this->assertTrue( extrachill_events_is_guest_invite_request() );
		// The no-referrer header cannot be sent: PHPUnit has already printed output.
		@extrachill_events_guest_invite_template_redirect(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only silences "headers already sent".
		$this->probe_directives( 'Copy pass link' );
		$html = $this->render_page();

		$this->assert_directives_processed( $html );
		$this->element( $html, 'data-wp-on--click', 'actions.copyShareLink' );
		$this->assertContains( 'extrachill-events/guest-list-management', $this->enqueued_modules() );
		$this->assertSame( 'Pass link copied.', $this->events_state()['guestListManagement']['copied'] );
		$this->assert_no_classic_scripts();
	}

	public function test_host_and_owner_list_copy_buttons(): void {
		wp_set_current_user( $this->host );
		$share = $this->capture( fn() => extrachill_events_render_guest_list_management( $this->event, true, 'share' ) );
		$this->element( $share, 'data-wp-on--click', 'actions.copyShareLink' );

		$owner = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $owner, true );
		wp_set_current_user( $owner );
		$this->assertNotWPError( extrachill_events_add_owner_list_name( 'venue', $this->venue, 'Sam Guest', '', $owner ) );
		$panel = $this->capture( fn() => extrachill_events_render_owner_guest_lists( $this->event ) );
		$this->element( $panel, 'data-wp-on--click', 'actions.copyShareLink' );
		$this->assertSame( 'Share link copied.', $this->events_state()['guestListManagement']['copied'], 'The owner panel keeps the host panel\'s message.' );
		$this->assert_no_classic_scripts();
	}
}
