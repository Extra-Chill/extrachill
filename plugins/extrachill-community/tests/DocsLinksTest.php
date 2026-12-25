<?php
/**
 * Links from Community, Artist Platform and Events screens to the docs site.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Builds docs URLs from the real network site map and renders the screens that link to them. */
class DocsLinksTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	private const HELPERS = array(
		'community'       => 'extrachill_community_docs_url',
		'artist-platform' => 'extrachill_artist_platform_docs_url',
		'events-calendar' => 'extrachill_events_docs_url',
	);

	/** Sites this class needs. */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'artist' );
	}

	/** Create the artist teams table and load the sibling helpers, whose plugins run on other sites. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
		require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/core/docs-links.php';
		require_once WP_PLUGIN_DIR . '/extrachill-events/inc/core/docs-links.php';
	}

	/** Sign in a member. */
	public function set_up(): void {
		$this->set_up_community_site();
		wp_set_current_user( $this->member( 'Member' ) );
	}

	/**
	 * Override the docs site URL.
	 *
	 * @param mixed $url Override value.
	 */
	private function use_docs_url( $url ): void {
		add_filter( 'ec_site_url_override', static fn( $override, $key ) => 'docs' === $key ? $url : $override, 10, 2 );
	}

	/**
	 * Assert the URL every section's helper builds.
	 *
	 * @param string $base Docs site URL.
	 */
	private function assert_section_urls( string $base ): void {
		foreach ( self::HELPERS as $section => $helper ) {
			$this->assertSame( $base . '/' . $section . '/getting-started', $helper( 'getting-started' ), $helper );
		}
	}

	/**
	 * Assert that a screen has one tracked help link to a Community doc.
	 *
	 * @param string $slug Doc slug.
	 * @param string $html Rendered screen.
	 */
	private function assert_help_link( string $slug, string $html ): void {
		$url = 'https://docs.example.test/community/' . $slug;
		$this->assertSame( $url, extrachill_community_docs_url( $slug ) );
		$this->assertSame( 1, substr_count( $html, '<a href="' . $url . '" data-ec-track="docs-help-' . $slug . '">' ) );
	}

	/** Each helper links to its own section, without doubling the site URL's trailing slash. */
	public function test_helpers_use_the_docs_site_url(): void {
		$this->use_docs_url( 'https://docs.example.test/' );
		$this->assert_section_urls( 'https://docs.example.test' );
	}

	/** Without an override the network resolves the production docs site. */
	public function test_helpers_default_to_the_production_docs_site(): void {
		$this->assertSame( 'https://docs.extrachill.com', ec_get_site_url( 'docs' ) );
		$this->assert_section_urls( 'https://docs.extrachill.com' );
	}

	/** A docs site URL that is not a string falls back to production. */
	public function test_helpers_fall_back_when_the_docs_url_is_unusable(): void {
		$this->use_docs_url( true );
		$this->assertTrue( ec_get_site_url( 'docs' ) );
		$this->assert_section_urls( 'https://docs.extrachill.com' );
	}

	/** The notifications page links to its doc. */
	public function test_notifications_page_links_its_doc(): void {
		$this->use_docs_url( 'https://docs.example.test/' );
		self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Notifications',
				'post_name'  => 'notifications',
			)
		);
		$this->go_to( home_url( '/notifications/' ) );
		$this->assertTrue( is_page( 'notifications' ) );
		$this->assert_help_link( 'notifications-system', self::render( 'extrachill_community_render_notifications_content' ) );
	}

	/** The new topic form links to its doc. */
	public function test_topic_form_links_its_doc(): void {
		$this->use_docs_url( 'https://docs.example.test/' );
		$this->go_to( get_permalink( $this->create_forum() ) );
		$this->assertTrue( bbp_is_single_forum() );
		$this->assert_help_link( 'using-the-forums', self::render( static fn() => bbp_get_template_part( 'form', 'topic' ) ) );
	}

	/** The profile editor receives its doc URL from PHP and tracks the link it renders. */
	public function test_profile_editor_links_its_doc(): void {
		$this->use_docs_url( 'https://docs.example.test/' );
		$url = 'https://docs.example.test/community/setting-up-your-user-profile';
		$this->assertSame( $url, extrachill_community_docs_url( 'setting-up-your-user-profile' ) );
		$this->assertStringContainsString( 'data-docs-help-url="' . $url . '"', $this->render_block_template( 'edit-profile' ) );

		// The link itself is rendered in the browser.
		$view = (string) file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'src/blocks/edit-profile/view.tsx' );
		$this->assertStringContainsString( '<a href={ docsHelpUrl } data-ec-track="docs-help-setting-up-your-user-profile">', $view );
	}
}
