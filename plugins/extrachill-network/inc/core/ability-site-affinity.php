<?php
/**
 * Site contract registry: self-published REST-visible ability names and catalogs.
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
 * Read a site's published REST ability records without bootstrapping that site.
 *
 * Schemas are decoded as associative arrays, like the HTTP REST client.
 *
 * @return array<int,array<string,mixed>>|null Null if no catalog is available.
 */
function ec_get_site_ability_catalog( string $site_key ): ?array {
	$json = get_site_option( 'ec_site_ability_catalog_' . $site_key );
	return is_string( $json ) ? json_decode( $json, true ) : null;
}

/**
 * Publish from this site's real bootstrap, never from a switched context.
 *
 * Each site owns a separate network option so concurrent publications from
 * different sites cannot overwrite each other. The name hash also detects
 * changes from external plugins and deployments outside the WP upgrader.
 */
function ec_publish_site_abilities(): void {
	$site_key = ec_site_ability_publication_site_key();
	if ( null === $site_key || ! function_exists( 'wp_get_abilities' ) ) {
		return;
	}

	$option  = 'ec_site_abilities_' . $site_key;
	$names   = array();
	$visible = array();
	foreach ( wp_get_abilities() as $name => $ability ) {
		if ( true === $ability->get_meta_item( 'show_in_rest' ) ) {
			$names[]   = $name;
			$visible[] = $ability;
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

	ec_publish_site_ability_catalog( $site_key, $visible );
}
add_action( 'ec_publish_site_abilities', 'ec_publish_site_abilities' );
add_action( 'ec_refresh_site_abilities', 'ec_publish_site_abilities' );

/**
 * Store the same fields as the core REST list, without dispatching its route
 * or needing a logged-in user. Only the small fingerprint is read on no-ops.
 *
 * @param WP_Ability[] $abilities REST-visible abilities from this bootstrap.
 */
function ec_publish_site_ability_catalog( string $site_key, array $abilities ): void {
	$fields     = array_fill_keys( array( 'name', 'label', 'description', 'category', 'input_schema' ), true );
	$request    = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' );
	$controller = new WP_REST_Abilities_V1_List_Controller();
	$request->set_param( '_fields', implode( ',', array_keys( $fields ) ) );

	$records = array();
	foreach ( $abilities as $ability ) {
		$records[] = array_intersect_key( $controller->prepare_item_for_response( $ability, $request )->get_data(), $fields );
	}

	// JSON preserves REST's object/array distinction without storing PHP objects.
	$json = wp_json_encode( $records );
	if ( false === $json ) {
		return;
	}

	$hash_option = 'ec_site_ability_catalog_hash_' . $site_key;
	$hash        = hash( 'sha256', $json );
	if ( get_site_option( $hash_option ) === $hash ) {
		return;
	}

	$option = 'ec_site_ability_catalog_' . $site_key;
	// A previous run may have written the catalog but not its fingerprint.
	if ( update_site_option( $option, $json ) || get_site_option( $option ) === $json ) {
		update_site_option( $hash_option, $hash );
	}
}

/** @return string|null Key for the bootstrapped site, never a switched site. */
function ec_site_ability_publication_site_key(): ?string {
	if ( is_multisite() && ms_is_switched() ) {
		return null;
	}

	return ec_get_blog_slug_by_id( get_current_blog_id() );
}

/** Register the catalog refresh interval on every bootstrap. */
function ec_site_ability_publication_schedule( array $schedules ): array {
	$schedules['ec_every_fifteen_minutes'] = array(
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => __( 'Every fifteen minutes', 'extrachill-network' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'ec_site_ability_publication_schedule' );

/** Seed missing publications and migrate the old daily event in place. */
function ec_schedule_site_ability_publication(): void {
	$site_key = ec_site_ability_publication_site_key();
	if ( null === $site_key || wp_doing_ajax() ) {
		return;
	}

	$hook  = 'ec_publish_site_abilities';
	$event = wp_get_scheduled_event( $hook );
	if ( $event && 'ec_every_fifteen_minutes' !== $event->schedule ) {
		if ( false === wp_clear_scheduled_hook( $hook ) ) {
			return;
		}
		$event = false;
	}
	if ( ! $event ) {
		wp_schedule_event( time(), 'ec_every_fifteen_minutes', $hook );
	}
	if ( ! wp_doing_cron() && ( false === get_site_option( 'ec_site_abilities_' . $site_key ) || false === get_site_option( 'ec_site_ability_catalog_hash_' . $site_key ) ) ) {
		ec_publish_site_abilities();
	}
}
add_action( 'admin_init', 'ec_schedule_site_ability_publication' );

/** Seed the refresh job even on sites that do not receive admin visits. */
function ec_schedule_site_ability_publication_on_cron(): void {
	if ( wp_doing_cron() ) {
		ec_schedule_site_ability_publication();
	}
}
add_action( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );

/** Queue a fresh bootstrap: the plugin set in an activation/deactivation/upgrade request may be stale. */
function ec_queue_site_ability_publication(): void {
	if ( null !== ec_site_ability_publication_site_key() && ! wp_next_scheduled( 'ec_refresh_site_abilities' ) ) {
		wp_schedule_single_event( time(), 'ec_refresh_site_abilities' );
	}
}
add_action( 'activated_plugin', 'ec_queue_site_ability_publication' );
add_action( 'deactivated_plugin', 'ec_queue_site_ability_publication' );
add_action( 'upgrader_process_complete', 'ec_queue_site_ability_publication' );
