<?php
/**
 * Read-only artist resolution pipeline.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

use WP_Error;

/** Resolve known links first, then ask keyless providers to enrich them. */
final class Resolver {
	/**
	 * Return the partial or complete record for a supported artist URL.
	 *
	 * @param string $url Artist platform URL.
	 * @return array|\WP_Error
	 */
	public static function resolve( string $url ) {
		$link = Platform_URL::identify( $url );
		if ( ! $link ) {
			return new WP_Error( 'invalid_artist_platform_url', __( 'Enter a supported platform’s artist or channel URL.', 'extrachill-artist-platform' ) );
		}
		$record = array(
			'links'  => array( $link['platform'] => $link['url'] ),
			'images' => array(),
			'genres' => array(),
			'stats'  => array(),
		);
		// Spotify and YouTube links can be discovered without querying their APIs.
		foreach ( array( new MusicBrainz(), new Deezer(), new ITunes() ) as $provider ) {
			$record = $provider->enrich( $record );
		}
		$genres = array();
		foreach ( $record['genres'] as $genre ) {
			if ( '' !== $genre ) {
				$genres[ strtolower( $genre ) ] ??= $genre;
			}
		}
		$record['genres'] = array_values( $genres );
		return $record;
	}
}
