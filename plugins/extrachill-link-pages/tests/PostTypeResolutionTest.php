<?php
/**
 * ec_link_page_post_type() resolution behavior.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

/**
 * Link Pages are always stored as `ec_link_page`.
 */
final class PostTypeResolutionTest extends LinkPagesTestCase {
	public function test_post_type_is_always_ec_link_page(): void {
		$this->assertSame( 'ec_link_page', ec_link_page_post_type() );
		$this->assertSame( 'ec_link_page', ec_link_page_post_type( 4 ) );
		$this->assertSame( 'ec_link_page', ec_link_page_post_type( 13 ) );
		$this->assertSame( 'ec_link_page', ec_link_page_post_type( 0 ) );
	}

	public function test_legacy_post_type_is_not_registered(): void {
		ec_register_link_page_post_type();
		$this->assertTrue( post_type_exists( 'ec_link_page' ) );
		$this->assertFalse( post_type_exists( 'artist_link_page' ) );
		$this->assertFalse( defined( 'EC_LINK_PAGE_POST_TYPE' ) );
	}
}
