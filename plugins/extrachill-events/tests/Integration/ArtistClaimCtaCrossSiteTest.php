<?php
/**
 * "Claim this artist" CTA on the Events site, resolved in-process (extrachill#2346).
 *
 * In production extrachill-artist-platform is active only on the artist
 * site. The claim state resolver `ec_artist_claim_term_state()` lives in
 * extrachill-network (artist-platform contract.php), which is loaded on
 * every site. This test loads that real resolver and NOT artist-platform,
 * fakes only the multisite storage (`switch_to_blog()` plus term/post reads
 * per blog), and fails on any HTTP request: the Events site must never loop
 * back to the artist host to render the CTA (extrachill#2334 regression).
 *
 * Runs in its own suite (phpunit-artist-claim-cta-cross-site.xml.dist) so no
 * other test's `ec_artist_claim_term_state()` stub leaks into the process.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone harness defines WordPress doubles before the test class.

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Unit/Core/Stubs/class-wpterm.php';

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return 0; }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) { return 'https://events.example' . $path; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { return 'https://events.example/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) { echo htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle ) {}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) {}
}
// The Events site does not run extrachill-artist-platform: no claim ability is registered here.
if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( $name ) { return false; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) { return abs( (int) $value ); }
}
if ( ! function_exists( 'ec_get_site_url' ) ) {
	function ec_get_site_url( $key ) { return 'artist' === $key ? 'https://artist.extrachill.com' : ''; }
}
if ( ! function_exists( 'ec_get_blog_id' ) ) {
	function ec_get_blog_id( $key ) {
		$ids = array(
			'main'   => 1,
			'artist' => 4,
			'events' => 7,
		);
		return $ids[ $key ] ?? 0;
	}
}
// Multisite storage: one in-memory store per blog.
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() { return (int) $GLOBALS['claim_xsite']['blog']; }
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		$GLOBALS['claim_xsite']['stack'][] = $GLOBALS['claim_xsite']['blog'];
		$GLOBALS['claim_xsite']['blog']    = (int) $blog_id;
		return true;
	}
}
if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['claim_xsite']['blog'] = (int) array_pop( $GLOBALS['claim_xsite']['stack'] );
		return true;
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term = $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['terms'][ (int) $term_id ] ?? null;
		return $term && $taxonomy === $term->taxonomy ? $term : null;
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['terms'] ?? array() as $term ) {
			if ( $taxonomy === $term->taxonomy && (string) $value === (string) $term->$field ) {
				return $term;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $term_id, $key, $single = false ) {
		return $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['term_meta'][ (int) $term_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args ) {
		$ids = array();
		foreach ( $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['terms'] ?? array() as $id => $term ) {
			if ( $args['taxonomy'] === $term->taxonomy && (string) get_term_meta( $id, $args['meta_key'], true ) === (string) $args['meta_value'] ) {
				$ids[] = (int) $id;
			}
		}
		return array_slice( $ids, 0, (int) $args['number'] );
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['posts'][ (int) $post_id ] ?? null;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		return $GLOBALS['claim_xsite']['blogs'][ get_current_blog_id() ]['post_meta'][ (int) $post_id ][ $key ] ?? '';
	}
}
// No HTTP on a page render: any request is recorded and fails.
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['claim_xsite']['http'][] = $url;
		return new WP_Error( 'http_forbidden', 'The claim CTA must not make HTTP requests.' );
	}
}

if ( ! function_exists( 'ec_with_blog' ) ) {
	function ec_with_blog( int $blog_id, callable $callback ) {
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
}
require_once dirname( __DIR__, 3 ) . '/extrachill-artist-platform/contract.php';
require_once dirname( __DIR__, 2 ) . '/inc/core/artist-claim-cta.php';

/**
 * @covers ::extrachill_events_artist_claim_term_state
 * @covers ::extrachill_events_render_artist_claim_cta
 * @covers ::ec_artist_claim_term_state
 */
final class ArtistClaimCtaCrossSiteTest extends TestCase {

	private const MAIN   = 1;
	private const ARTIST = 4;
	private const EVENTS = 7;

	protected function setUp(): void {
		$GLOBALS['claim_xsite'] = array(
			'blog'  => self::EVENTS,
			'stack' => array(),
			'http'  => array(),
			'blogs' => array(
				self::MAIN   => array(),
				self::ARTIST => array(),
				self::EVENTS => array(),
			),
		);
	}

	protected function tearDown(): void {
		$this->assertSame( array(), $GLOBALS['claim_xsite']['http'], 'The CTA never makes an HTTP request.' );
		$this->assertSame( array(), $GLOBALS['claim_xsite']['stack'], 'Every switch_to_blog() is restored.' );
		$this->assertSame( self::EVENTS, $GLOBALS['claim_xsite']['blog'] );
	}

