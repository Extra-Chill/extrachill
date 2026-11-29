<?php
/**
 * Integration tests for the keyless artist platform resolver.
 *
 * @package ExtraChillArtistPlatform
 */

use ExtraChillArtistPlatform\Platform_Resolution\Artist_Platform_Stats;
use ExtraChillArtistPlatform\Platform_Resolution\Resolver;

require_once __DIR__ . '/support/base-test-case.php';

/** Exercise real abilities, HTTP interception, and post meta. */
final class ArtistPlatformResolverTest extends EC_Artist_Platform_TestCase {
	private const DEEZER   = 'https://www.deezer.com/artist/399';
	private const MBID_URL = 'https://musicbrainz.org/artist/a74b1b7f-71a5-4011-9441-d0b5e4122711';
	private const SPOTIFY  = 'https://open.spotify.com/artist/4Z8W4fKeB5YxbusRsdQVPb';
	private const APPLE    = 'https://music.apple.com/us/artist/radiohead/657515';

	/** Expected HTTP requests in order, with fixture names or an HTTP error. */
	private array $requests = array();

	/** MusicBrainz request start times, for the rate-limit assertion. */
	private array $musicbrainz_starts = array();

	protected function setUp(): void {
		parent::setUp();
		$this->requests           = array();
		$this->musicbrainz_starts = array();
		$this->ec_inject_filter( 'pre_http_request', array( $this, 'mock_http' ) );
	}

