<?php
/**
 * Minimal wp_get_image_editor() stub recording resizes in $GLOBALS['ec_test']['image_editor'].
 *
 * Set `$GLOBALS['ec_test']['image_editor_error']` to make loading fail.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/class-ec-test-image-editor.php';

if ( ! function_exists( 'wp_get_image_editor' ) ) {
	function wp_get_image_editor( $path ) {
		if ( ! empty( $GLOBALS['ec_test']['image_editor_error'] ) ) {
			return new WP_Error( 'image_no_editor', 'No editor could be selected.' );
		}
		return is_file( $path ) ? new EC_Test_Image_Editor( $path ) : new WP_Error( 'error_loading_image', 'File does not exist.' );
	}
}
