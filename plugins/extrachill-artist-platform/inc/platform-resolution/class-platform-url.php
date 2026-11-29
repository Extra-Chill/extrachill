<?php
/**
 * Artist URL identification. Pasted/returned links are data, never HTTP targets.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Parse supported artist-level URLs and remove tracking parameters. */
final class Platform_URL {
	/** Return a strictly parsed HTTP(S) URL, or null. */
	public static function clean( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( strlen( $value ) > 2048 || ! filter_var( $value, FILTER_VALIDATE_URL ) || preg_match( '/[\\\\\s]/', $value ) ) {
			return null;
		}
		$parts = wp_parse_url( $value );
		if ( ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'https', 'http' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}
		return sanitize_url( $value, array( 'http', 'https' ) );
	}

	/** Return a platform, its canonical artist URL, and (where available) provider ID. */
	public static function identify( $value ): ?array {
		$url = self::clean( $value );
		if ( null === $url ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! isset( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		$path = rtrim( $parts['path'] ?? '', '/' );
		$id   = '';

		if ( 'open.spotify.com' === $host && preg_match( '~^/(?:intl-[a-z-]+/)?artist/([a-zA-Z0-9]{22})$~', $path, $matches ) ) {
			$platform = 'spotify';
			$id       = $matches[1];
			$path     = '/artist/' . $id;
		} elseif ( in_array( $host, array( 'music.apple.com', 'itunes.apple.com' ), true ) && preg_match( '~^/(?:[a-z]{2}/)?artist/(?:[^/]+/)?(?:id)?([0-9]+)$~', $path, $matches ) ) {
			$platform = 'apple_music';
			$id       = $matches[1];
		} elseif ( in_array( $host, array( 'deezer.com', 'www.deezer.com' ), true ) && preg_match( '~^/(?:[a-z]{2}/)?artist/([0-9]+)$~', $path, $matches ) ) {
			$platform = 'deezer';
			$id       = $matches[1];
			$host     = 'www.deezer.com';
			$path     = '/artist/' . $id;
		} elseif ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com' ), true ) && preg_match( '~^/(?:@[a-zA-Z0-9_.-]+|(?:channel|user|c)/[a-zA-Z0-9_.-]+)$~', $path ) ) {
			$platform = 'youtube';
			$host     = 'music.youtube.com' === $host ? $host : 'www.youtube.com';
		} elseif ( in_array( $host, array( 'soundcloud.com', 'www.soundcloud.com' ), true ) && preg_match( '~^/[a-zA-Z0-9_-]+$~', $path ) && ! in_array( $path, array( '/discover', '/search', '/stream', '/you', '/upload', '/settings' ), true ) ) {
			$platform = 'soundcloud';
			$host     = 'soundcloud.com';
		} elseif ( preg_match( '/^[a-z0-9-]+\.bandcamp\.com$/', $host ) && ! in_array( $host, array( 'www.bandcamp.com', 'daily.bandcamp.com', 'help.bandcamp.com' ), true ) && in_array( $path, array( '', '/music' ), true ) ) {
			$platform = 'bandcamp';
			$path     = '/';
		} elseif ( in_array( $host, array( 'musicbrainz.org', 'www.musicbrainz.org' ), true ) && str_starts_with( $path, '/artist/' ) && self::is_mbid( substr( $path, 8 ) ) ) {
			$platform = 'musicbrainz';
			$id       = strtolower( substr( $path, 8 ) );
			$host     = 'musicbrainz.org';
			$path     = '/artist/' . $id;
		} else {
			return null;
		}

		return array(
			'platform' => $platform,
			'url'      => 'https://' . $host . $path,
			'id'       => $id,
		);
	}

	/** Validate a MusicBrainz ID before interpolating it into a fixed API path. */
	public static function is_mbid( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value );
	}
}
