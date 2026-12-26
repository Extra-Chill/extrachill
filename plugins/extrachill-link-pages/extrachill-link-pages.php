<?php
/**
 * Plugin Name: Extra Chill Link Pages
 * Plugin URI: https://extrachill.com
 * Description: Owner-neutral Link Page storage and operation runtime for the Extra Chill network.
 * Version: 0.37.10
 * Author: Extra Chill
 * Author URI: https://extrachill.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: extrachill-link-pages
 * Requires at least: 6.5
 * Requires PHP: 8.4
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

defined( 'EXTRACHILL_LINK_PAGES_VERSION' ) || define( 'EXTRACHILL_LINK_PAGES_VERSION', '0.37.10' );
defined( 'EXTRACHILL_LINK_PAGES_PLUGIN_FILE' ) || define( 'EXTRACHILL_LINK_PAGES_PLUGIN_FILE', __FILE__ );
defined( 'EXTRACHILL_LINK_PAGES_PLUGIN_DIR' ) || define( 'EXTRACHILL_LINK_PAGES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
defined( 'EXTRACHILL_LINK_PAGES_PLUGIN_BASENAME' ) || define( 'EXTRACHILL_LINK_PAGES_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
defined( 'EC_LINK_PAGE_OWNER_META_KEY' ) || define( 'EC_LINK_PAGE_OWNER_META_KEY', '_ec_link_page_owner_reference' );

/**
 * Record the first runtime failure for operators and integrations.
 *
 * @param WP_Error $error Runtime failure.
 * @return WP_Error
 */
function ec_record_link_pages_runtime_error( $error ) {
	if ( ! isset( $GLOBALS['ec_link_pages_runtime_error'] ) ) {
		$GLOBALS['ec_link_pages_runtime_error'] = $error;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Boot failures need an operator-visible server log before admin hooks run.
		error_log( 'Extra Chill Link Pages: ' . $error->get_error_message() );
		do_action( 'ec_link_pages_runtime_error', $error );
	}
	return $error;
}

require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/post-type.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/owner-reference.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/operations.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/storage.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/public-runtime.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/edit-entry.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/public-projections.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/social-types.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/fonts.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/section-sources.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/tabs.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/feed-sections.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/tab-abilities.php';

// Platform feed providers extend the generic API rather than defining it.
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/integrations/platform-feeds.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/feed-ingestion.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/managed-qr/codes.php';

// Owner-definition engine: owner plugins extend it instead of hand-wiring providers.
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/class-owned-link-pages.php';
require_once EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'inc/editor-preview.php';

/**
 * Answer deployed consumers that still ask whether Link Pages is valid.
 *
 * Plugins deploy one after another, so older versions may run beside this one.
 *
 * @removal-condition Remove once the Artist Platform and Events versions that stopped calling them are live (#2765).
 *
 * @param bool $check_readiness Unused.
 * @return true
 */
function ec_validate_link_pages_runtime( $check_readiness = true ) {
	unset( $check_readiness );
	return true;
}

/**
 * Answer deployed consumers that still ask whether Link Pages is ready.
 *
 * @removal-condition Remove once the Artist Platform and Events versions that stopped calling them are live (#2765).
 *
 * @return true
 */
function ec_link_pages_runtime_ready() {
	return true;
}

/** Display the stored runtime failure to administrators. */
function ec_link_pages_runtime_error_notice() {
	$error = $GLOBALS['ec_link_pages_runtime_error'] ?? null;
	if ( is_wp_error( $error ) ) {
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error->get_error_message() ) );
	}
}

/** Register the portable editor block and public asset handle. */
function ec_register_link_page_editor() {
	$block = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'build/editor';
	if ( ! file_exists( $block . '/block.json' ) || ! file_exists( $block . '/index.asset.php' ) ) {
		return;
	}
	if ( class_exists( 'WP_Block_Type_Registry' ) && WP_Block_Type_Registry::get_instance()->is_registered( 'extrachill/link-page-editor' ) ) {
		return;
	}
	register_block_type( $block );
}

/** Whether consumers can safely embed the portable editor. */
function ec_link_page_editor_is_available() {
	return wp_script_is( 'extrachill-link-page-editor-view-script', 'registered' );
}

/** Enqueue the portable editor for an owning-platform mount point. */
function ec_enqueue_link_page_editor() {
	if ( ! ec_link_page_editor_is_available() ) {
		return false;
	}
	if ( function_exists( 'ec_register_link_page_public_styles' ) ) {
		ec_register_link_page_public_styles();
		wp_enqueue_style( 'extrch-font-awesome' );
	}
	wp_enqueue_script( 'wp-api-fetch' );
	wp_enqueue_script( 'extrachill-link-page-editor-view-script' );
	wp_enqueue_style( 'extrachill-link-page-editor-style' );
	return true;
}

add_action( 'init', 'ec_register_link_page_post_type_if_ready', 5 );
add_action( 'init', 'ec_register_link_page_editor', 20 );
add_action( 'wp_initialize_site', 'ec_initialize_link_pages_site', 200, 2 );
add_action( 'wp_loaded', 'ec_flush_queued_link_pages_sites', 200 );
add_action( 'admin_notices', 'ec_link_pages_runtime_error_notice' );
add_action( 'network_admin_notices', 'ec_link_pages_runtime_error_notice' );
register_activation_hook( __FILE__, 'ec_activate_link_pages' );
register_deactivation_hook( __FILE__, 'ec_deactivate_link_pages' );
