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

/** Build the URL of an artist's ticket sales page (extrachill#2671). */
function ec_events_get_artist_ticket_sales_url( int $artist_id ): string {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	$base_url       = $events_blog_id > 0 ? get_home_url( $events_blog_id, '/ticket-sales/' ) : home_url( '/ticket-sales/' );
	return add_query_arg( array( 'artist' => $artist_id ), $base_url );
}

/**
 * The artist a user may see ticket sales for, as the ticket sales page shows it.
 *
 * Same rule as selling as the artist and reading its sales
 * (TicketAbilities::can_manage_artist_seller()): finance access to the
 * artist, so a bandmate without it gets nothing (extrachill#2672). The
 * Tickets list re-checks it through `extrachill/list-seller-ticket-sales`.
 *
 * @param int $user_id   Viewer user ID.
 * @param int $artist_id Artist profile ID.
 * @return array{id:int,name:string,manage_url:string}|null Null when the viewer may not see it.
 */
function ec_events_get_artist_ticket_sales_seller( int $user_id, int $artist_id ): ?array {
	if ( $user_id < 1 || $artist_id < 1 || ! class_exists( '\\ExtraChillEvents\\Abilities\\TicketAbilities' )
		|| ! \ExtraChillEvents\Abilities\TicketAbilities::can_manage_artist_seller( $user_id, $artist_id ) ) {
		return null;
	}
	$artist = function_exists( 'ec_get_artist_identity' ) ? ec_get_artist_identity( array( 'profile_id' => $artist_id ) ) : null;
	return array(
		'id'         => $artist_id,
		'name'       => is_array( $artist ) ? (string) $artist['name'] : '',
		'manage_url' => function_exists( 'ec_get_artist_manage_url' ) ? (string) ec_get_artist_manage_url() : '',
	);
}
