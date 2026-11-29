<?php
/**
 * Shared HTTP settings for fixed provider API endpoints.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** JSON transport for the provider adapters. */
final class Http {
	/** Fetch a JSON object; network and provider errors produce no enrichment. */
	public static function get( string $endpoint, array $query = array() ): array {
		$url      = $endpoint . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 4,
				'redirection'         => 0,
				'limit_response_size' => 1024 * 1024,
				'user-agent'          => 'ExtraChillArtistPlatform/1.0 (https://extrachill.com)',
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true, 32 );
		return is_array( $decoded ) ? $decoded : array();
	}
}
