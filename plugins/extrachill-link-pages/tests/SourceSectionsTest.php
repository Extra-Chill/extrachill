<?php
/**
 * One-switch Link Page sections (#1689): free for every owner, no tabs rollout.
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

/**
 * One-switch sections round trip through the abilities, storage gate and public render.
 */
final class SourceSectionsTest extends TestCase {
	private $sections;

	protected function setUp(): void {
		ec_test_reset();
		unset( $GLOBALS['ec_link_page_tab_route'] );
		// The registry is append-only per process; duplicates are rejected.
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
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
						'id'        => '40-link-1',
						'link_text' => 'Listen',
						'link_url'  => 'https://example.com/listen',
					),
				),
			),
		);
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		update_post_meta( 40, '_link_page_links', $this->sections );
		update_post_meta( 40, '_link_page_next_section_id', 1 );
		$GLOBALS['ec_test']['cross_site_requests'] = array();
		$GLOBALS['ec_test']['cross_site_response'] = array(
			'owner_type' => 'artist',
			'upcoming'   => array(
				array(
					'title'        => 'Far Signal Tour at Signal Room',
					'permalink'    => 'https://events.test/far-signal-tour/',
					'date_iso'     => '2030-06-14T20:00:00+00:00',
					'venue_name'   => 'Signal Room DIY',
					'ticket_offer' => array(
						'state' => 'open',
						'label' => 'Buy tickets — USD 15.00',
						'url'   => 'https://events.test/far-signal-tour/#buy-tickets',
					),
				),
			),
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'], $GLOBALS['ec_link_page_tab_route'] );
	}

	private function allow_owner(): void {
		ec_register_link_page_operation_provider(
			'source-sections-test',
			static fn() => array(
				'authorize' => '__return_true',
				'read'      => static fn( $target ) => ec_read_link_page_persistence( $target['link_page_id'] ),
				'save'      => static fn( $target, $data ) => ec_save_link_page_persistence( $target['link_page_id'], $data ),
			)
		);
	}

	private function set( string $source, bool $enabled ) {
		return ec_set_link_page_source_section(
			array(
				'link_page_id' => 40,
				'source'       => $source,
				'enabled'      => $enabled,
			)
		);
	}

	private function render_page(): string {
		ec_resolve_link_page_public_query();
		ob_start();
		require dirname( __DIR__ ) . '/templates/single-link-page.php';
		return ob_get_clean();
	}

	private function entry( array $document, string $id ): array {
		return array_column( $document['sources'], null, 'id' )[ $id ];
	}

	public function test_editor_lists_registered_sources_that_need_no_typing_without_the_tabs_rollout(): void {
		$this->assertFalse( ec_link_page_tabs_available() );
		$configuration = ec_link_page_layout_editor_configuration( array() );
		$this->assertArrayNotHasKey( 'pageLayout', $configuration, 'Tabs stay behind their rollout.' );
		$ids = array_column( $configuration['sourceSections'], 'id' );
		$this->assertContains( 'shows', $ids );
		$this->assertNotContains( 'rss', $ids, 'A source that needs a typed URL stays in the Layout builder.' );
		$shows = array_column( $configuration['sourceSections'], null, 'id' )['shows'];
		$this->assertSame( 'Upcoming Shows', $shows['label'] );
		$this->assertSame( 'fas fa-ticket', $shows['icon'] );
		$this->assertArrayNotHasKey( 'feed_items', $shows, 'Callables never reach the editor.' );
	}

	public function test_owner_turns_upcoming_shows_on_and_the_public_page_lists_the_show_with_its_ticket_button(): void {
		$this->allow_owner();
		$listed = ec_list_link_page_source_sections( array( 'link_page_id' => 40 ) );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => false,
			),
			$this->entry( $listed, 'shows' )
		);
		$this->assertSame( array(), $GLOBALS['ec_test']['cross_site_requests'], 'Opening the editor never calls another site.' );

		$document = $this->set( 'shows', true );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => true,
				'count'   => 1,
			),
			$this->entry( $document, 'shows' ),
			'Turning it on counts what is showing now.'
		);
		$this->assertArrayNotHasKey( 'count', $this->entry( $document, 'products' ), 'Only the source just turned on is counted.' );
		$stored = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( $this->sections[0], $stored[0], 'Manual sections are untouched.' );
		$this->assertSame( 'feed', $stored[1]['type'] );
		$this->assertSame( 'Upcoming Shows', $stored[1]['section_title'] );
		$this->assertSame( array( array( 'type' => 'shows' ) ), $stored[1]['source_config']['sources'] );
		$this->assertSame( array(), ec_read_link_page_tabs( 40 ), 'No tab is created.' );

		$this->assertSame( $document, $this->set( 'shows', true ), 'Turning it on again changes nothing.' );
		$this->assertCount( 2, get_post_meta( 40, '_link_page_links', true ) );

		$html = $this->render_page();
		$this->assertStringContainsString( '<h2 class="extrch-link-page-section-title">Upcoming Shows</h2>', $html );
		$this->assertStringContainsString( 'href="https://events.test/far-signal-tour/#buy-tickets"', $html );
		$this->assertStringContainsString( 'Far Signal Tour at Signal Room', $html );
		$this->assertStringContainsString( 'Buy tickets — USD 15.00', $html );
		$this->assertStringContainsString( 'Listen', $html );
		$inputs = array_map( static fn( $request ) => $request[3]['query']['input'] ?? null, $GLOBALS['ec_test']['cross_site_requests'] );
		$this->assertContains(
			array(
				'owner_reference' => 'post:4:profile:20',
				'limit'           => 10,
			),
			$inputs,
			'Shows come from the page owner, never from anything typed.'
		);

		$off = $this->set( 'shows', false );
		$this->assertFalse( $this->entry( $off, 'shows' )['enabled'] );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
		$this->assertStringNotContainsString( 'Far Signal Tour at Signal Room', $this->render_page() );
	}

	public function test_venue_owner_gets_the_same_switch_and_its_shows_come_from_the_venue(): void {
		$GLOBALS['ec_test']['blogs'][7]['terms'][1524] = (object) array(
			'term_id'  => 1524,
			'taxonomy' => 'venue',
		);
		delete_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY );
		$this->assertTrue( ec_assign_link_page_owner( 40, 'term:7:venue:1524' ) );
		$this->allow_owner();
		$GLOBALS['ec_test']['cross_site_response']['owner_type'] = 'venue';
		$GLOBALS['ec_test']['cross_site_requests']               = array();

		$document = $this->set( 'shows', true );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => true,
				'count'   => 1,
			),
			$this->entry( $document, 'shows' )
		);
		$this->assertSame( 'term:7:venue:1524', $GLOBALS['ec_test']['cross_site_requests'][0][3]['query']['input']['owner_reference'] );
		$html = $this->render_page();
		$this->assertStringContainsString( 'href="https://events.test/far-signal-tour/#buy-tickets"', $html );
		unset( $GLOBALS['ec_test']['blogs'][7]['terms'][1524] );
	}

	public function test_a_later_editor_save_keeps_the_shows_section(): void {
		$this->allow_owner();
		$this->set( 'shows', true );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $this->sections ) ) );
		$stored = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( 'shows', $stored[1]['source_config']['sources'][0]['type'] );
	}

	public function test_empty_state_counts_zero_and_renders_nothing_until_a_show_exists(): void {
		$this->allow_owner();
		$GLOBALS['ec_test']['cross_site_response'] = array( 'upcoming' => array() );
		$document                                  = $this->set( 'shows', true );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => true,
				'count'   => 0,
			),
			$this->entry( $document, 'shows' )
		);
		$this->assertStringNotContainsString( 'Upcoming Shows', $this->render_page() );
	}

	public function test_switch_needs_page_permission_and_a_one_switch_source(): void {
		$denied = $this->set( 'shows', true );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertInstanceOf( WP_Error::class, ec_can_manage_link_page_source_sections( array( 'link_page_id' => 40 ), 'read' ) );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );

		$this->allow_owner();
		foreach ( array( 'rss', 'upcoming_events', 'nope' ) as $source ) {
			$invalid = $this->set( $source, true );
			$this->assertSame( 'invalid_link_page_source_section', $invalid->get_error_code(), $source );
			$this->assertSame( 400, $invalid->get_error_data()['status'] );
		}
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_switch_leaves_layout_built_feeds_alone_and_cannot_edit_them_without_tabs(): void {
		$this->allow_owner();
		$rss = array(
			'id'            => '40-section-2',
			'type'          => 'feed',
			'section_title' => 'News',
			'source_config' => array(
				'limit'   => 10,
				'sources' => array(
					array(
						'type' => 'rss',
						'url'  => 'https://example.org/feed.xml',
					),
				),
			),
			'links'         => array(),
		);
		update_post_meta( 40, '_link_page_links', array_merge( $this->sections, array( $rss ) ) );
		update_post_meta( 40, '_link_page_next_section_id', 2 );

		$this->assertTrue( $this->entry( $this->set( 'shows', true ), 'shows' )['enabled'] );
		$this->assertFalse( $this->entry( $this->set( 'shows', false ), 'shows' )['enabled'] );
		$stored = get_post_meta( 40, '_link_page_links', true );
		$this->assertCount( 2, $stored );
		$this->assertSame( $this->sections[0], $stored[0] );
		$this->assertSame( array( $rss['id'], $rss['section_title'], $rss['source_config'] ), array( $stored[1]['id'], $stored[1]['section_title'], $stored[1]['source_config'] ), 'The RSS feed is untouched.' );

		$removed = ec_save_link_page_persistence(
			40,
			array(
				'links'      => $this->sections,
				'edit_feeds' => true,
			)
		);
		$this->assertSame( 'link_page_tabs_unavailable', $removed->get_error_code(), 'Removing an RSS feed is still layout authoring.' );
	}

	public function test_feed_change_rule_allows_only_one_switch_sources(): void {
		$shows = array(
			'id'            => '40-section-2',
			'type'          => 'feed',
			'section_title' => 'Upcoming Shows',
			'source_config' => array( 'sources' => array( array( 'type' => 'shows' ) ) ),
			'links'         => array(),
		);
		$rss   = array(
			'type'          => 'feed',
			'source_config' => array( 'sources' => array( array( 'type' => 'rss' ) ) ),
		) + $shows;
		$this->assertTrue( ec_link_page_feed_change_is_toggle_only( $this->sections, array_merge( $this->sections, array( $shows ) ) ) );
		$this->assertTrue( ec_link_page_feed_change_is_toggle_only( array_merge( $this->sections, array( $shows ) ), $this->sections ) );
		$this->assertFalse( ec_link_page_feed_change_is_toggle_only( $this->sections, array_merge( $this->sections, array( $rss ) ) ) );
		$this->assertFalse( ec_link_page_feed_change_is_toggle_only( array_merge( $this->sections, array( $rss ) ), $this->sections ) );
		$this->assertTrue( ec_link_page_feed_change_is_toggle_only( array_merge( $this->sections, array( $rss ) ), array_merge( $this->sections, array( $rss, array( 'id' => '40-section-3' ) + $shows ) ) ) );
		$manual = array( 'type' => 'manual' ) + $shows;
		$this->assertFalse( ec_link_page_feed_change_is_toggle_only( array_merge( $this->sections, array( $shows ) ), array_merge( $this->sections, array( $manual ) ) ), 'A feed cannot be turned into a manual section.' );
		$this->assertFalse( ec_link_page_feed_change_is_toggle_only( $this->sections, 'not sections' ) );
	}

	/**
	 * Turning Upcoming Shows on links the artist to their Events calendar.
	 *
	 * The read-only render adapter never creates the artist mapping, so without
	 * this the page stayed empty until someone opened the artist profile.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_turning_shows_on_for_an_artist_links_them_to_their_events_calendar(): void {
		// Isolated process: these network helpers would change other tests' owner resolution.
		eval( 'function ec_get_blog_id( $name ) { return array( "artist" => 4, "events" => 7, "main" => 1 )[ $name ] ?? 0; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Defined only inside this isolated process.
		eval( 'function ec_get_artist_identity( $args ) { return 20 === (int) $args["profile_id"] ? array( "binding_valid" => true, "status" => "publish", "term_id" => 501 ) : array(); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Defined only inside this isolated process.
		$GLOBALS['ec_test']['blogs'][4]['posts'][20]->post_type = 'artist_profile';
		delete_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY );
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:artist_profile:20' ) );
		$this->allow_owner();
		$GLOBALS['ec_test']['cross_site_requests'] = array();

		$this->assertTrue( $this->entry( $this->set( 'shows', true ), 'shows' )['enabled'] );
		$this->assertSame(
			array(
				'events',
				'POST',
				'/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run',
				array(
					'body' => array(
						'input' => array(
							'artist_term_id' => 501,
							'scope'          => 'upcoming',
							'limit'          => 1,
						),
					),
				),
			),
			$GLOBALS['ec_test']['cross_site_requests'][0],
			'Events resolves the artist before the first render.'
		);

		$GLOBALS['ec_test']['cross_site_requests'] = array();
		$this->set( 'shows', true );
		$paths = array_column( $GLOBALS['ec_test']['cross_site_requests'], 2 );
		$this->assertNotContains( '/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run', $paths, 'An already-on section is not linked again.' );
	}
}
