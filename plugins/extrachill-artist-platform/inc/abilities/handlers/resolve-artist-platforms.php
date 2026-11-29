<?php
/**
 * Resolve one artist URL and optionally apply confirmed links locally.
 *
 * @package ExtraChillArtistPlatform
 */

use ExtraChillArtistPlatform\Platform_Resolution\Artist_Platform_Stats;
use ExtraChillArtistPlatform\Platform_Resolution\Platform_URL;
use ExtraChillArtistPlatform\Platform_Resolution\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve without writing to the profile.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_artist_platform_ability_resolve_artist_platforms( array $input ) {
	return Resolver::resolve( $input['url'] );
}

/** Limit outbound requests to users who can create artist profiles and trusted CLI. */
function extrachill_artist_platform_ability_resolve_platforms_permission(): bool {
	$actor = extrachill_artist_platform_ability_actor( 'manage_artist' );
	return $actor['trusted_system'] || ( $actor['user_id'] > 0 && function_exists( 'ec_user_can' ) && ec_user_can( 'create_artist_profile', array( 'user_id' => $actor['user_id'] ) ) );
}

/**
 * Apply a confirmed resolver record to an authorized artist on the artist site.
 *
 * @param int   $artist_id Artist profile ID.
 * @param array $record    Resolver record.
 * @return array|WP_Error
 */
function extrachill_artist_platform_apply_resolved_platforms( int $artist_id, array $record ) {
	if ( ! function_exists( 'ec_get_blog_id' ) || get_current_blog_id() !== (int) ec_get_blog_id( 'artist' ) || 'artist_profile' !== get_post_type( $artist_id ) ) {
		return new WP_Error( 'invalid_artist', __( 'Artist profile not found on this site.', 'extrachill-artist-platform' ) );
	}
	if ( ! extrachill_artist_platform_ability_artist_permission( array( 'artist_id' => $artist_id ) ) ) {
		return new WP_Error( 'artist_access_denied', __( 'You are not allowed to manage this artist.', 'extrachill-artist-platform' ) );
	}

	$keys    = array(
		'spotify'     => '_spotify_url',
		'apple_music' => '_apple_music_url',
		'bandcamp'    => '_bandcamp_url',
		'website'     => '_website_url',
		'deezer'      => Artist_Platform_Stats::DEEZER_LINK,
	);
	$applied = array();
	foreach ( $keys as $platform => $key ) {
		$url = $record['links'][ $platform ] ?? null;
		if ( null === $url || '' !== get_post_meta( $artist_id, $key, true ) ) {
			continue;
		}
		$link = Platform_URL::identify( $url );
		$url  = 'website' === $platform ? Platform_URL::clean( $url ) : ( ( $link['platform'] ?? null ) === $platform ? $link['url'] : null );
		if ( $url && update_post_meta( $artist_id, $key, wp_slash( $url ) ) ) {
			$applied[ $platform ] = $url;
		}
	}
	Artist_Platform_Stats::store( $artist_id, $record );
	return $applied;
}
