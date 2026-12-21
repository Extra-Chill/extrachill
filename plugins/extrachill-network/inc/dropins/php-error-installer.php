<?php
/**
 * Install and refresh the network's branded fatal-error drop-in.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Install the missing drop-in or bring an owned copy up to the plugin version.
 *
 * @return void
 */
function extrachill_network_maybe_refresh_php_error_dropin() {
	/**
	 * Filter the local path to the fatal-error drop-in.
	 *
	 * @param string $path Absolute target path, normally in wp-content.
	 */
	$path = apply_filters( 'extrachill_network_php_error_dropin_path', WP_CONTENT_DIR . '/php-error.php' );

	// Don't follow symlinks or read directories, pipes, or other special files.
	$is_file = is_file( $path );
	if ( is_link( $path ) || ( ! $is_file && file_exists( $path ) ) ) {
		return;
	}

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generate a PHP string literal for the version stamp, not debug output.
	$stamp = "define( 'EXTRACHILL_NETWORK_PHP_ERROR_VERSION', " . var_export( EXTRACHILL_NETWORK_VERSION, true ) . ' );';

	// Unlike advanced-cache.php, php-error.php isn't loaded on healthy requests.
	// Inspect it as text without running any PHP from the existing file.
	if ( $is_file ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native read of a local drop-in; unreadable files are left alone.
		$existing = @file_get_contents( $path );
		if ( false === $existing ) {
			return;
		}

		$managed = str_contains( $existing, ' * Managed by Extra Chill Network.' );
		if ( $managed && str_contains( $existing, "\n" . $stamp . "\n" ) ) {
			return;
		}
		if ( ! $managed && ! preg_match( '/^ \* Extra Chill — Custom Fatal Error Page\r?$/m', $existing ) ) {
			return;
		}
	}

	$backoff = 'extrachill_network_php_error_refresh_backoff';
	if ( get_site_transient( $backoff ) ) {
		return;
	}

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the bundled local template; a read failure also triggers backoff.
	$template = @file_get_contents( __DIR__ . '/php-error-template.php' );
	if ( false !== $template ) {
		$contents = str_replace( "define( 'EXTRACHILL_NETWORK_PHP_ERROR_VERSION', '__PLUGIN_VERSION__' );", $stamp, $template, $replacements );
		if ( 1 === $replacements && extrachill_network_write_php_error_dropin( $path, $contents ) ) {
			return;
		}
	}

	set_site_transient( $backoff, 1, 5 * MINUTE_IN_SECONDS );
}

/**
 * Atomically replace the drop-in so WordPress never sees a partial page.
 *
 * @param string $path     Destination path.
 * @param string $contents Complete file contents.
 * @return bool Whether the file was installed.
 */
function extrachill_network_write_php_error_dropin( $path, $contents ) {
	$directory = dirname( $path );
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Same-directory atomic replacement uses native local filesystem calls. Failures are handled by the caller.
	$temp = @tempnam( $directory, '.extrachill-network-' );
	if ( false === $temp ) {
		return false;
	}

	// tempnam() can fall back to the system temp directory. Don't rename across filesystems.
	if ( realpath( dirname( $temp ) ) !== realpath( $directory ) ) {
		@unlink( $temp );
		return false;
	}

	$mode = file_exists( $path ) ? @fileperms( $path ) : ( 0666 & ~umask() );
	if ( strlen( $contents ) !== @file_put_contents( $temp, $contents, LOCK_EX )
		|| false === $mode
		|| ! @chmod( $temp, $mode & 0777 )
		|| ! @rename( $temp, $path ) ) {
		@unlink( $temp );
		return false;
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions

	return true;
}
