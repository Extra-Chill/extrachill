<?php
/**
 * Canonical layout builder ("Set up my page") and empty-tab hiding.
 *
 * @package ExtraChillLinkPages
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
	function ec_cross_site_rest_request( $site_key, $method, $path, $args = array() ) {
		$GLOBALS['ec_test']['cross_site_requests'][] = array( $site_key, $method, $path, $args );
		return $GLOBALS['ec_test']['cross_site_response'] ?? array();
	}
}

if ( ! function_exists( 'ec_get_shop_manager_url' ) ) {
	function ec_get_shop_manager_url( $seller = null ) {
		return 'https://shop.example.test/manage/?seller=' . $seller['type'] . ':' . $seller['id'];
	}
}

final class LayoutSetupTest extends TestCase {
	private const SHOW = array(
		'title'     => 'Next show',
		'permalink' => 'https://events.example.test/next-show',
		'date_iso'  => '2099-06-01T20:00:00Z',
	);

	protected function setUp(): void {
		ec_test_reset();
		unset( $GLOBALS['ec_link_page_tab_route'] );
		$GLOBALS['ec_test']['blogs'][4]['posts'][40] = (object) array(
			'ID'          => 40,
			'post_type'   => 'ec_link_page',
			'post_status' => 'publish',
			'post_title'  => 'Band',
			'post_name'   => 'band',
		);
		$GLOBALS['ec_test']['blogs'][4]['posts'][20] = (object) array(
			'ID'          => 20,
			'post_type'   => 'profile',
			'post_status' => 'publish',
		);
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		update_post_meta(
			40,
			'_link_page_links',
			array(
				array(
					'id'            => '40-section-1',
					'section_title' => 'Music',
					'links'         => array(
						array(
							'id'        => '40-link-1',
							'link_text' => 'Listen',
							'link_url'  => 'https://example.com/listen',
						),
					),
				),
			)
		);
		update_post_meta( 40, '_ec_link_page_next_section_id', 1 );
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		// Duplicate registrations from other suites are refused; the first stays.
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		ec_register_link_page_operation_provider(
			'tabs-test',
			static fn() => array(
				'authorize' => '__return_true',
				'read'      => static fn( $target ) => ec_read_link_page_persistence( $target['link_page_id'] ),
				'save'      => static fn( $target, $data ) => ec_save_link_page_persistence( $target['link_page_id'], $data ),
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'], $GLOBALS['ec_link_page_tab_route'] );
	}

	/** Shows read `upcoming`, products read `items` from the same cross-site stub. */
	private function platform_has( array $response ): void {
		$GLOBALS['ec_test']['cross_site_response'] = $response;
		unset( $GLOBALS['ec_link_page_feed_item_counts'] );
	}

	private function tab_labels(): array {
		return array_column( ec_read_link_page_tabs( 40 ), 'label' );
	}

	private function feed_types(): array {
		return ec_link_page_covered_source_types( get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_empty_sources_produce_only_links(): void {
		$this->platform_has( array() );
		$this->assertNotInstanceOf( WP_Error::class, ec_seed_link_page_layout( 40, 'post:4:profile:20' ) );
		$this->assertSame( array( 'Links' ), $this->tab_labels() );
		$this->assertSame( array(), $this->feed_types() );
		$this->assertSame( array( '40-section-1' ), array_column( get_post_meta( 40, '_link_page_links', true ), 'id' ) );
	}

	public function test_initial_preset_filter_no_longer_seeds_an_empty_news_tab(): void {
		$this->platform_has( array() );
		add_filter( 'ec_link_page_initial_feed_preset', static fn() => 'news' );
		ec_seed_link_page_layout( 40, 'post:4:profile:20' );
		$this->assertSame( array( 'Links' ), $this->tab_labels() );
	}

	public function test_non_empty_source_produces_its_preset_tab(): void {
		$this->platform_has( array( 'upcoming' => array( self::SHOW ) ) );
		ec_build_link_page_layout( 40 );
		$this->assertSame( array( 'Links', 'Shows' ), $this->tab_labels() );
		$tabs     = ec_read_link_page_tabs( 40 );
		$sections = array_column( get_post_meta( 40, '_link_page_links', true ), null, 'id' );
		$this->assertCount( 1, $tabs[1]['section_ids'] );
		$feed = $sections[ $tabs[1]['section_ids'][0] ];
		$this->assertSame( 'feed', $feed['type'] );
		$this->assertSame( array( array( 'type' => 'shows' ) ), $feed['source_config']['sources'] );
		$this->assertSame( 'Music', $sections['40-section-1']['section_title'], 'Manual sections are kept.' );

		// Shop too, without a composite Feed tab duplicating Shows.
		ec_save_link_page_persistence( 40, array( 'tabs' => array() ) );
		update_post_meta( 40, '_link_page_links', array( reset( $sections ) ) );
		$this->platform_has(
			array(
				'upcoming' => array( self::SHOW ),
				'items'    => array( array( 'title' => 'Shirt' ) ),
			)
		);
		ec_build_link_page_layout( 40 );
		$this->assertSame( array( 'Links', 'Shows', 'Shop' ), $this->tab_labels() );
		$this->assertSame( array( 'shows', 'products' ), $this->feed_types() );
	}

	public function test_composite_preset_is_not_added_with_an_empty_half(): void {
		// Only coverage has items: News is added, not the Shows + News Feed tab.
		$this->platform_has( array( 'items' => array( array( 'title' => 'Shirt' ) ) ) );
		$candidates = ec_link_page_preset_candidates( 40 );
		$candidates['news']['count']    = 2;
		$candidates['news']['complete'] = true;
		$candidates['feed']['count']    = 2;
		$candidates['feed']['complete'] = false;
		$save = ec_link_page_layout_plan( 40, $candidates );
		$this->assertSame( array( 'Links', 'News', 'Shop' ), array_column( $save['tabs'], 'label' ) );
	}

	public function test_rerun_is_idempotent_and_keeps_owner_tabs(): void {
		$this->platform_has( array( 'upcoming' => array( self::SHOW ) ) );
		ec_build_link_page_layout( 40 );
		$tabs   = ec_read_link_page_tabs( 40 );
		$tabs[] = array(
			'id'          => 'owner-tab',
			'label'       => 'Press',
			'slug'        => 'press',
			'section_ids' => array(),
		);
		// The owner renames the generated tab; matching is by source, not label.
		$tabs[1]['label'] = 'Live';
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'tabs' => $tabs ) ) );
		$before = get_post_meta( 40, '_link_page_links', true );

		$this->assertTrue( ec_build_link_page_layout( 40 ) );
		$this->assertSame( array( 'Links', 'Live', 'Press' ), $this->tab_labels() );
		$this->assertSame( $before, get_post_meta( 40, '_link_page_links', true ) );

		// A source that becomes non-empty is added once.
		$this->platform_has(
			array(
				'upcoming' => array( self::SHOW ),
				'items'    => array( array( 'title' => 'Shirt' ) ),
			)
		);
		ec_build_link_page_layout( 40 );
		ec_build_link_page_layout( 40 );
		$this->assertSame( array( 'Links', 'Live', 'Press', 'Shop' ), $this->tab_labels() );
		$this->assertSame( array( 'owner-tab' ), array_values( array_intersect( array_column( ec_read_link_page_tabs( 40 ), 'id' ), array( 'owner-tab' ) ) ) );
	}

	public function test_setup_ability_runs_the_builder_with_owner_permission(): void {
		ec_register_link_page_tab_abilities();
		$ability = $GLOBALS['ec_test']['abilities']['extrachill/setup-link-page-layout'];
		$this->assertSame( 'site', $ability['category'] );
		$this->assertSame( array( 'link_page_id' ), $ability['input_schema']['required'] );
		$this->assertFalse( $ability['input_schema']['additionalProperties'] );

		$this->platform_has( array( 'upcoming' => array( self::SHOW, self::SHOW, self::SHOW ) ) );
		$layout = ec_run_link_page_tab_ability( 'setup-link-page-layout', array( 'link_page_id' => 40 ) );
		$this->assertSame( array( 'Links', 'Shows' ), array_column( $layout['tabs'], 'label' ) );
		$this->assertSame( array(), $layout['hidden_tab_ids'] );
		$this->assertSame( '3 upcoming', $layout['presets']['shows']['summary'] );
		$this->assertFalse( $layout['presets']['shows']['addable'], 'Shows is already on the page.' );
		$this->assertSame( 'no products yet', $layout['presets']['shop']['summary'] );
		$this->assertSame( 0, $layout['presets']['shop']['count'] );
		$this->assertArrayNotHasKey( 'action', $layout['presets']['shop'], 'Only artist pages sell.' );

		$again = ec_run_link_page_tab_ability( 'setup-link-page-layout', array( 'link_page_id' => 40 ) );
		$this->assertSame( $layout['tabs'], $again['tabs'] );

		$GLOBALS['ec_test']['features']['link_page_tabs'] = false;
		$this->assertSame( 'link_page_tabs_unavailable', ec_run_link_page_tab_ability( 'setup-link-page-layout', array( 'link_page_id' => 40 ) )->get_error_code() );
	}

	public function test_empty_shop_suggestion_links_artists_to_the_shop_manager(): void {
		$this->assertSame(
			array(
				'url'   => 'https://shop.example.test/manage/?seller=artist:20',
				'label' => 'List your first item',
			),
			ec_link_page_platform_preset_action( null, 'shop', 'post:2:artist_profile:20' )
		);
		$this->assertNull( ec_link_page_platform_preset_action( null, 'shop', 'post:4:profile:20' ) );
		$this->assertNull( ec_link_page_platform_preset_action( null, 'news', 'post:2:artist_profile:20' ) );
	}

	public function test_public_render_hides_all_empty_managed_tabs_and_their_urls_fall_back(): void {
		$this->platform_has( array() );
		$sections   = get_post_meta( 40, '_link_page_links', true );
		$sections[] = array(
			'id'            => '40-section-2',
			'type'          => 'feed',
			'section_title' => '',
			'source_config' => array( 'sources' => array( array( 'type' => 'shows' ) ) ),
			'links'         => array(),
		);
		update_post_meta( 40, '_link_page_links', $sections );
		$tabs = array(
			array(
				'id'          => 'a',
				'label'       => 'Links',
				'slug'        => 'links',
				'section_ids' => array( '40-section-1' ),
			),
			array(
				'id'          => 'b',
				'label'       => 'Shows',
				'slug'        => 'shows',
				'section_ids' => array( '40-section-2' ),
			),
		);
		update_post_meta( 40, '_link_page_tabs', $tabs );
		// Even as the stored default, an empty tab gives way to the first non-empty one.
		update_post_meta( 40, '_link_page_default_tab_id', 'b' );
		$this->assertSame( array( 'b' ), ec_link_page_hidden_tab_ids( 40, $tabs, $sections ) );
		$this->assertSame( array( 'b' ), ec_link_page_layout_document( 40 ) ? ec_link_page_editor_layout_document( 40, ec_link_page_layout_document( 40 ) )['hidden_tab_ids'] : null );

		$base                   = ec_get_link_page_public_url( 40 );
		$_SERVER['HTTP_HOST']   = wp_parse_url( ec_link_page_public_base_url(), PHP_URL_HOST );
		$_SERVER['REQUEST_URI'] = '/band/shows/';
		$GLOBALS['wp_query']    = $this->query();
		ec_resolve_link_page_public_query();
		$this->assertSame( array( $base, 302, false ), $GLOBALS['ec_test']['redirect'] );

		unset( $GLOBALS['ec_test']['redirect'] );
		$_SERVER['REQUEST_URI'] = '/band/';
		$GLOBALS['wp_query']    = $this->query();
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'class="extrch-link-page-tabs"', $html );
		$this->assertStringContainsString( 'href="' . $base . '" data-wp-on--click="actions.navigateTab" aria-current="page">Links</a>', $html );
		$this->assertStringNotContainsString( '>Shows</a>', $html );
		$this->assertStringContainsString( 'Listen', $html );
		$this->assertStringContainsString( 'rel="canonical" href="' . $base . '"', $html );

		// Once the source has items the tab shows again, from stored layout alone.
		$this->platform_has( array( 'upcoming' => array( self::SHOW ) ) );
		$this->assertSame( array(), ec_link_page_hidden_tab_ids( 40, $tabs, $sections ) );
		$GLOBALS['wp_query'] = $this->query();
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'aria-current="page">Shows</a>', $html );
		$this->assertStringContainsString( 'Next show', $html );
	}

	public function test_tabs_with_manual_or_no_sections_stay_visible(): void {
		$this->platform_has( array() );
		$sections = array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Empty manual',
				'links'         => array(),
			),
			array(
				'id'            => '40-section-2',
				'type'          => 'feed',
				'source_config' => array( 'sources' => array( array( 'type' => 'shows' ) ) ),
				'links'         => array(),
			),
			array(
				'id'    => '40-section-3',
				'type'  => 'stored_source',
				'links' => array( array( 'link_text' => 'Stored' ) ),
			),
		);
		$tabs     = array(
			array(
				'id'          => 'a',
				'label'       => 'Mixed',
				'slug'        => 'mixed',
				'section_ids' => array( '40-section-1', '40-section-2' ),
			),
			array(
				'id'          => 'b',
				'label'       => 'Blank',
				'slug'        => 'blank',
				'section_ids' => array(),
			),
			array(
				'id'          => 'c',
				'label'       => 'Stored',
				'slug'        => 'stored',
				'section_ids' => array( '40-section-3' ),
			),
		);
		$this->assertSame( array(), ec_link_page_hidden_tab_ids( 40, $tabs, $sections ) );
		$sections[2]['links'] = array();
		$this->assertSame( array( 'c' ), ec_link_page_hidden_tab_ids( 40, $tabs, $sections ) );
	}

	private function query() {
		return new class() extends stdClass {
			public $posts      = array();
			public $query_vars = array();
			public $is_404     = true;

			public function get_queried_object() {
				return $this->queried_object ?? null;
			}
		};
	}

	private function render_page(): string {
		ob_start();
		require dirname( __DIR__ ) . '/templates/single-link-page.php';
		return ob_get_clean();
	}
}
