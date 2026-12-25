<?php
/**
 * The plugin loaded on a real network, with its cache in a temporary directory.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

final class RuntimeTest extends CacheTestCase {

	public function test_each_site_caches_pages_in_its_own_directory(): void {
		$this->assertTrue( is_multisite() );
		$this->assertTrue( is_plugin_active_for_network( 'extrachill-cache/extrachill-cache.php' ) );

		$this->cache_page( home_url( '/' ) );
		$this->assertDirectoryExists( EXTRACHILL_CACHE_DIR . '/1' );

		switch_to_blog( self::$second_site );
		$this->cache_page( home_url( '/' ) );
		$this->assertDirectoryExists( EXTRACHILL_CACHE_DIR . '/' . self::$second_site );
	}
}
