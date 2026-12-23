<?php
/**
 * Child pages of the "search" page resolve, and the stored rewrite rules are
 * rebuilt exactly once per rewrite version.
 *
 * @package ExtraChillDocs
 */

final class SearchRewriteTest extends WP_UnitTestCase {

	/** Search child page IDs, keyed by slug. */
	private array $pages = array();

	/** How many times core has rebuilt the rewrite rules. */
	private int $rebuilds = 0;

	public function set_up(): void {
		parent::set_up();

		$parent = $this->create_page( 'search' );
		foreach ( array( 'search-faqs', 'searching-extra-chill' ) as $slug ) {
			$this->pages[ $slug ] = $this->create_page( $slug, $parent );
		}

		// Store the rules as they were before this plugin removed the search rules.
		remove_filter( 'search_rewrite_rules', '__return_empty_array' );
		$this->set_permalink_structure( '/%postname%/' );
		flush_rewrite_rules( false );
		add_filter( 'search_rewrite_rules', '__return_empty_array' );
		delete_option( EXTRACHILL_DOCS_REWRITE_VERSION_OPTION );

		add_action(
			'generate_rewrite_rules',
			function (): void {
				++$this->rebuilds;
			}
		);
	}

	private function create_page( string $slug, int $parent_id = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_parent' => $parent_id,
			)
		);
	}

	/** Stored rules that answer pretty /search/<term> addresses with search results. */
	private function search_rules(): array {
		return array_filter(
			get_option( 'rewrite_rules' ),
			static fn ( string $regex ): bool => str_starts_with( $regex, 'search/' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	public function test_plugin_registers_its_hooks(): void {
		// set_up() re-adds the filter, so read the hooks saved before any test ran.
		$this->assertArrayHasKey( '__return_empty_array', self::$hooks_saved['wp_filter']['search_rewrite_rules']->callbacks[10] );
		$this->assertSame( 10, has_action( 'wp_loaded', 'extrachill_docs_maybe_flush_rewrite_rules' ) );
	}

	public function test_the_refresh_removes_search_rules_so_child_pages_resolve(): void {
		$this->assertNotEmpty( $this->search_rules(), 'Core search rules are stored before the refresh.' );
		$this->go_to( home_url( '/search/search-faqs/' ) );
		$this->assertTrue( is_search(), 'The stored search rules hijack the child page.' );

		extrachill_docs_maybe_flush_rewrite_rules();

		$this->assertSame( array(), $this->search_rules() );
		foreach ( $this->pages as $slug => $id ) {
			$this->go_to( home_url( "/search/$slug/" ) );
			$this->assertFalse( is_search(), $slug );
			$this->assertTrue( is_page( $id ), $slug );
		}

		$this->go_to( home_url( '/?s=faqs' ) );
		$this->assertTrue( is_search(), 'Site search still works.' );
	}

	public function test_the_refresh_runs_once_per_rewrite_version(): void {
		extrachill_docs_maybe_flush_rewrite_rules();
		$this->assertSame( 1, $this->rebuilds );
		$this->assertSame( EXTRACHILL_DOCS_REWRITE_VERSION, get_option( EXTRACHILL_DOCS_REWRITE_VERSION_OPTION ) );

		extrachill_docs_maybe_flush_rewrite_rules();
		$this->assertSame( 1, $this->rebuilds, 'Later requests do not rebuild again.' );

		update_option( EXTRACHILL_DOCS_REWRITE_VERSION_OPTION, 'older' );
		extrachill_docs_maybe_flush_rewrite_rules();
		extrachill_docs_maybe_flush_rewrite_rules();
		$this->assertSame( 2, $this->rebuilds, 'A new rewrite version rebuilds once more.' );
	}
}
