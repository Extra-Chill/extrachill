<?php
/**
 * Rollout, server routes, feed projection and tab ability contracts.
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

	public function test_page_without_tabs_renders_all_manual_sections_without_tab_navigation(): void {
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringNotContainsString( 'class="extrch-link-page-tabs"', $html );
		$this->assertStringNotContainsString( 'class="extrch-link-page-tab-content"', $html );
		$this->assertStringNotContainsString( 'data-wp-router-region', $html );
		ec_enqueue_link_page_minimal_assets( 40 );
		$this->assertNotContains( 'extrch-link-page-tabs', $GLOBALS['ec_test']['enqueued_scripts'] );
		$this->assertStringContainsString( 'Listen', $html );
		$this->assertStringContainsString( 'Tickets', $html );
		$this->assertStringContainsString( 'Unassigned', $html );
	}

	public function test_non_flagged_user_cannot_author_tabs_or_feeds(): void {
		$this->assertArrayNotHasKey( 'pageLayout', ec_link_page_layout_editor_configuration( array() ) );
		$this->assertSame( 'link_page_tabs_unavailable', ec_save_link_page_persistence( 40, array( 'tabs' => $this->page_tabs ) )->get_error_code() );
		$this->assertSame(
			'link_page_tabs_unavailable',
			ec_save_link_page_persistence(
				40,
				array(
					'links'      => array_merge( $this->sections, array( $this->rss_feed() ) ),
					'edit_feeds' => true,
				)
			)->get_error_code()
		);
		foreach ( array( 'list-link-page-tabs', 'create-link-page-tab', 'add-link-page-feed-section' ) as $name ) {
			$this->assertSame( 'link_page_tabs_unavailable', ec_run_link_page_tab_ability( $name, array( 'link_page_id' => 40 ) )->get_error_code() );
		}
		$this->assertSame( array(), ec_read_link_page_tabs( 40 ) );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_logged_out_visitor_can_view_tab_routes_and_feeds(): void {
		$this->assertFalse( ec_link_page_tabs_available() );
		ec_register_link_page_section_source(
			'test_shows',
			array(
				'label'      => 'Shows',
				'feed_items' => static fn() => array(
					array(
						'title' => 'Next show',
						'url'   => 'https://example.com/next-show',
						'date'  => '2026-06-01T00:00:00Z',
						'image' => 'https://example.com/show.jpg',
					),
				),
			)
		);
		$feed                                = array(
			'id'            => '40-section-4',
			'type'          => 'feed',
			'section_title' => 'SHOWS',
			'source_config' => array( 'sources' => array( array( 'type' => 'test_shows' ) ) ),
			'links'         => array(),
		);
		$this->page_tabs[1]['section_ids'][] = $feed['id'];
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		update_post_meta( 40, '_link_page_links', array_merge( $this->sections, array( $feed ) ) );
		$_SERVER['REQUEST_URI'] = '/band/shows/';
		ec_resolve_link_page_public_query();
		$this->assertArrayNotHasKey( 'redirect', $GLOBALS['ec_test'] );
		$this->assertSame( 200, $GLOBALS['ec_test']['status'] );
		$this->assertSame( 'shows', ec_link_page_active_route_tab( 40 )['slug'] );
		$html = $this->render_page();
		$this->assertStringContainsString( '<title>Shows | Band</title>', $html );
		$this->assertStringContainsString( 'rel="canonical" href="' . ec_get_link_page_public_url( 40 ) . 'shows/"', $html );
		$this->assertStringContainsString( 'class="extrch-link-page-tabs"', $html );
		$this->assertStringContainsString( 'aria-current="page">Shows', $html );
		$this->assertStringContainsString( 'Tickets', $html );
		$this->assertStringContainsString( 'class="extrch-link-page-tab-content" data-wp-key="tab-b" data-wp-bind--aria-busy="state.tabBusy"', $html );
		// Tabs navigate through the Interactivity router (the store module),
		// not a classic script that swaps unhydrated markup.
		ec_enqueue_link_page_minimal_assets( 40 );
		$this->assertNotContains( 'extrch-link-page-tabs', $GLOBALS['ec_test']['enqueued_scripts'] );
		$this->assertContains( 'extrachill-link-pages/store', $GLOBALS['ec_test']['enqueued_script_modules'] );
		$this->assertStringContainsString( '<div class="extrch-link-page-tabs-region" data-wp-interactive="extrachill-link-pages" data-wp-router-region="extrch-link-page-tabs"><nav class="extrch-link-page-tabs"', $html );
		$this->assertStringContainsString( 'data-wp-watch="callbacks.syncTabPage" data-wp-on-window--popstate="actions.rememberTabFocus">', $html );
		$this->assertStringContainsString( 'href="' . ec_get_link_page_public_url( 40 ) . 'shows/" data-wp-on--click="actions.navigateTab" aria-current="page">Shows', $html );
		// Per-document state the store copies in after each swap.
		$state = $GLOBALS['ec_test']['interactivity_state']['extrachill-link-pages'];
		$this->assertSame( ec_get_link_page_public_url( 40 ) . 'shows/', $state['canonicalUrl'] );
		$this->assertSame( untrailingslashit( ec_get_link_page_public_url( 40 ) . 'shows/' ), $state['pageShareUrl'] );
		// A tab URL names its tab, so the store records one tab view for it.
		$this->assertSame( array( 'id' => 'b', 'slug' => 'shows' ), $state['tabView'] );
		$this->assertStringContainsString( 'class="extrch-link-page-feed"', $html );
		$this->assertStringContainsString( 'Next show', $html );
		$this->assertStringContainsString( '<time datetime="2026-06-01T00:00:00+00:00">Jun 1, 2026</time>', $html );
		$this->assertStringContainsString( '<h2 class="extrch-link-page-section-title">SHOWS</h2>', $html );
		$this->assertStringNotContainsString( 'extrch-link-page-feed-source', $html );
		$this->assertStringNotContainsString( 'Unassigned', $html );
		$this->assertStringNotContainsString( 'Listen', $html );

		$this->page_tabs[1]['section_ids'] = array( $feed['id'] );
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'Next show', $html );
		$this->assertStringNotContainsString( '<h2 class="extrch-link-page-section-title">', $html );

		$this->page_tabs[1]['section_ids'] = array( '40-section-2', $feed['id'] );
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		$_SERVER['REQUEST_URI'] = '/band/';
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'aria-current="page">Links', $html );
		// Share triggers of the active tab's links sit inside the router
		// region, so the router hydrates them after a swap.
		$region = substr( $html, strpos( $html, 'data-wp-router-region' ), strpos( $html, '</div></div>', strpos( $html, 'data-wp-router-region' ) ) - strpos( $html, 'data-wp-router-region' ) );
		$this->assertStringContainsString( 'data-wp-key="tab-a"', $region );
		$this->assertStringContainsString( 'extrch-share-item-trigger', $region );
		$this->assertSame( untrailingslashit( ec_get_link_page_public_url( 40 ) ), $GLOBALS['ec_test']['interactivity_state']['extrachill-link-pages']['pageShareUrl'] );
		$this->assertNull( $GLOBALS['ec_test']['interactivity_state']['extrachill-link-pages']['tabView'], 'The page URL is not a tab route.' );
		$this->assertStringContainsString( 'Unassigned', $html );
		$this->assertStringContainsString( 'Listen', $html );
		$this->assertStringNotContainsString( 'Tickets', $html );
		$this->assertStringNotContainsString( 'Next show', $html );

		$_SERVER['REQUEST_URI'] = '/band/missing';
		ec_resolve_link_page_public_query();
		$this->assertSame( array( ec_get_link_page_public_url( 40 ), 302, false ), $GLOBALS['ec_test']['redirect'] );
	}

	public function test_default_tab_uses_bare_url_while_first_tab_keeps_unassigned_sections(): void {
		update_post_meta( 40, '_link_page_tabs', $this->page_tabs );
		update_post_meta( 40, '_link_page_default_tab_id', 'b' );
		$base = ec_get_link_page_public_url( 40 );
		$this->assertSame( array( $base, $base . 'links/', $base . 'shows/' ), ec_link_page_public_urls( 40 ) );
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'href="' . $base . 'links/" data-wp-on--click="actions.navigateTab">Links</a><a href="' . $base . '" data-wp-on--click="actions.navigateTab" aria-current="page">Shows', $html );
		$this->assertStringContainsString( 'rel="canonical" href="' . $base . '"', $html );
		$this->assertStringContainsString( 'Tickets', $html );
		$this->assertStringNotContainsString( 'Unassigned', $html );
		$state = $GLOBALS['ec_test']['interactivity_state']['extrachill-link-pages'];
		$this->assertSame( $base, $state['canonicalUrl'] );
		$this->assertSame( untrailingslashit( $base ), $state['pageShareUrl'] );

		$_SERVER['REQUEST_URI'] = '/band/links/';
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringContainsString( 'aria-current="page">Links', $html );
		$this->assertStringContainsString( 'rel="canonical" href="' . $base . 'links/"', $html );
		$this->assertStringContainsString( 'Unassigned', $html );
		$this->assertStringNotContainsString( 'Tickets', $html );

		$_SERVER['REQUEST_URI'] = '/band/shows/';
		ec_resolve_link_page_public_query();
		$this->assertSame( array( $base, 301, false ), $GLOBALS['ec_test']['redirect'] );
	}

	public function test_default_tab_storage_validates_against_the_layout_and_falls_back_on_stale_meta(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$this->assertNull( ec_link_page_default_tab( 40, array() ) );
		$saved = ec_save_link_page_persistence(
			40,
			array(
				'tabs'           => $this->page_tabs,
				'default_tab_id' => 'b',
			)
		);
		$this->assertSame( 'b', $saved['default_tab_id'] );
		$this->assertSame( 'b', get_post_meta( 40, '_link_page_default_tab_id', true ) );
		$invalid = ec_save_link_page_persistence( 40, array( 'default_tab_id' => 'unknown' ) );
		$this->assertSame( 'invalid_link_page_default_tab', $invalid->get_error_code() );
		$this->assertSame( 'b', ec_link_page_layout_document( 40 )['default_tab_id'] );

		$failed = ec_save_link_page_persistence_composed(
			40,
			array( 'default_tab_id' => 'a' ),
			static fn() => new WP_Error( 'test_finalizer_failed', 'Test finalizer failed.' )
		);
		$this->assertSame( 'test_finalizer_failed', $failed->get_error_code() );
		$this->assertSame( 'b', get_post_meta( 40, '_link_page_default_tab_id', true ) );

		update_post_meta( 40, '_link_page_default_tab_id', 'stale' );
		$this->assertSame( 'a', ec_link_page_layout_document( 40 )['default_tab_id'] );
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

	public function test_upcoming_source_order_follows_registration_and_hides_past_shows(): void {
		$this->assertSame(
			'invalid_link_page_section_source',
			ec_register_link_page_section_source(
				'bad_order',
				array(
					'label'      => 'Bad',
					'feed_items' => '__return_empty_array',
					'order'      => 'oldest',
				)
			)->get_error_code()
		);
		ec_register_link_page_section_source(
			'tour_probe',
			array(
				'label'      => 'Tour',
				'order'      => 'upcoming',
				'feed_items' => static fn() => array(
					array(
						'title'   => 'Far show',
						'url'     => 'https://events.test/far',
						'date'    => '2026-09-01T20:00:00',
						'excerpt' => 'Far Venue',
					),
					array(
						'title'   => 'Past show',
						'url'     => 'https://events.test/past',
						'date'    => '2026-05-30T20:00:00',
						'excerpt' => 'Old Venue',
					),
					array(
						'title'      => 'Tonight',
						'url'        => 'https://events.test/tonight',
						'date'       => '2026-06-01T21:00:00',
						'excerpt'    => 'The Royal American',
						'ticket_url' => 'https://tickets.test/tonight',
					),
					array(
						'title'   => 'Next week',
						'url'     => 'https://events.test/next',
						'date'    => '2026-06-08T20:00:00',
						'excerpt' => 'Pour House',
					),
				),
			)
		);
		$this->assertSame( 'upcoming', ec_link_page_feed_source_order( 'tour_probe' ) );
		$this->assertSame( 'newest', ec_link_page_feed_source_order( 'rss' ), 'Sources default to newest first.' );

		$GLOBALS['ec_test']['now'] = strtotime( '2026-06-01T23:00:00Z' );
		$feed                      = $this->rss_feed();
		$feed['source_config']     = array( 'sources' => array( array( 'type' => 'tour_probe' ) ) );
		$html                      = ec_render_link_page_feed( $feed, 40 );
		$positions                 = array_map( static fn( $title ) => strpos( $html, '>' . $title . '<' ), array( 'Tonight', 'Next week', 'Far show' ) );
		$this->assertNotContains( false, $positions );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions, 'The next show is first.' );
		$this->assertStringNotContainsString( 'Past show', $html, 'Shows that have passed drop off at render.' );
		$this->assertStringContainsString( '<time datetime="2026-06-01">Mon, Jun 1, 2026</time>', $html );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-excerpt">The Royal American</span>', $html );
		$this->assertStringContainsString( 'href="https://events.test/tonight"', $html );
		$this->assertStringNotContainsString( 'https://tickets.test/tonight', $html, 'Ticket links live on the event page, not the card.' );
		$this->assertStringNotContainsString( 'feed-tickets', $html );
		$this->assertStringNotContainsString( 'has-tickets', $html );
		$this->assertSame( substr_count( $html, '<li>' ), substr_count( $html, '<a ' ), 'Each show is one tap target.' );

		// Once every show has passed, the section renders no list at all.
		$GLOBALS['ec_test']['now'] = strtotime( '2026-10-01T00:00:00Z' );
		$this->assertSame( '', ec_render_link_page_feed( $feed, 40 ) );
	}

	public function test_feed_section_cannot_mix_upcoming_and_newest_sources(): void {
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		$this->assertSame( 'upcoming', ec_link_page_section_source_registry()->get( 'shows' )['order'] );
		$this->assertSame( 'newest', ec_link_page_section_source_registry()->get( 'extra_chill_coverage' )['order'] );

		$mixed = array( 'sources' => array( array( 'type' => 'shows' ), array( 'type' => 'extra_chill_coverage' ) ) );
		$this->assertSame( 'mixed_link_page_feed_order', ec_sanitize_link_page_feed_config( $mixed )->get_error_code() );
		$this->assertIsArray( ec_sanitize_link_page_feed_config( array( 'sources' => array( array( 'type' => 'shows' ) ) ) ) );

		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		ec_register_link_page_operation_provider(
			'mixed-order-test',
			static fn() => array(
				'authorize' => '__return_true',
				'read'      => static fn( $target ) => ec_read_link_page_persistence( $target['link_page_id'] ),
				'save'      => static fn( $target, $data ) => ec_save_link_page_persistence( $target['link_page_id'], $data ),
			)
		);
		$added = ec_run_link_page_tab_ability(
			'add-link-page-feed-section',
			array(
				'link_page_id'  => 40,
				'source_config' => $mixed,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $added );
		$this->assertSame( 'mixed_link_page_feed_order', $added->get_error_code() );
		$this->assertSame( 400, $added->get_error_data()['status'] );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ), 'A rejected save changes nothing.' );

		$saved = ec_save_link_page_persistence(
			40,
			array(
				'edit_feeds' => true,
				'links'      => array_merge(
					$this->sections,
					array(
						array(
							'id'            => '40-section-9',
							'type'          => 'feed',
							'source_config' => $mixed,
							'links'         => array(),
						),
					)
				),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $saved );
		$this->assertSame( 'mixed_link_page_feed_order', $saved->get_error_code() );
	}

	public function test_feed_preset_adds_shows_then_news_sections_in_one_tab(): void {
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		$preset = ec_link_page_tab_presets()['feed'];
		$this->assertCount( 2, $preset['sections'] );
		$this->assertSame( array( 'Shows', 'News' ), array_column( $preset['sections'], 'section_title' ) );

		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		ec_register_link_page_operation_provider(
			'preset-test',
			static fn() => array(
				'authorize' => '__return_true',
				'read'      => static fn( $target ) => ec_read_link_page_persistence( $target['link_page_id'] ),
				'save'      => static fn( $target, $data ) => ec_save_link_page_persistence( $target['link_page_id'], $data ),
			)
		);
		$layout = ec_run_link_page_tab_ability(
			'apply-link-page-tab-preset',
			array(
				'link_page_id' => 40,
				'preset'       => 'feed',
			)
		);
		$this->assertIsArray( $layout );
		$tab = end( $layout['tabs'] );
		$this->assertSame( 'Feed', $tab['label'] );
		$this->assertCount( 2, $tab['section_ids'] );
		$feeds = array_column( $layout['sections'], null, 'id' );
		$this->assertSame( array( array( 'type' => 'shows' ) ), $feeds[ $tab['section_ids'][0] ]['source_config']['sources'] );
		$this->assertSame( 'Shows', $feeds[ $tab['section_ids'][0] ]['section_title'] );
		$this->assertSame( array( array( 'type' => 'extra_chill_coverage' ) ), $feeds[ $tab['section_ids'][1] ]['source_config']['sources'] );
		$this->assertSame( 'News', $feeds[ $tab['section_ids'][1] ]['section_title'] );
	}

	public function test_shows_feed_uses_the_same_events_ability_for_each_owner_type(): void {
		$GLOBALS['ec_test']['cross_site_requests'] = array();
		$show = array(
			'title'        => 'Local Show',
			'permalink'    => 'https://events.test/local-show/',
			'date_iso'     => '2030-06-14T20:00:00+00:00',
			'venue_name'   => 'Lo-Fi',
			'time_display' => '8:00 pm',
			'artist_names' => array( 'The Drin', 'Blimps' ),
			'ticket_url'   => 'https://tickets.test/local-show/',
		);
		$cases = array(
			'post:4:artist_profile:12' => array( 'artist', 'Lo-Fi' ),
			'term:7:venue:1524'        => array( 'venue', '8:00 pm · The Drin, Blimps' ),
			'term:7:promoter:220'      => array( 'promoter', 'Lo-Fi' ),
		);
		$index = 0;
		foreach ( $cases as $reference => list( $owner_type, $excerpt ) ) {
			$GLOBALS['ec_test']['cross_site_response'] = array(
				'owner_type' => $owner_type,
				'upcoming'   => array( $show ),
			);
			$this->assertSame(
				array(
					array(
						'title'   => 'Local Show',
						'url'     => 'https://events.test/local-show/',
						'date'    => '2030-06-14T20:00:00+00:00',
						'excerpt' => $excerpt,
					),
				),
				ec_link_page_shows_feed_items( array( 'owner_reference' => $reference ), array( 'type' => 'shows' ), 3 ),
				$reference
			);
			$this->assertSame(
				array(
					'events',
					'GET',
					'/wp-abilities/v1/abilities/extrachill-events/upcoming-shows-for-owner/run',
					array(
						'query' => array(
							'input' => array(
								'owner_reference' => $reference,
								'limit'           => 3,
							),
						),
					),
				),
				$GLOBALS['ec_test']['cross_site_requests'][ $index++ ]
			);
		}
	}

	public function test_shows_feed_carries_the_events_ticket_offer(): void {
		$GLOBALS['ec_test']['cross_site_requests'] = array();
		$show = array(
			'title'      => 'Local Show',
			'permalink'  => 'https://events.test/local-show/',
			'date_iso'   => '2030-06-14T20:00:00+00:00',
			'venue_name' => 'Lo-Fi',
		);
		$GLOBALS['ec_test']['cross_site_response'] = array(
			'owner_type' => 'artist',
			'upcoming'   => array(
				$show + array( 'ticket_offer' => array( 'state' => 'open', 'label' => 'Buy tickets — USD 30.00', 'url' => 'https://events.test/local-show/#buy-tickets' ) ),
				array( 'title' => 'Sold Show', 'permalink' => 'https://events.test/sold-show/' ) + $show + array( 'ticket_offer' => array( 'state' => 'sold_out', 'label' => 'Sold out', 'url' => 'https://events.test/sold-show/' ) ),
			),
		);
		$items = ec_link_page_shows_feed_items( array( 'owner_reference' => 'post:4:artist_profile:12' ), array( 'type' => 'shows' ), 3 );
		$this->assertSame( array( 'https://events.test/local-show/#buy-tickets', 'https://events.test/sold-show/' ), array_column( $items, 'url' ), 'Only an open sale links to checkout.' );
		$this->assertSame( array( 'Buy tickets — USD 30.00', 'Sold out' ), array_column( $items, 'status' ) );

		$merged = ec_merge_link_page_feed_items(
			array(
				array(
					'label' => 'Shows',
					'order' => 'upcoming',
					'items' => $items,
				),
			),
			5
		);
		$this->assertSame( array( 'Buy tickets — USD 30.00', 'Sold out' ), array_column( $merged, 'status' ) );
	}

	public function test_venue_show_subtitle_uses_time_and_lineup_without_repeating_the_title(): void {
		$base = array(
			'title'      => 'Grady Spencer & The Vegabonds',
			'venue_name' => 'Lo-Fi Brewing',
		);
		$this->assertSame( '8:00 pm', ec_link_page_show_subtitle( $base + array( 'time_display' => '8:00 pm', 'artist_names' => array( 'Grady Spencer & The Vegabonds' ) ), 'venue' ), 'A lineup that is just the title adds nothing.' );
		$this->assertSame( 'Bill Wilson', ec_link_page_show_subtitle( array( 'title' => 'Soul of Christmas', 'time_display' => '', 'artist_names' => array( 'Bill Wilson' ) ), 'venue' ) );
		$this->assertSame( '', ec_link_page_show_subtitle( $base, 'venue' ), 'Venue pages never fall back to the venue name.' );
		$this->assertSame( 'Lo-Fi Brewing', ec_link_page_show_subtitle( $base + array( 'time_display' => '8:00 pm' ), 'artist' ) );
		$this->assertSame( 'Lo-Fi Brewing', ec_link_page_show_subtitle( $base, 'promoter' ) );
		$this->assertSame( 'Jun 14', ec_link_page_show_subtitle( array( 'date_display' => 'Jun 14' ), '' ), 'Older Events responses keep the artist behavior.' );
	}

	public function test_shows_feed_renders_one_link_per_show_with_owner_subtitle(): void {
		ec_register_link_page_feed_sources();
		$GLOBALS['ec_test']['now'] = strtotime( '2030-06-01T12:00:00Z' );
		$shows = array(
			array(
				'title'        => 'The Drin w/ Blimps',
				'permalink'    => 'https://events.test/the-drin/',
				'date_iso'     => '2030-06-14T20:00:00+00:00',
				'venue_name'   => 'Lo-Fi Brewing',
				'time_display' => '8:00 pm',
				'artist_names' => array( 'The Drin', 'Blimps' ),
				'ticket_url'   => 'https://tickets.test/the-drin/',
			),
			array(
				'title'        => 'Funk Jam',
				'permalink'    => 'https://events.test/funk-jam/',
				'date_iso'     => '2030-06-15T19:00:00+00:00',
				'venue_name'   => 'Lo-Fi Brewing',
				'time_display' => '7:00 pm',
				'artist_names' => array(),
			),
		);
		$cases = array(
			'artist'   => array( 'post:4:artist_profile:12', array( 'Lo-Fi Brewing', 'Lo-Fi Brewing' ) ),
			'venue'    => array( 'term:7:venue:1524', array( '8:00 pm · The Drin, Blimps', '7:00 pm' ) ),
			'promoter' => array( 'term:7:promoter:220', array( 'Lo-Fi Brewing', 'Lo-Fi Brewing' ) ),
		);
		foreach ( $cases as $owner_type => list( $reference, $subtitles ) ) {
			ec_register_link_page_section_source(
				'shows_' . $owner_type,
				array(
					'label'      => 'Shows',
					'order'      => 'upcoming',
					'feed_items' => static fn( $context, $config, $limit ) => ec_link_page_shows_feed_items( array( 'owner_reference' => $reference ), $config, $limit ),
				)
			);
			$GLOBALS['ec_test']['cross_site_response'] = array(
				'owner_type' => $owner_type,
				'upcoming'   => $shows,
			);
			$feed                  = $this->rss_feed();
			$feed['section_title'] = 'Shows';
			$feed['source_config'] = array( 'sources' => array( array( 'type' => 'shows_' . $owner_type ) ) );
			$html                  = ec_render_link_page_feed( $feed, 40 );

			$this->assertSame( 2, substr_count( $html, '<li>' ), $owner_type );
			$this->assertSame( 2, substr_count( $html, '<a ' ), $owner_type . ': one tap target per show.' );
			$this->assertStringContainsString( 'class="extrch-link-button-wrapper extrch-link-page-feed-card" href="https://events.test/the-drin/"', $html );
			$this->assertStringNotContainsString( 'tickets.test', $html, $owner_type );
			$this->assertStringNotContainsString( 'Tickets', $html, $owner_type );
			foreach ( $subtitles as $subtitle ) {
				$this->assertStringContainsString( '<span class="extrch-link-page-feed-excerpt">' . esc_html( $subtitle ) . '</span>', $html, $owner_type );
			}
			$this->assertSame( count( array_unique( $subtitles ) ) > 1 ? 1 : 2, substr_count( $html, '<span class="extrch-link-page-feed-excerpt">' . esc_html( $subtitles[0] ) . '</span>' ), $owner_type );
		}
	}

	public function test_shows_feed_is_empty_when_events_ability_fails_or_has_no_shows(): void {
		$context = array( 'owner_reference' => 'term:7:venue:1524' );
		foreach ( array( array( 'upcoming' => array() ), new WP_Error( 'rest_no_route', 'Events adapter unavailable.' ) ) as $response ) {
			$GLOBALS['ec_test']['cross_site_response'] = $response;
			$this->assertSame( array(), ec_link_page_shows_feed_items( $context, array(), 3 ) );
		}
	}

	public function test_products_source_is_registered_by_link_pages_and_reads_the_shop_ability(): void {
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		$source = ec_link_page_section_source_registry()->get( 'products' );
		$this->assertSame( 'newest', $source['order'] );
		$this->assertSame( 'ec_link_page_products_feed_items', $source['feed_items'] );

		$GLOBALS['ec_test']['cross_site_requests'] = array();
		$GLOBALS['ec_test']['cross_site_response'] = array(
			'items' => array(
				array( 'title' => 'Tour shirt', 'url' => 'https://shop.test/shirt', 'price' => '$25.00' ),
				'not an item',
			),
		);
		$items = ec_link_page_products_feed_items( array( 'owner_reference' => 'post:4:artist_profile:12' ), array( 'seller_id' => 99 ), 40 );
		$this->assertSame( array( array( 'title' => 'Tour shirt', 'url' => 'https://shop.test/shirt', 'price' => '$25.00' ) ), $items );
		$request = $GLOBALS['ec_test']['cross_site_requests'][0];
		$this->assertSame( array( 'shop', 'GET', '/wp-abilities/v1/abilities/extrachill-shop/link-page-products/run' ), array_slice( $request, 0, 3 ) );
		$this->assertSame( array( 'owner_reference' => 'post:4:artist_profile:12', 'limit' => 25 ), $request[3]['query']['input'], 'The seller comes from the owner, never the config.' );

		$GLOBALS['ec_test']['cross_site_response'] = new WP_Error( 'rest_no_route', 'Shop is down.' );
		$this->assertSame( array(), ec_link_page_products_feed_items( array( 'owner_reference' => 'post:4:artist_profile:12' ), array(), 10 ) );
		$this->assertSame( array(), ec_link_page_products_feed_items( array(), array(), 10 ) );
	}

	public function test_shop_preset_adds_a_products_section(): void {
		$preset = ec_link_page_tab_presets()['shop'];
		$this->assertSame( 'Shop', $preset['label'] );
		$this->assertSame( array( array( 'sources' => array( array( 'type' => 'products' ) ) ) ), $preset['sections'] );
	}

	public function test_priced_items_show_the_price_where_the_date_sits(): void {
		ec_register_link_page_section_source(
			'merch_probe',
			array(
				'label'      => 'Merch',
				'order'      => 'newest',
				'feed_items' => static fn() => array(
					array(
						'title'             => 'Tour shirt',
						'url'               => 'https://shop.test/shirt',
						'date'              => '2026-05-01T00:00:00Z',
						'image'             => 'https://shop.test/shirt.jpg',
						'price'             => '$25.00',
						'in_stock'          => true,
						'presale_ships_by'  => '2026-06-01',
						'presale_remaining' => 3,
					),
					array(
						'title'         => 'Poster',
						'url'           => 'https://shop.test/poster',
						'date'          => '2026-04-01T00:00:00Z',
						'price'         => '$10.00',
						'regular_price' => '$15.00',
						'in_stock'      => false,
					),
				),
			)
		);
		$feed                  = $this->rss_feed();
		$feed['source_config'] = array( 'sources' => array( array( 'type' => 'merch_probe' ) ) );
		$html                  = ec_render_link_page_feed( $feed, 40 );
		$this->assertStringContainsString( 'href="https://shop.test/shirt"', $html );
		$this->assertMatchesRegularExpression( '#<span class="extrch-link-page-feed-price">\s*\$25\.00\s*</span>#', $html );
		$this->assertMatchesRegularExpression( '#<del>\$15\.00</del>\s*<ins>\$10\.00</ins>#', $html );
		$this->assertSame( 1, substr_count( $html, '<span class="extrch-link-page-feed-stock">Sold out</span>' ) );
		$this->assertStringContainsString( '<strong class="taxonomy-badge">Presale</strong>', $html );
		$this->assertStringContainsString( 'Ships by 2026-06-01 · 3 remaining', $html );
		$this->assertStringNotContainsString( '<time', $html, 'The price replaces the date.' );
		$this->assertLessThan( strpos( $html, 'Poster' ), strpos( $html, 'Tour shirt' ), 'Newest first.' );
	}

	public function test_labels_depend_on_sources_in_the_rendered_slice(): void {
		foreach ( array(
			'coverage'   => 'Coverage',
			'interviews' => 'Interviews',
		) as $type => $label ) {
			ec_register_link_page_section_source(
				$type,
				array(
					'label'      => $label,
					'feed_items' => static fn() => array(
						array(
							'title' => 'Story',
							'url'   => 'https://example.com/' . $type,
							'date'  => '2026-06-01T00:00:00Z',
						),
					),
				)
			);
		}
		$feed                               = $this->rss_feed();
		$feed['source_config']['sources'][] = array( 'type' => 'coverage' );
		$feed['source_config']['sources'][] = array( 'type' => 'interviews' );
		$feed['source_config']['limit']     = 2;
		$html                               = ec_render_link_page_feed( $feed, 40 );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">Coverage</span>', $html );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">Interviews</span>', $html );
		$this->assertStringNotContainsString( 'pending ingestion', $html );

		$feed['source_config']['limit'] = 1;
		$html                           = ec_render_link_page_feed( $feed, 40 );
		$this->assertStringContainsString( '>Story</span>', $html );
		$this->assertStringNotContainsString( '<small>', $html );
	}

	public function test_ability_schemas_include_optional_and_nested_properties(): void {
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		ec_register_link_page_tab_abilities();
		$abilities = $GLOBALS['ec_test']['abilities'];
		$this->assertCount( 11, $abilities );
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
		$this->assertInstanceOf(
			WP_Error::class,
			ec_run_link_page_tab_ability(
				'set-link-page-default-tab',
				array(
					'link_page_id' => 40,
					'tab_id'       => 'b',
				)
			)
		);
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
		$ids = array_column( $second['tabs'], 'id' );
		$this->assertSame( $ids[0], $second['default_tab_id'] );
		$default = array(
			'link_page_id' => 40,
			'tab_id'       => $ids[1],
		);
		$updated = ec_run_link_page_tab_ability( 'set-link-page-default-tab', $default );
		$this->assertSame( $ids[1], $updated['default_tab_id'] );
		$this->assertSame( $second['tabs'], $updated['tabs'] );
		$this->assertSame( $ids[1], ec_run_link_page_tab_ability( 'list-link-page-tabs', $input )['default_tab_id'] );
		foreach ( array( 'Edit', 'Analytics' ) as $reserved ) {
			$this->assertInstanceOf( WP_Error::class, ec_run_link_page_tab_ability( 'create-link-page-tab', array(
				'link_page_id' => 40,
				'label'        => $reserved,
			) ) );
			$this->assertInstanceOf( WP_Error::class, ec_run_link_page_tab_ability( 'update-link-page-tab', array(
				'link_page_id' => 40,
				'tab_id'       => $ids[0],
				'label'        => $reserved,
			) ) );
		}
		$reordered = ec_run_link_page_tab_ability(
			'reorder-link-page-tabs',
			array(
				'link_page_id' => 40,
				'tab_ids'      => array_reverse( $ids ),
			)
		);
		$this->assertSame( array_reverse( $ids ), array_column( $reordered['tabs'], 'id' ) );
		ec_run_link_page_tab_ability(
			'reorder-link-page-tabs',
			array(
				'link_page_id' => 40,
				'tab_ids'      => $ids,
			)
		);
		$this->assertSame( $ids[1], ec_run_link_page_tab_ability( 'list-link-page-tabs', $input )['default_tab_id'] );
		$deleted = ec_run_link_page_tab_ability(
			'delete-link-page-tab',
			array(
				'link_page_id' => 40,
				'tab_id'       => $ids[1],
			)
		);
		$this->assertSame( array( $ids[0] ), array_column( $deleted['tabs'], 'id' ) );
		$this->assertSame( $ids[0], $deleted['default_tab_id'] );
		$this->assertFalse( metadata_exists( 'post', 40, '_link_page_default_tab_id' ) );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
	}

	private function rss_feed(): array {
		return array(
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
	}

	public function test_pending_feed_survives_legacy_save_but_renders_nothing(): void {
		ec_register_link_page_feed_sources();
		$feed = $this->rss_feed();
		update_post_meta( 40, '_link_page_links', array_merge( $this->sections, array( $feed ) ) );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $this->sections ) ) );
		$sections = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( $feed['source_config'], end( $sections )['source_config'] );
		ec_resolve_link_page_public_query();
		$html = $this->render_page();
		$this->assertStringNotContainsString( 'External feeds are pending ingestion.', $html );
		$this->assertStringNotContainsString( 'extrch-link-page-feed', $html );
		$this->assertSame( '', ec_render_link_page_feed( $feed, 40 ) );
	}

	public function test_empty_feed_renders_nothing(): void {
		$feed                  = $this->rss_feed();
		$feed['source_config'] = array( 'sources' => array() );
		$this->assertSame( '', ec_render_link_page_feed( $feed, 40 ) );
	}

	public function test_featured_thumbnail_modifier_requires_a_thumbnail_not_the_flag(): void {
		$section = $this->sections[0];
		$this->assertStringContainsString( 'is-featured has-thumbnail', ec_render_link_page_section( $section, 40, false ) );
		unset( $section['links'][0]['thumbnail_url'] );
		$html = ec_render_link_page_section( $section, 40, false );
		$this->assertStringContainsString( 'is-featured', $html );
		$this->assertStringNotContainsString( 'has-thumbnail', $html );
	}
}
