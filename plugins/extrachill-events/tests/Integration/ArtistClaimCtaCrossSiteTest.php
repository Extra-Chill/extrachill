<?php
/**
 * "Claim this artist" CTA on the Events site, through the cross-site path (extrachill#2334).
 *
 * In production extrachill-artist-platform is active only on the artist
 * site, so `ec_artist_claim_term_state()` never exists where the CTA renders.
 * This test reproduces that: it defines NO `ec_artist_claim_term_state()`
 * and asserts the function is absent. It loads the real extrachill-network
 * cross-site REST helper and fakes only the HTTP layer
 * (`wp_remote_request()`), standing in for the artist host that serves
 * `extrachill/get-artist-claim-term-state`.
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
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) { return $GLOBALS['claim_xsite_transients'][ $key ]['value'] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['claim_xsite_transients'][ $key ] = array(
			'value' => $value,
			'ttl'   => $ttl,
		);
		return true;
	}
}
if ( ! function_exists( 'ec_get_site_url' ) ) {
	function ec_get_site_url( $key ) { return 'artist' === $key ? 'https://artist.extrachill.com' : ''; }
}
// The HTTP layer: the artist host answering the loopback.
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['claim_xsite_requests'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		$reply = $GLOBALS['claim_xsite_reply'];
		return is_callable( $reply ) ? $reply( $url, $args ) : $reply;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) { return (int) ( $response['response']['code'] ?? 0 ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) { return (string) ( $response['body'] ?? '' ); }
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $header ) { return ''; }
}

require_once dirname( __DIR__, 3 ) . '/extrachill-network/inc/core/cross-site-rest.php';
require_once dirname( __DIR__, 2 ) . '/inc/core/artist-claim-cta.php';

/**
 * @covers ::extrachill_events_artist_claim_term_state
 * @covers ::extrachill_events_render_artist_claim_cta
 */
final class ArtistClaimCtaCrossSiteTest extends TestCase {

	private const UNCLAIMED = array(
		'canonical_term_id' => 0,
		'artist_id'         => 0,
	);

	private const CLAIMED = array(
		'canonical_term_id' => 12,
		'artist_id'         => 77,
	);

	protected function setUp(): void {
		$GLOBALS['claim_xsite_transients'] = array();
		$GLOBALS['claim_xsite_requests']   = array();
		$GLOBALS['claim_xsite_reply']      = self::reply( 200, self::UNCLAIMED );
	}

	private static function reply( int $code, $body ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => (string) wp_json_encode( $body ),
		);
	}

	private function term( int $id = 314, string $name = 'Jabbawockeez' ): WP_Term {
		return new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => strtolower( $name ),
				'taxonomy' => 'artist',
			)
		);
	}

	private function render( WP_Term $term ): string {
		ob_start();
		extrachill_events_render_artist_claim_cta( $term );
		return (string) ob_get_clean();
	}

	public function test_artist_platform_binding_is_not_loaded_on_the_events_site(): void {
		$this->assertFalse( function_exists( 'ec_artist_claim_term_state' ), 'This suite must reproduce production: no artist-platform on Events.' );
		$this->assertTrue( function_exists( 'ec_cross_site_rest_request' ) );
	}

	public function test_unclaimed_artist_renders_the_cta_through_the_artist_site(): void {
		$html = $this->render( $this->term() );

		$this->assertStringContainsString( 'Claim this artist', $html );
		$this->assertStringContainsString( 'data-submit-url="https://events.example/wp-json/extrachill/v1/artist-claims"', $html );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">', $html, 'The manager step renders without the artist platform loaded.' );

		$this->assertCount( 1, $GLOBALS['claim_xsite_requests'] );
		$request = $GLOBALS['claim_xsite_requests'][0];
		$this->assertSame(
			'https://127.0.0.1/wp-json/wp-abilities/v1/abilities/extrachill/get-artist-claim-term-state/run?' . http_build_query( array( 'input' => array( 'artist_term_id' => 314 ) ) ),
			$request['url']
		);
		$this->assertSame( 'GET', $request['args']['method'] );
		$this->assertSame( 'artist.extrachill.com', $request['args']['headers']['Host'] );
		$this->assertLessThanOrEqual( 5, $request['args']['timeout'], 'A page render must not wait on a slow loopback.' );
	}

	public function test_claimed_artist_renders_nothing(): void {
		$GLOBALS['claim_xsite_reply'] = self::reply( 200, self::CLAIMED );

		$this->assertSame( '', $this->render( $this->term() ) );
		$this->assertSame( self::CLAIMED, extrachill_events_artist_claim_term_state( 314 ) );
	}

	public function test_state_is_cached_per_term_for_hours(): void {
		$this->render( $this->term() );
		$this->render( $this->term() );
		$this->render( $this->term( 315, 'Other' ) );

		$this->assertCount( 2, $GLOBALS['claim_xsite_requests'], 'One loopback per term, then the cache.' );
		$cached = $GLOBALS['claim_xsite_transients'][ EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_CACHE_PREFIX . '314' ];
		$this->assertSame( self::UNCLAIMED, $cached['value'] );
		$this->assertGreaterThanOrEqual( 3600, $cached['ttl'] );
	}

	public function test_failures_hide_the_cta_and_are_cached_briefly(): void {
		$GLOBALS['claim_xsite_reply'] = self::reply(
			500,
			array(
				'code'    => 'internal_server_error',
				'message' => 'Boom',
			)
		);

		$this->assertSame( '', $this->render( $this->term() ) );
		$this->assertSame( '', $this->render( $this->term() ) );
		$this->assertCount( 1, $GLOBALS['claim_xsite_requests'], 'A failure is cached so crawls do not stampede the artist host.' );
		$cached = $GLOBALS['claim_xsite_transients'][ EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_CACHE_PREFIX . '314' ];
		$this->assertLessThanOrEqual( 600, $cached['ttl'] );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_artist_claim_term_state( 314 ) );
	}

	public function test_transport_errors_and_malformed_replies_hide_the_cta(): void {
		$GLOBALS['claim_xsite_reply'] = new WP_Error( 'http_request_failed', 'cURL error 7: connection refused' );
		$this->assertSame( '', $this->render( $this->term( 400, 'Down' ) ) );

		$GLOBALS['claim_xsite_reply'] = self::reply( 200, array( 'unexpected' => true ) );
		$this->assertSame( '', $this->render( $this->term( 401, 'Odd' ) ) );
	}
}
