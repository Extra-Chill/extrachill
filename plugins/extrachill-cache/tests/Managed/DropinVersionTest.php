<?php
/**
 * Refreshing an outdated drop-in, and replacing files atomically.
 *
 * WordPress does not load the drop-in here, as under WP-CLI, so its version constant is
 * undefined and the plugin reads the version from the file. The loaded case is covered in
 * tests/ManagedConstants.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/DropinTestCase.php';

// phpcs:disable WordPress.WP.AlternativeFunctions -- These tests compare local file handles, inodes and permissions.
final class DropinVersionTest extends DropinTestCase {

	private const BACKOFF = 'extrachill_cache_dropin_refresh_backoff';
	private const CONFIG  = "<?php\ndefine( 'WP_CACHE', false );\n";

	/** Freshly generated drop-in contents. */
	private string $current;

	/** The same drop-in stamped with the version production once kept for months. */
	private string $stale;

	public function set_up() {
		parent::set_up();
		$this->assertFalse( defined( 'EXTRACHILL_CACHE_DROPIN_VERSION' ) );
		delete_site_transient( self::BACKOFF );
		$this->remove( $this->dropin() );
		$this->assertTrue( extrachill_cache_install_dropin( false ) );
		$this->current = $this->read( $this->dropin() );
		$this->stale   = str_replace( $this->version_line( EXTRACHILL_CACHE_VERSION ), $this->version_line( '0.2.0' ), $this->current );
	}

	public function test_the_dropin_declares_the_plugin_version_it_came_from(): void {
		$this->assertStringContainsString( $this->version_line( EXTRACHILL_CACHE_VERSION ), $this->current );
		$this->assertNotSame( $this->current, $this->stale );
	}

	public function test_a_current_dropin_is_left_alone(): void {
		$old_time = time() - HOUR_IN_SECONDS;
		touch( $this->dropin(), $old_time );
		clearstatcache( true, $this->dropin() );
		$old_inode = fileinode( $this->dropin() );

		extrachill_cache_maybe_refresh_dropin();

		clearstatcache( true, $this->dropin() );
		$this->assertSame( $old_time, filemtime( $this->dropin() ) );
		$this->assertSame( $old_inode, fileinode( $this->dropin() ) );
		$this->assertSame( $this->current, $this->read( $this->dropin() ) );
	}

	public function test_a_stale_dropin_is_replaced_atomically(): void {
		$this->write( $this->config(), self::CONFIG );
		$this->write( $this->dropin(), $this->stale );
		chmod( $this->dropin(), 0640 );
		$reader = fopen( $this->dropin(), 'rb' );

		extrachill_cache_maybe_refresh_dropin();

		$this->assertSame( $this->current, $this->read( $this->dropin() ) );
		$this->assertSame( self::CONFIG, $this->read( $this->config() ), 'Only activation may change WP_CACHE.' );
		$this->assertSame( $this->stale, stream_get_contents( $reader ), 'An open reader keeps the complete old file.' );
		fclose( $reader );
		$this->assert_permissions( 0640, $this->dropin() );
		$this->assert_no_temporary_files();
	}

	public function test_a_missing_dropin_is_installed(): void {
		$this->remove( $this->dropin() );

		extrachill_cache_maybe_refresh_dropin();

		$this->assertSame( $this->current, $this->read( $this->dropin() ) );
		$this->assert_no_temporary_files();
	}

	public function test_a_failed_rename_keeps_the_target_and_cleans_up(): void {
		$blocked = WP_CONTENT_DIR . '/blocked';
		mkdir( $blocked );

		try {
			$this->assertFalse( extrachill_cache_atomic_write( $blocked, 'replacement' ) );
			$this->assertDirectoryExists( $blocked );
			$this->assert_no_temporary_files();
		} finally {
			rmdir( $blocked );
		}
	}

	public function test_a_missing_directory_is_rejected(): void {
		$this->assertFalse( extrachill_cache_atomic_write( WP_CONTENT_DIR . '/missing/file.php', 'replacement' ) );
		$this->assert_no_temporary_files();
	}

	public function test_another_plugins_dropin_is_never_overwritten(): void {
		$foreign = "<?php\n// Breeze generated drop-in\n";
		$this->write( $this->dropin(), $foreign );

		$this->assertFalse( extrachill_cache_install_dropin( false ) );
		$this->assertSame( $foreign, $this->read( $this->dropin() ) );
	}

	public function test_a_failed_refresh_is_not_retried_on_every_request(): void {
		$this->write( $this->dropin(), "<?php\n// Breeze generated drop-in\n" );
		$this->assertFalse( get_site_transient( self::BACKOFF ) );

		extrachill_cache_maybe_refresh_dropin();

		$this->assertNotFalse( get_site_transient( self::BACKOFF ) );
		$this->write( $this->dropin(), $this->stale );
		extrachill_cache_maybe_refresh_dropin();
		$this->assertSame( $this->stale, $this->read( $this->dropin() ) );
	}

	public function test_enabling_wp_cache_replaces_the_config_atomically(): void {
		$this->write( $this->config(), self::CONFIG );
		chmod( $this->config(), 0600 );
		$reader = fopen( $this->config(), 'rb' );

		$this->assertTrue( extrachill_cache_set_wp_cache_constant( true ) );

		$this->assertSame( $this->enabled_config(), $this->read( $this->config() ) );
		$this->assertSame( self::CONFIG, stream_get_contents( $reader ), 'An open reader keeps the complete old file.' );
		fclose( $reader );
		$this->assert_permissions( 0600, $this->config() );
		$this->assert_no_temporary_files( ABSPATH );
	}

	public function test_enabling_wp_cache_keeps_a_symlinked_config(): void {
		$target = WP_CONTENT_DIR . '/real-config.php';
		$this->write( $target, self::CONFIG );
		$this->remove( $this->config() );

		try {
			$this->assertTrue( symlink( $target, $this->config() ) );
			$this->assertTrue( extrachill_cache_set_wp_cache_constant( true ) );

			$this->assertTrue( is_link( $this->config() ) );
			$this->assertSame( $this->enabled_config(), $this->read( $target ) );
			$this->assert_no_temporary_files();
			$this->assert_no_temporary_files( ABSPATH );
		} finally {
			$this->remove( $this->config() );
			$this->remove( $target );
		}
	}

	private function version_line( string $version ): string {
		return "define( 'EXTRACHILL_CACHE_DROPIN_VERSION', '{$version}' )";
	}

	private function enabled_config(): string {
		return str_replace( 'false', 'true', self::CONFIG );
	}

	private function assert_permissions( int $expected, string $path ): void {
		clearstatcache( true, $path );
		$this->assertSame( $expected, fileperms( $path ) & 0777 );
	}

	private function assert_no_temporary_files( string $directory = WP_CONTENT_DIR ): void {
		$this->assertSame( array(), glob( rtrim( $directory, '/' ) . '/.extrachill-cache-*' ) );
	}
}
