<?php
/**
 * Inquiry handoff from the "Where should my band play?" lookup (#2251).
 *
 * @package ExtraChillBooking\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed

if ( ! function_exists( 'absint' ) ) {
	/** Test double. */
	function absint( $value ) {
		return abs( (int) $value );
	}
}

require_once dirname( __DIR__ ) . '/inc/Core/where-to-play-handoff.php';

/** Venue action swap and inquiry-sent analytics. */
final class WhereToPlayHandoffTest extends BookingTestCase {

	private const FALLBACK = array(
		'type'      => 'claim',
		'label'     => 'Tell this venue about Extra Chill',
		'url'       => 'https://events.example/venue/room/',
		'claim_url' => 'https://docs.example/managing-a-venue/',
	);

	private static function enabled(): callable {
		return static fn( int $id ) => array(
			'enabled' => true,
			'fields'  => array(),
		);
	}

	private static function url(): callable {
		return static fn( int $id ) => 'https://events.example/venue/room/#booking-inquiry';
	}

	public function test_lookup_filter_is_registered(): void {
		$this->assertNotEmpty( $GLOBALS['ec_test_filters']['extrachill_events_where_to_play_venue_action'][10] ?? array() );
	}

	public function test_booking_enabled_venue_gets_send_booking_inquiry(): void {
		$action = extrachill_booking_where_to_play_action( self::FALLBACK, 12, self::enabled(), self::url() );

		$this->assertSame( 'inquiry', $action['type'] );
		$this->assertSame( 'Send booking inquiry', $action['label'] );
		$this->assertSame( 'https://events.example/venue/room/?ec_from=where-to-play#booking-inquiry', $action['url'] );
		$this->assertSame( '', $action['claim_url'] );
	}

	public function test_existing_query_string_is_preserved(): void {
		$action = extrachill_booking_where_to_play_action( self::FALLBACK, 12, self::enabled(), static fn() => 'https://events.example/?venue=room' );
		$this->assertSame( 'https://events.example/?venue=room&ec_from=where-to-play#booking-inquiry', $action['url'] );
	}

	public function test_venues_without_booking_keep_the_claim_path(): void {
		$disabled = static fn() => array( 'enabled' => false );
		$broken   = static fn() => new WP_Error( 'invalid_booking_public_config', 'nope' );

		$this->assertSame( self::FALLBACK, extrachill_booking_where_to_play_action( self::FALLBACK, 12, $disabled, self::url() ) );
		$this->assertSame( self::FALLBACK, extrachill_booking_where_to_play_action( self::FALLBACK, 12, $broken, self::url() ) );
		$this->assertSame( self::FALLBACK, extrachill_booking_where_to_play_action( self::FALLBACK, 12, self::enabled(), static fn() => '' ) );
		$this->assertSame( self::FALLBACK, extrachill_booking_where_to_play_action( self::FALLBACK, 0, self::enabled(), self::url() ) );
	}

	public function test_referral_detection_needs_the_exact_marker(): void {
		$this->assertTrue( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/?ec_from=where-to-play' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( 'https://events.example/venue/room/?ec_from=elsewhere' ) );
		$this->assertFalse( extrachill_booking_is_where_to_play_referral( '' ) );
	}

	public function test_inquiry_from_lookup_is_tracked_once_per_receipt(): void {
		$tracked = array();
		$seen    = array();
		$tracker = static function ( array $data ) use ( &$tracked ): void {
			$tracked[] = $data;
		};
		$guard   = static function ( string $id ) use ( &$seen ): bool {
			if ( isset( $seen[ $id ] ) ) {
				return true;
			}
			$seen[ $id ] = true;
			return false;
		};
		$receipt = array(
			'public_id'     => '7a9f0b0e-1d3c-4b5a-9e8f-0123456789ab',
			'venue_term_id' => 12,
			'submitted_at'  => '2030-01-01T00:00:00Z',
		);
		$referer = 'https://events.example/venue/room/?ec_from=where-to-play';

		$this->assertTrue( extrachill_booking_track_where_to_play_inquiry( $receipt, $referer, $tracker, $guard ) );
		$this->assertFalse( extrachill_booking_track_where_to_play_inquiry( $receipt, $referer, $tracker, $guard ), 'Idempotent replays are not counted twice.' );
		$this->assertSame(
			array(
				array(
					'venue_term_id' => 12,
					'surface'       => 'where_to_play',
				),
			),
			$tracked
		);
	}

	public function test_other_inquiries_and_failures_are_not_tracked(): void {
		$tracked = array();
		$tracker = static function ( array $data ) use ( &$tracked ): void {
			$tracked[] = $data;
		};
		$never   = static fn() => false;

		$this->assertFalse( extrachill_booking_track_where_to_play_inquiry( array( 'public_id' => 'x', 'venue_term_id' => 1 ), 'https://events.example/venue/room/', $tracker, $never ) );
		$this->assertFalse( extrachill_booking_track_where_to_play_inquiry( new WP_Error( 'booking_inquiry_rate_limited', 'slow down' ), 'https://events.example/?ec_from=where-to-play', $tracker, $never ) );
		$this->assertSame( array(), $tracked );
	}
}
