<?php
/**
 * How pages are stored on disk, and cleanup of expired pages before budget eviction.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Reads and writes local cache files natively, in the serialized format the drop-in uses.
final class CacheFootprintTest extends CacheTestCase {

	public function test_compressed_body_round_trips_with_original_headers(): void {
		$key     = extrachill_cache_key( 'https://example.com/events/' );
		$body    = '<html>' . str_repeat( '<p>Events &amp; Artists</p>', 5000 ) . '</html>';
		$headers = array(
			array(
				'name'  => 'Content-Type',
				'value' => 'text/html; charset=UTF-8',
			),
		);
		$expires = time() + 60;

		$this->assertTrue( extrachill_cache_write( $key, $body, $headers, 7, $expires ) );
		$path   = extrachill_cache_file_path( $key, 7 );
		$stored = unserialize( file_get_contents( $path ), array( 'allowed_classes' => false ) );
		$this->assertSame( 'gzip', $stored['body_encoding'] );
		$this->assertLessThan( strlen( $body ) / 10, filesize( $path ) );
		$this->assertSame( $expires, extrachill_cache_file_expires( $path ) );
		$this->assertSame(
			array(
				'expires' => $expires,
				'body'    => $body,
				'headers' => $headers,
			),
			extrachill_cache_read( $key, 7 )
		);
	}

	public function test_write_can_store_a_plain_body(): void {
		$key  = extrachill_cache_key( 'https://example.com/tiny/' );
		$body = '<p>Tiny</p>';

		$this->assertTrue( extrachill_cache_write( $key, $body, array(), 7 ) );
		$stored = unserialize( file_get_contents( extrachill_cache_file_path( $key, 7 ) ), array( 'allowed_classes' => false ) );
		$this->assertSame(
			array(
				'body'    => $body,
				'headers' => array(),
			),
			$stored
		);
		$this->assertSame( $stored, extrachill_cache_read( $key, 7 ) );
	}

	public function test_legacy_entry_is_served_unchanged(): void {
		$key     = extrachill_cache_key( 'https://example.com/legacy/' );
		$payload = array(
			'body'    => '<p>Legacy</p>',
			'headers' => array( 'Content-Type: text/html' ),
		);

		$this->assertTrue( wp_mkdir_p( extrachill_cache_blog_dir( 7 ) ) );
		$this->assertNotFalse( file_put_contents( extrachill_cache_file_path( $key, 7 ), serialize( $payload ) ) );
		$this->assertSame( $payload, extrachill_cache_read( $key, 7 ) );
	}

	public function test_ttl_cleanup_takes_precedence_over_budget_eviction(): void {
		$now     = time();
		$fresh   = $this->write_entry( 'fresh', 7, $now - 120 );
		$expired = $this->write_entry( 'expired', 7, $now - 10, $now - 5 );
		$old     = $this->write_entry( 'old', 7, $now - EXTRACHILL_CACHE_TTL - 5, $now + 600 );
		$this->set_budget( 7, filesize( $fresh ) );

		$dry = extrachill_cache_gc( array( 'dry_run' => true ) );
		$this->assertSame( 2, $dry['deleted'] );
		$this->assertSame( filesize( $old ) + filesize( $expired ), $dry['bytes'] );
		$this->assertFileExists( $expired );
		$this->assertFileExists( $old );

		$this->assertSame( $dry, extrachill_cache_gc() );
		$this->assertFileDoesNotExist( $expired );
		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $fresh );
	}
}
