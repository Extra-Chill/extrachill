<?php
/**
 * Rollout, server routes, feed projection and tab ability contracts.
 *
 * @package ExtraChillLinkPages
 */

use PHPUnit\Framework\TestCase;

/** Exercise the actual public shell and rollout policy. */
final class TabLayoutTest extends TestCase {
	private $sections;
	private $page_tabs;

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
		$GLOBALS['wp_query']                         = new class() extends stdClass {
			public $posts      = array();
			public $query_vars = array();
			public $is_404     = true;

			public function get_queried_object() {
				return $this->queried_object ?? null;
			}
		};
		$_SERVER['HTTP_HOST']                        = wp_parse_url( ec_link_page_public_base_url(), PHP_URL_HOST );
		$_SERVER['REQUEST_URI']                      = '/band/';
		$this->sections                              = array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Music',
				'links'         => array(
					array(
						'link_text'     => 'Listen',
						'link_url'      => 'https://example.com/listen',
						'featured'      => true,
						'thumbnail_url' => 'https://example.com/cover.jpg',
					),
				),
			),
			array(
				'id'            => '40-section-2',
				'section_title' => 'Tickets',
				'links'         => array(),
			),
			array(
				'id'            => '40-section-3',
				'section_title' => 'Unassigned',
				'links'         => array(),
			),
		);
		$this->page_tabs                             = array(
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
		$GLOBALS['ec_test']['blogs'][4]['posts'][20] = (object) array(
			'ID'          => 20,
			'post_type'   => 'profile',
			'post_status' => 'publish',
		);
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		update_post_meta( 40, '_link_page_links', $this->sections );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'], $GLOBALS['ec_link_page_tab_route'] );
	}

	private function render_page(): string {
		ob_start();
		require dirname( __DIR__ ) . '/templates/single-link-page.php';
		return ob_get_clean();
	}

	public function test_gate_off_html_is_identical_with_saved_tabs_and_feed(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = false;
		ec_resolve_link_page_public_query();
		$before = $this->render_page();
		$this->assertStringContainsString( 'Listen', $before );
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		update_post_meta(
			40,
			'_link_page_links',
			array_merge(
				$this->sections,
				array(
					array(
						'type'          => 'feed',
						'id'            => '40-section-4',
						'section_title' => 'News',
						'links'         => array(),
					),
				)
			)
		);
		$this->assertSame( $before, $this->render_page() );
		$this->assertFalse( ec_link_page_tabs_available() );
		$this->assertArrayNotHasKey( 'pageLayout', ec_link_page_layout_editor_configuration( array() ) );
		$this->assertSame(
			'link_page_tabs_unavailable',
			ec_run_link_page_tab_ability(
				'create-link-page-tab',
				array(
					'link_page_id' => 40,
					'label'        => 'Denied',
				)
			)->get_error_code()
		);
	}

	public function test_routes_and_default_tab_use_viewer_gate(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = false;
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		$_SERVER['REQUEST_URI'] = '/band/shows/';
		ec_resolve_link_page_public_query();
		$this->assertSame( array( ec_link_page_public_base_url(), 301, false ), $GLOBALS['ec_test']['redirect'] );

		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		ec_resolve_link_page_public_query();
		$this->assertSame( 200, $GLOBALS['ec_test']['status'] );
		$this->assertSame( 'shows', ec_link_page_active_route_tab( 40 )['slug'] );
		$html = $this->render_page();
		$this->assertStringContainsString( '<title>Shows | Band</title>', $html );
		$this->assertStringContainsString( 'rel="canonical" href="' . ec_get_link_page_public_url( 40 ) . 'shows/"', $html );
		$this->assertStringContainsString( 'aria-current="page">Shows', $html );
		$this->assertStringContainsString( 'Tickets', $html );
		$this->assertStringNotContainsString( 'Unassigned', $html );
		$this->assertStringNotContainsString( 'Listen', $html );

		$_SERVER['REQUEST_URI'] = '/band/';
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'Unassigned', $html );
		$this->assertStringContainsString( 'Listen', $html );
		$this->assertStringNotContainsString( 'Tickets', $html );

		$_SERVER['REQUEST_URI'] = '/band/missing';
		ec_resolve_link_page_public_query();
		$this->assertSame( array( ec_get_link_page_public_url( 40 ), 302, false ), $GLOBALS['ec_test']['redirect'] );
	}

	public function test_feed_merges_by_date_across_sources_and_caps_items(): void {
		$groups = array(
			array(
				'label' => 'Shows',
				'items' => array(
					array(
						'title' => 'Next show',
						'url'   => 'https://example.com/show',
						'date'  => '2026-06-01T00:00:00Z',
					),
				),
			),
			array(
				'label' => 'Coverage',
				'items' => array(
					array(
						'title' => 'Old story',
						'url'   => 'https://example.com/old',
						'date'  => '2026-01-01T00:00:00Z',
					),
					array(
						'title' => 'New story',
						'url'   => 'https://example.com/new',
						'date'  => '2026-05-01T00:00:00Z',
					),
					array(
						'title' => 'Invalid date',
						'url'   => 'https://example.com/bad',
						'date'  => '',
					),
				),
			),
		);
		$items  = ec_merge_link_page_feed_items( $groups, 2 );
		$this->assertSame( array( 'Next show', 'New story' ), array_column( $items, 'title' ) );
		$this->assertSame( array( 'Shows', 'Coverage' ), array_column( $items, 'source' ) );
	}

	public function test_ability_schemas_include_optional_and_nested_properties(): void {
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		ec_register_link_page_tab_abilities();
		$abilities = $GLOBALS['ec_test']['abilities'];
		$this->assertCount( 9, $abilities );
		foreach ( $abilities as $ability ) {
			$schema = $ability['input_schema'];
			$this->assertContains( 'link_page_id', $schema['required'] );
			foreach ( $schema['properties'] as $field ) {
				$this->assertNotEmpty( $field['type'] );
				$this->assertNotEmpty( $field['description'] );
			}
		}
		$fields = $abilities['extrachill/update-link-page-feed-section']['input_schema']['properties'];
		$this->assertArrayHasKey( 'section_title', $fields );
		$config = $fields['source_config']['properties'];
		$this->assertSame( 10, $config['limit']['default'] );
		$variants = array();
		foreach ( $config['sources']['items']['oneOf'] as $variant ) {
			$variants[ $variant['properties']['type']['enum'][0] ] = $variant;
		}
		$this->assertArrayHasKey( 'author_id', $variants['extra_chill_coverage']['properties'] );
		$this->assertArrayHasKey( 'artist_term_id', $variants['extra_chill_coverage']['properties'] );
		$this->assertContains( 'url', $variants['rss']['required'] );
	}

	public function test_tab_mutations_use_owner_permission_and_preserve_sections(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$input = array(
			'link_page_id' => 40,
			'label'        => 'Shows',
		);
		$this->assertInstanceOf( WP_Error::class, ec_run_link_page_tab_ability( 'create-link-page-tab', $input ) );
		ec_register_link_page_operation_provider(
			'tabs-test',
			static fn() => array(
				'authorize' => '__return_true',
				'read'      => static fn( $target ) => ec_read_link_page_persistence( $target['link_page_id'] ),
				'save'      => static fn( $target, $data ) => ec_save_link_page_persistence( $target['link_page_id'], $data ),
			)
		);
		$first = ec_run_link_page_tab_ability( 'create-link-page-tab', $input + array( 'section_ids' => array( '40-section-1' ) ) );
		$this->assertIsArray( $first );
		$second = ec_run_link_page_tab_ability( 'create-link-page-tab', $input + array( 'section_ids' => array( '40-section-1' ) ) );
		$this->assertSame( array( 'shows', 'shows-2' ), array_column( $second['tabs'], 'slug' ) );
		$this->assertSame( array(), $second['tabs'][0]['section_ids'] );
		$this->assertSame( array( '40-section-1' ), $second['tabs'][1]['section_ids'] );
		$ids       = array_column( $second['tabs'], 'id' );
		$reordered = ec_run_link_page_tab_ability(
			'reorder-link-page-tabs',
			array(
				'link_page_id' => 40,
				'tab_ids'      => array_reverse( $ids ),
			)
		);
		$this->assertSame( array_reverse( $ids ), array_column( $reordered['tabs'], 'id' ) );
		$deleted = ec_run_link_page_tab_ability(
			'delete-link-page-tab',
			array(
				'link_page_id' => 40,
				'tab_id'       => $ids[1],
			)
		);
		$this->assertSame( array( $ids[0] ), array_column( $deleted['tabs'], 'id' ) );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_pending_feed_survives_legacy_save_and_is_hidden_when_gate_is_off(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = false;
		ec_register_link_page_feed_sources();
		$feed = array(
			'id'            => '40-section-4',
			'type'          => 'feed',
			'section_title' => 'News',
			'source_config' => array(
				'sources' => array(
					array(
						'type' => 'rss',
						'url'  => 'https://example.org/feed.xml',
					),
				),
			),
			'links'         => array(),
		);
		update_post_meta( 40, '_link_page_links', array_merge( $this->sections, array( $feed ) ) );
		$this->assertSame( '', ec_render_link_page_feed( $feed, 40 ) );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $this->sections ) ) );
		$sections = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( $feed['source_config'], end( $sections )['source_config'] );
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$this->assertStringContainsString( 'External feeds are pending ingestion.', ec_render_link_page_feed( end( $sections ), 40 ) );
	}

	public function test_featured_thumbnail_modifier_requires_a_thumbnail(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$section = $this->sections[0];
		$this->assertStringContainsString( 'is-featured has-thumbnail', ec_render_link_page_section( $section, 40, false ) );
		unset( $section['links'][0]['thumbnail_url'] );
		$html = ec_render_link_page_section( $section, 40, false );
		$this->assertStringContainsString( 'is-featured', $html );
		$this->assertStringNotContainsString( 'has-thumbnail', $html );
	}
}
