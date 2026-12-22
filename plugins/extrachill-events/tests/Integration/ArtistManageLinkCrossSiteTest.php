<?php
/**
 * Owner links into the artist manager on the Events site, through the
 * cross-site path (extrachill#2336).
 *
 * extrachill-artist-platform is active only on the artist site, so neither
 * its binding writes nor `extrachill_artist_platform_manager_url*()` exist
 * where Events artist pages render. The bound profile is read in-process from
 * the real main and artist sites, and HTTP is refused (extrachill#2346).
 *
 * Guards:
 * - the "Manage your profile" owner link renders for a bound term with the
 *   artist-site manager URL (`?artist_id=N`), and nothing for unbound terms;
 * - the claim-confirmation manager step deep-links the bound profile, else
 *   the bare manager;
 * - the markup is identical for every visitor and the permissions URL stays
 *   on the Events REST base (forwarded by extrachill-api route affinity).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/**
 * @covers ::extrachill_events_artist_manager_url
 * @covers ::extrachill_events_artist_manage_link_markup
 * @covers ::extrachill_events_artist_claim_manage_step_markup
 */
final class ArtistManageLinkCrossSiteTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const SCRIPT = 'extrachill-events-artist-manage-link';

	/** @var string[] Requested URLs. */
	private array $http = array();

	/** @var WP_Term Artist bound to a profile. */
	private WP_Term $claimed;

	/** @var WP_Term Artist without a profile. */
	private WP_Term $unclaimed;

	/** @var int Profile bound to the claimed artist. */
	private int $profile_id;

	/** Store one claimed and one unclaimed artist; refuse and record HTTP requests. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->http = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->http[] = $url;
				return new WP_Error( 'http_forbidden', 'The owner link must not make HTTP requests.' );
			},
			10,
			3
		);
		wp_dequeue_script( self::SCRIPT );
		$this->claimed    = get_term( $this->create_term( 'artist', 'Bound' ), 'artist' );
		$this->unclaimed  = get_term( $this->create_term( 'artist', 'Unclaimed' ), 'artist' );
		$this->profile_id = $this->bind_artist_profile( $this->claimed->term_id );
	}

	/** Check the guarantees every render keeps. */
	public function tear_down(): void {
		$http    = $this->http;
		$blog_id = get_current_blog_id();
		$depth   = count( $GLOBALS['_wp_switched_stack'] );
		$this->leave_events_site();

		$this->assertSame( array(), $http, 'Owner links never make an HTTP request.' );
		$this->assertSame( ec_get_blog_id( 'events' ), $blog_id );
		$this->assertSame( 1, $depth, 'Every switch_to_blog() is restored.' );
	}

	public function test_artist_platform_is_not_loaded_on_the_events_site(): void {
		foreach ( array( 'ec_artist_claim_bind', 'extrachill_artist_platform_manager_url', 'extrachill_artist_platform_manager_url_for_events_term' ) as $function ) {
			$this->assertFalse( function_exists( $function ), $function . ' must be absent: this reproduces production Events.' );
		}
		$this->assertTrue( function_exists( 'ec_artist_claim_term_state' ), 'The shared site contract is loaded.' );
	}

	public function test_manager_url_is_built_on_events_with_the_manager_contract(): void {
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/', extrachill_events_artist_manager_url() );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?artist_id=12', extrachill_events_artist_manager_url( 12 ) );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?artist_id=12&tab=where-to-play', extrachill_events_artist_manager_url( 12, 'where-to-play' ) );
		$this->assertSame( 'https://artist.extrachill.com/manage-artist/?tab=shows', extrachill_events_artist_manager_url( 0, 'Shows' ) );

		// The arg names match extrachill-artist-platform's manager-links.php.
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/artist-manager/manager-links.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source.
		$this->assertStringContainsString( "const EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG = '" . EXTRACHILL_EVENTS_ARTIST_MANAGER_ARTIST_ARG . "';", $source );
		$this->assertStringContainsString( "const EXTRACHILL_ARTIST_MANAGER_TAB_ARG = '" . EXTRACHILL_EVENTS_ARTIST_MANAGER_TAB_ARG . "';", $source );
		$this->assertStringContainsString( "'manage-artist/'", $source );
	}

	public function test_owner_link_renders_for_a_bound_term_via_the_cross_site_state(): void {
		$this->assertSame(
			'<p hidden data-artist-manage data-permissions-url="' . home_url( '/wp-json/extrachill/v1/artists/' . $this->profile_id . '/permissions' ) . '" data-nonce-url="' . home_url( '/wp-admin/admin-ajax.php?action=rest-nonce' ) . '"><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/?artist_id=' . $this->profile_id . '">Manage your profile</a></p>',
			extrachill_events_artist_manage_link_markup( $this->claimed )
		);
	}

	public function test_owner_link_renders_nothing_for_an_unbound_term(): void {
		$this->assertSame( '', extrachill_events_artist_manage_link_markup( $this->unclaimed ) );

		ob_start();
		extrachill_events_render_artist_manage_link( $this->unclaimed );
		$this->assertSame( '', (string) ob_get_clean() );
		$this->assertFalse( wp_script_is( self::SCRIPT ), 'No script for an unbound term.' );
	}

	public function test_owner_link_markup_is_identical_for_every_visitor(): void {
		$render    = function ( int $user_id ): string {
			wp_set_current_user( $user_id );
			ob_start();
			extrachill_events_render_artist_manage_link( $this->claimed );
			return (string) ob_get_clean();
		};
		$anonymous = $render( 0 );
		$manager   = $render( $this->create_user( 'administrator' ) );

		$this->assertStringContainsString( 'href="https://artist.extrachill.com/manage-artist/?artist_id=' . $this->profile_id . '"', $anonymous );
		$this->assertSame( $anonymous, $manager );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertTrue( wp_script_is( self::SCRIPT ) );
	}

	public function test_claim_manage_step_deep_links_the_bound_profile(): void {
		$this->assertSame(
			'<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/?artist_id=' . $this->profile_id . '">Manage your profile</a></p>',
			extrachill_events_artist_claim_manage_step_markup( $this->claimed )
		);
	}

	public function test_claim_manage_step_falls_back_to_the_bare_manager_for_an_unbound_term(): void {
		$this->assertSame(
			'<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">Manage your profile</a></p>',
			extrachill_events_artist_claim_manage_step_markup( $this->unclaimed )
		);

		// The claim CTA (unbound term) carries it inside the claim container.
		ob_start();
		extrachill_events_render_artist_claim_cta( $this->unclaimed );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Claim this artist', $html );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">', $html );
	}
}
