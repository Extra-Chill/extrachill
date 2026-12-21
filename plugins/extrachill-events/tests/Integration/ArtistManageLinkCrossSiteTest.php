<?php
/**
 * Owner links into the artist manager on the Events site, through the
 * cross-site path (extrachill#2336).
 *
 * In production extrachill-artist-platform is active only on the artist
 * site, so neither `ec_artist_claim_term_state()` nor
 * `extrachill_artist_platform_manager_url*()` exist where Events artist pages
 * render. This test reproduces that: it defines none of them and asserts
 * they are absent. The bound profile comes from the real extrachill-network
 * shared resolver (artist-platform contract.php), in-process, with only
 * multisite storage faked and HTTP forbidden (extrachill#2346).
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
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value ); }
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
	function get_current_blog_id() { return (int) $GLOBALS['manage_xsite_store']['blog']; }
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		$GLOBALS['manage_xsite_store']['stack'][] = $GLOBALS['manage_xsite_store']['blog'];
		$GLOBALS['manage_xsite_store']['blog']    = (int) $blog_id;
		return true;
	}
}
if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['manage_xsite_store']['blog'] = (int) array_pop( $GLOBALS['manage_xsite_store']['stack'] );
		return true;
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term = $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['terms'][ (int) $term_id ] ?? null;
		return $term && $taxonomy === $term->taxonomy ? $term : null;
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['terms'] ?? array() as $term ) {
			if ( $taxonomy === $term->taxonomy && (string) $value === (string) $term->$field ) {
				return $term;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $term_id, $key, $single = false ) {
		return $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['term_meta'][ (int) $term_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args ) {
		$ids = array();
		foreach ( $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['terms'] ?? array() as $id => $term ) {
			if ( $args['taxonomy'] === $term->taxonomy && (string) get_term_meta( $id, $args['meta_key'], true ) === (string) $args['meta_value'] ) {
				$ids[] = (int) $id;
			}
		}
		return array_slice( $ids, 0, (int) $args['number'] );
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['posts'][ (int) $post_id ] ?? null;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		return $GLOBALS['manage_xsite_store']['blogs'][ get_current_blog_id() ]['post_meta'][ (int) $post_id ][ $key ] ?? '';
	}
}
// No HTTP on a page render: any request is recorded and fails.
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['manage_xsite_store']['http'][] = $url;
		return new WP_Error( 'http_forbidden', 'The owner link must not make HTTP requests.' );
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
		$GLOBALS['manage_xsite_scripts']    = array();
		$GLOBALS['manage_xsite_store']      = array(
			'blog'  => 7,
			'stack' => array(),
			'http'  => array(),
			'blogs' => array(
				1 => array(),
				4 => array(),
				7 => array(),
			),
		);
		self::add_events_term( 400, 'Claimed' );
		self::add_events_term( 401, 'Bound' );
		self::add_events_term( 314, 'Unclaimed' );
		self::bind( 900, 400, 12 );
		self::bind( 901, 401, 13 );
	}

	protected function tearDown(): void {
		$this->assertSame( array(), $GLOBALS['manage_xsite_store']['http'], 'Owner links never make an HTTP request.' );
		$this->assertSame( array(), $GLOBALS['manage_xsite_store']['stack'], 'Every switch_to_blog() is restored.' );
		$this->assertSame( 7, $GLOBALS['manage_xsite_store']['blog'] );
	}

	private static function add_events_term( int $id, string $name ): void {
		$GLOBALS['manage_xsite_store']['blogs'][7]['terms'][ $id ] = new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => strtolower( $name ),
				'taxonomy' => 'artist',
				'count'    => 1,
			)
		);
	}

	/** Map a main-site artist term to an Events term and bind it to a profile. */
	private static function bind( int $main_term, int $events_term, int $profile ): void {
		$GLOBALS['manage_xsite_store']['blogs'][1]['terms'][ $main_term ]                                        = new WP_Term(
			(object) array(
				'term_id'  => $main_term,
				'name'     => 'Main ' . $main_term,
				'slug'     => 'main-' . $main_term,
				'taxonomy' => 'artist',
				'count'    => 1,
			)
		);
		$GLOBALS['manage_xsite_store']['blogs'][1]['term_meta'][ $main_term ]['_extrachill_events_artist_term_id'] = $events_term;
		$GLOBALS['manage_xsite_store']['blogs'][1]['term_meta'][ $main_term ]['_artist_profile_id']                = $profile;
		$GLOBALS['manage_xsite_store']['blogs'][4]['posts'][ $profile ]                                            = (object) array(
			'ID'          => $profile,
			'post_type'   => 'artist_profile',
			'post_name'   => 'profile-' . $profile,
			'post_title'  => 'Profile ' . $profile,
			'post_status' => 'publish',
		);
		$GLOBALS['manage_xsite_store']['blogs'][4]['post_meta'][ $profile ]['_artist_term_id']                     = $main_term;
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
		foreach ( array( 'ec_artist_claim_bind', 'extrachill_artist_platform_manager_url', 'extrachill_artist_platform_manager_url_for_events_term' ) as $function ) {
			$this->assertFalse( function_exists( $function ), $function . ' must be absent: this suite reproduces production Events.' );
		}
		$this->assertTrue( function_exists( 'ec_artist_claim_term_state' ), 'The shared extrachill-network resolver is loaded.' );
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
