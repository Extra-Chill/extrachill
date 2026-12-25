<?php
/**
 * Base class for tests that write the sandbox's advanced-cache.php and wp-config.php.
 *
 * @package ExtraChillCache
 */

require_once __DIR__ . '/CacheTestCase.php';

/**
 * Refuses to run outside the sandbox and puts both files back after each test.
 */
abstract class DropinTestCase extends CacheTestCase {

	/** Original contents by path; null when the file did not exist. */
	private array $originals = array();

	public function set_up() {
		parent::set_up();
		$this->assertSame( '/wordpress/wp-content', WP_CONTENT_DIR, 'These tests may only write inside the sandbox.' );
		$this->assertSame( '/wordpress/', ABSPATH, 'These tests may only write inside the sandbox.' );
		foreach ( array( $this->dropin(), $this->config() ) as $path ) {
			$this->originals[ $path ] = is_file( $path ) ? $this->read( $path ) : null;
		}
	}

	public function tear_down() {
		foreach ( $this->originals as $path => $contents ) {
			$this->remove( $path );
			if ( null !== $contents ) {
				$this->write( $path, $contents );
			}
		}
		$this->originals = array();
		parent::tear_down();
	}

	protected function dropin(): string {
		return extrachill_cache_dropin_path();
	}

	protected function config(): string {
		return ABSPATH . 'wp-config.php';
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions -- The code under test replaces local files natively, before WP_Filesystem exists.
	protected function read( string $path ): string {
		return (string) file_get_contents( $path );
	}

	protected function write( string $path, string $contents ): void {
		$this->assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
	}

	protected function remove( string $path ): void {
		if ( is_file( $path ) || is_link( $path ) ) {
			$this->assertTrue( unlink( $path ) );
		}
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions
}
