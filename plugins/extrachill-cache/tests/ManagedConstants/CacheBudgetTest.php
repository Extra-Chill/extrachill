<?php
/**
 * Evicting pages by partition budget when EXTRACHILL_CACHE_MAX_BYTES sets the default.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

final class CacheBudgetTest extends CacheTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'EXTRACHILL_CACHE_MAX_BYTES' ) ) {
			define( 'EXTRACHILL_CACHE_MAX_BYTES', 1024 );
		}
	}

	public function test_gc_evicts_oldest_first_independently_of_ttl_batch(): void {
		$now    = time();
		$newest = $this->write_entry( 'newest', 7, $now - 10 );
		$oldest = $this->write_entry( 'oldest', 7, $now - 30 );
		$middle = $this->write_entry( 'middle', 7, $now - 20 );
		$other  = $this->write_entry( 'other', 2, $now - 100 );
		// Blog 0 means the current site once WordPress is loaded, so place the shared root file directly.
		$root = extrachill_cache_base_dir() . '/' . extrachill_cache_key( 'https://example.com/root/' ) . '.html';
		$this->assertTrue( copy( $other, $root ) );
		$this->set_mtime( $root, $now - 100 );
		$tmp = $newest . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- An unfinished write beside the local cache files.
		$this->assertSame( 4096, file_put_contents( $tmp, str_repeat( 'x', 4096 ) ) );

		$size = filesize( $newest );
		$this->set_budget( 7, $size );

		$dry = extrachill_cache_gc(
			array(
				'file_limit' => 1,
				'dry_run'    => true,
			)
		);
		$this->assertSame( 2, $dry['deleted'] );
		$this->assertSame( 2 * $size, $dry['bytes'] );
		$this->assertFileExists( $oldest );
		$this->assertFileExists( $middle );

		$stats = extrachill_cache_gc( array( 'file_limit' => 1 ) );
		$this->assertSame( $dry, $stats );
		$this->assertSame( 1, $stats['examined'] );
		$this->assertSame( 1, $stats['partitions'][7]['files'] );
		$this->assertSame( $size, $stats['partitions'][7]['bytes'] );
		$this->assertSame( 1024, $stats['partitions'][2]['max_bytes'] );
		$this->assertSame( $size, $stats['partitions'][0]['bytes'] );
		$this->assertFileDoesNotExist( $oldest );
		$this->assertFileDoesNotExist( $middle );
		$this->assertFileExists( $newest );
		$this->assertFileExists( $other );
		$this->assertFileExists( $root );
		$this->assertFileExists( $tmp );
	}
}
