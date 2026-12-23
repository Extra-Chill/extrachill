<?php
/**
 * Editor saves write and answer from the Link Page storage site.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/LinkPageStorageFixtures.php';

final class LinkPageEditorSaveTest extends EC_Artist_Platform_TestCase {
	use LinkPageStorageFixtures;

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	private int $artist_id;
	private int $link_page_id;

	protected function setUp(): void {
		parent::setUp();
		$this->use_separate_link_page_storage();
		$this->artist_id    = $this->create_managed_artist( 'Editor Save Band' );
		$this->link_page_id = $this->create_stored_link_page( $this->artist_id, 'editor-save-band' );
	}

	/** Create an image attachment, optionally with a fixed ID. */
	private function create_image( string $file, int $import_id = 0 ): int {
		return (int) self::factory()->attachment->create_object(
			$file,
			0,
			array(
				'post_mime_type' => 'image/png',
				'import_id'      => $import_id,
			)
		);
	}

	/** Save a profile image from the current site and compare it with a fresh read. */
	private function assert_profile_image_round_trip( int $image_id, string $expected_url ): void {
		$caller = get_current_blog_id();
		$saved  = extrachill_artist_platform_ability_save_link_page_settings(
			array(
				'artist_id'        => $this->artist_id,
				'profile_image_id' => $image_id,
			)
		);
		$this->assertNotWPError( $saved, "Image {$image_id} saved from blog {$caller}." );
		$read = extrachill_artist_platform_ability_get_link_page_data( array( 'artist_id' => $this->artist_id ) );
		$this->assertNotWPError( $read );

		$message = "Image {$image_id} saved from blog {$caller}.";
		$this->assertSame( $expected_url, $saved['profile_img_url'], $message );
		$this->assertSame( $saved['profile_img_url'], $read['profile_img_url'], $message );
		$this->assertSame( $image_id, $saved['settings']['profile_image_id'], $message );
		$this->assertSame( $caller, get_current_blog_id(), $message );
	}

	/** Media that does not exist is refused, and the saved setting is kept. */
	private function assert_missing_image_is_refused( int $missing_id ): void {
		$caller = get_current_blog_id();
		$result = extrachill_artist_platform_ability_save_link_page_settings(
			array(
				'artist_id'        => $this->artist_id,
				'profile_image_id' => $missing_id,
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_profile_image', $result->get_error_code() );
		$this->assertSame( '', extrachill_artist_platform_ability_get_link_page_data( array( 'artist_id' => $this->artist_id ) )['profile_img_url'] );
		$this->assertSame( $caller, get_current_blog_id() );
	}

	public function test_profile_image_resolves_on_the_storage_site_from_any_caller(): void {
		$image_id  = $this->on_storage(
			function () {
				// The save copies the file to the artist site, so it must exist.
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 1x1 PNG.
				$upload = wp_upload_bits( 'page-owned.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ) );
				$this->assertFalse( $upload['error'] );
				return $this->create_image( $upload['file'] );
			}
		);
		$image_url = $this->on_storage( static fn() => wp_get_attachment_url( $image_id ) );

		// The artist site has its own media: the same ID there is another file,
		// and the artist has a thumbnail the page must not fall back to.
		$this->assertNull( get_post( $image_id ) );
		$this->assertSame( $image_id, $this->create_image( '2026/01/wrong-site.jpg', $image_id ) );
		$thumbnail_id = $this->create_image( '2026/01/artist-thumbnail.jpg' );
		$this->assertNotSame( $image_id, $thumbnail_id );
		set_post_thumbnail( $this->artist_id, $thumbnail_id );

		$lookup_blogs = array();
		$this->ec_inject_filter(
			'wp_get_attachment_url',
			static function ( $url, $attachment_id ) use ( $image_id, &$lookup_blogs ) {
				if ( $image_id === (int) $attachment_id ) {
					$lookup_blogs[] = get_current_blog_id();
				}
				return $url;
			}
		);

		$missing_id = $image_id + 100000;
		foreach ( array( $this->artist_blog_id(), $this->storage_blog_id, $this->main_blog_id() ) as $caller ) {
			ec_with_blog(
				$caller,
				function () use ( $image_id, $image_url, $missing_id ) {
					$this->assert_profile_image_round_trip( $image_id, $image_url );
					$this->assert_profile_image_round_trip( 0, '' );
					$this->assert_missing_image_is_refused( $missing_id );
				}
			);
		}

		$this->assert_profile_image_round_trip( $image_id, $image_url );
		$data = ec_get_link_page_data( $this->artist_id, $this->link_page_id );
		$this->assertSame( $image_url, $data['profile_img_url'] );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
		$this->assertSame( array( $this->storage_blog_id ), array_values( array_unique( $lookup_blogs ) ) );

		$preview = ec_get_link_page_data( $this->artist_id, $this->link_page_id, array( 'profile_img_url' => 'https://preview.example/image.jpg' ) );
		$this->assertSame( 'https://preview.example/image.jpg', $preview['profile_img_url'] );

		// Media deleted after it was saved: no URL, and no artist-site fallback.
		$this->on_storage( fn() => update_post_meta( $this->link_page_id, '_link_page_profile_image_id', $missing_id ) );
		$this->assertSame( '', ec_get_link_page_data( $this->artist_id, $this->link_page_id )['profile_img_url'] );
	}

	private function save_styles( array $css_vars ) {
		return extrachill_artist_platform_ability_save_link_page_styles(
			array(
				'artist_id' => $this->artist_id,
				'css_vars'  => $css_vars,
			)
		);
	}

	private function stored_styles() {
		return $this->on_storage( fn() => get_post_meta( $this->link_page_id, '_link_page_custom_css_vars', true ) );
	}

	public function test_partial_style_save_merges_on_the_storage_site(): void {
		// The same ID on the artist site is an unrelated post.
		$this->assertNull( get_post( $this->link_page_id ) );
		self::factory()->post->create( array( 'import_id' => $this->link_page_id ) );
		$decoy = array( '--link-page-text-color' => '#010101' );
		update_post_meta( $this->link_page_id, '_link_page_custom_css_vars', $decoy );

		$saved_pages = array();
		$this->ec_inject_filter(
			'ec_link_page_persistence_saved',
			static function ( $page_id, $meta_keys ) use ( &$saved_pages ) {
				// The artist identity push may also save schema fields here.
				if ( in_array( '_link_page_custom_css_vars', $meta_keys, true ) ) {
					$saved_pages[] = array( get_current_blog_id(), (int) $page_id, $meta_keys );
				}
			}
		);

		$palette = array(
			'--link-page-background-color'          => '#112233',
			'--link-page-button-bg-color'           => '#FF3D8B',
			'--link-page-background-gradient-start' => '#223344',
			'--link-page-background-gradient-end'   => '#556677',
			'--link-page-text-color'                => '#ffffff',
		);
		$this->assertNotWPError( $this->save_styles( $palette ) );
		$this->assertEquals( $palette, $this->stored_styles() );

		// Only the sanitized incoming key changes; unsent colors keep their values.
		$result   = $this->save_styles( array( '--link-page-text-color' => '  #aabbcc  ' ) );
		$expected = array_merge( $palette, array( '--link-page-text-color' => '#aabbcc' ) );
		$this->assertNotWPError( $result );
		$this->assertEquals( $expected, $this->stored_styles() );
		$this->assertEquals( $expected, array_intersect_key( $result['css_vars'], $expected ) );
		$this->assertSame( $this->link_page_id, $result['link_page_id'] );

		$editable = array(
			'--link-page-card-bg-color'           => '#123456',
			'--link-page-button-hover-text-color' => '#abcdef',
		);
		$this->assertNotWPError( $this->save_styles( $editable ) );
		$this->assertEquals( array_merge( $expected, $editable ), $this->stored_styles() );

		$this->assertSame(
			array_fill( 0, 3, array( $this->storage_blog_id, $this->link_page_id, array( '_link_page_custom_css_vars' ) ) ),
			$saved_pages
		);
		$this->assertSame( $decoy, get_post_meta( $this->link_page_id, '_link_page_custom_css_vars', true ) );
	}

	public function test_invalid_styles_fail_before_storage_and_storage_errors_propagate(): void {
		$stored = array( '--link-page-text-color' => '#ffffff' );
		$this->assertNotWPError( $this->save_styles( $stored ) );

		$writes = 0;
		$this->ec_inject_filter(
			'update_post_metadata',
			static function ( $check, $page_id, $meta_key ) use ( &$writes ) {
				$writes += '_link_page_custom_css_vars' === $meta_key ? 1 : 0;
				return $check;
			}
		);
		$this->assertWPError( $this->save_styles( array( '--link-page-text-color' => 'red;display:none' ) ) );
		$this->assertSame( 0, $writes );
		$this->assertSame( $stored, $this->stored_styles() );

		$this->fail_meta_updates( 'post', 1, '_link_page_custom_css_vars' );
		$failed = $this->save_styles( array( '--link-page-text-color' => '#000000' ) );
		$this->assertWPError( $failed );
		$this->assertSame( 'link_page_save_failed', $failed->get_error_code() );
		$this->assertSame( '_link_page_custom_css_vars', $failed->get_error_data()['meta_key'] );
		$this->assertSame( $stored, $this->stored_styles() );
	}

	/** Guards #1170. */
	public function test_button_finish_saves_only_the_sent_style_and_refuses_unknown_values(): void {
		$saved_pages = array();
		$this->ec_inject_filter(
			'ec_link_page_persistence_saved',
			static function ( $page_id, $meta_keys ) use ( &$saved_pages ) {
				if ( in_array( '_link_page_custom_css_vars', $meta_keys, true ) ) {
					$saved_pages[] = (int) $page_id;
				}
			}
		);
		$gloss  = array( '--link-page-button-finish' => 'gloss' );
		$result = $this->save_styles( $gloss );
		$this->assertNotWPError( $result );
		$this->assertSame( 'gloss', $result['css_vars']['--link-page-button-finish'] );
		$this->assertSame( $gloss, $this->stored_styles() );
		$this->assertSame( $this->link_page_id, $result['link_page_id'] );

		$this->assertWPError( $this->save_styles( array( '--link-page-button-finish' => 'shiny' ) ) );
		$this->assertSame( $gloss, $this->stored_styles() );
		$this->assertSame( array( $this->link_page_id ), $saved_pages, 'An unknown finish never reaches storage.' );
	}

	/** Link Page meta belongs to the storage site, so no handler may read it directly. */
	public function test_no_ability_handler_touches_link_page_meta_on_the_caller_site(): void {
		$handlers = glob( dirname( __DIR__ ) . '/inc/abilities/handlers/*.php' );
		$this->assertNotEmpty( $handlers );
		foreach ( $handlers as $file ) {
			$this->assertDoesNotMatchRegularExpression(
				'/\b(?:get|update|delete)_post_meta\(\s*\$link_page_id\b/',
				php_strip_whitespace( $file ),
				basename( $file )
			);
		}
	}
}
