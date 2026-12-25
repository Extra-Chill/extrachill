<?php
/**
 * Inquiry handoff from the "Where should my band play?" lookup (#2251).
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Tests read and clear disposable analytics rows directly.

use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Core\VenueBookingEmbed;

require_once __DIR__ . '/BookingStateTestCase.php';

/** Venue action swap from stored venue config, and inquiry-sent analytics in the real events table. */
final class WhereToPlayHandoffTest extends BookingStateTestCase {

	private const FALLBACK = array(
		'type'      => 'claim',
		'label'     => 'Tell this venue about Extra Chill',
		'url'       => 'https://events.example/venue/room/',
		'claim_url' => 'https://docs.example/managing-a-venue/',
	);

	/** Accept inquiries at the test venue, on the Events site. */
	public function set_up(): void {
		// Admission refuses to run anywhere but the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$config                     = ( new VenueBookingConfig() )->defaults();
		$config['enabled']          = true;
		$config['intake']['fields'] = array();
		$config['spaces']           = array(
			array(
				'key'        => 'main-room',
				'name'       => 'Main Room',
				'is_default' => true,
			),
		);
		$this->configure( $config );
	}

	/** Forget the referring page. */
	public function tear_down(): void {
		unset( $_SERVER['HTTP_REFERER'] );
		parent::tear_down();
	}

	public function test_lookup_filter_is_registered(): void {
		$this->assertSame( 10, has_filter( 'extrachill_events_where_to_play_venue_action', 'extrachill_booking_where_to_play_action' ) );
	}

	public function test_booking_enabled_venue_gets_send_booking_inquiry(): void {
		$action = $this->action( $this->venue_id );

		$this->assertSame( 'inquiry', $action['type'] );
		$this->assertSame( 'Send booking inquiry', $action['label'] );
		$this->assertSame( $this->marked_url(), $action['url'] );
		$this->assertStringEndsWith( 'ec_from=where-to-play#booking-inquiry', $action['url'] );
		$this->assertSame( '', $action['claim_url'] );
	}

	public function test_existing_query_string_is_preserved(): void {
		add_filter( 'term_link', static fn(): string => 'https://events.example/?venue=room' );
		$this->assertSame( 'https://events.example/?venue=room&ec_from=where-to-play#booking-inquiry', $this->action( $this->venue_id )['url'] );
	}

	public function test_venues_without_booking_keep_the_claim_path(): void {
		$this->assertSame( self::FALLBACK, $this->action( 0 ) );

		$unlinked = static fn(): WP_Error => new WP_Error( 'invalid_term' );
		add_filter( 'term_link', $unlinked );
		$this->assertSame( self::FALLBACK, $this->action( $this->venue_id ), 'A venue without a page has nowhere to send the inquiry.' );
		remove_filter( 'term_link', $unlinked );
		$this->assertSame( 'inquiry', $this->action( $this->venue_id )['type'] );

		$this->configure( array( 'enabled' => false ) );
		$this->assertSame( self::FALLBACK, $this->action( $this->venue_id ) );

		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, 'corrupt' );
		$this->assertErrorCode( 'invalid_booking_public_config', ( new VenueBookingConfig() )->get_public_projection( $this->venue_id ) );
		$this->assertSame( self::FALLBACK, $this->action( $this->venue_id ) );
	}

	public function test_referral_detection_needs_the_exact_marker(): void {
		$this->assertTrue( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/?ec_from=where-to-play' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/?ec_from=elsewhere' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( '' ) );
	}

	/**
	 * A replayed inquiry returns the same receipt and is counted once.
	 *
	 * @group host-sibling-plugins-gap
	 */
	public function test_inquiry_from_lookup_is_tracked_once_per_receipt(): void {
		$this->clear_events();
		$receipt = $this->send_inquiry( 'from-lookup', $this->marked_url() );
		$this->assertNotWPError( $receipt );
		$replay = $this->send_inquiry( 'from-lookup', $this->marked_url() );
		$this->assertNotWPError( $replay );
		$this->assertSame( $receipt['public_id'], $replay['public_id'] );

		$events = $this->events();
		$this->assertCount( 1, $events, 'Idempotent replays are not counted twice.' );
		$data = json_decode( $events[0]['event_data'], true );
		$this->assertSame( $this->venue_id, $data['venue_term_id'] );
		$this->assertSame( 'where_to_play', $data['surface'] );
	}

	/**
	 * Other pages and refused inquiries leave no analytics event.
	 *
	 * @group host-sibling-plugins-gap
	 */
	public function test_other_inquiries_and_failures_are_not_tracked(): void {
		$this->clear_events();
		$this->assertNotWPError( $this->send_inquiry( 'from-venue', get_term_link( $this->venue_id, 'venue' ) ) );
		$this->configure( array( 'enabled' => false ) );
		$this->assertWPError( $this->send_inquiry( 'refused', $this->marked_url() ) );
		$this->assertSame( array(), $this->events() );
	}

	/** Ask the lookup's own filter what to offer for one venue. */
	private function action( int $venue_id ): array {
		return apply_filters( 'extrachill_events_where_to_play_venue_action', self::FALLBACK, $venue_id );
	}

	/** The venue's real inquiry URL with the lookup marker ahead of its fragment. */
	private function marked_url(): string {
		list( $page, $fragment ) = explode( '#', VenueBookingEmbed::booking_url( get_term( $this->venue_id, 'venue' ) ), 2 );
		return $page . ( str_contains( $page, '?' ) ? '&' : '?' ) . 'ec_from=where-to-play#' . $fragment;
	}

	/** Submit an inquiry through the registered ability, as sent from one page. */
	private function send_inquiry( string $key, string $referer ) {
		$_SERVER['HTTP_REFERER'] = $referer;
		return wp_get_ability( 'extrachill/create-booking-inquiry' )->execute(
			array(
				'idempotency_key'     => $key,
				'venue_term_id'       => $this->venue_id,
				'artist_name'         => 'New Band',
				'requested_space_key' => 'main-room',
				'requested_start_at'  => '2027-01-15 20:00:00',
				'requested_end_at'    => '2027-01-15 23:00:00',
				'intake'              => array(
					'config_revision' => ( new VenueBookingConfig() )->get_public_projection( $this->venue_id )['revision'],
					'message'         => 'Please consider us.',
					'fields'          => array(),
					'consent'         => array(
						'id'       => 'booking-privacy',
						'version'  => 1,
						'accepted' => true,
					),
				),
			)
		);
	}

	/** Start from an empty analytics table. */
	private function clear_events(): void {
		global $wpdb;
		$this->assertTrue( extrachill_analytics_events_ensure_ready() );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', extrachill_analytics_events_table() ) );
	}

	/** Stored inquiry-sent events. */
	private function events(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event_type = %s ORDER BY id', extrachill_analytics_events_table(), EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT ), ARRAY_A );
	}
}
