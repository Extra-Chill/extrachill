<?php
/**
 * "Claim this artist" CTA on Events artist pages (extrachill#2232).
 *
 * Guards the three properties the CTA depends on:
 * - the markup is byte-identical for logged-in and logged-out visitors,
 *   because logged-out artist pages are page-cached;
 * - auth is decided on click, on the server, and the click is a funnel event;
 * - every class is real extrachill theme design-system vocabulary.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local sources.

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers ::extrachill_events_artist_claim_cta_markup */
final class ArtistClaimCtaTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const SCRIPT  = 'extrachill-events-artist-claim';
	private const TRACKER = 'extrachill/track-analytics-event';

	/** @var WP_Term Unclaimed artist. */
	private WP_Term $term;

	/** Store an unclaimed artist. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_dequeue_script( self::SCRIPT );
		$this->term = get_term( $this->create_term( 'artist', 'Jabbawockeez' ), 'artist' );
	}

	/** Remove the recording analytics ability. */
	public function tear_down(): void {
		if ( wp_has_ability( self::TRACKER ) ) {
			wp_unregister_ability( self::TRACKER );
		}
		$this->leave_events_site();
	}

	/** Render the archive CTA as a visitor. */
	private function render_as( int $user_id, ?WP_Term $term ): string {
		wp_set_current_user( $user_id );
		ob_start();
		extrachill_events_render_artist_claim_cta( $term );
		return (string) ob_get_clean();
	}

	public function test_markup_is_identical_for_logged_in_and_logged_out_visitors(): void {
		$anonymous = $this->render_as( 0, $this->term );
		$member    = $this->render_as( $this->create_user(), $this->term );

		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $member, 'Cached artist pages must not vary by visitor.' );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
		$this->assertStringContainsString( 'Claim this artist', $anonymous );
		$this->assertStringContainsString( 'name="action" value="extrachill_artist_claim"', $anonymous );
		$this->assertStringContainsString( 'name="artist_term_id" value="' . $this->term->term_id . '"', $anonymous );
		$this->assertStringContainsString( 'name="source" value="artist"', $anonymous );
		$this->assertStringContainsString( '<div id="artist-claim" ', $anonymous, 'The artist page keeps the #artist-claim return anchor.' );
		$this->assertStringContainsString( 'data-submit-url="' . home_url( '/wp-json/extrachill/v1/artist-claims' ) . '"', $anonymous );
		$this->assertMatchesRegularExpression( '/<form hidden data-artist-claim-form>/', $anonymous, 'The claim form stays hidden until a logged-in return opens it.' );
		$this->assertTrue( wp_script_is( self::SCRIPT ) );
		$this->assertStringContainsString( '"flag":"artist_claim"', wp_scripts()->get_data( self::SCRIPT, 'data' ) );
	}

	public function test_form_and_confirmation_offer_an_instagram_dm(): void {
		$html = html_entity_decode( $this->render_as( 0, $this->term ), ENT_QUOTES );
		$text = "No website? Send @extrachill a DM on Instagram from your band's account and mention your claim.";
		$id   = 'artist-claim-evidence-' . $this->term->term_id . '-instagram';

		$this->assertStringContainsString( '(optional, helps us verify you)', $html );
		$this->assertStringContainsString( 'aria-describedby="' . $id . '"', $html );
		$this->assertStringContainsString( '<p id="' . $id . '">' . $text . '</p>', $html );

		$this->assertSame( 1, preg_match( '/ecArtistClaim = (\{.*\});/', (string) wp_scripts()->get_data( self::SCRIPT, 'data' ), $data ) );
		$this->assertSame(
			'Claim #%d is pending review by the Extra Chill team. ' . $text,
			json_decode( $data[1], true )['messages']['submitted']
		);
	}

	public function test_claimed_or_foreign_terms_render_nothing(): void {
		$this->bind_artist_profile( $this->term->term_id );
		$this->assertSame( '', $this->render_as( 0, $this->term ), 'An artist bound to a profile is already claimed.' );

		$this->assertSame( '', $this->render_as( 0, get_term( $this->create_term( 'venue', 'Some Venue' ), 'venue' ) ) );
		$this->assertSame( '', $this->render_as( 0, null ) );
	}

	public function test_click_routes_by_auth_state_on_the_server(): void {
		// The login redirect accepts only the network's https hosts, so serve the artist page from the production one.
		add_filter( 'term_link', static fn() => 'https://events.extrachill.com/artist/jabbawockeez/' );
		$return = 'https://events.extrachill.com/artist/jabbawockeez/?artist_claim=1#artist-claim';

		$this->assertSame( $return, extrachill_events_artist_claim_destination( $this->term, $this->create_user() ) );
		$this->assertSame(
			home_url( '/login/?redirect_to=' ) . rawurlencode( $return ),
			extrachill_events_artist_claim_destination( $this->term, 0 ),
			'Logged-out visitors log in or register, then return to the claim.'
		);
	}

	public function test_click_is_recorded_as_a_funnel_event(): void {
		$calls = $this->record_ability( self::TRACKER );

		extrachill_events_track_artist_claim_click( $this->term, 0 );
		extrachill_events_track_artist_claim_click( $this->term, 42, 'event' );
		extrachill_events_track_artist_claim_click( $this->term, 7, 'bogus' );

		$this->assertCount( 3, $calls );
		$this->assertSame( 'artist_claim_cta_clicked', $calls[0]['event_type'] );
		$this->assertSame(
			array(
				'user_id'        => 0,
				'artist_term_id' => $this->term->term_id,
				'source'         => 'artist',
			),
			$calls[0]['event_data']
		);
		$this->assertSame( 42, $calls[1]['event_data']['user_id'] );
		$this->assertSame( 'event', $calls[1]['event_data']['source'] );
		$this->assertSame( 'artist', $calls[2]['event_data']['source'], 'Unknown sources fall back to the artist page.' );
	}

	public function test_event_page_roots_get_per_term_ids(): void {
		$html = extrachill_events_artist_claim_cta_markup( $this->term, 'event' );

		$this->assertStringContainsString( '<div id="artist-claim-' . $this->term->term_id . '" ', $html );
		$this->assertStringContainsString( 'name="source" value="event"', $html );
		$this->assertSame( 'artist-claim', extrachill_events_artist_claim_root_id( $this->term, 'bogus' ) );
	}

	public function test_click_tracking_is_optional(): void {
		$this->assertFalse( wp_has_ability( self::TRACKER ) );
		extrachill_events_track_artist_claim_click( $this->term, 0 );
	}

	public function test_cta_uses_only_theme_design_system_classes(): void {
		$this->assert_theme_classes( extrachill_events_artist_claim_cta_markup( $this->term ) . $this->script_classes() );
	}

	public function test_every_cta_button_is_styled(): void {
		preg_match_all( '/<button\b[^>]*>/s', extrachill_events_artist_claim_cta_markup( $this->term ), $buttons );

		$this->assertCount( 2, $buttons[0] );
		foreach ( $buttons[0] as $button ) {
			$this->assertMatchesRegularExpression( '/class="[^"]*\bbutton-(primary|secondary|tertiary)\b/', $button );
		}
	}

	/** Class attribute listing every class the CTA script can add: 'notice-' plus a tone, and any it names in full. */
	private function script_classes(): string {
		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-claim.js' );
		preg_match_all( "/'((?:notice|button)-[a-z0-9-]+)'/", $js, $named );
		preg_match_all( "/setStatus\\([^)]*'(info|success|error)'\\s*\\)/", $js, $tones );
		$this->assertNotEmpty( $tones[1], 'The script status tones were found.' );

		$classes = array_merge( $named[1], array_map( static fn( string $tone ): string => 'notice-' . $tone, $tones[1] ) );
		return ' class="' . implode( ' ', $classes ) . '"';
	}
}
