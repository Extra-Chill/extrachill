<?php
/**
 * Configure the shared dashboard on private Link Page routes.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Enqueue the existing dashboard bundle in per-page mode. */
function extrachill_analytics_mount_link_page_dashboard( $mount, $link_page_id ) {
	if ( ! is_user_logged_in() || ! function_exists( 'ec_get_link_page_public_url' ) ) {
		return $mount;
	}
	$bundle = 'extrachill-artist-platform/build/blocks/artist-analytics/';
	$file   = WP_PLUGIN_DIR . '/' . $bundle . 'view.asset.php';
	if ( ! is_readable( $file ) ) {
		return $mount;
	}
	$config = apply_filters(
		'ec_link_page_analytics_dashboard_config',
		array(
			'endpoint'    => rest_url( 'wp-abilities/v1/abilities/extrachill/get-link-page-analytics/run' ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'linkPageId'  => $link_page_id,
			'linkPageUrl' => ec_get_link_page_public_url( $link_page_id ),
		),
		$link_page_id
	);
	$asset  = require $file;
	$handle = 'extrachill-link-page-analytics';
	wp_enqueue_style( 'extrachill-analytics-date-range' );
	wp_enqueue_style( $handle, plugins_url( $bundle . 'style-index.css' ), array(), $asset['version'] );
	wp_enqueue_script( $handle, plugins_url( $bundle . 'view.js' ), array_unique( array_merge( $asset['dependencies'], array( 'extrachill-analytics-chart', 'extrachill-analytics-date-range' ) ) ), $asset['version'], true );
	wp_add_inline_script( $handle, 'window.ecLinkPageAnalyticsConfig = ' . wp_json_encode( $config, JSON_HEX_TAG ) . ';', 'before' );
	return 'ec-link-page-analytics-root';
}
add_filter( 'ec_link_page_analytics_mount', 'extrachill_analytics_mount_link_page_dashboard', 10, 2 );
