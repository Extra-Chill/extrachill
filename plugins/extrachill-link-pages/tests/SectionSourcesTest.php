<?php
/**
 * Section types (manual and feed) and the feed source registry
 * (extrachill-link-pages#37).
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class SectionSourcesTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
		$this->create_link_page( 40, array( 'post_title' => 'Sections Page', 'post_name' => 'sections-page' ) );
		$this->create_profile();
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
	}


	public function test_registry_rejects_invalid_ids_and_manual_reserved_word(): void {
		$this->assertSame( 'invalid_link_page_section_source', $this->error_code( ec_register_link_page_section_source( 'manual', array( 'label' => 'x', 'feed_items' => static fn() => array() ) ) ) );
		$this->assertSame( 'invalid_link_page_section_source', $this->error_code( ec_register_link_page_section_source( 'Bad Id', array( 'label' => 'x', 'feed_items' => static fn() => array() ) ) ) );
		$this->assertSame( 'invalid_link_page_section_source', $this->error_code( ec_register_link_page_section_source( 'ok', array( 'label' => '', 'feed_items' => static fn() => array() ) ) ) );
		$this->assertSame( 'invalid_link_page_section_source', $this->error_code( ec_register_link_page_section_source( 'snapshot', array( 'label' => 'Snapshot', 'resolve' => static fn() => array() ) ) ), 'A source must supply feed items; snapshot (resolve) sources are gone.' );
		$this->assertTrue( ec_register_link_page_section_source( 'ok', array( 'label' => 'OK', 'feed_items' => static fn() => array() ) ) );
		$this->assertSame( 'duplicate_link_page_section_source', $this->error_code( ec_register_link_page_section_source( 'ok', array( 'label' => 'OK', 'feed_items' => static fn() => array() ) ) ) );
	}

	public function test_manual_only_sections_keep_the_exact_historical_shape(): void {
		$saved = ec_save_link_page_persistence(
			40,
			array(
				'links' => array(
					array( 'id' => 'new-1', 'section_title' => 'Listen', 'links' => array( array( 'id' => '', 'link_text' => 'Song', 'link_url' => 'https://example.com/song' ) ) ),
				),
			)
		);
		$this->assertIsArray( $saved );
		$section = $saved['links'][0];
		$this->assertSame( array( 'id', 'section_title', 'links' ), array_keys( $section ) );
	}

	public function test_only_manual_and_feed_section_types_are_stored(): void {
		$this->assertSame(
			'invalid_link_page_section_type',
			$this->error_code( ec_save_link_page_persistence( 40, array( 'links' => array( array( 'id' => 'new-1', 'section_title' => 'Auto', 'type' => 'upcoming_events', 'links' => array() ) ) ) ) )
		);
		$this->assertSame( '', get_post_meta( 40, '_link_page_links', true ) );
	}

	public function test_a_feed_section_cannot_hold_typed_links(): void {
		ec_register_link_page_platform_feed_sources();
		$this->set_tabs_rollout( true );
		$this->assertSame(
			'link_page_feed_section_links_readonly',
			$this->error_code(
				ec_save_link_page_persistence(
					40,
					array(
						'edit_feeds' => true,
						'links'      => array(
							array(
								'id'            => 'new-1',
								'section_title' => 'Shows',
								'type'          => 'feed',
								'source_config' => array( 'sources' => array( array( 'type' => 'shows' ) ) ),
								'links'         => array( array( 'id' => '', 'link_text' => 'Hand typed', 'link_url' => 'https://example.com/hand' ) ),
							),
						),
					)
				)
			)
		);
	}
}
