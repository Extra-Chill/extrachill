<?php
/**
 * Supply posix_geteuid() where PHP has no posix extension.
 *
 * WordPress Playground's PHP is built without it, so private storage would
 * refuse every directory. Hosts with the extension keep the real function, and
 * BookingPrivateFileProviderTest covers the ownership check there.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

if ( ! function_exists( 'posix_geteuid' ) ) {
	/** Owner ID of a file this process just created. */
	function posix_geteuid(): int {
		static $owner = null;
		if ( null === $owner ) {
			$file  = tempnam( sys_get_temp_dir(), 'ec-owner-' );
			$owner = (int) fileowner( $file );
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable probe file.
		}
		return $owner;
	}
}
