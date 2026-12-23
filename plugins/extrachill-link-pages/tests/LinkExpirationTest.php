<?php
/**
 * Link expiration instants: offsets, the site time zone, and unusable values.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

/** Verifies when a link ends and that unusable values never remove it. */
final class LinkExpirationTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/New_York' );
		$this->create_link_page();
		update_post_meta( 40, '_link_expiration_enabled', '1' );
	}

	/** Build one section holding a single link with the given end value. */
	private function sections( string $expires_at ): array {
		return array(
			array(
				'id'            => '40-section-1',
				'section_title' => '',
				'links'         => array(
					array(
						'id'         => '40-link-1',
						'link_text'  => 'Show',
						'link_url'   => 'https://example.com/show',
						'expires_at' => $expires_at,
					),
				),
			),
		);
	}

	/** Run cleanup and report whether the stored link remains. */
	private function survives_cleanup(): bool {
		$this->assertTrue( ec_cleanup_expired_link_page_links() );
		return array() !== get_post_meta( 40, '_link_page_links', true );
	}

	/** Stored value and the UTC time it ends. */
	public static function ending_values(): array {
		return array(
			'UTC instant'             => array( '2026-12-25T01:00:00.000Z', '2026-12-25 01:00:00' ),
			'offset beats site zone'  => array( '2026-12-24T20:00:00-08:00', '2026-12-25 04:00:00' ),
			'no offset, winter (EST)' => array( '2026-12-24T20:00', '2026-12-25 01:00:00' ),
			'no offset, summer (EDT)' => array( '2026-07-04T20:00', '2026-07-05 00:00:00' ),
		);
	}

	/**
	 * A stored value names one exact instant.
	 *
	 * @dataProvider ending_values
	 */
	public function test_stored_value_names_its_instant( string $value, string $end ): void {
		$this->assertSame( strtotime( $end . ' UTC' ), ec_link_page_expiration_datetime( $value )->getTimestamp() );
	}

	/** Formats a stored value can take, and the time zone each is written in. */
	public static function stored_formats(): array {
		return array(
			'UTC instant'            => array( 'Y-m-d\TH:i:s\Z', 'UTC' ),
			'offset beats site zone' => array( DATE_ATOM, 'America/Los_Angeles' ),
			'no offset, site zone'   => array( 'Y-m-d\TH:i', 'America/New_York' ),
		);
	}

	/**
	 * A link stays until its end time and is removed after it.
	 *
	 * Two hours either side is shorter than any gap between these time zones, so
	 * reading a value in the wrong one keeps or removes the wrong link.
	 *
	 * @dataProvider stored_formats
	 */
	public function test_link_ends_at_the_stored_time( string $format, string $zone ): void {
		$now    = new DateTimeImmutable( 'now', new DateTimeZone( $zone ) );
		$future = $this->sections( $now->modify( '+2 hours' )->format( $format ) );
		update_post_meta( 40, '_link_page_links', $future );
		$this->assertTrue( $this->survives_cleanup() );
		$this->assertSame( $future, get_post_meta( 40, '_link_page_links', true ), 'Cleanup must not rewrite a link that has not ended.' );

		update_post_meta( 40, '_link_page_links', $this->sections( $now->modify( '-2 hours' )->format( $format ) ) );
		$this->assertFalse( $this->survives_cleanup() );
	}

	/** Values that name no complete calendar date. */
	public static function unusable_values(): array {
		return array(
			'text'            => array( 'not-a-date' ),
			'relative'        => array( 'now' ),
			'time only'       => array( '20:00' ),
			'military zone'   => array( 'x' ),
			'impossible date' => array( '2026-02-31T20:00' ),
			'zero date'       => array( '0000-00-00 00:00:00' ),
		);
	}

	/**
	 * A value that names no instant is kept and returned unchanged.
	 *
	 * @dataProvider unusable_values
	 */
	public function test_unusable_value_keeps_the_link( string $value ): void {
		update_post_meta( 40, '_link_page_links', $this->sections( $value ) );
		$this->assertTrue( $this->survives_cleanup() );
		$this->assertSame( $value, ec_read_link_page_persistence( 40 )['link_sections'][0]['links'][0]['expires_at'] );
	}

	public function test_reads_give_old_values_the_site_offset_without_migrating_them(): void {
		$stored = $this->sections( '2026-12-24T20:00' );
		update_post_meta( 40, '_link_page_links', $stored );
		$data = ec_read_link_page_persistence( 40 );
		$this->assertSame( '2026-12-24T20:00:00-05:00', $data['link_sections'][0]['links'][0]['expires_at'] );
		$this->assertSame( $data['links'], $data['link_sections'] );
		$this->assertSame( $stored, get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_saves_store_an_explicit_offset(): void {
		foreach ( array(
			'2026-12-25T01:00:00.000Z' => '2026-12-25T01:00:00+00:00',
			'2026-07-04T20:00'         => '2026-07-04T20:00:00-04:00',
			'not-a-date'               => 'not-a-date',
		) as $submitted => $expected ) {
			$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $this->sections( $submitted ) ) ) );
			$this->assertSame( $expected, get_post_meta( 40, '_link_page_links', true )[0]['links'][0]['expires_at'] );
		}
	}
}
