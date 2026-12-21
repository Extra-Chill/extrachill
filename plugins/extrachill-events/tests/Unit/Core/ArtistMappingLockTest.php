<?php
/**
 * Artist mapping lock: the SQLite option-row lease.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Core\ArtistMappingLock;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * @covers \ExtraChillEvents\Core\ArtistMappingLock
 */
final class ArtistMappingLockTest extends WP_UnitTestCase {

	/** Run a private lease method; the lease is plain SQL, so it runs on every engine. */
	private function lease( string $method, string $lock_name ): bool {
		$reflection = new ReflectionMethod( ArtistMappingLock::class, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( null, $lock_name );
	}

	/** The lock row, read past the object cache. */
	private function row( string $lock_name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->get_blog_prefix( get_main_site_id() ) . 'options', 'ec_events_lock_' . md5( $lock_name ) ) );
	}

	/** Write the lock row as another request would. */
	private function put_row( string $lock_name, int $expires ): string {
		global $wpdb;
		$value = maybe_serialize(
			array(
				'owner'   => 'another-request',
				'expires' => $expires,
			)
		);
		$wpdb->replace(
			$wpdb->get_blog_prefix( get_main_site_id() ) . 'options',
			array(
				'option_name'  => 'ec_events_lock_' . md5( $lock_name ),
				'option_value' => $value,
				'autoload'     => 'off',
			)
		);
		return $value;
	}

	public function test_lease_is_exclusive_until_released(): void {
		$this->assertTrue( $this->lease( 'acquire_lease', 'mapping-a' ) );
		$this->assertNotNull( $this->row( 'mapping-a' ) );

		$this->assertTrue( $this->lease( 'release_lease', 'mapping-a' ) );
		$this->assertNull( $this->row( 'mapping-a' ) );
		$this->assertTrue( $this->lease( 'acquire_lease', 'mapping-a' ) );
		$this->assertTrue( $this->lease( 'release_lease', 'mapping-a' ) );
	}

	public function test_live_lease_held_by_another_request_is_not_taken(): void {
		$theirs = $this->put_row( 'mapping-b', time() + 60 );

		$this->assertFalse( $this->lease( 'acquire_lease', 'mapping-b' ) );
		$this->assertSame( $theirs, $this->row( 'mapping-b' ) );
	}

	public function test_expired_lease_is_taken_over(): void {
		$stale = $this->put_row( 'mapping-c', time() - 1 );

		$this->assertTrue( $this->lease( 'acquire_lease', 'mapping-c' ) );
		$this->assertNotSame( $stale, $this->row( 'mapping-c' ) );
		$this->assertTrue( $this->lease( 'release_lease', 'mapping-c' ) );
	}

	public function test_release_never_deletes_a_lease_taken_over_by_another_request(): void {
		$this->assertTrue( $this->lease( 'acquire_lease', 'mapping-d' ) );
		$theirs = $this->put_row( 'mapping-d', time() + 60 );

		$this->assertFalse( $this->lease( 'release_lease', 'mapping-d' ) );
		$this->assertSame( $theirs, $this->row( 'mapping-d' ) );
	}

	public function test_sqlite_sites_lock_and_release_mappings(): void {
		global $wpdb;
		if ( ! str_contains( strtolower( get_class( $wpdb ) ), 'sqlite' ) ) {
			$this->markTestSkipped( 'Runs on the SQLite database driver.' );
		}

		$lock = ArtistMappingLock::acquire( 4242 );
		$this->assertSame( 'ec_events_artist_mapping_4242', $lock );
		$this->assertNotNull( $this->row( $lock ) );
		$busy = ArtistMappingLock::acquire( 4242 );
		$this->assertWPError( $busy );
		$this->assertSame( 'events_artist_mapping_lock_busy', $busy->get_error_code() );

		$this->assertTrue( ArtistMappingLock::release( $lock ) );
		$this->assertNull( $this->row( $lock ) );
	}
}
