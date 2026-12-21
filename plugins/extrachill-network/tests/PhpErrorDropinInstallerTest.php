<?php
/**
 * Tests for installing the branded fatal-error drop-in.
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Tests create and inspect local filesystem fixtures directly.
class PhpErrorDropinInstallerTest extends WP_UnitTestCase {

	private const BACKOFF = 'extrachill_network_php_error_refresh_backoff';

	private string $directory;
	private string $path;

	public function set_up() {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/inc/dropins/php-error-installer.php';

		$this->directory = sys_get_temp_dir() . '/ec-php-error-' . wp_generate_uuid4();
		$this->assertTrue( mkdir( $this->directory ) );
		$this->path = $this->directory . '/php-error.php';

		delete_site_transient( self::BACKOFF );
		add_filter( 'extrachill_network_php_error_dropin_path', array( $this, 'dropin_path' ) );
	}

	public function tear_down() {
		remove_filter( 'extrachill_network_php_error_dropin_path', array( $this, 'dropin_path' ) );
		delete_site_transient( self::BACKOFF );
		if ( is_file( $this->path ) ) {
			unlink( $this->path );
		}
		if ( dirname( $this->path ) !== $this->directory && is_dir( dirname( $this->path ) ) ) {
			rmdir( dirname( $this->path ) );
		}
		rmdir( $this->directory );
		parent::tear_down();
	}

	public function dropin_path(): string {
		return $this->path;
	}

	private function assert_installed_dropin(): void {
		$this->assertFileExists( $this->path );
		$contents = file_get_contents( $this->path );
		$this->assertStringContainsString( 'Managed by Extra Chill Network.', $contents );
		$this->assertStringContainsString( "define( 'EXTRACHILL_NETWORK_PHP_ERROR_VERSION', '" . EXTRACHILL_NETWORK_VERSION . "' );", $contents );
		$this->assertStringContainsString( '<h1>Something went wrong</h1>', $contents );
	}

	public function test_installs_when_missing(): void {
		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assert_installed_dropin();
	}

	public function test_adopts_the_unmanaged_legacy_page(): void {
		file_put_contents( $this->path, "<?php\n/**\n * Extra Chill — Custom Fatal Error Page\n */\n" );

		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assert_installed_dropin();
	}

	public function test_refreshes_an_owned_copy_with_version_drift(): void {
		file_put_contents( $this->path, "<?php\n/**\n * Managed by Extra Chill Network.\n */\ndefine( 'EXTRACHILL_NETWORK_PHP_ERROR_VERSION', '0.0.0' );\n" );

		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assert_installed_dropin();
		$this->assertStringNotContainsString( '0.0.0', file_get_contents( $this->path ) );
	}

	public function test_does_not_rewrite_the_current_dropin(): void {
		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assert_installed_dropin();
		$modified = time() - HOUR_IN_SECONDS;
		$this->assertTrue( touch( $this->path, $modified ) );

		extrachill_network_maybe_refresh_php_error_dropin();
		clearstatcache( true, $this->path );
		$this->assertSame( $modified, filemtime( $this->path ) );
	}

	public function test_leaves_a_foreign_dropin_untouched(): void {
		$foreign = '<?php echo "A different fatal-error page";';
		file_put_contents( $this->path, $foreign );

		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assertSame( $foreign, file_get_contents( $this->path ) );
		$this->assertFalse( get_site_transient( self::BACKOFF ) );
	}

	public function test_backs_off_after_a_write_failure(): void {
		// A missing parent forces the write to fail even for a privileged test user.
		$this->path        = $this->directory . '/missing/php-error.php';
		$expiration        = null;
		$record_expiration = static function ( $seconds ) use ( &$expiration ) {
			$expiration = $seconds;
			return $seconds;
		};
		add_filter( 'expiration_of_site_transient_' . self::BACKOFF, $record_expiration );
		try {
			extrachill_network_maybe_refresh_php_error_dropin();
		} finally {
			remove_filter( 'expiration_of_site_transient_' . self::BACKOFF, $record_expiration );
		}
		$this->assertFileDoesNotExist( $this->path );
		$this->assertNotFalse( get_site_transient( self::BACKOFF ) );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $expiration );

		$this->assertTrue( mkdir( dirname( $this->path ) ) );
		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assertFileDoesNotExist( $this->path );

		delete_site_transient( self::BACKOFF );
		extrachill_network_maybe_refresh_php_error_dropin();
		$this->assert_installed_dropin();
	}
}
