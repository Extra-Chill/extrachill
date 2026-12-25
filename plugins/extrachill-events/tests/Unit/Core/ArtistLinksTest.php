<?php
/**
 * Artist archive links and the page-cache purge that follows them.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Renders real term links through Data Machine Events and the theme's icons. */
final class ArtistLinksTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var int Artist term ID. */
	private int $artist;

	/** @var string[] Cached pages this test wrote. */
	private array $cached = array();

	public function set_up(): void {
		$this->enter_events_site();
		$this->artist = $this->create_term( 'artist', 'Example' );
	}

	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->cached );
		$this->leave_events_site();
	}

	/** Render the links of the artist archive. */
	private function render(): string {
		$this->assertSame( 30, has_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_links' ) );
		ob_start();
		extrachill_events_render_artist_links( get_term( $this->artist, 'artist' ) );
		return (string) ob_get_clean();
	}

	/** Cache a term archive the way a visitor's request does. */
	private function cache_archive( int $term_id, string $taxonomy ): string {
		$key  = extrachill_cache_key( extrachill_cache_normalize_url_identity( get_term_link( $term_id, $taxonomy ) ) );
		$file = extrachill_cache_file_path( $key, get_current_blog_id() );
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, 'cached' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Seeds a cached page.
		$this->cached[] = $file;
		return $file;
	}

	public function test_empty_profile_renders_nothing(): void {
		$this->assertSame( '', $this->render() );
	}

	public function test_instagram_renders_without_other_links(): void {
		update_term_meta( $this->artist, 'instagram', 'the.band' );
		$html = $this->render();
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
		$this->assertSame( 1, substr_count( $html, 'href="https://www.instagram.com/the.band/"' ) );
	}

	public function test_links_render_in_a_stable_order_with_theme_icons(): void {
		update_term_meta( $this->artist, 'instagram', 'the.band' );
		update_term_meta(
			$this->artist,
			'links',
			array(
				'website'     => 'https://example.com/?q=artist&ref=music',
				'apple_music' => 'https://music.apple.com/artist/example',
				'x'           => 'https://x.com/example',
				'facebook'    => 'https://www.facebook.com/example',
				'tiktok'      => 'https://www.tiktok.com/@example',
				'youtube'     => 'https://www.youtube.com/@example',
				'soundcloud'  => 'https://soundcloud.com/example',
				'bandcamp'    => 'https://example.bandcamp.com',
				'spotify'     => 'https://open.spotify.com/artist/example',
			)
		);
		$html = $this->render();

		preg_match_all( '/<a href="([^"]+)" target="_blank" rel="noopener" aria-label="([^"]+)">/', $html, $anchors );
		$this->assertSame(
			array( 'Spotify', 'Apple Music', 'Bandcamp', 'SoundCloud', 'YouTube', 'TikTok', 'Facebook', 'X', 'Website', 'Instagram' ),
			$anchors[2],
			'Labels and outbound attributes are stable regardless of stored order.'
		);
		$this->assertSame(
			array(
				'https://open.spotify.com/artist/example',
				'https://music.apple.com/artist/example',
				'https://example.bandcamp.com',
				'https://soundcloud.com/example',
				'https://www.youtube.com/@example',
				'https://www.tiktok.com/@example',
				'https://www.facebook.com/example',
				'https://x.com/example',
				'https://example.com/?q=artist&#038;ref=music',
				'https://www.instagram.com/the.band/',
			),
			$anchors[1],
			'Outbound URLs are escaped.'
		);
		$this->assertMatchesRegularExpression( '/aria-label="Apple Music">\s*Apple Music\s*<\/a>/', $html, 'Use text when a platform has no sprite icon.' );
		$this->assert_theme_classes( $html );

		preg_match_all( '/<use href="#([^"]+)"/', $html, $icons );
		$this->assertSame( array( 'spotify', 'bandcamp', 'soundcloud', 'youtube', 'tiktok', 'facebook', 'x-twitter', 'globe', 'instagram' ), $icons[1] );
		$sprite = (string) file_get_contents( WP_PLUGIN_DIR . '/extrachill-theme/assets/fonts/extrachill.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local theme sprite.
		foreach ( $icons[1] as $icon ) {
			$this->assertStringContainsString( 'id="' . $icon . '"', $sprite );
		}
	}

	public function test_only_artist_link_and_handle_changes_purge_the_archive(): void {
		$venue = $this->create_term( 'venue', 'Example Hall' );
		// Each write is a different hook: added, updated, then deleted term meta.
		$changes = array(
			'added'   => static fn( int $term_id, string $key ) => add_term_meta( $term_id, $key, 'one' ),
			'updated' => static fn( int $term_id, string $key ) => update_term_meta( $term_id, $key, 'two' ),
			'deleted' => static fn( int $term_id, string $key ) => delete_term_meta( $term_id, $key ),
		);
		foreach ( $changes as $change => $write ) {
			foreach ( array( 'links', 'instagram' ) as $key ) {
				$page = $this->cache_archive( $this->artist, 'artist' );
				$this->assertNotFalse( $write( $this->artist, $key ) );
				$this->assertFileDoesNotExist( $page, "$key $change" );
			}

			$page       = $this->cache_archive( $this->artist, 'artist' );
			$venue_page = $this->cache_archive( $venue, 'venue' );
			$this->assertNotFalse( $write( $this->artist, 'unrelated' ) );
			$this->assertNotFalse( $write( $venue, 'links' ) );
			$this->assertFileExists( $page, "unrelated $change" );
			$this->assertFileExists( $venue_page, "venue links $change" );
		}
	}
}
