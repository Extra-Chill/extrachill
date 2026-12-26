<?php
/**
 * Assert what consumers (Artist Platform, Events) rely on: the storage names
 * keep their historical values and the live consumer accepts this plugin.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class RuntimeApiContractTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
	}

	/**
	 * Existing owner references are stored under this key.
	 */
	public function test_owner_meta_key_is_stable(): void {
		$this->assertSame( '_ec_link_page_owner_reference', EC_LINK_PAGE_OWNER_META_KEY );
	}

	/**
	 * The post type resolver is always the dedicated-site type.
	 */
	public function test_post_type_resolves_to_the_dedicated_type(): void {
		$this->assertTrue( function_exists( 'ec_link_page_post_type' ) );
		$this->assertSame( 'ec_link_page', ec_link_page_post_type() );
	}

	/**
	 * When the consumer worktree is available, run the consumer's validator
	 * against this loaded runtime.
	 */
	public function test_live_consumer_handoff_accepts_runtime(): void {
		$path = getenv( 'ARTIST_PLATFORM_WORKTREE' );
		if ( ! is_string( $path ) || '' === $path || ! is_file( $path . '/inc/link-pages/runtime-handoff.php' ) ) {
			$this->markTestSkipped( 'The optional consumer handoff worktree is unavailable (set ARTIST_PLATFORM_WORKTREE).' );
		}

		require_once $path . '/inc/link-pages/runtime-handoff.php';

		update_option( 'active_plugins', array( 'extrachill-link-pages/extrachill-link-pages.php' ) );
		$this->assertTrue(
			extrachill_artist_platform_validate_link_pages_runtime(),
			'The consumer runtime validator rejected this runtime.'
		);
	}
}
