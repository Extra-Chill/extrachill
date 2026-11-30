<?php
/**
 * Load the theme's extrachill_ui_dropdown() renderer for standalone tests.
 *
 * The network dropdown renders through the theme-owned `extrachill/ui`
 * dropdown piece. Standalone tests load the real renderer from the monorepo
 * with minimal WordPress doubles, so the plugin's markup contract is checked
 * against the markup the theme actually emits.
 *
 * Callers must define esc_attr() before requiring this file.
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable -- WordPress standalone doubles intentionally share one file.

if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return dirname( __DIR__, 4 ) . '/themes/extrachill'; }
}
if ( ! function_exists( 'get_template_directory_uri' ) ) {
	function get_template_directory_uri() { return 'https://example.org/theme'; }
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
}
if ( ! function_exists( 'wp_register_script_module' ) ) {
	function wp_register_script_module( $id, $src, $deps = array(), $version = false ) {}
}
if ( ! function_exists( 'wp_enqueue_script_module' ) ) {
	function wp_enqueue_script_module( $id ) { $GLOBALS['theme_ui_enqueued_modules'][] = $id; }
}
if ( ! function_exists( 'wp_interactivity_data_wp_context' ) ) {
	function wp_interactivity_data_wp_context( array $context ) { return "data-wp-context='" . json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP ) . "'"; }
}
if ( ! function_exists( 'wp_interactivity_process_directives' ) ) {
	function wp_interactivity_process_directives( $html ) { return $html; }
}

require_once dirname( __DIR__, 4 ) . '/themes/extrachill/inc/components/ui.php';
require_once dirname( __DIR__, 4 ) . '/themes/extrachill/inc/components/ui-dropdown.php';
