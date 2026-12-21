<?php
/**
 * "Where should you play next?" prefill for an artist profile (extrachill#2332, #2336).
 *
 * Resolves the artist and city that prefill the booking-intel lookup for a
 * profile. The artist manager's "Where to play" tab uses the same values
 * (see inc/artist-manager/manager-links.php), and the owner dashboard link
 * now opens that tab instead of the public Events page.
 *
 * The artist value is the Events artist term bound to this profile (main
 * term `_extrachill_events_artist_term_id`, see
 * inc/artist-claims/artist-claim-binding.php), else the profile slug.
 *
 * The city is the Events home city of the bound term (most frequent event
 * city, then the claimed profile's Local Scene, cached per term), read from
 * the artist site through the Events site contract that extrachill-network
 * loads on every blog (extrachill#2694). Without a bound Events term it is
 * the profile's Local Scene label (else its legacy free-text city), omitted
 * when unknown. The artist can edit the city in the tab before running the
 * lookup.
 *
 * Clicks are tracked by the analytics CTA listener: `data-ec-track` names the
 * CTA and `data-ec-track-placement` is the `artist_platform_manage` surface.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * The lookup prefill for an artist profile.
 *
 * Reads the artist blog. Callers that expose it to a visitor must check
 * management first (extrachill_artist_platform_manager_where_to_play_prefill()).
 *
 * @param int $artist_id Artist profile ID.
 * @return array{artist:string,city:string} artist '' when no slug resolves.
 */
function extrachill_artist_platform_where_to_play_prefill( int $artist_id ): array {
	$source         = ec_artist_contract_where_to_play_source( $artist_id );
	$events_term_id = ec_network_artist_events_mapping( $source['term_id'], (int) ec_get_blog_id( 'main' ) );
	$events         = $events_term_id > 0 ? ec_artist_claim_read_events_term( $events_term_id ) : array();
	$slug           = $events['slug'] ?? '';
	$city           = $events_term_id > 0 ? trim( sanitize_text_field( extrachill_events_artist_home_city_for_term( $events_term_id ) ) ) : '';
	if ( '' === $city ) {
		$hometown = ec_artist_profile_hometown( $artist_id );
		$city     = $hometown['legacy'];
		if ( '' !== $hometown['scene'] ) {
			$scene = extrachill_artist_platform_resolve_local_support_scene( $hometown['scene'] );
			if ( ! is_wp_error( $scene ) ) {
				$city = $scene['hierarchy']['label'] ?? $scene['name'] ?? '';
			}
		}
		$city = trim( sanitize_text_field( $city ) );
	}

	return array(
		'artist' => sanitize_title( '' !== $slug ? $slug : $source['slug'] ),
		'city'   => $city,
	);
}

/**
 * The public prefilled where-to-play URL for an artist profile.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string '' when no slug can be resolved.
 */
function extrachill_artist_platform_where_to_play_url( int $artist_id ): string {
	$prefill = extrachill_artist_platform_where_to_play_prefill( $artist_id );
	$slug    = $prefill['artist'];
	if ( '' === $slug ) {
		return '';
	}
	$city = $prefill['city'];

	if ( function_exists( 'extrachill_events_where_to_play_url' ) ) {
		return extrachill_events_where_to_play_url( $slug, $city );
	}

	$base = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'events' ) : '';
	if ( '' === $base ) {
		return '';
	}
	$args = array( 'artist' => $slug );
	if ( '' !== $city ) {
		$args['city'] = $city;
	}
	return rtrim( $base, '/' ) . '/where-to-play/?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}

/**
 * The dashboard link markup for one artist profile.
 *
 * Opens the artist manager's "Where to play" tab for this profile, where the
 * lookup runs with the same prefill (extrachill#2336).
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string
 */
function extrachill_artist_platform_where_to_play_link( int $artist_id ): string {
	if ( ! function_exists( 'extrachill_artist_platform_manager_url' ) ) {
		return '';
	}
	$url = extrachill_artist_platform_manager_url( $artist_id, EXTRACHILL_ARTIST_MANAGER_WHERE_TO_PLAY_TAB );
	return '<a class="button-3 button-small" href="' . esc_url( $url ) . '" data-ec-track="where_to_play_link" data-ec-track-placement="artist_platform_manage">'
		. esc_html__( 'Where should you play next?', 'extrachill-artist-platform' )
		. '</a>';
}
