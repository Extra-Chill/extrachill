<?php
/**
 * Keyless Apple Music artist URL and genre via iTunes lookup.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Read Apple artist details by artist ID. */
final class ITunes implements Provider {
	/** {@inheritDoc} */
	public function enrich( array $record ): array {
		$link = Platform_URL::identify( $record['links']['apple_music'] ?? null );
		if ( ! $link || 'apple_music' !== $link['platform'] ) {
			return $record;
		}
		$data = Http::get( 'https://itunes.apple.com/lookup', array( 'id' => $link['id'] ) );
		foreach ( (array) ( $data['results'] ?? array() ) as $artist ) {
			if ( 'artist' !== ( $artist['wrapperType'] ?? '' ) || ! is_int( $artist['artistId'] ?? null ) || (string) $artist['artistId'] !== $link['id'] ) {
				continue;
			}
			$apple = Platform_URL::identify( $artist['artistLinkUrl'] ?? null );
			if ( $apple && 'apple_music' === $apple['platform'] && $link['id'] === $apple['id'] ) {
				$record['links']['apple_music'] = $apple['url'];
			}
			if ( is_string( $artist['primaryGenreName'] ?? null ) ) {
				$record['genres'][] = sanitize_text_field( $artist['primaryGenreName'] );
			}
			break;
		}
		return $record;
	}
}
