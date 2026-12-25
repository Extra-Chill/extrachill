<?php
/**
 * The plugin on a request where WordPress loaded the generated drop-in.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/DropinTestCase.php';

final class LoadedDropinTest extends DropinTestCase {

	public function set_up() {
		parent::set_up();
		if ( defined( 'EXTRACHILL_CACHE_DROPIN_VERSION' ) ) {
			return;
		}
		// Load the drop-in like wp-settings.php does. Nothing is cached, so it returns without serving a page.
		$this->remove( $this->dropin() );
		$this->assertTrue( extrachill_cache_install_dropin( false ) );
		include $this->dropin();
	}

	public function test_a_map_that_matches_the_network_is_fresh(): void {
		$drift = extrachill_cache_get_blog_map_drift();

		$this->assertSame(
			array(
				self::main_host()  => 1,
				self::SECOND_HOST => self::$second_site,
			),
			$drift['baked']
		);
		$this->assertTrue( $drift['installed'] );
		$this->assertFalse( $drift['stale'] );
		$this->assertSame( 'good', extrachill_cache_blog_map_site_health_test()['status'] );
	}

	public function test_an_alias_missing_from_the_map_is_reported_as_critical(): void {
		add_filter( 'extrachill_cache_dropin_alias_hosts', static fn() => array( 'extrachill.link' => self::$second_site ) );

		$drift = extrachill_cache_get_blog_map_drift();

		$this->assertTrue( $drift['stale'] );
		$this->assertSame( array( 'extrachill.link' ), $drift['missing'] );
		$this->assertSame( array(), $drift['changed'] );
		$this->assertSame( array(), $drift['removed'] );
		$this->assertSame( 'critical', extrachill_cache_blog_map_site_health_test()['status'] );
	}

	public function test_a_matching_version_returns_without_touching_the_file(): void {
		$this->assertSame( EXTRACHILL_CACHE_VERSION, EXTRACHILL_CACHE_DROPIN_VERSION );
		delete_site_transient( 'extrachill_cache_dropin_refresh_backoff' );
		$this->remove( $this->dropin() );

		extrachill_cache_maybe_refresh_dropin();

		$this->assertFileDoesNotExist( $this->dropin() );
	}
}
