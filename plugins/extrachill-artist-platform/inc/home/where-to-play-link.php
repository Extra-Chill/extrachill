<?php
/**
 * "Where should you play next?" link on the owner's artist dashboard (extrachill#2332).
 *
 * Sends an artist owner to the Events booking-intel lookup
 * (events.extrachill.com/where-to-play/) with their own artist and hometown
 * prefilled. The URL comes from extrachill_events_where_to_play_url() when
 * Events is loaded; otherwise it is built from the network site map.
 *
 * The artist value is the Events artist term bound to this profile (main
 * term `_extrachill_events_artist_term_id`, see
 * inc/artist-claims/artist-claim-binding.php), else the profile slug. The
 * city is the profile's Local Scene label, omitted when unknown.
 *
 * Clicks are tracked by the analytics CTA listener: `data-ec-track` names the
 * CTA and `data-ec-track-placement` is the `artist_platform_manage` surface.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Events artist slug for a profile: its bound Events term, else the profile slug.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string
 */
function extrachill_artist_platform_where_to_play_artist_slug( int $artist_id ): string {
	$post_name    = get_post_field( 'post_name', $artist_id );
	$profile_slug = is_string( $post_name ) ? $post_name : '';
	$main_term_id = (int) get_post_meta( $artist_id, '_artist_term_id', true );
	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	if ( $main_term_id < 1 || $main_blog_id < 1 || ! function_exists( 'ec_artist_claim_read_events_term' ) ) {
		return $profile_slug;
	}

	switch_to_blog( $main_blog_id );
	try {
		$events_term_id = absint( get_term_meta( $main_term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
	} finally {
		restore_current_blog();
	}

	$events      = $events_term_id > 0 ? ec_artist_claim_read_events_term( $events_term_id ) : array();
	$events_slug = isset( $events['slug'] ) ? $events['slug'] : '';
	return '' !== $events_slug ? $events_slug : $profile_slug;
}

/**
 * The prefilled where-to-play URL for an artist profile.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string '' when no slug can be resolved.
 */
function extrachill_artist_platform_where_to_play_url( int $artist_id ): string {
	$slug = sanitize_title( extrachill_artist_platform_where_to_play_artist_slug( $artist_id ) );
	if ( '' === $slug ) {
		return '';
	}
	$city = function_exists( 'extrachill_artist_platform_get_local_scene_label' )
		? trim( sanitize_text_field( (string) extrachill_artist_platform_get_local_scene_label( $artist_id ) ) )
		: '';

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
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string
 */
function extrachill_artist_platform_where_to_play_link( int $artist_id ): string {
	$url = extrachill_artist_platform_where_to_play_url( $artist_id );
	if ( '' === $url ) {
		return '';
	}
	return '<a class="button-3 button-small" href="' . esc_url( $url ) . '" data-ec-track="where_to_play_link" data-ec-track-placement="artist_platform_manage">'
		. esc_html__( 'Where should you play next?', 'extrachill-artist-platform' )
		. '</a>';
}
