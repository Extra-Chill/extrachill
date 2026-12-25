<?php
/**
 * Report the sandbox's PHP user as the owner of the files it creates.
 *
 * WordPress Playground gives new files a different owner ID than
 * posix_geteuid() returns, so private storage would refuse its own directory.
 * BookingPrivateFileProviderTest covers the ownership check on a real file system.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

namespace ExtraChillEvents\Core;

if ( ! function_exists( __NAMESPACE__ . '\posix_geteuid' ) ) {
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
