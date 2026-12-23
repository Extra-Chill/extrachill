<?php
/**
 * One-switch Link Page sections (#1689): free for every owner, no tabs rollout.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

/**
 * One-switch sections round trip through the abilities, storage gate and public render.
 */
final class SourceSectionsTest extends LinkPagesTestCase {
	private $sections;

	public function set_up(): void {
		parent::set_up();
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
		$this->create_link_page( 40, array( 'post_title' => 'Band', 'post_name' => 'band' ) );
		$this->create_profile();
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
		$this->cross_site_requests = array();
		$this->cross_site_response = array(
			'owner_type' => 'artist',
			'upcoming'   => array(
				array(
					'title'        => 'Far Signal Tour at Signal Room',
					'permalink'    => 'https://events.test/far-signal-tour/',
					'date_iso'     => '2099-06-14T20:00:00+00:00',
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

	private function visit(): string {
		$this->request( '/band/' );
		ec_resolve_link_page_public_query();
		return $this->render_page();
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
		$this->assertSame( array(), $this->cross_site_requests, 'Opening the editor never calls another site.' );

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

		$html = $this->visit();
		$this->assertStringContainsString( '<h2 class="extrch-link-page-section-title">Upcoming Shows</h2>', $html );
		$this->assertStringContainsString( 'href="https://events.test/far-signal-tour/#buy-tickets"', $html );
		$this->assertStringContainsString( 'Far Signal Tour at Signal Room', $html );
		$this->assertStringContainsString( 'Buy tickets — USD 15.00', $html );
		$this->assertStringContainsString( 'Listen', $html );
		$inputs = array_map( static fn( $request ) => $request[3]['query']['input'] ?? null, $this->cross_site_requests );
		$this->assertContains(
			array(
				'owner_reference' => 'post:4:profile:20',
				'limit'           => '10',
			),
			$inputs,
			'Shows come from the page owner, never from anything typed.'
		);

		$off = $this->set( 'shows', false );
		$this->assertFalse( $this->entry( $off, 'shows' )['enabled'] );
		$this->assertSame( $this->sections, get_post_meta( 40, '_link_page_links', true ) );
		$this->assertStringNotContainsString( 'Far Signal Tour at Signal Room', $this->visit() );
	}

	public function test_venue_owner_gets_the_same_switch_and_its_shows_come_from_the_venue(): void {
		$this->create_place( 1524, 'venue' );
		delete_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY );
		$this->assertTrue( ec_assign_link_page_owner( 40, 'term:7:venue:1524' ) );
		$this->allow_owner();
		$this->cross_site_response['owner_type'] = 'venue';
		$this->cross_site_requests               = array();

		$document = $this->set( 'shows', true );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => true,
				'count'   => 1,
			),
			$this->entry( $document, 'shows' )
		);
		$this->assertSame( 'term:7:venue:1524', $this->cross_site_requests[0][3]['query']['input']['owner_reference'] );
		$html = $this->visit();
		$this->assertStringContainsString( 'href="https://events.test/far-signal-tour/#buy-tickets"', $html );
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
		$this->cross_site_response = array( 'upcoming' => array() );
		$document                                  = $this->set( 'shows', true );
		$this->assertSame(
			array(
				'id'      => 'shows',
				'enabled' => true,
				'count'   => 0,
			),
			$this->entry( $document, 'shows' )
		);
		$this->assertStringNotContainsString( 'Upcoming Shows', $this->visit() );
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
	 */
	public function test_turning_shows_on_for_an_artist_links_them_to_their_events_calendar(): void {
		$term_id = ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			static function (): int {
				$term_id = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
				update_term_meta( $term_id, '_artist_profile_id', 20 );
				return $term_id;
			}
		);
		ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static function () use ( $term_id ): void {
				set_post_type( 20, 'artist_profile' );
				update_post_meta( 20, '_artist_term_id', $term_id );
			}
		);
		delete_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY );
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:artist_profile:20' ) );
		$this->allow_owner();
		$this->cross_site_requests = array();

		$this->assertTrue( $this->entry( $this->set( 'shows', true ), 'shows' )['enabled'] );
		$this->assertSame(
			array(
				'events',
				'POST',
				'/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run',
				array(
					'body' => array(
						'input' => array(
							'artist_term_id' => $term_id,
							'scope'          => 'upcoming',
							'limit'          => 1,
						),
					),
				),
			),
			$this->cross_site_requests[0],
			'Events resolves the artist before the first render.'
		);

		$this->cross_site_requests = array();
		$this->set( 'shows', true );
		$paths = array_column( $this->cross_site_requests, 2 );
		$this->assertNotContains( '/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run', $paths, 'An already-on section is not linked again.' );
	}
}
