<?php
/**
 * Viewing the Link Page editor never creates a page; it offers to.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/LinkPageStorageFixtures.php';

final class ManageLinkPagePromptTest extends EC_Artist_Platform_TestCase {
	use LinkPageStorageFixtures;

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	private function render_editor(): string {
		return render_block(
			array(
				'blockName'    => 'extrachill/link-page-editor',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<div id="editor-mount"></div>',
				'innerContent' => array( '<div id="editor-mount"></div>' ),
			)
		);
	}

	private function count_link_pages(): int {
		return $this->on_storage(
			static fn() => count(
				get_posts(
					array(
						'post_type'   => 'ec_link_page',
						'post_status' => 'any',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			)
		);
	}

	public function test_editor_offers_setup_without_provisioning_a_page(): void {
		$this->use_separate_link_page_storage();
		$artist_id = $this->create_managed_artist( 'Setup Band' );
		$before    = $this->count_link_pages();
		$created   = did_action( 'ec_link_page_created' );

		$html = $this->render_editor();

		$this->assertStringContainsString( 'data-link-page-setup-state="create"', $html );
		$this->assertStringContainsString( 'Create Link Page for Setup Band', $html );
		$this->assertSame( $before, $this->count_link_pages() );
		$this->assertSame( $created, did_action( 'ec_link_page_created' ) );
		$this->assertFalse( ec_get_link_page_for_artist( $artist_id, true ) );

		$this->create_stored_link_page( $artist_id, 'setup-band' );
		$this->assertStringNotContainsString( 'data-link-page-setup-state', $this->render_editor() );
	}
}
