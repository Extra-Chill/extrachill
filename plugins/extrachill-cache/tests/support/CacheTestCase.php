<?php
/**
 * Base class for tests that look at real cache files on a two-site network.
 *
 * @package ExtraChillCache
 */

/**
 * Provides the main site, a second site, and cached pages in a temporary directory.
 *
 * The sandbox starts with an empty sites table, so the main site's row is added too.
 */
abstract class CacheTestCase extends WP_UnitTestCase {

	protected const SECOND_HOST = 'artist.example.org';

	/** Blog ID of the second site. */
	protected static int $second_site;

	public static function set_up_before_class() {
		global $wpdb;
		parent::set_up_before_class();

		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => 1,
				'site_id'      => 1,
				'domain'       => self::main_host(),
				'path'         => '/',
				'registered'   => current_time( 'mysql', true ),
				'last_updated' => current_time( 'mysql', true ),
			)
		);
		clean_blog_cache( 1 );
		self::$second_site = self::factory()->blog->create(
			array(
				'domain' => self::SECOND_HOST,
				'path'   => '/',
			)
		);
		self::commit_transaction();
	}

	public static function tear_down_after_class() {
		global $wpdb;
		wp_uninitialize_site( self::$second_site );
		foreach ( array( self::$second_site, 1 ) as $blog_id ) {
			$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		self::commit_transaction();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		// homeboy.json points the cache at a temporary directory; never delete any other.
		$this->assertSame( '/tmp/extrachill-cache-tests', extrachill_cache_base_dir() );
		extrachill_cache_rrmdir( extrachill_cache_base_dir() );
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$GLOBALS['wp_rewrite']->init();
		extrachill_cache_rrmdir( extrachill_cache_base_dir() );
		parent::tear_down();
	}

	protected static function main_host(): string {
		return (string) wp_parse_url( get_home_url( 1 ), PHP_URL_HOST );
	}

	/** Store the desktop and mobile copies of a page, as two anonymous visits would. */
	protected function cache_page( string $url, int $blog_id = 0 ): void {
		foreach ( $this->cache_files( $url, $blog_id ) as $key => $file ) {
			$this->assertTrue( extrachill_cache_write( $key, '<html>Cached</html>', array(), $blog_id ) );
			$this->assertFileExists( $file );
		}
	}

	/** Store one small page with a chosen modification time and return its file. */
	protected function write_entry( string $name, int $blog_id, int $mtime, int $expires = 0 ): string {
		$key = extrachill_cache_key( 'https://example.com/' . $name . '/' );
		$this->assertTrue( extrachill_cache_write( $key, str_repeat( '<p>Event</p>', 20 ), array(), $blog_id, $expires ) );
		$path = extrachill_cache_file_path( $key, $blog_id );
		$this->set_mtime( $path, $mtime );
		return $path;
	}

	protected function set_mtime( string $path, int $mtime ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Eviction order depends on the age of local cache files.
		$this->assertTrue( touch( $path, $mtime ) );
		clearstatcache( true, $path );
	}

	/** Set the byte budget of one partition; the others keep the default. */
	protected function set_budget( int $blog_id, int $max_bytes ): void {
		add_filter(
			'extrachill_cache_max_bytes',
			static fn( $default_bytes, $partition ) => $blog_id === $partition ? $max_bytes : $default_bytes,
			10,
			2
		);
	}

	protected function assert_cached( string $url, int $blog_id = 0, string $message = '' ): void {
		foreach ( $this->cache_files( $url, $blog_id ) as $file ) {
			$this->assertFileExists( $file, "{$message} ({$url} stays cached)" );
		}
	}

	protected function assert_not_cached( string $url, int $blog_id = 0, string $message = '' ): void {
		foreach ( $this->cache_files( $url, $blog_id ) as $file ) {
			$this->assertFileDoesNotExist( $file, "{$message} ({$url} is removed)" );
		}
	}

	/** Record the arguments of every call to an action or filter, without changing its value. */
	protected function record_hook( string $hook ): ArrayObject {
		$calls = new ArrayObject();
		add_filter(
			$hook,
			static function ( ...$args ) use ( $calls ) {
				$calls[] = $args;
				return $args[0] ?? null;
			},
			PHP_INT_MAX,
			10
		);
		return $calls;
	}

	/** Return the cache files of a page by cache key. */
	private function cache_files( string $url, int $blog_id ): array {
		$files = array();
		foreach ( array( 'desktop', 'mobile' ) as $device ) {
			$key           = extrachill_cache_key( extrachill_cache_normalize_url_identity( $url ), $device );
			$files[ $key ] = extrachill_cache_file_path( $key, $blog_id );
		}
		return $files;
	}
}
