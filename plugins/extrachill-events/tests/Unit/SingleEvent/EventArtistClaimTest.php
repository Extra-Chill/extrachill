<?php
/**
 * "Claim this artist" on single event pages (extrachill#2497).
 *
 * Guards the event-page renderer: one CTA per claimable linked artist,
 * nothing for bound or unreadable terms or non-event posts, unique root ids
 * so several artists can share a page, identical markup for every visitor
 * (event pages are page-cached), and theme-only classes.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers ::extrachill_events_render_event_artist_claims */
final class EventArtistClaimTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const SCRIPT = 'extrachill-events-artist-claim';

	/** Start each test without the claim script. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_dequeue_script( self::SCRIPT );
	}

	/** Publish an event linked to artist terms. */
	private function event_with_artists( int ...$term_ids ): int {
		return $this->create_event( array(), '', array( 'artist' => $term_ids ) );
	}

	/** Render the event's claim CTAs. */
	private function render( int $post_id, int $user_id = 0 ): string {
		wp_set_current_user( $user_id );
		ob_start();
		extrachill_events_render_event_artist_claims( $post_id );
		return (string) ob_get_clean();
	}

	public function test_renders_one_cta_per_claimable_artist_with_unique_ids(): void {
		$headliner = $this->create_term( 'artist', 'hiiiHarmony' );
		$opener    = $this->create_term( 'artist', 'Opener' );
		$html      = $this->render( $this->event_with_artists( $headliner, $opener ) );

		$this->assertSame( 2, substr_count( $html, 'data-artist-claim ' ) );
		$this->assertStringContainsString( 'Are you hiiiHarmony? Claim this artist', $html );
		$this->assertStringContainsString( 'Are you Opener? Claim this artist', $html );
		$this->assertStringContainsString( 'id="artist-claim-' . $headliner . '"', $html );
		$this->assertStringContainsString( 'id="artist-claim-' . $opener . '"', $html );
		$this->assertStringNotContainsString( 'id="artist-claim"', $html, 'The bare anchor id belongs to the artist page.' );

		preg_match_all( '/\bid="([^"]+)"/', $html, $ids );
		$this->assertSame( $ids[1], array_values( array_unique( $ids[1] ) ), 'Every id on the event page is unique.' );

		$this->assertSame( 2, substr_count( $html, 'name="source" value="event"' ) );
		$this->assertStringContainsString( 'name="artist_term_id" value="' . $headliner . '"', $html );
		$this->assertTrue( wp_script_is( self::SCRIPT ) );
	}

	public function test_markup_is_identical_for_every_visitor(): void {
		$event_id  = $this->event_with_artists( $this->create_term( 'artist', 'hiiiHarmony' ) );
		$anonymous = $this->render( $event_id );
		$member    = $this->render( $event_id, $this->create_user() );

		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $member, 'Cached event pages must not vary by visitor.' );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
	}

	public function test_skips_bound_unreadable_and_foreign_terms(): void {
		$claimed = $this->create_term( 'artist', 'Claimed' );
		$this->bind_artist_profile( $claimed );

		// The main-site artist with this slug belongs to a different Events term, so the claim state is an error.
		$unreadable = $this->create_term( 'artist', 'Unreadable' );
		ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			fn() => update_term_meta( $this->create_term( 'artist', 'Unreadable' ), EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $claimed + 1000 )
		);
		$this->assertWPError( extrachill_events_artist_claim_term_state( $unreadable ) );

		$claimable = $this->create_term( 'artist', 'hiiiHarmony' );
		$html      = $this->render(
			$this->create_event(
				array(),
				'',
				array(
					'artist' => array( $claimed, $unreadable, $claimable ),
					'venue'  => $this->create_term( 'venue', 'Carousel' ),
				)
			)
		);

		$this->assertSame( 1, substr_count( $html, 'data-artist-claim ' ) );
		$this->assertStringContainsString( 'id="artist-claim-' . $claimable . '"', $html );
		$this->assertStringNotContainsString( 'Claimed', $html );
		$this->assertStringNotContainsString( 'Unreadable', $html );
		$this->assertStringNotContainsString( 'Carousel', $html );
	}

	public function test_renders_nothing_when_no_artist_is_claimable(): void {
		$claimed = $this->create_term( 'artist', 'Claimed' );
		$this->bind_artist_profile( $claimed );

		$this->assertSame( '', $this->render( $this->event_with_artists( $claimed ) ) );
		$this->assertFalse( wp_script_is( self::SCRIPT ), 'No CTA, no script.' );
	}

	public function test_renders_nothing_for_non_event_posts_or_events_without_artists(): void {
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, array( $this->create_term( 'artist', 'hiiiHarmony' ) ), 'artist' );

		$this->assertSame( '', $this->render( $post_id ), 'Only event posts get the CTA.' );
		$this->assertSame( '', $this->render( 0 ) );
		$this->assertSame( '', $this->render( $this->create_event() ), 'An event without artist terms renders nothing.' );
	}

	public function test_lineup_is_capped(): void {
		$lineup = array();
		for ( $i = 1; $i <= EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT + 3; $i++ ) {
			$lineup[] = $this->create_term( 'artist', 'Act' . $i );
		}

		$this->assertSame( EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT, substr_count( $this->render( $this->event_with_artists( ...$lineup ) ), 'data-artist-claim ' ) );
	}

	public function test_hooks_the_event_action_buttons_ahead_of_later_modules(): void {
		$this->assertSame( 20, has_action( 'data_machine_events_action_buttons', 'extrachill_events_render_event_artist_claims' ) );
	}

	public function test_cta_uses_only_theme_design_system_classes(): void {
		$this->assert_theme_classes( $this->render( $this->event_with_artists( $this->create_term( 'artist', 'hiiiHarmony' ) ) ) );
	}
}
