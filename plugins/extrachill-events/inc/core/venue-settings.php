<?php
/**
 * Venue workspace URLs and bootstrap helpers.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * Build the method map for discoverable Extra Chill REST abilities.
 *
 * Like core's discovery endpoint, this uses REST visibility, not execution
 * permissions. Those are checked by the runner against the actual input.
 *
 * @param array<string, WP_Ability> $abilities Registered abilities.
 * @return array<string, string> Ability names and their required HTTP methods.
 */
function ec_events_get_venue_settings_ability_methods( array $abilities ): array {
	$methods = array();
	foreach ( $abilities as $name => $ability ) {
		if ( ! str_starts_with( $name, 'extrachill/' ) || ! $ability->get_meta_item( 'show_in_rest' ) ) {
			continue;
		}

		// Match WP_REST_Abilities_V1_Run_Controller::validate_request_method().
		$annotations = $ability->get_meta_item( 'annotations' );
		if ( ! empty( $annotations['readonly'] ) ) {
			$methods[ $name ] = 'GET';
		} elseif ( ! empty( $annotations['destructive'] ) && ! empty( $annotations['idempotent'] ) ) {
			$methods[ $name ] = 'DELETE';
		} else {
			$methods[ $name ] = 'POST';
		}
	}

	return $methods;
}

/** Build the canonical venue workspace URL with optional tab context. */
function ec_events_get_venue_settings_url( int $venue_term_id = 0, string $tab = '' ): string {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	$base_url       = $events_blog_id > 0 ? get_home_url( $events_blog_id, '/venue-settings' ) : home_url( '/venue-settings' );
	if ( $venue_term_id > 0 ) {
		$base_url = add_query_arg( array( 'venue_id' => $venue_term_id ), $base_url );
	}
	return $base_url . ( '' !== $tab ? '#tab-' . $tab : '' );
}

/** Build the Venue Settings URL that opens a promoter workspace. */
function ec_events_get_promoter_settings_url( int $promoter_term_id ): string {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	$base_url       = $events_blog_id > 0 ? get_home_url( $events_blog_id, '/venue-settings' ) : home_url( '/venue-settings' );
	return add_query_arg( array( 'identity' => 'promoter:' . $promoter_term_id ), $base_url );
}

/** Build the canonical administrator claim-review URL. */
function ec_events_get_venue_claim_review_url( int $venue_term_id = 0 ): string {
	return ec_events_get_venue_settings_url( $venue_term_id, 'claims' );
}
