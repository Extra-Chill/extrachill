<?php
/**
 * Host-panel pass image upload (extrachill#1118): authorization and file
 * validation run before anything reaches the media library.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Uploads real image files into the Events media library. */
final class GuestListPassImageUploadTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	/** A 1x1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private int $event;
	private int $manager;
	private string $upload = '';

	/** Files that got past the plugin's own checks to WordPress' upload handler. */
	private int $handled = 0;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->event   = $this->create_event();
		$this->manager = $this->create_user( 'editor' );
		$this->handled = 0;
		add_filter(
			'wp_handle_upload_prefilter',
			function ( $file ) {
				++$this->handled;
				return $file;
			}
		);
	}

	public function tear_down(): void {
		$_FILES = array();
		wp_delete_file( $this->upload );
		$this->tear_down_events_site();
	}

	private function file( string $name, int $size = 2048, int $error = UPLOAD_ERR_OK ): void {
		$this->upload = (string) tempnam( sys_get_temp_dir(), 'ec-pass-image' );
		file_put_contents( $this->upload, base64_decode( self::PNG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test fixture.
		$_FILES['pass_image'] = array(
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $this->upload,
			'error'    => $error,
			'size'     => $size,
		);
	}

	/** Upload as a user and require a refusal before the media library. */
	private function assert_refused( string $code, int $user_id ): void {
		$result = extrachill_events_handle_pass_image_upload( $this->event, $user_id );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 0, $this->handled );
		$this->assertSame( array(), get_children( array( 'post_parent' => $this->event ) ) );
	}

	public function test_a_user_who_cannot_manage_the_event_is_rejected(): void {
		$this->file( 'deer.png' );
		$this->assert_refused( 'forbidden', $this->create_user() );
	}

	public function test_a_failed_upload_is_rejected(): void {
		$this->file( 'deer.png', 2048, UPLOAD_ERR_PARTIAL );
		$this->assert_refused( 'invalid_pass_image', $this->manager );
	}

	public function test_an_oversized_image_is_rejected(): void {
		$this->file( 'deer.png', EXTRACHILL_EVENTS_PASS_IMAGE_MAX_BYTES + 1 );
		$this->assert_refused( 'invalid_pass_image', $this->manager );
	}

	public function test_a_non_image_file_is_rejected(): void {
		$this->file( 'guest-list.pdf' );
		$this->assert_refused( 'invalid_pass_image', $this->manager );
	}

	public function test_a_manager_uploads_an_image_attached_to_the_event(): void {
		$this->file( 'deer.png' );
		// PHP only accepts files from a real POST, so store the refused file where WordPress would have moved it.
		add_filter(
			'wp_handle_upload_overrides',
			static function ( $overrides ) {
				$overrides['upload_error_handler'] = static function ( $file ) {
					$stored = wp_upload_bits( $file['name'], null, file_get_contents( $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
					return array(
						'file' => $stored['file'],
						'url'  => $stored['url'],
						'type' => $stored['type'],
					);
				};
				return $overrides;
			}
		);

		$image_id = extrachill_events_handle_pass_image_upload( $this->event, $this->manager );

		$this->assertIsInt( $image_id );
		$this->assertSame( 1, $this->handled );
		$image = get_post( $image_id );
		$this->assertSame( 'attachment', $image->post_type );
		$this->assertSame( 'image/png', $image->post_mime_type );
		$this->assertSame( $this->event, $image->post_parent );
		$this->assertSame( $this->manager, (int) $image->post_author );
		wp_delete_attachment( $image_id, true );
	}
}