	/** Short-circuit all provider HTTP; unexpected calls fail the test. */
	public function mock_http( $pre, array $args, string $url ): array|WP_Error {
		$this->assertNotEmpty( $this->requests, 'Unexpected request: ' . $url );
		list( $expected, $fixture ) = array_shift( $this->requests );
		$this->assertSame( $expected, $url );
		$this->assertSame( 'GET', $args['method'] );
		$this->assertStringContainsString( 'extrachill.com', $args['user-agent'] );
		$this->assertSame( 0, $args['redirection'] );
		if ( str_starts_with( $url, 'https://musicbrainz.org/' ) ) {
			$this->musicbrainz_starts[] = microtime( true );
		}
		if ( null === $fixture ) {
			return new WP_Error( 'http_request_failed', 'Fixture outage.' );
		}
		return array(
			'body'     => file_get_contents( __DIR__ . '/fixtures/artist-platforms/' . $fixture . '.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture, not a remote request.
			'response' => array( 'code' => 200 ),
		);
	}

	/** Resolves exact relationships and does not contact credentialed APIs. */
	public function test_registered_ability_resolves_url_and_enriches_without_credentials(): void {
		wp_set_current_user( $this->create_admin_user( 'superadmin' ) );
		$this->requests = array(
			array( 'https://musicbrainz.org/ws/2/url?resource=' . rawurlencode( self::DEEZER ) . '&inc=artist-rels&fmt=json', 'musicbrainz-url' ),
			array( str_replace( '/artist/', '/ws/2/artist/', self::MBID_URL ) . '?inc=url-rels%2Bgenres&fmt=json', 'musicbrainz-artist' ),
			array( 'https://api.deezer.com/artist/399', 'deezer' ),
			array( 'https://itunes.apple.com/lookup?id=657515', 'itunes' ),
		);
		$ability        = wp_get_ability( 'extrachill/resolve-artist-platforms' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$result = $ability->execute( array( 'url' => 'https://www.deezer.com/en/artist/399?utm_source=shared' ) );
		$this->assertIsArray( $result );
		$this->assertSame( self::DEEZER, $result['links']['deezer'] );
		$this->assertSame( self::MBID_URL, $result['links']['musicbrainz'] );
		$this->assertSame( self::SPOTIFY, $result['links']['spotify'] );
		$this->assertSame( self::APPLE, $result['links']['apple_music'] );
		$this->assertSame( 'https://radiohead.bandcamp.com/', $result['links']['bandcamp'] );
		// The old YouTube channel relationship has ended; use the active music channel.
		$this->assertSame( 'https://music.youtube.com/channel/UCr_iyUANcn9OX_yy9piYoLw', $result['links']['youtube'] );
		$this->assertSame( 'https://soundcloud.com/radiohead', $result['links']['soundcloud'] );
		$this->assertSame( 'https://radiohead.com/', $result['links']['website'] );
		$this->assertContains( 'alternative rock', $result['genres'] );
		$this->assertContains( 'Alternative', $result['genres'] );
		$this->assertSame( 'deezer', $result['images'][0]['platform'] );
		$this->assertStringStartsWith( 'https://cdn-images.dzcdn.net/', $result['images'][0]['url'] );
		$this->assertCount( 1, $result['stats'] );
		$this->assertSame( 'deezer', $result['stats'][0]['platform'] );
		$this->assertSame( 'fans', $result['stats'][0]['metric'] );
		$this->assertSame( 4131172, $result['stats'][0]['value'] );
		$this->assertGreaterThanOrEqual( 1.0, $this->musicbrainz_starts[1] - $this->musicbrainz_starts[0] );
		$this->assertLessThanOrEqual( 10, abs( time() - strtotime( $result['stats'][0]['fetched_at'] ) ) );
		$this->assertSame( array(), $this->requests );
	}

	/** Reject unsupported URLs before transport; require an authorized caller. */
	public function test_invalid_and_unauthorized_inputs_do_not_call_providers(): void {
		$ability = wp_get_ability( 'extrachill/resolve-artist-platforms' );
		$this->assertWPError( $ability->execute( array( 'url' => self::DEEZER ) ) );
		foreach ( array( 'https://www.deezer.com.evil.test/artist/399', 'https://www.youtube.com/watch?v=abc', 'https://www.deezer.com@evil.test/artist/399', 'https://open.spotify.com/album/4Z8W4fKeB5YxbusRsdQVPb' ) as $url ) {
			$this->assertSame( 'invalid_artist_platform_url', Resolver::resolve( $url )->get_error_code() );
		}
	}

	/** A MusicBrainz failure still leaves the pasted link and direct-provider stats. */
	public function test_musicbrainz_failure_preserves_direct_deezer_enrichment(): void {
		$this->requests = array(
			array( 'https://musicbrainz.org/ws/2/url?resource=' . rawurlencode( self::DEEZER ) . '&inc=artist-rels&fmt=json', null ),
			array( 'https://api.deezer.com/artist/399', 'deezer' ),
		);
		$result         = Resolver::resolve( self::DEEZER );
		$this->assertSame( array( 'deezer' => self::DEEZER ), $result['links'] );
		$this->assertSame( 4131172, $result['stats'][0]['value'] );
		$this->assertSame( array(), $this->requests );
	}

	/** Local apply never touches manual links or images; cron reads only saved links. */
	public function test_apply_preserves_manual_fields_and_refresh_keeps_last_good_stats(): void {
		wp_set_current_user( $this->create_admin_user( 'superadmin' ) );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$id = (int) self::factory()->post->create( array( 'post_type' => 'artist_profile' ) );
			update_post_meta( $id, '_spotify_url', 'https://open.spotify.com/artist/0' );
			update_post_meta( $id, '_website_url', 'https://artist.example/' );
			update_post_meta( $id, '_thumbnail_id', 123 );
			update_post_meta( $id, '_apple_music_url', '' );
			$record  = array(
				'links'  => array(
					'spotify'     => self::SPOTIFY,
					'apple_music' => self::APPLE,
					'website'     => 'https://radiohead.com/',
					'bandcamp'    => 'https://radiohead.bandcamp.com/',
					'deezer'      => self::DEEZER,
				),
				'images' => array( array( 'url' => 'https://example.org/photo.jpg' ) ),
				'stats'  => array(),
			);
			$applied = extrachill_artist_platform_apply_resolved_platforms( $id, $record );
			$this->assertSame( array( 'apple_music', 'bandcamp', 'deezer' ), array_keys( $applied ) );
			$this->assertSame( self::APPLE, get_post_meta( $id, '_apple_music_url', true ) );
			$this->assertSame( 'https://open.spotify.com/artist/0', get_post_meta( $id, '_spotify_url', true ) );
			$this->assertSame( 'https://artist.example/', get_post_meta( $id, '_website_url', true ) );
			$this->assertSame( 123, get_post_thumbnail_id( $id ) );

			Artist_Platform_Stats::schedule();
			$this->assertIsInt( wp_next_scheduled( Artist_Platform_Stats::REFRESH_HOOK ) );
			$this->requests = array( array( 'https://api.deezer.com/artist/399', 'deezer' ) );
			do_action( Artist_Platform_Stats::REFRESH_HOOK );
			$snapshot = get_post_meta( $id, Artist_Platform_Stats::DEEZER_STATS, true );
			$this->assertSame( self::DEEZER, $snapshot['source_url'] );
			$this->assertSame( 4131172, $snapshot['stats'][0]['value'] );
			$this->assertSame( array(), $this->requests );

			// A fresh snapshot does not query again. An outage does not clear stale data.
			do_action( Artist_Platform_Stats::REFRESH_HOOK );
			$snapshot['stats'][0]['fetched_at'] = gmdate( DATE_RFC3339, time() - 2 * DAY_IN_SECONDS );
			update_post_meta( $id, Artist_Platform_Stats::DEEZER_STATS, $snapshot );
			$this->requests = array( array( 'https://api.deezer.com/artist/399', null ) );
			do_action( Artist_Platform_Stats::REFRESH_HOOK );
			$this->assertSame( $snapshot, get_post_meta( $id, Artist_Platform_Stats::DEEZER_STATS, true ) );
			$this->assertSame( array(), $this->requests );
		} finally {
			restore_current_blog();
		}
	}
}
