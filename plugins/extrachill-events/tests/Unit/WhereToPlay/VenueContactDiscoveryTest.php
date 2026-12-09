<?php
/**
 * Venue booking-contact discovery: request budget, storage, 90-day rule (extrachill#2420).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/VenueContactDiscovery.php';

/** Discovery over an in-memory fetcher and term meta store. */
final class VenueContactDiscoveryTest extends \BookingTestCase {

	private const NOW = 1900000000;

	/** @var array<int,array<string,string>> In-memory term meta. */
	private array $meta = array();

	/** @var array<string,mixed> url => html or WP_Error. */
	private array $pages = array();

	/** @var string[] Fetched URLs. */
	private array $fetched = array();

	protected function tearDown(): void {
		$this->meta    = array();
		$this->pages   = array();
		$this->fetched = array();
		parent::tearDown();
	}

	private function discovery(): VenueContactDiscovery {
		return new VenueContactDiscovery(
			array(
				'fetch'    => function ( string $url ) {
					$this->fetched[] = $url;
					return $this->pages[ $url ] ?? new \WP_Error( 'http_404', 'HTTP 404' );
				},
				'get_meta' => fn( int $id, string $key ) => $this->meta[ $id ][ $key ] ?? '',
				'set_meta' => function ( int $id, string $key, string $value ): void {
					if ( '' === $value ) {
						unset( $this->meta[ $id ][ $key ] );
						return;
					}
					$this->meta[ $id ][ $key ] = $value;
				},
				'now'      => static fn(): int => self::NOW,
			)
		);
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
		$this->meta[10]                       = array( VenueContactDiscovery::META_WEBSITE => 'venue.com' );
		$this->pages['https://venue.com']     = '<p><a href="mailto:booking@venue.com">booking@venue.com</a></p><a href="/contact">Contact</a>';
		$result                               = $this->discovery()->run( 10 );

		$this->assertSame( 'found_email', $result['status'] );
		$this->assertSame( 1, $result['requests'] );
		$this->assertSame( array( 'https://venue.com' ), $this->fetched );
		$this->assertSame( 'booking@venue.com', $this->meta[10][ VenueContactDiscovery::META_EMAIL ] );
		$this->assertSame( (string) self::NOW, $this->meta[10][ VenueContactDiscovery::META_CHECKED_AT ] );
	}

	public function test_follow_up_pages_are_capped_at_three_requests_total(): void {
		$this->meta[11]                            = array( VenueContactDiscovery::META_WEBSITE => 'https://venue.com/' );
		$this->pages['https://venue.com/']         = '<a href="/booking">Booking</a><a href="/contact">Contact</a><a href="/talent">Talent</a><a href="/contact-us">Contact us</a>';
		$this->pages['https://venue.com/booking']  = '<p>Use the form below.</p>';
		$this->pages['https://venue.com/talent']   = '<p>Nothing</p>';
		$this->pages['https://venue.com/contact']  = '<p>For booking, email music@venue.com</p>';
		$result                                    = $this->discovery()->run( 11 );

		$this->assertLessThanOrEqual( VenueContactDiscovery::MAX_REQUESTS, count( $this->fetched ) );
		$this->assertSame( 3, $result['requests'] );
		$this->assertSame( 'found_url', $result['status'], 'Only two follow-ups run; the contact page past the budget is never fetched.' );
		$this->assertSame( 'https://venue.com/booking', $this->meta[11][ VenueContactDiscovery::META_URL ] );
		$this->assertArrayNotHasKey( VenueContactDiscovery::META_EMAIL, $this->meta[11] );
	}

	public function test_email_on_a_follow_up_page_is_found(): void {
		$this->meta[12]                           = array( VenueContactDiscovery::META_WEBSITE => 'https://venue.com/' );
		$this->pages['https://venue.com/']        = '<a href="/contact">Contact</a><p>info@venue.com</p>';
		$this->pages['https://venue.com/contact'] = '<h2>Booking inquiries</h2><p>Write to shows@venue.com</p>';
		$result                                   = $this->discovery()->run( 12 );

		$this->assertSame( 'found_email', $result['status'] );
		$this->assertSame( 'shows@venue.com', $this->meta[12][ VenueContactDiscovery::META_EMAIL ] );
	}

	public function test_checked_at_is_set_when_nothing_is_found_and_old_values_clear(): void {
		$this->meta[13]                    = array(
			VenueContactDiscovery::META_WEBSITE => 'https://venue.com/',
			VenueContactDiscovery::META_EMAIL   => 'old@venue.com',
		);
		$this->pages['https://venue.com/'] = '<p>Contact us at info@venue.com</p>';
		$result                            = $this->discovery()->run( 13 );

		$this->assertSame( 'none', $result['status'] );
		$this->assertSame( (string) self::NOW, $this->meta[13][ VenueContactDiscovery::META_CHECKED_AT ] );
		$this->assertArrayNotHasKey( VenueContactDiscovery::META_EMAIL, $this->meta[13] );
	}

	public function test_fetch_error_and_missing_website_still_stamp_checked_at(): void {
		$this->meta[14] = array(
			VenueContactDiscovery::META_WEBSITE => 'https://down.example/',
			VenueContactDiscovery::META_EMAIL   => 'booking@down.example',
		);
		$this->assertSame( 'error', $this->discovery()->run( 14 )['status'] );
		$this->assertSame( (string) self::NOW, $this->meta[14][ VenueContactDiscovery::META_CHECKED_AT ] );
		$this->assertSame( 'booking@down.example', $this->meta[14][ VenueContactDiscovery::META_EMAIL ], 'A failed fetch keeps the earlier find.' );

		$this->meta[15] = array();
		$this->assertSame( 'no_website', $this->discovery()->run( 15 )['status'] );
		$this->assertSame( (string) self::NOW, $this->meta[15][ VenueContactDiscovery::META_CHECKED_AT ] );
	}

	public function test_fresh_venues_are_skipped_unless_forced_and_dry_run_writes_nothing(): void {
		$this->meta[16]                    = array(
			VenueContactDiscovery::META_WEBSITE    => 'https://venue.com/',
			VenueContactDiscovery::META_CHECKED_AT => (string) ( self::NOW - 86400 ),
		);
		$this->pages['https://venue.com/'] = '<a href="mailto:booking@venue.com">Booking</a>';

		$this->assertSame( 'skipped', $this->discovery()->run( 16 )['status'] );
		$this->assertSame( array(), $this->fetched );

		$dry = $this->discovery()->run( 16, true, true );
		$this->assertSame( 'found_email', $dry['status'] );
		$this->assertArrayNotHasKey( VenueContactDiscovery::META_EMAIL, $this->meta[16] );
		$this->assertSame( (string) ( self::NOW - 86400 ), $this->meta[16][ VenueContactDiscovery::META_CHECKED_AT ] );
	}

	public function test_website_normalization(): void {
		$this->assertSame( 'https://venue.com', VenueContactDiscovery::normalize_website( ' venue.com ' ) );
		$this->assertSame( 'http://venue.com/', VenueContactDiscovery::normalize_website( 'http://venue.com/' ) );
		$this->assertSame( '', VenueContactDiscovery::normalize_website( 'mailto:a@b.com' ) );
		$this->assertSame( '', VenueContactDiscovery::normalize_website( '' ) );
	}
}
