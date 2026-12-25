<?php
/**
 * The host to blog ID map built from the network's sites and declared aliases.
 *
 * Drift against an installed map is covered in tests/ManagedConstants.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/DropinTestCase.php';

final class BlogMapTest extends DropinTestCase {

	public function test_the_map_holds_only_the_networks_sites_without_aliases(): void {
		$this->assertSame( $this->sites(), extrachill_cache_build_blog_map() );
	}

	public function test_declared_aliases_join_the_map(): void {
		$aliases = array(
			'extrachill.link'     => self::$second_site,
			'www.extrachill.link' => self::$second_site,
		);
		add_filter( 'extrachill_cache_dropin_alias_hosts', static fn() => $aliases );

		$this->assertSame( $this->sites() + $aliases, extrachill_cache_build_blog_map() );
	}

	public function test_aliases_without_a_host_or_blog_id_are_dropped(): void {
		add_filter(
			'extrachill_cache_dropin_alias_hosts',
			static fn() => array(
				''                => self::$second_site,
				'bad.example.com' => 0,
				'ok.example.com'  => self::$second_site,
			)
		);

		$this->assertSame( $this->sites() + array( 'ok.example.com' => self::$second_site ), extrachill_cache_build_blog_map() );
	}

	public function test_an_alias_list_that_is_not_an_array_is_ignored(): void {
		add_filter( 'extrachill_cache_dropin_alias_hosts', static fn() => 'not-an-array' );

		$this->assertSame( $this->sites(), extrachill_cache_build_blog_map() );
	}

	public function test_site_health_runs_the_freshness_check_directly(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';

		$this->assertSame( 10, has_filter( 'site_status_tests', 'extrachill_cache_register_blog_map_site_health_test' ) );
		$tests = WP_Site_Health::get_tests();
		$this->assertSame(
			'extrachill_cache_blog_map_site_health_test',
			$tests['direct']['extrachill_cache_blog_map_freshness']['test'] ?? null
		);
	}

	public function test_site_health_recommends_installing_a_missing_dropin(): void {
		$this->remove( $this->dropin() );

		$this->assertSame( 'recommended', extrachill_cache_blog_map_site_health_test()['status'] );
	}

	private function sites(): array {
		return array(
			self::main_host()  => 1,
			self::SECOND_HOST => self::$second_site,
		);
	}
}
