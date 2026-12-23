<?php
/**
 * Section pages list their articles from code, and leave every other page alone.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

/** Renders real pages the way the theme does. */
final class SectionLandingTest extends DocsSiteTestCase {

	private const COMMUNITY_INTRO = 'Meet other music fans, share what you\'re listening to, and join the discussion.';

	/** @var array<string,int> Page IDs by slug. They outlive each test because section articles are cached per request. */
	private static array $pages = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		switch_to_blog( (int) ec_get_blog_id( 'docs' ) );

		$sections = array(
			'community'       => array(
				'post_content' => '',
				'post_excerpt' => 'Old excerpt',
			),
			'events-calendar' => array( 'post_content' => '<p>Stored introduction</p><!-- wp:page-list /-->' ),
			'login'           => array( 'post_content' => '<p>Sign in</p>' ),
			'about'           => array( 'post_content' => '<p>About us</p>' ),
			'more-help'       => array( 'post_content' => '' ),
			'search'          => array( 'post_content' => '<p>No published articles yet</p>' ),
		);
		foreach ( $sections as $slug => $fields ) {
			self::add_page( $slug, '', $fields );
		}
		foreach ( array( 'login', 'more-help' ) as $slug ) {
			update_post_meta( self::$pages[ $slug ], '_extrachill_docs_platform_parent', '1' );
		}

		self::add_page( 'last', 'community', array( 'post_title' => 'Zulu', 'menu_order' => 1 ) );
		self::add_page( 'second', 'community', array( 'post_title' => 'Alpha & Beta', 'menu_order' => 1 ) );
		self::add_page( 'read-first', 'community', array( 'post_title' => 'Start here', 'post_content' => '<p>Article body</p>' ) );
		self::add_page( 'draft', 'community', array( 'post_title' => 'Hidden draft', 'post_status' => 'draft' ) );
		self::add_page( 'private', 'community', array( 'post_title' => 'Private article', 'post_status' => 'private' ) );
		self::add_page( 'nested', 'read-first', array( 'post_title' => 'Grandchild' ) );
		self::add_page( 'find-shows', 'events-calendar' );
		self::add_page( 'login-child', 'login' );
		self::add_page( 'about-child', 'about' );
		self::add_page( 'more-help-child', 'more-help' );

		restore_current_blog();
	}

	private static function add_page( string $slug, string $parent_slug, array $fields = array() ): void {
		self::$pages[ $slug ] = self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_name'    => $slug,
					'post_title'   => $slug,
					'post_excerpt' => '',
					'post_parent'  => '' === $parent_slug ? 0 : self::$pages[ $parent_slug ],
				),
				$fields
			)
		);
	}

	/** Visit a page and print it as the theme's page template does. */
	private function render_page( string $slug ): string {
		$this->go_to( get_permalink( self::$pages[ $slug ] ) );
		$this->assertSame( self::$pages[ $slug ], get_queried_object_id() );

		return $this->render(
			static function (): void {
				while ( have_posts() ) {
					the_post();
					the_content();
					do_action( 'extrachill_after_page_content' );
				}
			}
		);
	}

	private function assert_untouched( string $slug ): void {
		$this->assertSame( get_post( self::$pages[ $slug ] )->post_content, trim( $this->render_page( $slug ) ) );
	}

	public function test_every_mapped_section_has_a_description(): void {
		$map = extrachill_docs_load_platform_map();
		$this->assertNotEmpty( $map );
		foreach ( $map as $entry ) {
			$this->assertNotEmpty( extrachill_docs_get_section_description( $entry['parent_slug'] ), $entry['parent_slug'] );
		}
	}

	public function test_empty_section_lists_its_published_children(): void {
		$output = $this->render_page( 'community' );

		$this->assertStringContainsString( esc_html( self::COMMUNITY_INTRO ), $output );
		$this->assertSame( 1, substr_count( $output, '<ul' ) );
		// Menu order first, then title. Drafts, private pages and grandchildren are left out.
		preg_match_all( '~<li><a href="([^"]+)">([^<]+)</a></li>~', $output, $links );
		$this->assertSame(
			array(
				'https://docs.extrachill.com/community/read-first/',
				'https://docs.extrachill.com/community/second/',
				'https://docs.extrachill.com/community/last/',
			),
			$links[1]
		);
		$this->assertSame( array( 'Start here', 'Alpha &#038; Beta', 'Zulu' ), array_map( 'wptexturize', array_map( 'wp_specialchars_decode', $links[2] ) ) );
		$this->assertSame( 3, substr_count( $output, '<li' ) );
	}

	public function test_stored_section_body_is_replaced(): void {
		$output = $this->render_page( 'events-calendar' );

		$this->assertSame( 1, substr_count( $output, '<ul' ) );
		$this->assertStringContainsString( 'href="https://docs.extrachill.com/events-calendar/find-shows/"', $output );
		$this->assertSame( 1, substr_count( $output, 'Find shows, keep track of the ones you go to' ) );
		$this->assertStringNotContainsString( 'Stored', $output );
		$this->assertStringNotContainsString( 'wp-block-page-list', $output );
	}

	public function test_sections_do_not_ask_for_feedback(): void {
		foreach ( array( 'community', 'events-calendar' ) as $slug ) {
			$this->assertStringNotContainsString( 'docs-feedback', $this->render_page( $slug ) );
			$this->assertSame( '', extrachill_docs_feedback_markup() );
		}
	}

	public function test_flagged_section_needs_no_map_entry(): void {
		$this->assertNull( extrachill_docs_get_section_description( 'more-help' ) );
		$this->assertStringContainsString( 'href="https://docs.extrachill.com/more-help/more-help-child/"', $this->render_page( 'more-help' ) );
	}

	public function test_login_page_is_untouched(): void {
		$this->assert_untouched( 'login' );
	}

	public function test_unmanaged_page_with_children_is_untouched(): void {
		$this->assert_untouched( 'about' );
	}

	public function test_mapped_page_without_articles_is_untouched(): void {
		$this->assertNotNull( extrachill_docs_get_section_description( 'search' ) );
		$this->assert_untouched( 'search' );
	}

	public function test_child_article_body_is_untouched(): void {
		$output = $this->render_page( 'read-first' );

		$this->assertStringStartsWith( '<p>Article body</p>', $output );
		$this->assertStringNotContainsString( 'docs-section-landing', $output );
	}

	public function test_another_loop_item_is_not_the_section(): void {
		$this->go_to( get_permalink( self::$pages['events-calendar'] ) );
		the_post();
		$content = get_the_content();
		$this->assertNotNull( extrachill_docs_get_section_landing() );

		$GLOBALS['post'] = get_post( self::$pages['login'] );
		setup_postdata( $GLOBALS['post'] );

		$output = apply_filters( 'the_content', $content );
		$this->assertStringContainsString( 'Stored introduction', $output );
		$this->assertStringContainsString( 'wp-block-page-list', $output );
	}

	public function test_homepage_card_prefers_the_map_description(): void {
		$this->go_to( home_url( '/' ) );
		$homepage = $this->render( static fn() => do_action( 'extrachill_homepage_content' ) );

		$this->assertStringContainsString( '<p class="docs-category-description">' . esc_html( self::COMMUNITY_INTRO ) . '</p>', $homepage );
		$this->assertStringNotContainsString( 'Old excerpt', $homepage );
	}
}
