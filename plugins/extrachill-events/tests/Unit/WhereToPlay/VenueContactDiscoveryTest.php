<?php
/**
 * Venue booking-contact discovery: request budget, storage, 90-day rule (extrachill#2420).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\WhereToPlay\VenueContactDiscovery;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Discovery over real venue terms, with venue websites answered at the HTTP edge. */
final class VenueContactDiscoveryTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const NOW = 1900000000;

	/** @var array<string,string> Page HTML by URL; other URLs answer 404. */
	private array $pages = array();

	/** @var string[] Fetched URLs. */
	private array $fetched = array();

	/** Answer every request from the stored pages. */
	public function set_up(): void {
		$this->enter_events_site();
		add_filter(
			'pre_http_request',
			function ( $response, array $args, string $url ): array {
				$this->fetched[] = $url;
				return array(
					'headers'  => array(),
					'body'     => $this->pages[ $url ] ?? '',
					'response' => array(
						'code'    => isset( $this->pages[ $url ] ) ? 200 : 404,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/** Store a venue with its contact meta. */
	private function venue( array $meta = array() ): int {
		$venue_id = $this->create_term( 'venue', uniqid( 'Venue ' ) );
		foreach ( $meta as $key => $value ) {
			update_term_meta( $venue_id, $key, $value );
		}
		return $venue_id;
	}

	/** Read one stored value; missing meta is an empty string. */
	private function stored( int $venue_id, string $key ): string {
		return (string) get_term_meta( $venue_id, $key, true );
	}

	/** Discovery at a fixed time. */
	private function discovery(): VenueContactDiscovery {
		return new VenueContactDiscovery( array( 'now' => static fn(): int => self::NOW ) );
	}

	public function test_ninety_day_recheck_rule(): void {
		$this->assertTrue( VenueContactDiscovery::needs_check( '', self::NOW ), 'Never checked.' );
		$this->assertTrue( VenueContactDiscovery::needs_check( 0, self::NOW ) );
		$this->assertFalse( VenueContactDiscovery::needs_check( self::NOW - 89 * 86400, self::NOW ) );
		$this->assertTrue( VenueContactDiscovery::needs_check( self::NOW - 90 * 86400, self::NOW ) );
		$this->assertTrue( VenueContactDiscovery::needs_check( (string) ( self::NOW - 200 * 86400 ), self::NOW ) );
	}

	public function test_due_is_deduped_and_capped(): void {
		$contacts = array(
			1 => array( 'checked_at' => 0 ),
			2 => array( 'checked_at' => self::NOW - 86400 ),
			3 => array( 'checked_at' => self::NOW - 100 * 86400 ),
			4 => array( 'checked_at' => 0 ),
			5 => array( 'checked_at' => 0 ),
		);
		$this->assertSame( array( 1, 3, 4 ), VenueContactDiscovery::due( $contacts, self::NOW ) );
		$this->assertSame( array( 1 ), VenueContactDiscovery::due( $contacts, self::NOW, 1 ) );
	}

	public function test_home_page_booking_email_is_stored_with_one_request(): void {
		$venue_id                         = $this->venue( array( VenueContactDiscovery::META_WEBSITE => 'venue.com' ) );
		$this->pages['https://venue.com'] = '<p><a href="mailto:booking@venue.com">booking@venue.com</a></p><a href="/contact">Contact</a>';
		$result                           = $this->discovery()->run( $venue_id );

		$this->assertSame( 'found_email', $result['status'] );
		$this->assertSame( 1, $result['requests'] );
		$this->assertSame( array( 'https://venue.com' ), $this->fetched );
		$this->assertSame( 'booking@venue.com', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ) );
		$this->assertSame( (string) self::NOW, $this->stored( $venue_id, VenueContactDiscovery::META_CHECKED_AT ) );
	}

	public function test_follow_up_pages_are_capped_at_three_requests_total(): void {
		$venue_id                                 = $this->venue( array( VenueContactDiscovery::META_WEBSITE => 'https://venue.com/' ) );
		$this->pages['https://venue.com/']        = '<a href="/booking">Booking</a><a href="/contact">Contact</a><a href="/talent">Talent</a><a href="/contact-us">Contact us</a>';
		$this->pages['https://venue.com/booking'] = '<p>Use the form below.</p>';
		$this->pages['https://venue.com/talent']  = '<p>Nothing</p>';
		$this->pages['https://venue.com/contact'] = '<p>For booking, email music@venue.com</p>';
		$result                                   = $this->discovery()->run( $venue_id );

		$this->assertLessThanOrEqual( VenueContactDiscovery::MAX_REQUESTS, count( $this->fetched ) );
		$this->assertSame( 3, $result['requests'] );
		$this->assertSame( 'found_url', $result['status'], 'Only two follow-ups run; the contact page past the budget is never fetched.' );
		$this->assertSame( 'https://venue.com/booking', $this->stored( $venue_id, VenueContactDiscovery::META_URL ) );
		$this->assertSame( '', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ) );
	}

	public function test_email_on_a_follow_up_page_is_found(): void {
		$venue_id                                 = $this->venue( array( VenueContactDiscovery::META_WEBSITE => 'https://venue.com/' ) );
		$this->pages['https://venue.com/']        = '<a href="/contact">Contact</a><p>info@venue.com</p>';
		$this->pages['https://venue.com/contact'] = '<h2>Booking inquiries</h2><p>Write to shows@venue.com</p>';
		$result                                   = $this->discovery()->run( $venue_id );

		$this->assertSame( 'found_email', $result['status'] );
		$this->assertSame( 'shows@venue.com', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ) );
	}

	public function test_checked_at_is_set_when_nothing_is_found_and_old_values_clear(): void {
		$venue_id                          = $this->venue(
            array(
			VenueContactDiscovery::META_WEBSITE => 'https://venue.com/',
			VenueContactDiscovery::META_EMAIL   => 'old@venue.com',
            ) 
        );
		$this->pages['https://venue.com/'] = '<p>Contact us at info@venue.com</p>';
		$result                            = $this->discovery()->run( $venue_id );

		$this->assertSame( 'none', $result['status'] );
		$this->assertSame( (string) self::NOW, $this->stored( $venue_id, VenueContactDiscovery::META_CHECKED_AT ) );
		$this->assertSame( '', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ) );
	}

	public function test_fetch_error_and_missing_website_still_stamp_checked_at(): void {
		$venue_id = $this->venue(
            array(
			VenueContactDiscovery::META_WEBSITE => 'https://down.example/',
			VenueContactDiscovery::META_EMAIL   => 'booking@down.example',
            ) 
        );
		$this->assertSame( 'error', $this->discovery()->run( $venue_id )['status'] );
		$this->assertSame( (string) self::NOW, $this->stored( $venue_id, VenueContactDiscovery::META_CHECKED_AT ) );
		$this->assertSame( 'booking@down.example', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ), 'A failed fetch keeps the earlier find.' );

		$venue_id = $this->venue();
		$this->assertSame( 'no_website', $this->discovery()->run( $venue_id )['status'] );
		$this->assertSame( (string) self::NOW, $this->stored( $venue_id, VenueContactDiscovery::META_CHECKED_AT ) );
	}

	public function test_fresh_venues_are_skipped_unless_forced_and_dry_run_writes_nothing(): void {
		$venue_id                          = $this->venue(
            array(
			VenueContactDiscovery::META_WEBSITE    => 'https://venue.com/',
			VenueContactDiscovery::META_CHECKED_AT => (string) ( self::NOW - 86400 ),
            ) 
        );
		$this->pages['https://venue.com/'] = '<a href="mailto:booking@venue.com">Booking</a>';

		$this->assertSame( 'skipped', $this->discovery()->run( $venue_id )['status'] );
		$this->assertSame( array(), $this->fetched );

		$dry = $this->discovery()->run( $venue_id, true, true );
		$this->assertSame( 'found_email', $dry['status'] );
		$this->assertSame( '', $this->stored( $venue_id, VenueContactDiscovery::META_EMAIL ) );
		$this->assertSame( (string) ( self::NOW - 86400 ), $this->stored( $venue_id, VenueContactDiscovery::META_CHECKED_AT ) );
	}

	public function test_website_normalization(): void {
		$this->assertSame( 'https://venue.com', VenueContactDiscovery::normalize_website( ' venue.com ' ) );
		$this->assertSame( 'http://venue.com/', VenueContactDiscovery::normalize_website( 'http://venue.com/' ) );
		$this->assertSame( '', VenueContactDiscovery::normalize_website( 'mailto:a@b.com' ) );
		$this->assertSame( '', VenueContactDiscovery::normalize_website( '' ) );
	}
}
