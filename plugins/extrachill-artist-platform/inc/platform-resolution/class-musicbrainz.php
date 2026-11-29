<?php
/**
 * MusicBrainz artist relationships and genres.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Joins exact platform URLs via MusicBrainz artist IDs. */
final class MusicBrainz implements Provider {
	/** {@inheritDoc} */
	public function enrich( array $record ): array {
		$mbid = isset( $record['links']['musicbrainz'] )
			? ( Platform_URL::identify( $record['links']['musicbrainz'] )['id'] ?? '' )
			: $this->lookup( reset( $record['links'] ) );
		if ( ! Platform_URL::is_mbid( $mbid ) ) {
			return $record;
		}

		$record['links']['musicbrainz'] = 'https://musicbrainz.org/artist/' . $mbid;
		$artist                         = $this->request( 'artist/' . $mbid, 'url-rels+genres' );
		$links                          = array();
		foreach ( (array) ( $artist['relations'] ?? array() ) as $rel ) {
			if ( ! empty( $rel['ended'] ) || 'url' !== ( $rel['target-type'] ?? '' ) ) {
				continue;
			}
			$url  = $rel['url']['resource'] ?? null;
			$link = Platform_URL::identify( $url );
			if ( $link && 'musicbrainz' !== $link['platform'] ) {
				// Regional and legacy Apple links can refer to the same artist ID.
				$key                                = '' !== $link['id'] ? $link['id'] : $link['url'];
				$links[ $link['platform'] ][ $key ] = $link['url'];
			} elseif ( 'official homepage' === ( $rel['type'] ?? '' ) && Platform_URL::clean( $url ) ) {
				// Collapse HTTP/HTTPS and www aliases of the same homepage.
				$key = preg_replace( '~^https?://(?:www\.)?~i', '', rtrim( $url, '/' ) );
				if ( ! isset( $links['website'][ $key ] ) || str_starts_with( $url, 'https://' ) ) {
					$links['website'][ $key ] = Platform_URL::clean( $url );
				}
			}
		}
		foreach ( $links as $platform => $candidates ) {
			// Prefer the pasted link; don't guess when MusicBrainz has multiple accounts.
			if ( ! isset( $record['links'][ $platform ] ) && 1 === count( $candidates ) ) {
				$record['links'][ $platform ] = reset( $candidates );
			}
		}
		foreach ( (array) ( $artist['genres'] ?? array() ) as $genre ) {
			if ( is_string( $genre['name'] ?? null ) ) {
				$record['genres'][] = sanitize_text_field( $genre['name'] );
			}
		}
		return $record;
	}

	/** Find one unambiguous artist relationship for the URL. */
	private function lookup( string $url ): string {
		$resource = $this->request( 'url', 'artist-rels', array( 'resource' => $url ) );
		$ids      = array();
		foreach ( (array) ( $resource['relations'] ?? array() ) as $rel ) {
			$id = $rel['artist']['id'] ?? null;
			if ( empty( $rel['ended'] ) && 'artist' === ( $rel['target-type'] ?? '' ) && Platform_URL::is_mbid( $id ) ) {
				$ids[ strtolower( $id ) ] = true;
			}
		}
		return 1 === count( $ids ) ? array_key_first( $ids ) : '';
	}

	/** Use a network-wide atomic time gate; concurrent callers cannot claim the same slot. */
	private function request( string $path, string $includes, array $query = array() ): array {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( get_main_site_id() ) . 'options';
		$key   = 'ec_artist_musicbrainz_next_request_ms';
		// Avoid add_option(): its upsert can replace a concurrently reserved slot.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $table, $key, '0', 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Shared atomic rate gate, not a cached option.
		$now = (int) ceil( microtime( true ) * 1000 );
		$due = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the current slot across workers.
		if ( $due - $now > 1050 ) {
			return array();
		}
		if ( $due > $now ) {
			usleep( ( $due - $now ) * 1000 );
		}
		$now     = (int) ceil( microtime( true ) * 1000 );
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, (string) ( $now + 1050 ), $key, (string) $due ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare-and-swap so contending callers skip MusicBrainz.
		if ( 1 !== $claimed ) {
			return array();
		}
		return Http::get(
			'https://musicbrainz.org/ws/2/' . $path,
			$query + array(
				'inc' => $includes,
				'fmt' => 'json',
			)
		);
	}
}
