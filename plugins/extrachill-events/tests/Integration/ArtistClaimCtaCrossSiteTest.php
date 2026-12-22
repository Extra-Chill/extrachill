<?php
/**
 * "Claim this artist" CTA on the Events site, resolved in-process (extrachill#2346).
 *
 * extrachill-artist-platform is active only on the artist site. The claim
 * state comes from its site contract, which every site loads, so this runs
 * without the artist platform: artist terms, mappings and profiles are stored
 * on the real Events, main and artist sites. Any HTTP request fails the test:
 * the Events site must never loop back to the artist host to render the CTA
 * (extrachill#2334 regression).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/**
 * @covers ::extrachill_events_artist_claim_term_state
 * @covers ::extrachill_events_render_artist_claim_cta
 * @covers ::ec_artist_claim_term_state
 */
final class ArtistClaimCtaCrossSiteTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var string[] Requested URLs. */
	private array $http = array();

	/** Refuse and record HTTP requests. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->http = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->http[] = $url;
				return new WP_Error( 'http_forbidden', 'The claim CTA must not make HTTP requests.' );
			},
			10,
			3
		);
	}

	/** Check the guarantees every render keeps. */
	public function tear_down(): void {
		$http    = $this->http;
		$blog_id = get_current_blog_id();
		$depth   = count( $GLOBALS['_wp_switched_stack'] );
		$this->leave_events_site();

		$this->assertSame( array(), $http, 'The CTA never makes an HTTP request.' );
		$this->assertSame( ec_get_blog_id( 'events' ), $blog_id );
		$this->assertSame( 1, $depth, 'Every switch_to_blog() is restored.' );
	}

	/** Create an artist term on the main site, optionally mapped to an Events term. */
	private function main_term( string $name, int $mapped_to = 0 ): int {
		return ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			function () use ( $name, $mapped_to ): int {
				$term_id = $this->create_term( 'artist', $name );
				if ( $mapped_to > 0 ) {
					update_term_meta( $term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $mapped_to );
				}
				return $term_id;
			}
		);
	}

	/** Render the CTA for an Events artist term. */
	private function render( int $term_id ): string {
		ob_start();
		extrachill_events_render_artist_claim_cta( get_term( $term_id, 'artist' ) );
		return (string) ob_get_clean();
	}

	public function test_binding_profile_read_goes_through_the_artist_contract(): void {
		$source = file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ArtistAuthorization.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source.
		$this->assertMatchesRegularExpression( '/ec_artist_binding_read_profile\(\s*\$profile_id,\s*\$artist_blog_id\s*\)/', $source );
		$this->assertStringContainsString( 'ec_artist_active_member_ids( $profile_id )', $source );
		$this->assertStringNotContainsString( 'switch_to_blog( $artist_blog_id )', $source );
	}

	public function test_artist_platform_is_not_loaded_but_the_shared_resolver_is(): void {
		$this->assertFalse( function_exists( 'ec_artist_claim_bind' ), 'This must reproduce production: no artist-platform on Events.' );
		$this->assertFalse( function_exists( 'ec_acquire_artist_binding_lock' ) );
		$this->assertTrue( function_exists( 'ec_artist_claim_term_state' ) );
	}

	public function test_unclaimed_artist_renders_the_cta_in_process(): void {
		$term_id = $this->create_term( 'artist', 'Susto' );

		$html = $this->render( $term_id );

		$this->assertStringContainsString( 'Claim this artist', $html );
		$this->assertStringContainsString( 'Are you Susto?', $html );
		$this->assertStringContainsString( 'data-submit-url="' . home_url( '/wp-json/extrachill/v1/artist-claims' ) . '"', $html );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">', $html, 'The manager step renders without the artist platform loaded.' );
		$this->assertSame(
			array(
				'canonical_term_id' => 0,
				'artist_id'         => 0,
			),
			extrachill_events_artist_claim_term_state( $term_id )
		);
	}

	public function test_canonical_term_without_a_bound_profile_still_offers_the_claim(): void {
		$term_id      = $this->create_term( 'artist', 'Alexandra Kay' );
		$main_term_id = $this->main_term( 'Alexandra Kay' );

		$this->assertStringContainsString( 'Claim this artist', $this->render( $term_id ) );
		$this->assertSame(
			array(
				'canonical_term_id' => $main_term_id,
				'artist_id'         => 0,
			),
			extrachill_events_artist_claim_term_state( $term_id )
		);
	}

	public function test_claimed_artist_renders_nothing(): void {
		$term_id      = $this->create_term( 'artist', 'Susto' );
		$main_term_id = $this->main_term( 'Susto Main', $term_id );
		$profile_id   = $this->create_artist_profile( $main_term_id );

		$this->assertSame( '', $this->render( $term_id ) );
		$this->assertSame(
			array(
				'canonical_term_id' => $main_term_id,
				'artist_id'         => $profile_id,
			),
			extrachill_events_artist_claim_term_state( $term_id )
		);
	}

	public function test_trashed_or_one_sided_profiles_do_not_count_as_claimed(): void {
		$term_id      = $this->create_term( 'artist', 'Susto' );
		$main_term_id = $this->main_term( 'Susto' );
		$this->create_artist_profile( $main_term_id, 'trash' );
		$this->assertSame( 0, extrachill_events_artist_claim_term_state( $term_id )['artist_id'] );

		$profile_id = $this->create_artist_profile( $main_term_id );
		$this->assertSame( $profile_id, extrachill_events_artist_claim_term_state( $term_id )['artist_id'] );

		ec_with_blog( (int) ec_get_blog_id( 'artist' ), static fn() => update_post_meta( $profile_id, '_artist_term_id', $main_term_id + 1 ) );
		$this->assertSame( 0, extrachill_events_artist_claim_term_state( $term_id )['artist_id'] );
	}

	public function test_mapping_conflicts_and_unknown_terms_hide_the_cta(): void {
		$term_id = $this->create_term( 'artist', 'Susto' );
		$this->main_term( 'Susto', $term_id + 1 );

		$this->assertSame( '', $this->render( $term_id ) );
		$state = extrachill_events_artist_claim_term_state( $term_id );
		$this->assertInstanceOf( WP_Error::class, $state );
		$this->assertSame( 'artist_claim_mapping_conflict', $state->get_error_code() );

		$this->assertInstanceOf( WP_Error::class, extrachill_events_artist_claim_term_state( $term_id + 1000 ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_artist_claim_term_state( 0 ) );
	}
}
