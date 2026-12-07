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
 * The city is the profile's Local Scene label (else its legacy free-text
 * city), omitted when unknown. In production this plugin runs only on the
 * artist site and extrachill-events only on the Events site, so
 * extrachill_events_artist_home_city() is not loaded here and the Local
 * Scene is what the manager tab prefills. When both are loaded in one
 * process (single-site setups, tests) the Events home city of the bound
 * term (most frequent event city, then the Local Scene, cached per term) is
 * preferred. There is no cross-site home-city lookup; the artist can edit
 * the city in the tab before running the lookup.
 *
 * Clicks are tracked by the analytics CTA listener: `data-ec-track` names the
 * CTA and `data-ec-track-placement` is the `artist_platform_manage` surface.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Events artist term ID bound to a profile, or 0.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return int
 */
function extrachill_artist_platform_where_to_play_events_term_id( int $artist_id ): int {
	$main_term_id = (int) get_post_meta( $artist_id, '_artist_term_id', true );
	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	if ( $main_term_id < 1 || $main_blog_id < 1 || ! defined( 'EC_ARTIST_CLAIM_EVENTS_MAPPING_META' ) ) {
		return 0;
	}

	switch_to_blog( $main_blog_id );
	try {
		return absint( get_term_meta( $main_term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
	} finally {
		restore_current_blog();
	}
}

/**
 * The Events artist slug for a profile: its bound Events term, else the profile slug.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string
 */
function extrachill_artist_platform_where_to_play_artist_slug( int $artist_id ): string {
	$post_name    = get_post_field( 'post_name', $artist_id );
	$profile_slug = is_string( $post_name ) ? $post_name : '';
	if ( ! function_exists( 'ec_artist_claim_read_events_term' ) ) {
		return $profile_slug;
	}

	$events_term_id = extrachill_artist_platform_where_to_play_events_term_id( $artist_id );
	$events         = $events_term_id > 0 ? ec_artist_claim_read_events_term( $events_term_id ) : array();
	$events_slug    = isset( $events['slug'] ) ? $events['slug'] : '';
	return '' !== $events_slug ? $events_slug : $profile_slug;
}

/**
 * The lookup city for a profile.
 *
 * Reuses the Events home-city resolution for the bound term when Events is
 * loaded in this process (not on the production artist site), else the
 * profile's Local Scene label.
 *
 * @param int $artist_id Artist profile ID (artist blog).
 * @return string '' when unknown.
 */
function extrachill_artist_platform_where_to_play_city( int $artist_id ): string {
	$events_term_id = extrachill_artist_platform_where_to_play_events_term_id( $artist_id );
	$events_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'events' ) : 0;
	if ( $events_term_id > 0 && $events_blog_id > 0 && function_exists( 'extrachill_events_artist_home_city' ) ) {
		switch_to_blog( $events_blog_id );
		try {
			$term = get_term( $events_term_id, 'artist' );
			$city = $term instanceof WP_Term ? extrachill_events_artist_home_city( $term ) : '';
		} finally {
			restore_current_blog();
		}
		if ( '' !== trim( (string) $city ) ) {
			return trim( sanitize_text_field( (string) $city ) );
		}
	}

	return function_exists( 'extrachill_artist_platform_get_local_scene_label' )
		? trim( sanitize_text_field( (string) extrachill_artist_platform_get_local_scene_label( $artist_id ) ) )
		: '';
}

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
	$artist_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'artist' ) : 0;
	$switched       = $artist_blog_id > 0 && (int) get_current_blog_id() !== $artist_blog_id;
	if ( $switched ) {
		switch_to_blog( $artist_blog_id );
	}
	try {
		return array(
			'artist' => sanitize_title( extrachill_artist_platform_where_to_play_artist_slug( $artist_id ) ),
			'city'   => extrachill_artist_platform_where_to_play_city( $artist_id ),
		);
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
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
