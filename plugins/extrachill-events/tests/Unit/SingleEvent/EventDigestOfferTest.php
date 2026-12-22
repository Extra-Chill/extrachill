<?php
/**
 * Single-event Local Scene digest offer (extrachill-events#962).
 *
 * Runs against the real extrachill-users settings and subscription abilities,
 * registered here because the sandbox builds its ability registry before that
 * plugin adds its hooks.
 * Only the analytics ability, owned by a plugin this sandbox does not run, is
 * replaced by a recorder.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * @covers ::extrachill_events_render_event_digest_offer
 * @covers ::extrachill_events_subscribe_to_event_digest
 */
final class EventDigestOfferTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const MODULE  = 'extrachill-events/digest-offer';
	private const TRACKER = 'extrachill/track-analytics-event';

	/** Abilities each extrachill-users registrar owns. */
	private const USER_ABILITIES = array(
		'extrachill_users_register_settings_abilities' => array(
			'extrachill/get-user-settings',
			'extrachill/update-user-settings',
			'extrachill/change-user-email',
			'extrachill/change-user-password',
		),
		'extrachill_users_register_entity_subscription_abilities' => array(
			'extrachill/entity-subscribe',
			'extrachill/entity-unsubscribe',
			'extrachill/entity-subscription-status',
			'extrachill/list-entity-subscriptions',
			'extrachill/resolve-entity-subscription-recipients',
		),
	);

	/** @var string[] Abilities this test registered. */
	private array $registered = array();

	/** @var int Event in Charleston. */
	private int $event_id;

	/** @var WP_Term Charleston. */
	private WP_Term $city;

	/** @var ArrayObject Recorded analytics inputs. */
	private ArrayObject $tracked;

	/** Store two cities and an event in Charleston. */
	public function set_up(): void {
		$this->enter_events_site();
		$_GET = array();
		wp_dequeue_script_module( self::MODULE );
		$this->register_user_abilities();
		$this->tracked = $this->record_ability( self::TRACKER );
		$this->city    = get_term( $this->create_city( 'Charleston' ), 'location' );
		$this->create_city( 'Columbia' );
		$this->event_id = $this->create_event( array(), '', array( 'location' => $this->city->term_id ) );
	}

	/** Remove the recording ability and request state. */
	public function tear_down(): void {
		array_map( 'wp_unregister_ability', array( self::TRACKER, ...$this->registered ) );
		$this->registered = array();
		$_GET             = array();
		$this->leave_events_site();
	}

	/** Run the extrachill-users registrars whose abilities are missing. */
	private function register_user_abilities(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		extrachill_users_register_category();
		array_pop( $wp_current_filter );

		foreach ( self::USER_ABILITIES as $registrar => $names ) {
			$present = array_filter( $names, 'wp_has_ability' );
			if ( $present === $names ) {
				continue;
			}
			array_map( 'wp_unregister_ability', $present );
			$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
			$registrar();
			array_pop( $wp_current_filter );
			array_push( $this->registered, ...array_diff( $names, $present ) );
		}
	}

	/** Sign in a new member, optionally with a saved city. */
	private function login( string $scene = '' ): int {
		$user_id = $this->create_user();
		wp_set_current_user( $user_id );
		if ( '' !== $scene ) {
			$this->assertNotWPError( wp_get_ability( 'extrachill/update-user-settings' )->execute( array( 'local_scene' => $scene ) ) );
		}
		return $user_id;
	}

	/** The member's saved city slug. */
	private function saved_scene( int $user_id ): string {
		return (string) get_user_meta( $user_id, EXTRACHILL_USERS_LOCAL_SCENE_META_KEY, true );
	}

	/** Subscribe the current member through the event. */
	private function subscribe( string $surface = 'event_page', bool $via_continuation = false ): string {
		return extrachill_events_subscribe_to_event_digest( $this->event_id, $surface, $via_continuation );
	}

	/** Payloads of the recorded digest subscriptions. */
	private function digest_events(): array {
		$events = array_filter( $this->tracked->getArrayCopy(), static fn( array $call ): bool => 'local_scene_digest_subscribed' === $call['event_type'] );
		return array_column( $events, 'event_data' );
	}

	/** Render the offer. */
	private function render( int $post_id = 0 ): string {
		ob_start();
		extrachill_events_render_event_digest_offer( $post_id > 0 ? $post_id : $this->event_id, '', 'upcoming' );
		return (string) ob_get_clean();
	}

	/** Whether the offer's script module is enqueued. */
	private function module_is_enqueued(): bool {
		return in_array( self::MODULE, wp_script_modules()->get_queue(), true );
	}

	/** The raw, stable href of the anonymous sign-in link. */
	private function signin_href( string $html ): string {
		$this->assertSame( 1, preg_match( '/data-ec-track="event-digest-signin" rel="nofollow" href="([^"]+)"/', $html, $m ) );
		return html_entity_decode( $m[1] );
	}

	/** Follow the stable sign-in link like a browser: request it, then land after login. */
	private function follow_login_redirect( string $html ): void {
		parse_str( (string) wp_parse_url( $this->signin_href( $html ), PHP_URL_QUERY ), $args );
		$this->go_to(
			add_query_arg(
				array(
					'post_type'                => 'data_machine_events',
					'p'                        => $this->event_id,
					'ec_events_intent_request' => $args['ec_events_intent_request'],
				),
				home_url( '/' )
			)
		);
		parse_str( (string) wp_parse_url( (string) extrachill_events_resolve_archive_intent_request(), PHP_URL_QUERY ), $login );
		$this->assertStringStartsWith( (string) get_permalink( $this->event_id ), $login['redirect_to'] );
		parse_str( (string) wp_parse_url( $login['redirect_to'], PHP_URL_QUERY ), $_GET );
	}

	public function test_signin_href_is_stable_then_signed_on_follow(): void {
		$first = $this->render();
		sleep( 1 );
		$href = $this->signin_href( $first );

		$this->assertSame( $href, $this->signin_href( $this->render() ), 'Two renders must produce byte-identical intent hrefs.' );
		$this->assertSame( add_query_arg( 'ec_events_intent_request', 'subscribe_digest', get_permalink( $this->event_id ) ), $href );
		$this->assertStringNotContainsString( 'ec_events_intent=', $first );

		$this->follow_login_redirect( $first );
		$claims = extrachill_verify( 'events.archive_intent', (string) $_GET['ec_events_intent'] );
		$this->assertIsArray( $claims );
		$this->assertSame( 'subscribe_digest', $claims['intent'] );
		$this->assertSame( 'charleston', $claims['term'] );
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 27, has_action( 'data_machine_events_action_buttons', 'extrachill_events_render_event_digest_offer' ) );
		$this->assertSame( 10, has_action( 'extrachill_users_entity_subscription_created', 'extrachill_events_record_digest_subscription' ) );
	}

	public function test_city_resolves_only_from_city_depth_location(): void {
		$this->assertSame( $this->city->term_id, extrachill_events_get_event_scene_term( $this->event_id )->term_id );

		$state_only  = $this->create_event( array(), '', array( 'location' => $this->city->parent ) );
		$no_location = $this->create_event();
		$this->assertNull( extrachill_events_get_event_scene_term( $state_only ) );
		$this->assertNull( extrachill_events_get_event_scene_term( $no_location ) );
		$this->assertSame( '', $this->render( $no_location ) );
	}

	public function test_anonymous_prompt_names_city_without_the_offer_script(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'Get this week&#039;s shows in Charleston by email', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="event_digest_offer"', $html );
		$this->assertStringContainsString( 'class="notice notice-info event-digest-offer"', $html );
		// Anonymous offers have nothing to dismiss or reframe.
		$this->assertFalse( $this->module_is_enqueued() );
		$this->assertStringNotContainsString( 'initDigestOffer', $html );
	}

	public function test_actionable_offer_renders_events_store_directives_and_state(): void {
		$this->login( 'charleston' );

		$html = $this->render();

		$this->assertTrue( $this->module_is_enqueued() );
		$this->assertStringContainsString( 'data-wp-interactive="extrachill/events"', $html );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initDigestOffer"', $html );
		$this->assertStringContainsString( 'data-wp-bind--hidden="context.dismissed"', $html );
		$this->assertStringContainsString( 'aria-labelledby="ec-event-digest-heading"', $html );
		$this->assertSame( 1, preg_match( "/data-wp-context='([^']+)'/", $html, $m ) );
		$this->assertSame(
			array(
				'city'            => 'charleston',
				'ready'           => false,
				'dismissed'       => false,
				'heading'         => "Get this week's shows in Charleston by email",
				'postMarkHeading' => "You're in. Get the rest of this week's shows in Charleston by email",
				'surface'         => 'event_page',
			),
			json_decode( html_entity_decode( $m[1] ), true )
		);
		$this->assertStringContainsString( '<strong data-wp-text="context.heading">Get this week&#039;s shows in Charleston by email</strong>', $html );
		$this->assertStringContainsString( 'value="event_page" data-wp-bind--value="context.surface"', $html );
		// No-JS first paint: the dismiss control is hidden until the store hydrates.
		$this->assertSame( 1, preg_match( '/<button[^>]*data-ec-track="event-digest-dismiss"[^>]*>/', $html, $button ) );
		$this->assertStringContainsString( ' hidden ', $button[0] );
		$this->assertStringContainsString( 'data-wp-bind--hidden="!context.ready"', $button[0] );
		$this->assertStringContainsString( 'data-wp-on--click="actions.dismissDigestOffer"', $button[0] );
		$this->assertStringContainsString( 'type="button"', $button[0] );
	}

	public function test_subscribed_offer_stays_plain_markup(): void {
		$this->login();
		$_GET       = array( 'digest_status' => 'subscribed' );
		$subscribed = $this->render();

		$this->assertStringContainsString( 'data-event-digest-mode="subscribed"', $subscribed );
		$this->assertStringNotContainsString( 'data-wp-', $subscribed );
		$this->assertStringNotContainsString( 'event-digest-dismiss', $subscribed );
		$this->assertFalse( $this->module_is_enqueued() );
	}

	public function test_member_without_scene_gets_one_click_set_scene_offer(): void {
		$this->login();

		$html = $this->render();

		$this->assertStringContainsString( 'data-event-digest-mode="set_scene"', $html );
		$this->assertStringContainsString( 'saves Charleston as your city', $html );
		$this->assertStringContainsString( 'data-ec-track="event-digest-subscribe"', $html );
		$this->assertSame( 1, preg_match( '/name="extrachill_events_digest_nonce" value="([^"]+)"/', $html, $m ) );
		$this->assertSame( 1, wp_verify_nonce( $m[1], 'extrachill_events_event_digest_' . $this->event_id ) );
	}

	public function test_failed_status_keeps_the_offer_with_a_retry_notice(): void {
		$this->login( 'charleston' );
		$this->assertStringContainsString( 'data-event-digest-mode="subscribe"', $this->render() );

		$_GET = array( 'digest_status' => 'failed' );
		$html = $this->render();

		$this->assertStringContainsString( 'data-event-digest-mode="subscribe"', $html );
		$this->assertStringContainsString( 'We could not turn that on. Nothing was changed.', $html );
	}

	public function test_member_in_another_city_sees_nothing_and_cannot_subscribe(): void {
		$user_id = $this->login( 'columbia' );

		$this->assertSame( '', $this->render() );
		$this->assertSame( 'failed', $this->subscribe() );
		$this->assertSame( 'columbia', $this->saved_scene( $user_id ) );
		$this->assertFalse( extrachill_events_event_digest_is_subscribed( $this->city ) );
	}

	public function test_one_click_sets_scene_subscribes_and_emits_once(): void {
		$user_id = $this->login();

		$this->assertSame( 'subscribed', $this->subscribe() );
		$this->assertSame( 'charleston', $this->saved_scene( $user_id ) );
		$this->assertTrue( extrachill_events_event_digest_is_subscribed( $this->city ) );
		$this->assertSame(
			array(
				array(
					'user_id'          => $user_id,
					'surface'          => 'event_page',
					'via_continuation' => false,
					'event_id'         => $this->event_id,
				),
			),
			$this->digest_events()
		);
	}

	public function test_anonymous_continuation_round_trip_subscribes_exactly_once(): void {
		$this->follow_login_redirect( $this->render() );
		$user_id = $this->login();

		$confirm = $this->render();
		$this->assertStringContainsString( 'data-event-digest-mode="confirm"', $confirm );
		$this->assertStringContainsString( 'name="extrachill_events_digest_continuation" value="1"', $confirm );
		$this->assertStringContainsString( 'autofocus', $confirm );
		$this->assertStringNotContainsString( 'data-wp-', $confirm, 'Confirm is a plain one-click form.' );
		$this->assertStringNotContainsString( 'event-digest-dismiss', $confirm );
		$this->assertStringContainsString( 'action="' . esc_url( get_permalink( $this->event_id ) ) . '#ec-event-digest"', $confirm );

		$this->assertSame( 'subscribed', $this->subscribe( 'event_page', true ) );
		$this->assertSame( 'subscribed', $this->subscribe( 'event_page', true ) );
		$this->assertCount( 1, $this->digest_events(), 'A replayed confirm must not double count.' );
		$this->assertTrue( $this->digest_events()[0]['via_continuation'] );

		$_GET = array( 'digest_status' => 'subscribed' );
		$this->assertStringContainsString( 'You&#039;re getting this week&#039;s shows in Charleston', $this->render() );
		$_GET = array();
		$this->assertSame( '', $this->render(), 'Hidden once subscribed.' );
		$this->assertSame( 'charleston', $this->saved_scene( $user_id ) );
	}

	public function test_continuation_for_member_in_another_city_says_it_switches_city(): void {
		$this->follow_login_redirect( $this->render() );
		$user_id = $this->login( 'columbia' );

		$this->assertStringContainsString( 'switches your city from Columbia to Charleston', $this->render() );
		$this->assertSame( 'subscribed', $this->subscribe( 'event_page', true ) );
		$this->assertSame( 'charleston', $this->saved_scene( $user_id ) );
	}

	public function test_tampered_continuation_is_ignored(): void {
		$_GET['ec_events_intent'] = 'forged';
		$this->login();

		$this->assertStringContainsString( 'data-event-digest-mode="set_scene"', $this->render() );
	}

	public function test_post_mark_surface_is_recorded_and_unknown_surfaces_are_normalized(): void {
		$this->login( 'charleston' );
		$this->subscribe( 'post_mark' );
		$this->login( 'charleston' );
		$this->subscribe( 'somewhere-else' );

		$this->assertSame( array( 'post_mark', 'event_page' ), array_column( $this->digest_events(), 'surface' ) );
	}

	public function test_other_entity_types_never_emit_digest_events(): void {
		$this->assertFalse( extrachill_events_record_digest_subscription( 5, array( 'entity_type' => 'artist' ) ) );
		$this->assertSame( array(), $this->digest_events() );
	}
}
