<?php
/**
 * Plugin Name: Extra Chill News Wire
 * Description: News Wire and Festival Wire post types for music news coverage with fast-loading archives and template overrides.
 * Version: 0.10.1
 * Requires PHP: 8.4
 * Requires Plugins: data-machine
 * Author: Chris Huber
 * Text Domain: extrachill
 * Domain Path: /languages
 *
 * @package ExtraChillNewsWire
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FESTIVAL_WIRE_PLUGIN_DIR', plugin_dir_path(__FILE__) );
define( 'FESTIVAL_WIRE_INCLUDE_DIR', FESTIVAL_WIRE_PLUGIN_DIR . 'includes/' );
define( 'FESTIVAL_WIRE_TEMPLATE_DIR', FESTIVAL_WIRE_PLUGIN_DIR . 'templates/' );

require_once __DIR__ . '/contract.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/post-types.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'festival-wire-post-type.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'news-wire-post-type.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'news-wire-meta.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'festival-wire-query-filters.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'classification.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'festival-metadata.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'entity-notifications.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'recent-activity-ability.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'stories-abilities.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'pulse/snapshots.php';
register_deactivation_hook( __FILE__, 'ExtraChill\\NewsWire\\Pulse\\unschedule_snapshot' );
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'theme-integration.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/breadcrumbs.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/post-meta.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/festival-term-meta.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/festival-hub-header.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/network-bridge.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'core/redirects.php';
require_once FESTIVAL_WIRE_INCLUDE_DIR . 'migration/register.php';

function enqueue_festival_wire_assets() {
	global $wp_query;

	$wire_site_url = ec_get_site_url( 'wire' );

	// Archive pages: Load CSS and JS
	if ( is_post_type_archive( ec_news_wire_post_types() ) || ( $wire_site_url && ( is_front_page() || is_home() ) && untrailingslashit( home_url() ) === untrailingslashit( $wire_site_url ) ) ) {

		// Main Festival Wire CSS
		$css_file_path = plugin_dir_path(__FILE__) . 'assets/festival-wire.css';
		$css_file_uri  = plugin_dir_url(__FILE__) . 'assets/festival-wire.css';
		if ( file_exists( $css_file_path ) ) {
			wp_enqueue_style(
				'extrachill-festival-wire',
				$css_file_uri,
				array( 'extrachill-root', 'extrachill-style' ),
				(string) filemtime( $css_file_path )
			);
		}

		// Festival Wire JavaScript (filters and FAQ accordion).
		// Distinct handle from the stylesheet; the script is a self-contained
		// IIFE with no JavaScript dependencies, so it declares none. The theme
		// handles extrachill-root / extrachill-style are stylesheet handles and
		// must never be passed as script dependencies.
		$js_file_path = plugin_dir_path(__FILE__) . 'assets/festival-wire.js';
		$js_file_uri  = plugin_dir_url(__FILE__) . 'assets/festival-wire.js';
		if ( file_exists( $js_file_path ) ) {
			wp_enqueue_script(
				'extrachill-festival-wire-script',
				$js_file_uri,
				array(),
				(string) filemtime( $js_file_path ),
				true
			);
		}
	} elseif ( is_singular( ec_news_wire_post_types() ) ) {
		// Single pages: Load CSS only
		$css_file_path = plugin_dir_path(__FILE__) . 'assets/festival-wire.css';
		$css_file_uri  = plugin_dir_url(__FILE__) . 'assets/festival-wire.css';
		if ( file_exists( $css_file_path ) ) {
			wp_enqueue_style(
				'extrachill-festival-wire',
				$css_file_uri,
				array(),
				(string) filemtime( $css_file_path )
			);
		}
	}
}
add_action( 'wp_enqueue_scripts', 'enqueue_festival_wire_assets' );

add_filter( 'extrachill_template_archive', 'ec_news_wire_override_archive_template' );
add_filter( 'extrachill_template_single_post', 'ec_news_wire_override_single_template' );
add_action( 'extrachill_homepage_content', 'ec_news_wire_render_wire_hub_homepage' );

/**
 * Override archive template for News Wire post types
 *
 * @param string $template Default template path from theme
 * @return string Template path to use
 */
function ec_news_wire_override_archive_template( $template ) {
	if ( is_post_type_archive( ec_news_wire_post_types() ) ) {
		return FESTIVAL_WIRE_TEMPLATE_DIR . 'archive-festival_wire.php';
	}
	return $template;
}

/**
 * Override single template for News Wire post types
 *
 * @param string $template Default template path from theme
 * @return string Template path to use
 */
function ec_news_wire_override_single_template( $template ) {
	if ( is_singular( ec_news_wire_post_types() ) ) {
		return FESTIVAL_WIRE_TEMPLATE_DIR . 'single-festival_wire.php';
	}
	return $template;
}

function ec_news_wire_render_wire_hub_homepage() {
	if ( ! is_front_page() && ! is_home() ) {
		return;
	}

	$wire_site_url = ec_get_site_url( 'wire' );
	if ( ! $wire_site_url || untrailingslashit( home_url() ) !== untrailingslashit( $wire_site_url ) ) {
		return;
	}

	require FESTIVAL_WIRE_TEMPLATE_DIR . 'home-wire.php';
}
