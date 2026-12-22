<?php
/**
 * Apple Music public chart source.
 *
 * @package ExtraChillNewsWire
 */

namespace ExtraChill\NewsWire\Pulse;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AppleMusicSource implements ChartSource {
	public function fetch( array $chart ): array {
		$country = $chart['country'] ?? null;
		$type    = $chart['type'] ?? null;
		$limit   = $chart['limit'] ?? null;
		if ( ! is_string( $country ) || ! preg_match( '/^[a-z]{2}$/D', $country ) || ! in_array( $type, array( 'songs', 'albums' ), true ) || ! is_int( $limit ) || $limit < 1 || $limit > 100 ) {
			throw new RuntimeException( 'Invalid Apple Music chart configuration (country, type, or limit).' );
		}

		$url      = "https://rss.marketingtools.apple.com/api/v2/{$country}/music/most-played/{$limit}/{$type}.json";
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'user-agent'          => 'ExtraChill Pulse (+https://wire.extrachill.com/)',
				'redirection'         => 0,
				'limit_response_size' => 2 * MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( esc_html( $response->get_error_message() ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $status ) {
			throw new RuntimeException( esc_html( sprintf( 'Apple Music returned HTTP %s.', $status ) ) );
		}

		$feed    = json_decode( wp_remote_retrieve_body( $response ), true );
		$results = $feed['feed']['results'] ?? null;
		if ( ! is_array( $results ) || ! array_is_list( $results ) || ! $results ) {
			throw new RuntimeException( 'Apple Music response has no ranked results.' );
		}

		$rows = array();
		foreach ( array_slice( $results, 0, $limit ) as $index => $result ) {
			$artist = $result['artistName'] ?? null;
			$name   = $result['name'] ?? null;
			$id     = $result['id'] ?? null;
			if ( ! is_string( $artist ) || '' === trim( $artist ) || ! is_string( $name ) || '' === trim( $name ) || ! is_string( $id ) || '' === trim( $id ) || mb_strlen( $artist, 'UTF-8' ) > 255 || mb_strlen( $name, 'UTF-8' ) > 255 || mb_strlen( $id, 'UTF-8' ) > 128 ) {
				throw new RuntimeException( esc_html( sprintf( 'Invalid Apple Music result at position %d.', $index + 1 ) ) );
			}

			$rows[] = array(
				'position'    => $index + 1,
				'artist_name' => $artist,
				// Store the ranked item name here for both songs and albums.
				'track_name'  => $name,
				'external_id' => $id,
			);
		}

		return $rows;
	}
}
