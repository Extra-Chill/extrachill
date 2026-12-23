<?php
/**
 * Public host and root page are host configuration, not hardcoded.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class PublicHostDefaultTest extends LinkPagesTestCase {
	public function test_defaults_to_the_storage_site_domain_with_no_root_page(): void {
		remove_all_filters( 'ec_link_page_public_host' );
		remove_all_filters( 'ec_link_page_root_slug' );
		update_option( 'home', 'https://www.Storage.test' );

		$this->assertSame( 'storage.test', ec_link_page_public_host() );
		$this->assertSame( 'https://storage.test/', ec_link_page_public_base_url() );
		$this->assertSame( '', ec_link_page_root_slug() );
		$this->assertTrue( ec_is_link_page_public_host( 'storage.test' ) );
		$this->assertTrue( ec_is_link_page_public_host( 'www.storage.test' ) );
		$this->assertFalse( ec_is_link_page_public_host( 'extrachill.link' ) );
	}

	public function test_host_site_can_configure_a_dedicated_domain(): void {
		$this->assertSame( 'extrachill.link', ec_link_page_public_host() );
		$this->assertSame( 'extra-chill', ec_link_page_root_slug() );
		$this->assertTrue( ec_is_link_page_public_host( 'www.extrachill.link:443' ) );
	}
}
