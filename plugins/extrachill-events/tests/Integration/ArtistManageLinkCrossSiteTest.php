<?php
/**
 * Owner links into the artist manager on the Events site, through the
 * cross-site path (extrachill#2336).
 *
 * In production extrachill-artist-platform is active only on the artist
 * site, so neither `ec_artist_claim_term_state()` nor
 * `extrachill_artist_platform_manager_url*()` exist where Events artist pages
 * render. This test reproduces that: it defines none of them and asserts
 * they are absent. It loads the real extrachill-network cross-site REST
 * helper and fakes only the HTTP layer (`wp_remote_request()`), standing in
 * for the artist host that serves `extrachill/get-artist-claim-term-state`.
 *
 * Guards:
 * - the "Manage your profile" owner link renders for a bound term with the
 *   artist-site manager URL (`?artist_id=N`), and nothing for unbound terms;
 * - the claim-confirmation manager step deep-links the bound profile, else
 *   the bare manager;
 * - the markup is identical for every visitor and the permissions URL stays
 *   on the Events REST base (forwarded by extrachill-api route affinity).
 *
 * Runs in its own suite (phpunit-artist-manage-link-cross-site.xml.dist) so
 * no other test's artist-platform stubs leak into the process.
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
	function get_current_user_id() {
		return (int) ( $GLOBALS['manage_xsite_user'] ?? 0 ); }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://events.example' . $path; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://events.example/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle ) {
		$GLOBALS['manage_xsite_scripts'][] = $handle; }
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) {}
}
// The Events site does not run extrachill-artist-platform: no claim ability is registered here.
if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( $name ) {
		return false; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['manage_xsite_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['manage_xsite_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'ec_get_site_url' ) ) {
	function ec_get_site_url( $key ) {
		return 'artist' === $key ? 'https://artist.extrachill.com' : 'https://events.extrachill.com'; }
}
// The HTTP layer: the artist host answering the claim-state loopback.
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['manage_xsite_requests'][] = $url;
		$query                              = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$term_id = (int) ( $query['input']['artist_term_id'] ?? 0 );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) wp_json_encode(
				array(
					'canonical_term_id' => 0,
					'artist_id'         => (int) ( $GLOBALS['manage_xsite_bound'][ $term_id ] ?? 0 ),
				)
			),
		);
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return (int) ( $response['response']['code'] ?? 0 ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return (string) ( $response['body'] ?? '' ); }
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $header ) {
		return ''; }
}

require_once dirname( __DIR__, 3 ) . '/extrachill-network/inc/core/cross-site-rest.php';
require_once dirname( __DIR__, 2 ) . '/inc/core/artist-claim-cta.php';
require_once dirname( __DIR__, 2 ) . '/inc/core/artist-manage-link.php';

/**
 * @covers ::extrachill_events_artist_manager_url
 * @covers ::extrachill_events_artist_manage_link_markup
 * @covers ::extrachill_events_artist_claim_manage_step_markup
 */
final class ArtistManageLinkCrossSiteTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['manage_xsite_user']       = 0;
		$GLOBALS['manage_xsite_transients'] = array();
		$GLOBALS['manage_xsite_requests']   = array();
		$GLOBALS['manage_xsite_scripts']    = array();
		$GLOBALS['manage_xsite_bound']      = array(
			400 => 12,
			401 => 13,
		);
	}

	private function term( int $id, string $name = 'Claimed' ): WP_Term {
		return new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => strtolower( $name ),
				'taxonomy' => 'artist',
			)
		);
	}

	public function test_artist_platform_is_not_loaded_on_the_events_site(): void {
		foreach ( array( 'ec_artist_claim_term_state', 'extrachill_artist_platform_manager_url', 'extrachill_artist_platform_manager_url_for_events_term' ) as $function ) {
			$this->assertFalse( function_exists( $function ), $function . ' must be absent: this suite reproduces production Events.' );
		}
		$this->assertTrue( function_exists( 'ec_cross_site_rest_request' ) );
	}

	public function test_manager_url_is_built_on_events_with_the_manager_contract(): void {
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/', extrachill_events_artist_manager_url() );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?artist_id=12', extrachill_events_artist_manager_url( 12 ) );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?artist_id=12&tab=where-to-play', extrachill_events_artist_manager_url( 12, 'where-to-play' ) );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?tab=shows', extrachill_events_artist_manager_url( 0, 'Shows' ) );

		// The arg names match extrachill-artist-platform's manager-links.php.
		$contract = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR ) . '/extrachill-artist-platform/inc/artist-manager/manager-links.php';
		if ( is_readable( $contract ) ) {
			$source = (string) file_get_contents( $contract ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source.
			$this->assertStringContainsString( "const EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG = '" . EXTRACHILL_EVENTS_ARTIST_MANAGER_ARTIST_ARG . "';", $source );
			$this->assertStringContainsString( "const EXTRACHILL_ARTIST_MANAGER_TAB_ARG = '" . EXTRACHILL_EVENTS_ARTIST_MANAGER_TAB_ARG . "';", $source );
			$this->assertStringContainsString( "'manage-artist/'", $source );
		}
	}

	public function test_owner_link_renders_for_a_bound_term_via_the_cross_site_state(): void {
		$this->assertSame(
			'<p hidden data-artist-manage data-permissions-url="https://events.example/wp-json/extrachill/v1/artists/12/permissions" data-nonce-url="https://events.example/wp-admin/admin-ajax.php?action=rest-nonce"><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/?artist_id=12">Manage your profile</a></p>',
			extrachill_events_artist_manage_link_markup( $this->term( 400 ) )
		);
		$this->assertCount( 1, $GLOBALS['manage_xsite_requests'], 'The binding came from the artist site.' );
		$this->assertStringContainsString( 'extrachill/get-artist-claim-term-state/run', $GLOBALS['manage_xsite_requests'][0] );
	}

	public function test_owner_link_renders_nothing_for_an_unbound_term(): void {
		$this->assertSame( '', extrachill_events_artist_manage_link_markup( $this->term( 314, 'Unclaimed' ) ) );

		ob_start();
		extrachill_events_render_artist_manage_link( $this->term( 314, 'Unclaimed' ) );
		$this->assertSame( '', (string) ob_get_clean() );
		$this->assertSame( array(), $GLOBALS['manage_xsite_scripts'], 'No script for an unbound term.' );
	}

	public function test_owner_link_markup_is_identical_for_every_visitor(): void {
		$render    = function ( int $user_id ): string {
			$GLOBALS['manage_xsite_user'] = $user_id;
			ob_start();
			extrachill_events_render_artist_manage_link( $this->term( 400 ) );
			return (string) ob_get_clean();
		};
		$anonymous = $render( 0 );
		$manager   = $render( 42 );

		$this->assertStringContainsString( 'href="https://artist.extrachill.com/manage-artist/?artist_id=12"', $anonymous );
		$this->assertSame( $anonymous, $manager );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertContains( 'extrachill-events-artist-manage-link', $GLOBALS['manage_xsite_scripts'] );
		$this->assertCount( 1, $GLOBALS['manage_xsite_requests'], 'The claim state is cached per term.' );
	}

	public function test_claim_manage_step_deep_links_the_bound_profile(): void {
		$this->assertSame(
			'<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/?artist_id=13">Manage your profile</a></p>',
			extrachill_events_artist_claim_manage_step_markup( $this->term( 401, 'Bound' ) )
		);
	}

	public function test_claim_manage_step_falls_back_to_the_bare_manager_for_an_unbound_term(): void {
		$this->assertSame(
			'<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">Manage your profile</a></p>',
			extrachill_events_artist_claim_manage_step_markup( $this->term( 314, 'Unclaimed' ) )
		);

		// The claim CTA (unbound term) carries it inside the claim container.
		ob_start();
		extrachill_events_render_artist_claim_cta( $this->term( 314, 'Unclaimed' ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Claim this artist', $html );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">', $html );
	}
}
