<?php
/**
 * The preview-link-page ability: page selection, styles, contrast and screenshots.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/LinkPageStorageFixtures.php';

final class PreviewLinkPageTest extends EC_Artist_Platform_TestCase {
	use LinkPageStorageFixtures;

	private const IMAGE_URL = 'https://example.org/background.jpg';

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	private int $artist_id;
	private int $link_page_id;

	/** Capture jobs the screenshot runner received. */
	private array $jobs = array();

	/** Background image URLs fetched over HTTP. */
	private array $requests = array();

	protected function setUp(): void {
		parent::setUp();
		$this->use_separate_link_page_storage();
		$this->artist_id    = $this->create_managed_artist( 'Preview Band' );
		$this->link_page_id = $this->create_stored_link_page(
			$this->artist_id,
			'preview-band',
			array(
				'--link-page-card-bg-color'   => '#fff',
				'--link-page-link-text-color' => '#000000',
				'--link-page-button-bg-color' => '#ffffff',
			)
		);
	}

	protected function tearDown(): void {
		$dir = $this->preview_dir();
		foreach ( is_dir( $dir ) ? $this->preview_files() : array() as $file ) {
			wp_delete_file( $dir . '/' . $file );
		}
		parent::tearDown();
	}

	private function preview( array $input = array() ) {
		return extrachill_artist_platform_ability_preview_link_page( $input + array( 'artist_id' => $this->artist_id ) );
	}

	private function preview_dir(): string {
		return wp_upload_dir()['basedir'] . '/link-page-previews';
	}

	private function preview_files(): array {
		return is_dir( $this->preview_dir() ) ? array_values( array_diff( scandir( $this->preview_dir() ), array( '.', '..' ) ) ) : array();
	}

	/** Replace Chromium: write a 1x1 PNG, or leave a partial file and fail. */
	private function use_screenshot_runner( ?WP_Error $error = null ): void {
		$this->ec_inject_filter(
			'extrachill_artist_platform_preview_screenshot_runner',
			fn() => function ( $job ) use ( $error ) {
				$this->jobs[] = $job;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test image.
				file_put_contents( $job['output'], base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ) );
				return $error ?? true;
			}
		);
	}

	public function test_ability_is_read_only_and_requires_an_artist_manager(): void {
		$ability = wp_get_ability( 'extrachill/preview-link-page' );
		$input   = array( 'artist_id' => $this->artist_id );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		$this->assertTrue( $ability->check_permissions( $input ) );
		$this->assertTrue( wp_get_ability( 'extrachill/save-link-page-styles' )->check_permissions( $input + array( 'css_vars' => array() ) ) );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $ability->check_permissions( $input ) );
		$this->assertSame( 'artist_access_denied', $this->preview()->get_error_code() );
	}

	public function test_preview_reports_the_artists_own_page_with_resolved_styles(): void {
		$other_page = $this->create_stored_link_page( $this->create_artist_profile( 'Other Band' ), 'other-band' );
		$preview    = $this->preview( array( 'link_page_id' => $other_page ) );

		$this->assertNotWPError( $preview );
		$this->assertSame( ec_get_link_page_public_url( $this->link_page_id ), $preview['public_url'] );
		$this->assertStringEndsWith( '/preview-band/', $preview['public_url'] );
		$this->assertSame(
			array(
				'width'  => 390,
				'height' => 844,
			),
			$preview['viewport']
		);
		$this->assertSame( '#fff', $preview['resolved_styles']['--link-page-card-bg-color'] );
		$this->assertSame( '#000000', $preview['resolved_styles']['--link-page-button-hover-text-color'], 'Hover text derives from link text.' );
		$this->assertSame( 21.0, $preview['contrast_report']['button_text_on_button']['ratio'] );
		$this->assertSame( $preview['contrast_report']['page_text_on_background'], $preview['contrast_report']['icons_on_background'], 'Icons default to page text.' );
		$this->assertSame( 'unavailable', $preview['screenshot']['status'] );
		$this->assertNull( $preview['screenshot']['url'] );
	}

	public function test_viewport_and_target_validation(): void {
		$viewport = array(
			'width'  => 800,
			'height' => 600,
		);
		$this->assertSame( $viewport, $this->preview( array( 'viewport' => $viewport ) )['viewport'] );

		$viewport['width'] = 0;
		$this->assertSame( 'invalid_viewport', $this->preview( array( 'viewport' => $viewport ) )->get_error_code() );
		$this->assertSame( 'missing_artist_id', extrachill_artist_platform_ability_preview_link_page( array() )->get_error_code() );

		$without_page = $this->create_managed_artist( 'Pageless Band' );
		$this->assertSame( 'no_link_page', extrachill_artist_platform_ability_preview_link_page( array( 'artist_id' => $without_page ) )->get_error_code() );
	}

	public function test_missing_chromium_reports_unavailable(): void {
		$this->ec_inject_filter( 'extrachill_artist_platform_preview_chrome_path', static fn() => '/nonexistent/chrome' );
		$preview = $this->preview();

		$this->assertSame( 'unavailable', $preview['screenshot']['status'] );
		$this->assertNull( $preview['screenshot']['url'] );
		$this->assertStringContainsString( 'EXTRACHILL_PREVIEW_CHROME_PATH', $preview['screenshot']['reason'] );
		$this->assertArrayHasKey( 'page_text_on_background', $preview['contrast_report'] );
		$this->assertSame( array(), $this->preview_files() );
	}

	public function test_capture_stores_one_image_of_the_public_url_per_page(): void {
		$other_page = $this->create_stored_link_page( $this->create_artist_profile( 'Other Band' ), 'other-band' );
		$this->use_screenshot_runner();
		$shot       = $this->preview(
			array(
				'link_page_id' => $other_page,
				'url'          => 'http://169.254.169.254/latest/meta-data',
			)
		)['screenshot'];
		$public_url = ec_get_link_page_public_url( $this->link_page_id );
		$file       = $this->link_page_id . '.png';

		$this->assertSame( 'captured', $shot['status'] );
		$this->assertSame( $public_url, $this->jobs[0]['url'], 'Only the artist selects the captured page.' );
		$this->assertSame( array( 390, 844, 30, '' ), array( $this->jobs[0]['width'], $this->jobs[0]['height'], $this->jobs[0]['timeout'], $this->jobs[0]['resolve_ip'] ) );
		$this->assertStringStartsWith( wp_upload_dir()['baseurl'] . "/link-page-previews/{$file}?v=", $shot['url'] );
		$this->assertFileExists( $this->preview_dir() . '/' . $file );
		$this->assertTrue( $shot['full_page'] );
		$this->assertSame( 1, $shot['width'], 'Dimensions come from the capture.' );
		$this->assertNotFalse( strtotime( $shot['captured_at'] ) );

		$this->preview(
			array(
				'viewport' => array(
					'width'  => 1280,
					'height' => 800,
				),
			)
		);
		$this->assertSame( 1280, $this->jobs[1]['width'] );
		$this->assertSame( array( $file ), $this->preview_files(), 'A new capture replaces the old one.' );

		$this->assertSame( 'skipped', $this->preview( array( 'screenshot' => false ) )['screenshot']['status'] );
		$this->assertCount( 2, $this->jobs );
	}

	public function test_origin_pin_accepts_only_an_ip_address(): void {
		$this->use_screenshot_runner();
		$pin = '127.0.0.1';
		$this->ec_inject_filter(
			'extrachill_artist_platform_preview_resolve_ip',
			static function () use ( &$pin ) {
				return $pin;
			}
		);
		$this->preview();
		$this->assertSame( '127.0.0.1', $this->jobs[0]['resolve_ip'] );
		$this->assertSame( ec_get_link_page_public_url( $this->link_page_id ), $this->jobs[0]['url'] );

		$pin = 'evil.example --remote-debugging-port=9222';
		$this->preview();
		$this->assertSame( '', $this->jobs[1]['resolve_ip'] );
	}

	public function test_failed_capture_reports_the_reason_and_removes_the_partial_file(): void {
		$this->use_screenshot_runner( new WP_Error( 'screenshot_timeout', 'Capture timed out after 30s.' ) );
		$shot = $this->preview()['screenshot'];

		$this->assertCount( 1, $this->jobs );
		$this->assertSame( 'unavailable', $shot['status'] );
		$this->assertStringContainsString( 'timed out', $shot['reason'] );
		$this->assertSame( array(), $this->preview_files() );
	}

	/** The sandbox cannot start node, so the browser script is checked as text. */
	public function test_browser_script_waits_for_load_and_blocks_tracking(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source file.
		$script = file_get_contents( dirname( __DIR__ ) . '/inc/abilities/handlers/preview-link-page-screenshot.php' );
		$this->assertStringContainsString( "waitUntil: 'load'", $script );
		$this->assertStringNotContainsString( 'networkidle', $script );
		$this->assertStringContainsString( 'ecLinkEditHandoffAttempted', $script );
		$this->assertStringContainsString( 'route.abort()', $script );
		$this->assertStringContainsString( '\\/extrachill\\/v1\\/analytics\\/', $script );
		$this->assertStringContainsString( 'track-page-view', $script );
	}

	/** Contrast for black page text on white, white link text on black buttons. */
	private function contrast( array $styles = array(), array $settings = array() ): array {
		return extrachill_artist_platform_preview_contrast(
			$styles + array(
				'--link-page-background-type'  => 'color',
				'--link-page-background-color' => '#ffffff',
				'--link-page-text-color'       => '#000000',
				'--link-page-link-text-color'  => '#ffffff',
				'--link-page-button-bg-color'  => '#000000',
				'--link-page-card-bg-color'    => 'rgba(0, 0, 0, 0.4)',
			),
			$settings
		);
	}

	public function test_color_parsing_and_compositing(): void {
		$this->assertSame( 153.0, extrachill_artist_platform_preview_composite( array( 0, 0, 0, 0.4 ), array( 255, 255, 255, 1 ) )[0] );
		$this->assertNull( extrachill_artist_platform_preview_color( 'var(--unknown)' ) );
		$this->assertNull( extrachill_artist_platform_preview_color( 'rgb(999,0,0)' ) );

		$solid = $this->contrast();
		$this->assertSame( 21.0, $solid['page_text_on_background']['ratio'] );
		$this->assertSame( 21.0, $solid['button_text_on_button']['ratio'] );
		$this->assertSame( $solid['page_text_on_background'], $solid['icons_on_background'] );
	}

	public function test_image_without_a_source_is_unknown_but_opaque_buttons_are_measured(): void {
		$report = $this->contrast( array( '--link-page-background-type' => 'image' ), array( 'overlay_enabled' => true ) );
		$this->assertSame( 'unknown', $report['page_text_on_card']['status'] );
		$this->assertSame( 'pass', $report['button_text_on_button']['status'] );
	}

	public function test_gradient_reports_every_stop_and_the_worst_ratio(): void {
		$overlay  = array( 'overlay_enabled' => true );
		$gradient = array(
			'--link-page-background-type'            => 'gradient',
			'--link-page-background-gradient-start'  => '#003A5C',
			'--link-page-background-gradient-end'    => '#00726E',
			'--link-page-background-gradient-middle' => '',
			'--link-page-icon-color'                 => '#FF8C00',
		);
		$report   = $this->contrast( $gradient, $overlay );
		$this->assertNotEmpty( $report );
		foreach ( $report as $name => $entry ) {
			$this->assertCount( 2, $entry['stops'], $name );
			$this->assertNotNull( $entry['ratio'], $name );
			$this->assertSame( min( array_column( $entry['stops'], 'ratio' ) ), $entry['ratio'], $name );
			foreach ( $entry['stops'] as $stop ) {
				$solid = $this->contrast(
					array(
						'--link-page-background-color' => $stop['color'],
						'--link-page-icon-color'       => '#FF8C00',
					),
					$overlay
				);
				$this->assertSame( $solid[ $name ]['ratio'], $stop['ratio'], $name );
			}
		}
		$this->assertNotSame( $report['page_text_on_background']['ratio'], $report['icons_on_background']['ratio'] );

		$other_link_text = $this->contrast( array( '--link-page-link-text-color' => '#123456' ) + $gradient, $overlay );
		$this->assertSame( $report['icons_on_background'], $other_link_text['icons_on_background'] );
		$this->assertSame( $report['icons_on_card'], $other_link_text['icons_on_card'] );

		$three = $this->contrast( array( '--link-page-background-gradient-middle' => '#ffffff' ) + $gradient );
		$this->assertSame( array( '#003A5C', '#ffffff', '#00726E' ), array_column( $three['page_text_on_background']['stops'], 'color' ) );
	}

	private function image_styles(): array {
		return array(
			'--link-page-background-type'      => 'image',
			'--link-page-background-image-url' => 'url("' . self::IMAGE_URL . '")',
			'--link-page-overlay-color'        => 'rgba(0, 0, 0, 0.5)',
		);
	}

	/** Answer background image requests. */
	private function serve_background( int $status, string $body ): void {
		$this->ec_inject_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status, $body ) {
				$this->requests[] = $url;
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
	}

	/** An 8x8 white image. */
	private function white_png(): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test image.
		return base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWP8//8/AzbAhFV00EoAAFbUAw00q2Z5AAAAAElFTkSuQmCC' );
	}

	private function sample_key(): string {
		return 'ec_preview_average_' . md5( '0|' . self::IMAGE_URL . '|' );
	}

	public function test_background_image_average_is_composited_from_the_storage_site_cache(): void {
		$this->serve_background( 404, '' );
		$this->on_storage( fn() => set_transient( $this->sample_key(), array( 'color' => array( 255, 255, 255, 1.0 ) ), 300 ) );
		set_transient( $this->sample_key(), array( 'color' => array( 0, 0, 0, 1.0 ) ), 300 );

		$this->assertSame( 21.0, $this->contrast( $this->image_styles() )['page_text_on_background']['ratio'] );
		$overlay = $this->contrast( $this->image_styles(), array( 'overlay_enabled' => true ) );
		$this->assertEqualsWithDelta( 5.2808, $overlay['page_text_on_background']['ratio'], 0.0001 );
		$this->assertLessThan( $overlay['page_text_on_background']['ratio'], $overlay['page_text_on_card']['ratio'] );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_unreadable_background_image_is_unknown_and_cached(): void {
		$this->serve_background( 404, '' );
		$entry = $this->contrast( $this->image_styles() )['page_text_on_background'];
		$this->assertSame( 'unknown', $entry['status'] );
		$this->assertNotEmpty( $entry['reason'] );

		$this->contrast( $this->image_styles() );
		$this->assertSame( array( self::IMAGE_URL ), $this->requests );
		$this->assertSame( array( 'color' => null ), $this->on_storage( fn() => get_transient( $this->sample_key() ) ) );
		$this->assertFalse( get_transient( $this->sample_key() ) );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	/** Report contrast over a white attachment stored with the Link Page. */
	private function contrast_over_attachment(): array {
		$attachment_id = $this->on_storage(
			function () {
				$upload = wp_upload_bits( 'preview-background.png', null, $this->white_png() );
				$this->assertFalse( $upload['error'] );
				return (int) self::factory()->attachment->create_object( $upload['file'], 0, array( 'post_mime_type' => 'image/png' ) );
			}
		);
		$this->serve_background( 404, '' );
		try {
			return $this->contrast( $this->image_styles(), array( 'background_image_id' => $attachment_id ) );
		} finally {
			$this->on_storage( static fn() => wp_delete_attachment( $attachment_id, true ) );
		}
	}

	public function test_background_attachment_is_read_from_the_storage_site(): void {
		$this->contrast_over_attachment();
		$this->assertSame( array(), $this->requests, 'The local file is read, not the URL.' );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_background_attachment_pixels_are_decoded(): void {
		if ( ! function_exists( 'imagecreatefromstring' ) && ! class_exists( 'Imagick' ) ) {
			$this->markTestSkipped( 'Requires GD or Imagick to decode an image.' );
		}
		$this->assertSame( 21.0, $this->contrast_over_attachment()['page_text_on_background']['ratio'] );
	}
}
