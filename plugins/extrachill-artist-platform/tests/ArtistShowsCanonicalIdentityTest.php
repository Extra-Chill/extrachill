<?php
/**
 * The profile Shows section reads the Events projection by canonical artist term.
 *
 * Results are memoized per term ID for the whole process, so each case uses its own ID.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistShowsCanonicalIdentityTest extends EC_Artist_Platform_TestCase {
	private const NO_SHOWS = array(
		'term_id'   => 0,
		'term_slug' => '',
		'upcoming'  => array(),
		'past'      => array(),
	);

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	protected function setUp(): void {
		parent::setUp();
		$this->forbid_http_requests();
	}

	public function test_renamed_main_and_events_slugs_use_canonical_identity(): void {
		$this->publish_artist_shows(
			301,
			array(
				'term_id'   => 901,
				'term_slug' => 'renamed-events-band',
				'upcoming'  => array( array( 'event_id' => 9 ) ),
				'past'      => array( array( 'event_id' => 8 ) ),
			)
		);

		$result = ec_artist_shows_gather( 301 );

		$this->assertSame(
			array(
				'term_id'   => 901,
				'term_slug' => 'renamed-events-band',
				'upcoming'  => array( array( 'event_id' => 9 ) ),
				'past'      => array( array( 'event_id' => 8 ) ),
			),
			$result
		);
		$this->assertSame(
			untrailingslashit( get_home_url( ec_get_blog_id( 'events' ) ) ) . '/artist/renamed-events-band',
			ec_artist_shows_archive_url( $result['term_slug'] )
		);
		$this->assertSame( array(), $this->queued_artist_shows(), 'A stored result queues nothing.' );
	}

	public function test_a_cold_miss_renders_empty_and_queues_the_canonical_lookup(): void {
		$this->assertSame( self::NO_SHOWS, ec_artist_shows_gather( 303 ) );
		$this->assertPublicShowsAreEmpty( 303 );
		$this->assertSame(
			array(
				array(
					'artist_term_id' => 303,
					'scope'          => 'all',
					'limit'          => 12,
				),
			),
			$this->queued_artist_shows()
		);
	}

	public function test_upcoming_rows_show_the_events_ticket_offer(): void {
		$row = static fn( int $id, string $slug, array $offer = array() ) => array(
			'event_id'     => $id,
			'title'        => ucwords( str_replace( '-', ' ', $slug ) ),
			'permalink'    => "https://events.test/$slug/",
			'venue_name'   => 'Lo-Fi',
			'date_iso'     => '2030-06-14T20:00:00+00:00',
			'date_display' => 'Jun 14',
			'timing'       => 'upcoming',
		) + ( $offer ? array( 'ticket_offer' => $offer ) : array() );

		ob_start();
		ec_render_artist_shows_group(
			'Upcoming Shows',
			array(
				$row( 1, 'open-show', array( 'state' => 'open', 'label' => 'Buy tickets — USD 30.00', 'url' => 'https://events.test/open-show/#buy-tickets' ) ),
				$row( 2, 'sold-show', array( 'state' => 'sold_out', 'label' => 'Sold out', 'url' => 'https://events.test/sold-show/' ) ),
				$row( 3, 'cancelled-show', array( 'state' => 'cancelled', 'label' => 'Cancelled', 'url' => 'https://events.test/cancelled-show/' ) ),
				$row( 4, 'free-show' ),
			)
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<a class="button-1 button-small" href="https://events.test/open-show/#buy-tickets">Buy tickets — USD 30.00</a>', $html );
		$this->assertStringContainsString( '<span class="notice notice-info">Sold out</span>', $html );
		$this->assertStringContainsString( '<span class="notice notice-info">Cancelled</span>', $html );
		$this->assertSame( 1, substr_count( $html, 'button-1' ), 'Only the open sale gets a buy button.' );
		$this->assertSame( 3, substr_count( $html, 'artist-show-ticket' ), 'Shows without native tickets stay plain.' );
	}

	private function assertPublicShowsAreEmpty( int $artist_term_id ): void {
		$this->assertFalse( ec_artist_profile_has_shows( 50, $artist_term_id ) );

		ob_start();
		ec_render_artist_profile_shows_section( 50, $artist_term_id );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_missing_mapping_error_preserves_empty_public_rendering(): void {
		$this->publish_artist_shows( 304, new WP_Error( 'artist_mapping_missing', 'None', array( 'status' => 404 ) ) );

		$this->assertPublicShowsAreEmpty( 304 );
		$this->assertSame( array(), $this->queued_artist_shows(), 'An artist without an Events term is not rebuilt on render.' );
	}

	public function test_stale_mapping_error_preserves_empty_public_rendering(): void {
		$this->publish_artist_shows( 305, new WP_Error( 'stale_artist_mapping', 'Stale', array( 'status' => 409 ) ) );

		$this->assertPublicShowsAreEmpty( 305 );
		$this->assertSame( array(), $this->queued_artist_shows() );
	}

	public function test_adapter_unavailability_preserves_empty_public_rendering(): void {
		// Without its ability the Events site stores nothing, so the artist stays queued.
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->assertNull( ec_with_blog( (int) ec_get_blog_id( 'events' ), static fn() => ec_build_owner_projection( 'events-artist-shows', array( 'artist_term_id' => 306 ) ) ) );

		$this->assertPublicShowsAreEmpty( 306 );
		$this->assertSame( array( 306 ), array_column( $this->queued_artist_shows(), 'artist_term_id' ) );
	}

	public function test_malformed_adapter_response_preserves_empty_public_rendering(): void {
		$this->publish_artist_shows(
			307,
			array(
				'term_id'   => 0,
				'term_slug' => 'invalid-identity',
				'upcoming'  => array( array( 'event_id' => 11 ) ),
			)
		);

		$this->assertPublicShowsAreEmpty( 307 );
	}

	public function test_invalid_canonical_id_returns_no_shows_and_queues_nothing(): void {
		$this->assertSame( self::NO_SHOWS, ec_artist_shows_gather( 0 ) );
		$this->assertSame( array(), $this->queued_artist_shows() );
	}
}
