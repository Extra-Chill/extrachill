<?php
/**
 * Site contract registry: self-published REST-visible ability names.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve an ability by name, preferring a local registration.
 *
 * @param string $ability_name Fully-qualified ability name.
 * @return string|null Site key, or null when local, unknown or ambiguous.
 */
function ec_get_ability_site_affinity( string $ability_name ): ?string {
	if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name ) ) {
		return null;
	}

	$owners = ec_get_network_ability_owner_index()[ $ability_name ] ?? array();
	return 1 === count( $owners ) ? array_key_first( $owners ) : null;
}

/** @return array<string,string> Ability name => site key, omitting ambiguous ownership. */
function ec_get_network_abilities(): array {
	$resolved = array();
	foreach ( ec_get_network_ability_owner_index() as $name => $owners ) {
		if ( 1 === count( $owners ) ) {
			$resolved[ $name ] = array_key_first( $owners );
		}
	}
	return $resolved;
}

/** @return array<string,array<string,bool>> Ability name => {site_key => true}. */
function ec_get_network_ability_owner_index(): array {
	$owners   = array();
	$blog_ids = is_multisite() ? ec_get_all_site_ids() : array( get_current_blog_id() );
	foreach ( $blog_ids as $blog_id ) {
		$site_key = ec_get_blog_slug_by_id( (int) $blog_id );
		if ( null === $site_key ) {
			continue;
		}

		$publication = get_site_option( 'ec_site_abilities_' . $site_key );
		foreach ( $publication['names'] ?? array() as $name ) {
			$owners[ $name ][ $site_key ] = true;
		}
	}
	return $owners;
}

/**
 * Publish from this site's real bootstrap, never from a switched context.
 *
 * Each site owns a separate network option so concurrent publications from
 * different sites cannot overwrite each other. The name hash also detects
 * changes from external plugins and deployments outside the WP upgrader.
 */
function ec_publish_site_abilities(): void {
	$option = ec_site_ability_publication_option();
	if ( null === $option || ! function_exists( 'wp_get_abilities' ) ) {
		return;
	}

	$names = array();
	foreach ( wp_get_abilities() as $name => $ability ) {
		if ( true === $ability->get_meta_item( 'show_in_rest' ) ) {
			$names[] = $name;
		}
	}
	sort( $names, SORT_STRING );
	$hash = hash( 'sha256', implode( "\n", $names ) );
	if ( ( get_site_option( $option )['hash'] ?? null ) !== $hash ) {
		update_site_option(
			$option,
			array(
				'hash'  => $hash,
				'names' => $names,
			)
		);
	}
}
add_action( 'ec_publish_site_abilities', 'ec_publish_site_abilities' );
add_action( 'ec_refresh_site_abilities', 'ec_publish_site_abilities' );

/** @return string|null Network option for the bootstrapped site's publication. */
function ec_site_ability_publication_option(): ?string {
	if ( is_multisite() && ms_is_switched() ) {
		return null;
	}

	$site_key = ec_get_blog_slug_by_id( get_current_blog_id() );
	return null === $site_key ? null : 'ec_site_abilities_' . $site_key;
}

/** Seed missing publications on admin visits and ensure a daily refresh is scheduled. */
function ec_schedule_site_ability_publication(): void {
	$option = ec_site_ability_publication_option();
	if ( null === $option || wp_doing_ajax() ) {
		return;
	}

	if ( ! wp_next_scheduled( 'ec_publish_site_abilities' ) ) {
		wp_schedule_event( time(), 'daily', 'ec_publish_site_abilities' );
	}
	if ( ! wp_doing_cron() && false === get_site_option( $option ) ) {
		ec_publish_site_abilities();
	}
}
add_action( 'admin_init', 'ec_schedule_site_ability_publication' );

/** Seed the daily job even on sites that do not receive admin visits. */
function ec_schedule_site_ability_publication_on_cron(): void {
	if ( wp_doing_cron() ) {
		ec_schedule_site_ability_publication();
	}
}
add_action( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );

/** Queue a fresh bootstrap: the plugin set in an activation/deactivation/upgrade request may be stale. */
function ec_queue_site_ability_publication(): void {
	if ( null !== ec_site_ability_publication_option() && ! wp_next_scheduled( 'ec_refresh_site_abilities' ) ) {
		wp_schedule_single_event( time(), 'ec_refresh_site_abilities' );
	}
}
add_action( 'activated_plugin', 'ec_queue_site_ability_publication' );
add_action( 'deactivated_plugin', 'ec_queue_site_ability_publication' );
add_action( 'upgrader_process_complete', 'ec_queue_site_ability_publication' );
