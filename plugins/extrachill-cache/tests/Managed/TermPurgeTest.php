<?php
/**
 * Which cached pages a term change removes: exact URLs, never the whole site.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

final class TermPurgeTest extends CacheTestCase {

	/** Arguments of each extrachill_cache_term_change_urls call. */
	private ArrayObject $url_filter_calls;

	/** Terms whose archive link was resolved. */
	private ArrayObject $resolved_links;

	public function set_up() {
		parent::set_up();
		switch_to_blog( self::$second_site );
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		register_taxonomy( 'private_taxonomy', 'post', array( 'publicly_queryable' => false ) );
		foreach ( array( '/', '/about/', '/extra/', '/menu/' ) as $path ) {
			$this->cache_page( home_url( $path ) );
			$this->cache_page( home_url( $path ), 1 );
		}
	}

	public function test_creating_a_term_removes_only_its_archive(): void {
		$archive = home_url( '/category/jazz/' );
		$this->cache_archive( $archive );
		$this->record_calls();

		$term_id = $this->insert_term( 'Jazz', 'category' );

		$this->assert_filter_call( array( $archive ), $term_id, 'created' );
		$this->assert_link_resolved_for( $term_id, 'jazz' );
		$this->assert_not_cached( $archive );
		$this->assert_cached( home_url( '/' ) );
		$this->assert_nothing_else_removed( $archive );
	}

	public function test_editing_a_term_removes_its_archive_and_the_home_page(): void {
		$term_id = $this->insert_term( 'Jazz', 'category' );
		$archive = get_term_link( $term_id, 'category' );
		$this->cache_archive( $archive );
		$this->record_calls();

		$this->edit_term( $term_id, 'category' );

		$this->assert_filter_call( array( $archive, home_url( '/' ) ), $term_id, 'edited' );
		$this->assert_link_resolved_for( $term_id, 'jazz' );
		$this->assert_not_cached( $archive );
		$this->assert_not_cached( home_url( '/' ) );
		$this->assert_nothing_else_removed( $archive );
	}

	public function test_deleting_a_term_removes_its_archive_and_the_home_page(): void {
		$term_id = $this->insert_term( 'Jazz', 'category' );
		$archive = get_term_link( $term_id, 'category' );
		self::factory()->post->create( array( 'post_category' => array( $term_id ), 'post_status' => 'draft' ) );
		$this->cache_archive( $archive );
		$this->record_calls();

		$this->assertTrue( wp_delete_term( $term_id, 'category' ) );

		$this->assertNull( get_term( $term_id, 'category' ), 'The archive can only come from the deleted object.' );
		$this->assert_filter_call( array( $archive, home_url( '/' ) ), $term_id, 'deleted' );
		$this->assert_link_resolved_for( $term_id, 'jazz' );
		$this->assert_not_cached( $archive );
		$this->assert_not_cached( home_url( '/' ) );
		$this->assert_nothing_else_removed( $archive );
	}

	public static function url_filters(): array {
		return array(
			'added URLs'                          => array( 'add', true, true ),
			'replaced URLs'                       => array( 'replace', false, true ),
			'an empty list deletes nothing'       => array( 'empty', false, false ),
			'an invalid result keeps the default' => array( 'invalid', true, false ),
		);
	}

	/**
	 * @dataProvider url_filters
	 */
	public function test_the_filter_changes_which_urls_are_removed( string $mode, bool $removes_defaults, bool $removes_extra ): void {
		$term_id = $this->insert_term( 'Jazz', 'category' );
		$archive = get_term_link( $term_id, 'category' );
		$extra   = home_url( '/extra/' );
		$this->cache_page( $archive );
		add_filter(
			'extrachill_cache_term_change_urls',
			static function ( $urls ) use ( $mode, $extra ) {
				$list = array( $extra, $extra, false );
				return match ( $mode ) {
					'add'     => array_merge( $urls, $list ),
					'replace' => $list,
					'empty'   => array(),
					'invalid' => false,
				};
			}
		);

		$this->edit_term( $term_id, 'category' );

		foreach ( array( $archive, home_url( '/' ) ) as $url ) {
			$removes_defaults ? $this->assert_not_cached( $url ) : $this->assert_cached( $url );
		}
		$removes_extra ? $this->assert_not_cached( $extra ) : $this->assert_cached( $extra );
		$this->assert_cached( home_url( '/about/' ) );
	}

	public static function taxonomies_without_public_archives(): array {
		return array(
			'not publicly queryable' => array( 'private_taxonomy' ),
			'menus'                  => array( 'nav_menu' ),
			'post formats'           => array( 'post_format' ),
			'block themes'           => array( 'wp_theme' ),
			'template part areas'    => array( 'wp_template_part_area' ),
			'pattern categories'     => array( 'wp_pattern_category' ),
			'link categories'        => array( 'link_category' ),
		);
	}

	/**
	 * @dataProvider taxonomies_without_public_archives
	 */
	public function test_a_taxonomy_without_public_archives_removes_nothing( string $taxonomy ): void {
		$this->assertTrue( taxonomy_exists( $taxonomy ) );
		// Core only accepts its own post format names.
		$term_id = $this->insert_term( 'post_format' === $taxonomy ? 'post-format-aside' : 'Jazz', $taxonomy );
		$archive = get_term_link( $term_id, $taxonomy );
		$this->assertIsString( $archive );
		$this->cache_page( $archive );
		$this->record_calls();

		$this->edit_term( $term_id, $taxonomy );

		$this->assertSame( array( array( array(), $term_id, $taxonomy, 'edited' ) ), $this->url_filter_calls->getArrayCopy() );
		$this->assertCount( 0, $this->resolved_links );
		$this->assert_cached( $archive );
		$this->assert_cached( home_url( '/' ) );
	}

	public function test_a_taxonomy_that_is_no_longer_registered_removes_nothing(): void {
		register_taxonomy( 'unknown', 'post' );
		$term_id = $this->insert_term( 'Jazz', 'unknown' );
		$archive = get_term_link( $term_id, 'unknown' );
		$this->cache_page( $archive );
		unregister_taxonomy( 'unknown' );
		$this->record_calls();

		do_action( 'edited_term', $term_id, $term_id, 'unknown', array() );

		$this->assertSame( array( array( array(), $term_id, 'unknown', 'edited' ) ), $this->url_filter_calls->getArrayCopy() );
		$this->assertCount( 0, $this->resolved_links );
		$this->assert_cached( $archive );
		$this->assert_cached( home_url( '/' ) );
	}

	public function test_an_integration_can_give_an_internal_taxonomy_exact_urls(): void {
		$term_id = $this->insert_term( 'Main menu', 'nav_menu' );
		add_filter( 'extrachill_cache_term_change_urls', static fn() => array( home_url( '/menu/' ) ) );

		$this->edit_term( $term_id, 'nav_menu' );

		$this->assert_not_cached( home_url( '/menu/' ) );
		$this->assert_cached( home_url( '/' ) );
	}

	public static function events_for_a_missing_term(): array {
		return array(
			'created removes nothing'        => array( 'created_term', false ),
			'edited still removes home page' => array( 'edited_term', true ),
		);
	}

	/**
	 * @dataProvider events_for_a_missing_term
	 */
	public function test_a_term_link_error_is_skipped( string $hook, bool $removes_home ): void {
		$this->assertWPError( get_term_link( 999999, 'category' ) );

		do_action( $hook, 999999, 999999, 'category', array() );

		$removes_home ? $this->assert_not_cached( home_url( '/' ) ) : $this->assert_cached( home_url( '/' ) );
		$this->assert_cached( home_url( '/about/' ) );
	}

	private function insert_term( string $name, string $taxonomy ): int {
		$term = wp_insert_term( $name, $taxonomy );
		$this->assertIsArray( $term );
		return (int) $term['term_id'];
	}

	private function edit_term( int $term_id, string $taxonomy ): void {
		$this->assertIsArray( wp_update_term( $term_id, $taxonomy, array( 'description' => 'Changed' ) ) );
	}

	/** Cache a term archive on the current site, and the same URL in the main site's directory. */
	private function cache_archive( string $url ): void {
		$this->cache_page( $url );
		$this->cache_page( $url, 1 );
	}

	private function record_calls(): void {
		$this->url_filter_calls = $this->record_hook( 'extrachill_cache_term_change_urls' );
		$this->resolved_links   = $this->record_hook( 'pre_term_link' );
	}

	private function assert_filter_call( array $urls, int $term_id, string $action ): void {
		$this->assertSame( array( array( $urls, $term_id, 'category', $action ) ), $this->url_filter_calls->getArrayCopy() );
	}

	private function assert_link_resolved_for( int $term_id, string $slug ): void {
		$this->assertCount( 1, $this->resolved_links );
		$this->assertSame( array( $term_id, $slug ), array( $this->resolved_links[0][1]->term_id, $this->resolved_links[0][1]->slug ) );
	}

	/** The current site keeps its other pages, and the main site keeps every page. */
	private function assert_nothing_else_removed( string $archive ): void {
		$this->assert_cached( home_url( '/about/' ) );
		foreach ( array( $archive, home_url( '/' ), home_url( '/about/' ) ) as $url ) {
			$this->assert_cached( $url, 1 );
		}
	}
}
