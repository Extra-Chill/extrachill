<?php
/**
 * Keyless Deezer artist image candidates and fan counts.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Read public Deezer artist details. */
final class Deezer implements Provider {
	/** {@inheritDoc} */
	public function enrich( array $record ): array {
		$link = Platform_URL::identify( $record['links']['deezer'] ?? null );
		if ( ! $link || 'deezer' !== $link['platform'] ) {
			return $record;
		}
		$data = Http::get( 'https://api.deezer.com/artist/' . $link['id'] );
		if ( ! is_int( $data['id'] ?? null ) || (string) $data['id'] !== $link['id'] ) {
			return $record;
		}
		$image = Platform_URL::clean( $data['picture_xl'] ?? null );
		if ( $image ) {
			$record['images'][] = array(
				'platform' => 'deezer',
				'url'      => $image,
			);
		}
		$fans = $data['nb_fan'] ?? null;
		if ( is_int( $fans ) && $fans >= 0 ) {
			$record['stats'][] = array(
				'platform'   => 'deezer',
				'metric'     => 'fans',
				'value'      => $fans,
				'fetched_at' => gmdate( DATE_RFC3339 ),
			);
		}
		return $record;
	}
}
