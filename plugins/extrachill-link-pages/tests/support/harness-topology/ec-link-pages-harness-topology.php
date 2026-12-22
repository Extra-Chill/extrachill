<?php
/**
 * Plugin Name: Extra Chill Link Pages Harness Topology
 * Description: Test-only must-use plugin. Creates the canonical network sites before WP Codebox activates plugins.
 *
 * Link Pages refuses network activation until its storage site exists, and
 * production resolves sites by fixed IDs that wp_insert_site() cannot assign,
 * so the rows are inserted directly and core installs each site.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$seeded = false;
	$seed   = static function () use ( &$seeded ): void {
		global $wpdb;
		if ( $seeded || ! is_multisite() || ! defined( 'WP_DEFAULT_THEME' ) ) {
			return;
		}
		$suppressed = $wpdb->suppress_errors();
		$network    = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->site} LIMIT 1" );
		$wpdb->suppress_errors( $suppressed );
		if ( ! $network ) {
			return;
		}
		$seeded = true;
		$sites  = array(
			1  => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			4  => 'artist.extrachill.com',
			7  => 'events.extrachill.com',
			13 => 'extrachill.link',
		);
		foreach ( $sites as $blog_id => $domain ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = %d", $blog_id ) ) ) {
				continue;
			}
			$now = current_time( 'mysql', true );
			$wpdb->insert(
				$wpdb->blogs,
				array(
					'blog_id'      => $blog_id,
					'site_id'      => $network,
					'domain'       => $domain,
					'path'         => '/',
					'registered'   => $now,
					'last_updated' => $now,
					'public'       => 1,
				)
			);
			clean_blog_cache( $blog_id );
			if ( 1 === $blog_id ) {
				continue; // The primary site already has its tables.
			}
			switch_to_blog( $blog_id );
			install_blog( $blog_id, $domain );
			update_option( 'home', 'https://' . $domain );
			update_option( 'siteurl', 'https://' . $domain );
			restore_current_blog();
			clean_blog_cache( $blog_id );
		}
	};

	// Recipe steps load this as an ordinary must-use plugin; the managed PHPUnit
	// bootstrap loads it mid-install and only fires activation hooks.
	$seed();
	add_action( 'init', $seed, -1000 );
	add_action(
		'all',
		static function ( $hook_name ) use ( $seed ): void {
			if ( is_string( $hook_name ) && str_starts_with( $hook_name, 'activate_' ) ) {
				$seed();
			}
		}
	);
} )();

// The core test library unhooks core's ability categories at priority 10, but
// plugin abilities register into them, as they do in production.
if ( function_exists( 'wp_register_core_ability_categories' ) ) {
	add_action( 'wp_abilities_api_categories_init', 'wp_register_core_ability_categories', 11 );
}
