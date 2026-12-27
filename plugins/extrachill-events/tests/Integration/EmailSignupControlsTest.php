<?php
/**
 * Weekly email signup on city and venue pages: the guest form (extrachill#2031)
 * and the signed-in subscription toggle, both `extrachill/events` store pieces.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/RenderedPageFixtures.php';

/**
 * @covers ::extrachill_events_render_guest_digest_form
 * @covers ::extrachill_events_render_venue_show_updates_toggle
 * @covers ::extrachill_events_subscription_toggle_attributes
 */
final class EmailSignupControlsTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** Charleston. */
	private WP_Term $city;

	/** A venue whose event pages offer show updates. */
	private WP_Term $venue;

	/** Event at the venue. */
	private int $event;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		update_site_option( 'ec_turnstile_site_key', 'test-site-key' );
		update_site_option( 'ec_turnstile_secret_key', 'test-secret-key' );

		$this->city  = get_term( $this->create_city( 'Charleston' ), 'location' );
		$this->venue = get_term( $this->create_term( 'venue', 'The Royal American' ), 'venue' );
		update_term_meta( $this->venue->term_id, EXTRACHILL_EVENTS_VENUE_UPDATES_OFFER_META, '1' );
		$this->event = $this->create_event( array(), '+3 days', array( 'venue' => $this->venue->term_id ) );
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** The city archive's signup panel, through the hook the archive template fires. */
	private function city_panel(): string {
		$this->visit_term( 'location', $this->city->term_id );
		$this->assertSame( 10, has_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta' ) );
		return $this->capture( 'extrachill_events_render_archive_scene_cta' );
	}

	/** The event page's venue show-updates panel. */
	private function venue_panel(): string {
		$this->assertSame( 28, has_action( 'data_machine_events_action_buttons', 'extrachill_events_render_event_venue_show_updates' ) );
		return $this->capture( fn() => extrachill_events_render_event_venue_show_updates( $this->event ) );
	}

	/** The one match of a pattern. */
	private function only_match( string $pattern, string $html ): array {
		$this->assertSame( 1, preg_match_all( $pattern, $html, $matches, PREG_SET_ORDER ), $pattern );
		return $matches[0];
	}

	public function test_guest_form_loads_only_its_own_piece_and_turnstile(): void {
		$this->probe_directives( "Get this week's shows" );
		$html = $this->city_panel();

		$this->assertSame( array( 'extrachill-events/guest-digest' ), $this->enqueued_modules() );
		$this->assert_piece_printed( 'guest-digest' );
		$this->assertSame(
			array( 'ec-turnstile-boot', 'cloudflare-turnstile', 'extrachill-users-email-typo' ),
			wp_scripts()->queue,
			'The only classic scripts are Turnstile and the shared email typo hint; the form has none of its own.'
		);
		$this->assert_directives_processed( $html );
		$widget = $this->only_match( '/<div [^>]*class="cf-turnstile"[^>]*><\/div>/', $this->only_match( '#<form .*</form>#s', $html )[0] )[0];
		$this->assertStringContainsString( 'data-sitekey="test-site-key"', $widget );
		$this->assertStringContainsString( 'data-appearance="interaction-only"', $widget );
	}

	public function test_guest_form_first_paint_on_a_city_page(): void {
		$html    = $this->city_panel();
		$form    = $this->only_match( '/<form [^>]*>/', $html )[0];
		$context = $this->context_of( $html );

		$this->assertStringContainsString( 'class="ec-digest-guest" data-ec-digest-guest data-location-slug="' . $this->city->slug . '" data-digest-scope="location" novalidate', $form );
		$this->assertStringContainsString( 'data-wp-interactive="extrachill/events"', $form );
		$this->assertStringContainsString( 'data-wp-on--submit="actions.submitGuestDigest"', $form );
		$this->assertSame(
			array(
				'endpoint' => rest_url( 'extrachill/v1/events/local-scene-digest/guest-subscribe' ),
				'slug'     => $this->city->slug,
				'scope'    => 'location',
				'sending'  => false,
				'done'     => false,
				'status'   => '',
				'success'  => false,
				'error'    => false,
				'messages' => array(
					'sending' => 'Sending...',
					'success' => 'Check your inbox for an email from Extra Chill and tap Confirm. Not there? Check spam or Promotions.',
					'error'   => 'Something went wrong. Check your email address and try again.',
				),
			),
			$context
		);

		$this->assertStringContainsString( 'id="ec-digest-guest-email-archive_scene-' . $this->city->term_id . '" aria-label="Email" name="email" autocomplete="email"', $html );
		$this->assertStringContainsString( 'required data-wp-bind--disabled="context.done"', $html, 'The email locks after success.' );

		$button = $this->only_match( '/<button[^>]*>([^<]*)<\/button>/', $html );
		$this->assertStringContainsString( 'type="submit" class="button-secondary button-small" data-ec-track="digest-guest-archive_scene"', $button[0] );
		$this->assertStringContainsString( 'data-wp-bind--disabled="context.sending"', $button[0] );
		$this->assertStringContainsString( 'data-wp-bind--hidden="context.done"', $button[0] );
		$this->assertSame( "Get this week's shows", html_entity_decode( $button[1], ENT_QUOTES ) );

		$status = $this->only_match( '/<div class="notice ec-digest-guest__status"[^>]*>/', $html )[0];
		$this->assertStringContainsString( 'role="status" hidden data-wp-bind--hidden="!context.status"', $status, 'Hidden until there is a message.' );
		$this->assertStringContainsString( 'data-wp-class--notice-success="context.success"', $status );
		$this->assertStringContainsString( 'data-wp-class--notice-error="context.error"', $status );
		$this->assertStringContainsString( 'data-wp-text="context.status"', $status );
	}

	public function test_guest_form_on_an_event_page_asks_about_the_venue(): void {
		$html = $this->venue_panel();

		$this->assertSame( 'venue', $this->context_of( $html )['scope'] );
		$this->assertSame( $this->venue->slug, $this->context_of( $html )['slug'] );
		$this->assertStringContainsString( 'data-digest-scope="venue"', $html );
		$this->assertStringContainsString( '>Get show updates</button>', $html );
	}

	public function test_guest_form_is_only_for_logged_out_visitors_of_a_term(): void {
		$this->assertSame( '', $this->capture( static fn() => do_action( 'extrachill_events_render_guest_digest_form', null, 'archive_scene' ) ), 'Not a term.' );

		wp_set_current_user( $this->create_user() );
		$this->assertSame( '', $this->capture( fn() => do_action( 'extrachill_events_render_guest_digest_form', $this->city, 'archive_scene' ) ), 'Signed in.' );
		$this->assertStringNotContainsString( 'ec-digest-guest', $this->venue_panel() );
		$this->assertNotContains( 'extrachill-events/guest-digest', $this->enqueued_modules() );
	}

	public function test_store_and_module_names(): void {
		$this->assertSame( 'extrachill/events', EXTRACHILL_EVENTS_STORE );
		$this->assertSame( 'extrachill-events/subscription-toggle', extrachill_events_interactivity_module_id( 'subscription-toggle' ) );
		$this->assertSame( 'extrachill-events/badpiece', extrachill_events_interactivity_module_id( '../Bad_Piece' ), 'A piece name cannot leave the module directory.' );
	}

	/** The archive control, where the listings come first. */
	private function archive_control(): string {
		return $this->capture( fn() => extrachill_events_render_venue_show_updates_control( $this->venue, 'venue_updates_archive' ) );
	}

	public function test_venue_archive_guest_form_opens_from_one_button(): void {
		$html = $this->only_match( '#<details>.*</details>#s', $this->archive_control() )[0];
		$this->assertStringContainsString( '<summary class="button-secondary button-small"', $html );
		$this->assertStringContainsString( 'id="ec-venue-show-updates"', $html );
		$this->assertStringContainsString( 'data-digest-scope="venue"', $html );
	}

	public function test_venue_archive_shows_the_signed_in_toggle_without_a_disclosure(): void {
		wp_set_current_user( self::factory()->user->create() );
		$html = $this->archive_control();
		$this->assertStringNotContainsString( '<details', $html );
		$this->assertStringContainsString( 'id="ec-venue-show-updates"', $html );
		$this->assertStringContainsString( 'venue-updates-toggle-venue_updates_archive', $html );
	}

	public function test_venue_toggle_loads_only_its_own_piece(): void {
		wp_set_current_user( $this->create_user() );
		$this->probe_directives( 'Get show updates' );
		$html = $this->venue_panel();

		$this->assertSame( array( 'extrachill-events/subscription-toggle' ), $this->enqueued_modules() );
		$this->assert_piece_printed( 'subscription-toggle' );
		$this->assertStringContainsString( '>Get show updates</button>', $html, 'Core prints the label from the context, over the probed text.' );
		$this->assertStringNotContainsString( 'tests/probe', $html );
		$this->only_match( '#<div data-local-scene-digest-control data-wp-interactive="extrachill/events" #', $html );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initSubscriptionToggle"', $html, 'The status check runs on hydration.' );
	}

	public function test_venue_toggle_first_paint(): void {
		wp_set_current_user( $this->create_user() );
		$html    = $this->venue_panel();
		$context = $this->context_of( $html );

		$this->assertSame( 1, wp_verify_nonce( $context['nonce'], 'wp_rest' ) );
		unset( $context['nonce'] );
		$this->assertSame(
			array(
				'endpoint'   => rest_url( 'wp-abilities/v1/abilities/' ),
				'input'      => array(
					'entity_type' => 'venue_show_updates',
					'taxonomy'    => 'venue',
					'slug'        => $this->venue->slug,
				),
				'subscribed' => false,
				'busy'       => true,
				'label'      => 'Get show updates',
				'status'     => '',
				'labels'     => array(
					'on'  => 'Getting show updates',
					'off' => 'Get show updates',
				),
				'messages'   => array(
					'on'          => 'Weekly show updates from this venue are on.',
					'off'         => 'One email a week when this venue has shows coming up.',
					'unavailable' => 'Subscription status is unavailable. Please try again.',
					'failed'      => 'Unable to update your subscription. Please try again.',
				),
			),
			$context
		);

		$button = $this->only_match( '/<button[^>]*>([^<]*)<\/button>/', $html );
		$tag    = new WP_HTML_Tag_Processor( $button[0] );
		$tag->next_tag();
		$this->assertSame( 'button-secondary button-small', $tag->get_attribute( 'class' ) );
		$this->assertSame( 'button', $tag->get_attribute( 'type' ) );
		$this->assertTrue( $tag->get_attribute( 'disabled' ), 'Disabled until hydration.' );
		$this->assertSame( 'false', $tag->get_attribute( 'aria-pressed' ) );
		$this->assertSame( 'venue-updates-toggle-venue_updates_event', $tag->get_attribute( 'data-ec-track' ) );
		$this->assertSame( 'context.busy', $tag->get_attribute( 'data-wp-bind--disabled' ) );
		$this->assertSame( 'context.subscribed', $tag->get_attribute( 'data-wp-bind--aria-pressed' ) );
		$this->assertSame( 'context.label', $tag->get_attribute( 'data-wp-text' ) );
		$this->assertSame( 'actions.toggleSubscription', $tag->get_attribute( 'data-wp-on--click' ) );
		$this->assertSame( 'Get show updates', $button[1] );
		$this->assertStringContainsString( '<p class="venue-show-updates__status" data-local-scene-digest-status data-wp-text="context.status"></p>', $html );
		$this->assertStringNotContainsString( 'data-endpoint=', $html );
		$this->assertStringNotContainsString( 'data-label-on=', $html );
	}

	/** A signed-in member on their saved city's page gets the toggle with its city defaults. */
	public function test_city_toggle_defaults_to_the_local_scene_digest(): void {
		$this->install_user_settings();
		wp_set_current_user( $this->create_user() );
		$this->assertNotWPError( wp_get_ability( 'extrachill/update-user-settings' )->execute( array( 'local_scene' => $this->city->slug ) ) );
		$html    = $this->city_panel();
		$context = $this->context_of( $html );

		$this->assertSame(
			array(
				'entity_type' => 'local_scene_digest',
				'taxonomy'    => 'location',
				'slug'        => $this->city->slug,
			),
			$context['input'] ?? null
		);
		$this->assertSame(
			array(
				'on'  => 'Subscribed to email + updates',
				'off' => 'Subscribe to email + updates',
			),
			$context['labels']
		);
		$this->assertSame( 'Weekly email and in-app updates are off.', $context['messages']['off'] );
		$this->assertStringContainsString( '>Subscribe to email + updates</button>', $html );
	}
}
