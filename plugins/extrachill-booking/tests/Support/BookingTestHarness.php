<?php
/**
 * WordPress stand-ins for the host-run private file provider tests.
 *
 * Everything else about bookings is tested on real WordPress in tests/MySQLIntegration.
 *
 * @package ExtraChillEvents\Tests
 */

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value ); }
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $value ) {
		$value = basename( (string) $value );
		return preg_replace( '/[^A-Za-z0-9._-]/', '-', $value ); }
}
if ( ! function_exists( 'wp_check_filetype' ) ) {
	function wp_check_filetype( $filename, $mimes = null ) {
		$mimes = $mimes ? $mimes : array();
		foreach ( $mimes as $extensions => $mime ) {
			if ( preg_match( '/\.(' . $extensions . ')$/i', $filename, $match ) ) {
				return array(
					'ext'  => strtolower( $match[1] ),
					'type' => $mime,
				);
			}
		}
		return array(
			'ext'  => false,
			'type' => false,
		);
	}
}
if ( ! function_exists( 'wp_max_upload_size' ) ) {
	function wp_max_upload_size() {
		return $GLOBALS['ec_artist_test']['max_upload_size'] ?? 2 * 1024 * 1024;
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		return array(
			'basedir' => $GLOBALS['ec_artist_test']['uploads_basedir'] ?? ABSPATH . 'uploads',
		);
	}
}
if ( ! function_exists( 'wp_is_uuid' ) ) {
	function wp_is_uuid( $uuid, $version = null ) {
		$pattern = null === $version ? '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i' : '/^[0-9a-f]{8}-[0-9a-f]{4}-' . (int) $version . '[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
		return 1 === preg_match( $pattern, (string) $uuid );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/Core/BookingPrivateFileProvider.php';
require_once dirname( __DIR__, 2 ) . '/inc/Core/LocalBookingPrivateFileProvider.php';
require_once dirname( __DIR__, 2 ) . '/inc/Core/BookingAttachmentPolicy.php';
