<?php
/**
 * "Where should you play next?" links from artist surfaces (extrachill#2332).
 *
 * Guards:
 * - the URL builder (slug + city encoding, omitted city, network site URL);
 * - lookup param handling on /where-to-play/ (both run, one prefills) and
 *   the display name shown after a successful lookup;
 * - home-city resolution: most frequent event city, profile fallback, cache;
 * - archive markup for claimed and unclaimed artists, identical for every
 *   visitor, plus the hidden claim-confirmation next step;
 * - the crawl guard, the CTA id / surface enum and theme classes.
 *
 * ArtistManageLinkCrossSiteTest covers the owner link's server markup.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local sources.

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers ::extrachill_events_where_to_play_url */
final class ArtistWhereToPlayLinkTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const LOOKUP = 'https://events.extrachill.com/where-to-play/';

	/** @var WP_Term Unclaimed artist without events. */
	private WP_Term $term;

	/** Store an unclaimed artist. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->term = $this->artist( 'Jabbawockeez' );
	}

	/** Store an artist. */
	private function artist( string $name ): WP_Term {
		return get_term( $this->create_term( 'artist', $name ), 'artist' );
	}

	/** Publish events linking an artist to a location. */
	private function play( WP_Term $artist, int $location_id, int $shows ): void {
		for ( $i = 0; $i < $shows; $i++ ) {
			$this->create_event(
				array(),
				'',
				array(
					'artist'   => $artist->term_id,
					'location' => $location_id,
				)
			);
		}
	}

	/** Write meta on an artist-site profile. */
	private function set_profile_meta( int $profile_id, string $key, string $value ): void {
		ec_with_blog( (int) ec_get_blog_id( 'artist' ), static fn() => update_post_meta( $profile_id, $key, $value ) );
	}

	/** Render the public artist archive actions as a visitor. */
	private function render_as( int $user_id ): string {
		wp_set_current_user( $user_id );
		ob_start();
		extrachill_events_render_artist_claim_cta( $this->term );
		extrachill_events_render_artist_where_to_play_link( $this->term );
		return (string) ob_get_clean();
	}

	public function test_url_encodes_slug_and_city(): void {
		$this->assertSame( self::LOOKUP . '?artist=the-band&city=Charleston%2C%20SC', extrachill_events_where_to_play_url( 'the-band', 'Charleston, SC' ) );
		$this->assertSame( self::LOOKUP . '?artist=a-b&city=Winston-Salem%2C%20NC%20%26%20more', extrachill_events_where_to_play_url( 'a-b', 'Winston-Salem, NC & more' ) );
	}

	public function test_url_omits_unknown_city(): void {
		$this->assertSame( self::LOOKUP . '?artist=the-band', extrachill_events_where_to_play_url( 'the-band' ) );
		$this->assertSame( self::LOOKUP . '?artist=the-band', extrachill_events_where_to_play_url( 'the-band', '   ' ) );
	}

	public function test_params_run_only_with_both_values(): void {
		$this->assertSame(
			array(
				'artist' => 'the-band',
				'city'   => 'Charleston, SC',
				'run'    => true,
			),
			extrachill_events_where_to_play_params(
				array(
					'artist' => 'the-band',
					'city'   => 'Charleston, SC',
				)
			)
		);
		$this->assertSame(
			array(
				'artist' => 'the-band',
				'city'   => '',
				'run'    => false,
			),
			extrachill_events_where_to_play_params( array( 'artist' => 'the-band' ) ),
			'One param only prefills.'
		);
		$this->assertFalse( extrachill_events_where_to_play_params( array( 'city' => 'Austin' ) )['run'] );
		$this->assertFalse(
			extrachill_events_where_to_play_params(
				array(
					'artist' => array( 'x' ),
					'city'   => 'Austin',
				)
			)['run'],
			'Array params are ignored.'
		);
	}

	public function test_artist_field_shows_display_name_after_lookup(): void {
		$result = array( 'reference' => array( 'name' => 'The Band' ) );
		$this->assertSame( 'The Band', extrachill_events_where_to_play_artist_field( 'the-band', $result ) );
		$this->assertSame( 'the-band', extrachill_events_where_to_play_artist_field( 'the-band', null ) );
		$this->assertSame( 'the-band', extrachill_events_where_to_play_artist_field( 'the-band', new WP_Error( 'x', 'y' ) ) );
	}

	public function test_template_uses_param_helpers(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/where-to-play.php' );
		$this->assertStringContainsString( 'extrachill_events_where_to_play_params( $_GET )', $source );
		$this->assertStringContainsString( "if ( \$ec_wtp_params['run'] )", $source );
		$this->assertStringContainsString( 'extrachill_events_where_to_play_artist_field(', $source );
	}

	public function test_home_city_is_most_frequent_event_city(): void {
		$charleston = $this->create_city( 'Charleston' );
		$this->play( $this->term, (int) get_term( $charleston, 'location' )->parent, 3 );
		$this->play( $this->term, $this->create_city( 'Austin', 'Texas' ), 1 );
		$this->play( $this->term, $charleston, 2 );

		$this->assertSame( 'Charleston, SC', extrachill_events_artist_home_city( $this->term ), 'The state term is not a city, so Charleston wins.' );
	}

	public function test_only_the_artists_published_events_count(): void {
		$charleston = $this->create_city( 'Charleston' );
		$austin     = $this->create_city( 'Austin', 'Texas' );
		$this->play( $this->term, $austin, 1 );
		$this->play( $this->artist( 'Someone Else' ), $charleston, 2 );
		for ( $i = 0; $i < 2; $i++ ) {
			$this->create_event(
				array( 'post_status' => 'draft' ),
				'',
				array(
					'artist'   => $this->term->term_id,
					'location' => $charleston,
				)
			);
		}

		$this->assertSame( array( $austin => 1 ), extrachill_events_artist_location_counts( $this->term->term_id ) );
	}

	public function test_pick_breaks_ties_by_lower_term_id(): void {
		$is_city = static fn( int $id ): bool => in_array( $id, array( 3, 5 ), true );
		$this->assertSame(
			3,
			extrachill_events_pick_home_city_term(
				array(
					5 => 4,
					3 => 4,
				),
				$is_city
			)
		);
		$this->assertSame( 0, extrachill_events_pick_home_city_term( array( 2 => 4 ), $is_city ) );
		$this->assertSame( 0, extrachill_events_pick_home_city_term( array(), $is_city ) );
	}

	public function test_city_outside_the_state_map_uses_the_bare_name(): void {
		$this->assertSame( 'London', extrachill_events_location_city_label( $this->create_city( 'London', 'England', 'United Kingdom' ) ) );
		$this->assertSame( 'Toronto, ON', extrachill_events_location_city_label( $this->create_city( 'Toronto', 'Ontario', 'Canada' ) ) );
	}

	public function test_home_city_is_cached_per_term(): void {
		$this->play( $this->term, $this->create_city( 'Austin', 'Texas' ), 1 );
		$this->assertSame( 'Austin, TX', extrachill_events_artist_home_city( $this->term ) );

		$this->play( $this->term, $this->create_city( 'Charleston' ), 2 );
		$this->assertSame( 'Austin, TX', extrachill_events_artist_home_city( $this->term ), 'A cached city skips the read.' );
		$this->assertSame( array( 'city' => 'Austin, TX' ), get_transient( 'ec_artist_home_city_' . $this->term->term_id ) );
	}

	public function test_home_city_falls_back_to_profile_scene_then_omits(): void {
		$this->create_city( 'Charleston' );
		$this->set_profile_meta( $this->bind_artist_profile( $this->term->term_id ), '_local_support_scene', 'charleston' );
		$other = $this->artist( 'Other' );
		$this->set_profile_meta( $this->bind_artist_profile( $other->term_id ), '_local_city', 'Asheville, NC' );
		$nobody = $this->artist( 'Nobody' );

		$this->assertSame( 'Charleston, SC', extrachill_events_artist_home_city( $this->term ) );
		$this->assertSame( 'Asheville, NC', extrachill_events_artist_home_city( $other ) );
		$this->assertSame( '', extrachill_events_artist_home_city( $nobody ) );
		$this->assertSame( array( 'city' => '' ), get_transient( 'ec_artist_home_city_' . $nobody->term_id ), 'An unknown city is cached too.' );
	}

	public function test_archive_link_renders_for_unclaimed_and_claimed_artists(): void {
		$this->play( $this->term, $this->create_city( 'Charleston' ), 1 );
		$this->assertSame(
			'<p><a class="button-3 button-small" href="' . esc_url( self::LOOKUP . '?artist=jabbawockeez&city=Charleston%2C%20SC' ) . '" rel="nofollow" data-ec-track="where_to_play_link" data-ec-track-placement="events_artist_archive">Where should you play next?</a></p>',
			extrachill_events_artist_where_to_play_markup( $this->term )
		);

		$claimed = $this->artist( 'Claimed' );
		$this->bind_artist_profile( $claimed->term_id );
		$markup = extrachill_events_artist_where_to_play_markup( $claimed );
		$this->assertStringContainsString( '?artist=claimed', $markup );
		$this->assertStringContainsString( 'Where should you play next?', $markup );
	}

	public function test_artist_links_render_nothing_for_a_venue(): void {
		$venue = get_term( $this->create_term( 'venue', 'Some Venue' ), 'venue' );
		$this->assertSame( '', extrachill_events_artist_where_to_play_markup( $venue ) );
		$this->assertSame( '', extrachill_events_artist_manage_link_markup( $venue ) );
	}

	public function test_archive_markup_is_identical_for_every_visitor(): void {
		$anonymous = $this->render_as( 0 );
		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $this->render_as( $this->create_user() ) );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
	}

	public function test_claim_container_carries_hidden_next_step(): void {
		$markup = extrachill_events_artist_claim_cta_markup( $this->term );
		$this->assertMatchesRegularExpression( '#<p hidden data-artist-claim-next><a class="button-3 button-small" href="https://events.extrachill.com/where-to-play/\?artist=jabbawockeez" rel="nofollow" data-ec-track="where_to_play_link" data-ec-track-placement="artist_claim_confirmation">Next: find rooms that book acts like you</a></p>\s*</div>#', $markup );

		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-claim.js' );
		$this->assertMatchesRegularExpression( "/messages\\.submitted[^;]*;\\s*\\/\\/[^\\n]*\\n\\s*const next = root\\.querySelector\\( '\\[data-artist-claim-next\\]' \\);\\s*if \\( next \\) \\{\\s*next\\.hidden = false;/", $js, 'The link is revealed only after a submitted claim.' );
		$this->assertMatchesRegularExpression( "/'approved' === body\\.status \\) \\{\\s*revealManage\\( root, status \\);/", $js );
		$this->assertStringContainsString( "root.querySelector( '[data-artist-claim-manage]' )", $js );
	}

	public function test_every_surface_link_carries_nofollow(): void {
		foreach ( EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES as $surface ) {
			$this->assertStringContainsString( ' rel="nofollow" ', extrachill_events_where_to_play_link( self::LOOKUP . '?artist=a&city=b', $surface, 'x' ), $surface );
		}
	}

	public function test_robots_txt_disallows_the_lookup_on_the_events_site(): void {
		$lookup = array( '/where-to-play', '/where-to-play/', '/where-to-play?', '/where-to-play/?' );
		$paths  = static fn(): array => apply_filters( 'extrachill_seo_robots_extra_disallow_paths', array( '/example/' ) );
		$events = $paths();

		$this->assertContains( '/example/', $events, 'Paths from other callers are kept.' );
		$this->assertSame( $lookup, array_values( array_intersect( $events, $lookup ) ) );
		$this->assertSame( array(), array_intersect( ec_with_blog( (int) ec_get_blog_id( 'main' ), $paths ), $lookup ), 'Other network sites are untouched.' );
	}

	public function test_lookup_page_sends_noindex_nofollow(): void {
		$this->go_to( home_url( '/' ) );
		$directives = array(
			'index'             => true,
			'follow'            => true,
			'max-image-preview' => 'large',
		);

		set_query_var( 'ec_events_router', 'where-to-play' );
		$robots = apply_filters( 'wp_robots', $directives );
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertArrayNotHasKey( 'index', $robots );
		$this->assertArrayNotHasKey( 'follow', $robots );

		set_query_var( 'ec_events_router', 'all' );
		$this->assertSame( $directives, extrachill_events_where_to_play_wp_robots( $directives ), 'Other pages are untouched.' );
	}

	public function test_robots_are_unchanged_before_main_query_exists(): void {
		$query = $GLOBALS['wp_query'];
		unset( $GLOBALS['wp_query'] );
		try {
			$robots = array( 'max-image-preview' => 'large' );
			$this->assertSame( $robots, extrachill_events_where_to_play_wp_robots( $robots ) );
			$this->assertFalse( extrachill_events_is_all_events_page() );
			$this->assertFalse( extrachill_events_is_venue_settings_page() );
			$this->assertFalse( extrachill_events_is_router_page() );
		} finally {
			$GLOBALS['wp_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the query this test removed.
		}
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 10, has_action( 'template_redirect', 'extrachill_events_where_to_play_robots_header' ) );

		$archive = 'extrachill_events_artist_archive_actions';
		$claim   = has_action( $archive, 'extrachill_events_render_artist_claim_cta' );
		$this->assertNotFalse( $claim );
		$this->assertLessThan( 15, $claim, 'The claim CTA comes first.' );
		$this->assertSame( 15, has_action( $archive, 'extrachill_events_render_artist_manage_link' ) );
		$this->assertSame( 20, has_action( $archive, 'extrachill_events_render_artist_where_to_play_link' ) );
	}

	public function test_surface_enum_and_cta_id_match_the_analytics_registry(): void {
		$this->assertSame( 'where_to_play_link', EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA );
		$this->assertSame( array( 'events_artist_archive', 'artist_claim_confirmation', 'artist_platform_manage' ), EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES );
		$this->assertSame( EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK, EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA );
		$this->assertSame( EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES, EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES );
		$this->assertSame( '', extrachill_events_where_to_play_link( self::LOOKUP, 'homepage', 'x' ) );
	}

	public function test_copy_has_no_popularity_numbers(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php' );
		$this->assertDoesNotMatchRegularExpression( '/follower|popularity|\bAI\b/i', (string) preg_replace( '#/\*\*.*?\*/#s', '', $source ) );
	}

	public function test_links_use_only_theme_classes(): void {
		$this->bind_artist_profile( $this->term->term_id );
		$this->assert_theme_classes(
			extrachill_events_artist_where_to_play_markup( $this->term )
			. extrachill_events_artist_claim_next_step_markup( $this->term )
			. extrachill_events_artist_manage_link_markup( $this->term )
			. extrachill_events_artist_claim_manage_step_markup( $this->term )
		);
	}

	public function test_owner_link_is_decided_client_side_for_logged_in_managers_only(): void {
		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-manage-link.js' );
		$this->assertStringContainsString( "document.body.classList.contains( 'logged-in' )", $js );
		$this->assertStringContainsString( "'X-WP-Nonce': nonce", $js );
		$this->assertStringContainsString( 'true === body.can_edit', $js );
		$this->assertStringContainsString( 'a[data-ec-track="where_to_play_link"][data-ec-track-placement="events_artist_archive"]', $js, 'Managers swap the public lookup link for the manager link.' );
	}
}
