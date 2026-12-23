<?php
/**
 * Artist Platform homepage action and artist memberships on profiles.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Resolves artist teams and profiles from a real Artist site. */
class ArtistIdentityTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}
	use MemberFixtures;

	private const ARTIST_URL = 'https://artist.extrachill.com';

	/** @var int Signed-in member. */
	private int $member;

	/** Sites this class needs. */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'artist' );
	}

	/** Create the table artist teams are stored in. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
	}

	/** Create a member and sign in. */
	public function set_up(): void {
		$this->set_up_community_site();
		ec_forget_artist_identity();
		$this->member = $this->member( 'Member' );
		wp_set_current_user( $this->member );
	}

	/** Forget the displayed member. */
	public function tear_down(): void {
		$this->leave_profile();
		$this->tear_down_community_site();
	}

	/**
	 * Override the Artist site URL.
	 *
	 * @param string $url URL.
	 */
	private function use_artist_url( string $url ): void {
		add_filter( 'ec_site_url_override', static fn( $override, $key ) => 'artist' === $key ? $url : $override, 10, 2 );
	}

	/**
	 * Assert the resolved homepage action.
	 *
	 * @param string $label Action label.
	 * @param string $path  Path below the Artist site.
	 */
	private function assert_action( string $label, string $path = '' ): void {
		$this->assertSame(
			array(
				'url'   => self::ARTIST_URL . $path,
				'label' => $label,
			),
			ec_community_get_artist_platform_action()
		);
	}

	/** Visitors explore, without any membership lookup. */
	public function test_visitors_explore(): void {
		wp_set_current_user( 0 );
		$queries = get_num_queries();
		$this->assert_action( 'Explore Artist Platform' );
		$this->assertSame( $queries, get_num_queries() );
	}

	/** Members without artist access explore. */
	public function test_ordinary_members_explore(): void {
		$this->assertFalse( ec_can_create_artist_profiles( $this->member ) );
		$this->assert_action( 'Explore Artist Platform' );
	}

	/** Approved artists without a profile create one. */
	public function test_approved_artists_create(): void {
		update_user_meta( $this->member, 'user_is_artist', '1' );
		$this->assert_action( 'Create Artist Profile', '/create-artist' );
	}

	/** Artist membership wins over the ability to create. */
	public function test_artist_members_manage(): void {
		update_user_meta( $this->member, 'user_is_artist', '1' );
		$this->join_artist( $this->artist_profile( 'Managed Artist' ), $this->member );
		$this->assert_action( 'Manage Artists', '/manage-artist' );
	}

	/** A trailing slash on the site URL is not carried over. */
	public function test_trailing_slash_is_removed(): void {
		$this->use_artist_url( self::ARTIST_URL . '/' );
		$this->assert_action( 'Explore Artist Platform' );
	}

	/** The homepage action escapes its URL and label. */
	public function test_homepage_action_is_escaped(): void {
		update_user_meta( $this->member, 'user_is_artist', '1' );
		$this->use_artist_url( self::ARTIST_URL . '/" onclick="alert(1)' );
		add_filter( 'gettext', static fn( $text, $source ) => 'Create Artist Profile' === $source ? '<script>Create</script>' : $text, 10, 2 );

		$html = self::render( static fn() => do_action( 'extrachill_community_home_after_forums' ) );
		$this->assertStringNotContainsString( '" onclick=', $html );
		$this->assertStringContainsString( '/create-artist"', $html );
		$this->assertStringContainsString( '&lt;script&gt;Create&lt;/script&gt;', $html );
		$this->assertStringContainsString( 'class="button-secondary button-medium"', $html );
	}

	/** The action is centered on desktop and stacked with a bounded width on mobile. */
	public function test_homepage_action_layout(): void {
		$css = file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'inc/assets/css/home.css' );
		$this->assertMatchesRegularExpression( '/\.artist-platform-homepage-actions\s*\{[^}]*display:\s*flex;[^}]*justify-content:\s*center;/s', $css );
		$this->assertMatchesRegularExpression( '/@media\s*\(max-width:\s*767px\)\s*\{\s*\.artist-platform-homepage-actions\s*\{[^}]*flex-direction:\s*column;[^}]*\}\s*\.artist-platform-homepage-actions a\s*\{[^}]*width:\s*100%;[^}]*max-width:\s*300px;/s', $css );
	}

	/** Only published, existing artists are listed, linked to their own site. */
	public function test_memberships_list_published_artists(): void {
		$published = $this->artist_profile( 'The Example Band' );
		foreach ( array( $published, $this->artist_profile( 'Unpublished Artist', 'draft' ), 999999 ) as $artist_id ) {
			$this->join_artist( $artist_id, $this->member );
		}
		$switches = $GLOBALS['_wp_switched_stack'];
		update_blog_option( ec_get_blog_id( 'artist' ), 'permalink_structure', '' );

		$expected = array( 'The Example Band' => get_home_url( ec_get_blog_id( 'artist' ), '?artist_profile=the-example-band' ) );
		$this->assertSame( $expected, extrachill_community_get_artist_memberships( $this->member ) );

		update_blog_option( ec_get_blog_id( 'artist' ), 'home', 'https://artist.example.com' );
		update_blog_option( ec_get_blog_id( 'artist' ), 'permalink_structure', '/%postname%/' );
		ec_forget_artist_identity( $published );
		$this->assertSame(
			array( 'The Example Band' => 'https://artist.example.com/artists/the-example-band/' ),
			extrachill_community_get_artist_memberships( $this->member )
		);
		$this->assertSame( (int) ec_get_blog_id( 'community' ), get_current_blog_id() );
		$this->assertSame( $switches, $GLOBALS['_wp_switched_stack'] );
	}

	/** The profile header lists memberships with names and URLs escaped. */
	public function test_identity_line_is_escaped(): void {
		global $wpdb;
		$artist = $this->artist_profile( 'Unsafe Artist' );
		$this->join_artist( $artist, $this->member );
		switch_to_blog( ec_get_blog_id( 'artist' ) );
		// Written directly: core sanitizes titles and slugs on save.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rolled back with the test.
			$wpdb->posts,
			array(
				'post_title' => '<script>alert("name")</script>',
				'post_name'  => 'artist" onclick="alert(1)',
			),
			array( 'ID' => $artist )
		);
		clean_post_cache( $artist );
		restore_current_blog();
		ec_forget_artist_identity( $artist );

		$this->visit_profile( $this->member );
		$switches = $GLOBALS['_wp_switched_stack'];
		$html     = self::render( 'extrachill_community_display_identity_line' );

		$this->assertStringContainsString( 'Member of:', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '" onclick=', $html );
		$this->assertSame( $switches, $GLOBALS['_wp_switched_stack'] );
	}
}