	private static function add_term( int $blog, int $id, string $name, string $slug = '' ): WP_Term {
		$term = new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => '' === $slug ? strtolower( str_replace( ' ', '-', $name ) ) : $slug,
				'taxonomy' => 'artist',
				'count'    => 1,
			)
		);
		$GLOBALS['claim_xsite']['blogs'][ $blog ]['terms'][ $id ] = $term;
		return $term;
	}

	private static function bind( int $main_term, int $profile, string $status = 'publish' ): void {
		$GLOBALS['claim_xsite']['blogs'][ self::MAIN ]['term_meta'][ $main_term ]['_artist_profile_id'] = $profile;
		$GLOBALS['claim_xsite']['blogs'][ self::ARTIST ]['posts'][ $profile ]                           = (object) array(
			'ID'          => $profile,
			'post_type'   => 'artist_profile',
			'post_name'   => 'profile-' . $profile,
			'post_title'  => 'Profile ' . $profile,
			'post_status' => $status,
		);
		$GLOBALS['claim_xsite']['blogs'][ self::ARTIST ]['post_meta'][ $profile ]['_artist_term_id']    = $main_term;
	}

	private function render( WP_Term $term ): string {
		ob_start();
		extrachill_events_render_artist_claim_cta( $term );
		return (string) ob_get_clean();
	}

	public function test_binding_profile_read_goes_through_the_artist_contract(): void {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/inc/core/ArtistAuthorization.php' );
		$this->assertMatchesRegularExpression( '/ec_artist_binding_read_profile\(\s*\$profile_id,\s*\$artist_blog_id\s*\)/', $source );
		$this->assertStringContainsString( 'ec_artist_active_member_ids( $profile_id )', $source );
		$this->assertStringNotContainsString( 'switch_to_blog( $artist_blog_id )', $source );
	}

	public function test_artist_platform_is_not_loaded_but_the_shared_resolver_is(): void {
		$this->assertFalse( function_exists( 'ec_artist_claim_bind' ), 'This suite must reproduce production: no artist-platform on Events.' );
		$this->assertFalse( function_exists( 'ec_acquire_artist_binding_lock' ) );
		$this->assertFalse( function_exists( 'ec_cross_site_rest_request' ), 'The loopback helper is not needed to render the CTA.' );
		$this->assertTrue( function_exists( 'ec_artist_claim_term_state' ) );
	}

	public function test_unclaimed_artist_renders_the_cta_in_process(): void {
		$term = self::add_term( self::EVENTS, 314, 'Susto' );

		$html = $this->render( $term );

		$this->assertStringContainsString( 'Claim this artist', $html );
		$this->assertStringContainsString( 'Are you Susto?', $html );
		$this->assertStringContainsString( 'data-submit-url="https://events.example/wp-json/extrachill/v1/artist-claims"', $html );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">', $html, 'The manager step renders without the artist platform loaded.' );
		$this->assertSame(
			array(
				'canonical_term_id' => 0,
				'artist_id'         => 0,
			),
			extrachill_events_artist_claim_term_state( 314 )
		);
	}

	public function test_canonical_term_without_a_bound_profile_still_offers_the_claim(): void {
		$term = self::add_term( self::EVENTS, 314, 'Alexandra Kay' );
		self::add_term( self::MAIN, 12, 'Alexandra Kay' );

		$this->assertStringContainsString( 'Claim this artist', $this->render( $term ) );
		$this->assertSame(
			array(
				'canonical_term_id' => 12,
				'artist_id'         => 0,
			),
			extrachill_events_artist_claim_term_state( 314 )
		);
	}

	public function test_claimed_artist_renders_nothing(): void {
		$term = self::add_term( self::EVENTS, 314, 'Susto' );
		self::add_term( self::MAIN, 12, 'Susto Main', 'susto-main' );
		$GLOBALS['claim_xsite']['blogs'][ self::MAIN ]['term_meta'][12][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] = 314;
		self::bind( 12, 77 );

		$this->assertSame( '', $this->render( $term ) );
		$this->assertSame(
			array(
				'canonical_term_id' => 12,
				'artist_id'         => 77,
			),
			extrachill_events_artist_claim_term_state( 314 )
		);
	}

	public function test_trashed_or_one_sided_profiles_do_not_count_as_claimed(): void {
		self::add_term( self::EVENTS, 314, 'Susto' );
		self::add_term( self::MAIN, 12, 'Susto' );
		self::bind( 12, 77, 'trash' );
		$this->assertSame( 0, extrachill_events_artist_claim_term_state( 314 )['artist_id'] );

		self::bind( 12, 78 );
		$GLOBALS['claim_xsite']['blogs'][ self::ARTIST ]['post_meta'][78]['_artist_term_id'] = 99;
		$this->assertSame( 0, extrachill_events_artist_claim_term_state( 314 )['artist_id'] );
	}

	public function test_mapping_conflicts_and_unknown_terms_hide_the_cta(): void {
		$term = self::add_term( self::EVENTS, 314, 'Susto' );
		self::add_term( self::MAIN, 12, 'Susto' );
		$GLOBALS['claim_xsite']['blogs'][ self::MAIN ]['term_meta'][12][ EC_ARTIST_CLAIM_EVENTS_MAPPING_META ] = 999;

		$this->assertSame( '', $this->render( $term ) );
		$state = extrachill_events_artist_claim_term_state( 314 );
		$this->assertInstanceOf( WP_Error::class, $state );
		$this->assertSame( 'artist_claim_mapping_conflict', $state->get_error_code() );

		$this->assertInstanceOf( WP_Error::class, extrachill_events_artist_claim_term_state( 4040 ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_artist_claim_term_state( 0 ) );
	}
}
