<?php
/**
 * Tests for which site a media upload lands on and what is undone when a step fails.
 *
 * @package ExtraChill\API\Tests
 */

require_once dirname( __DIR__, 3 ) . '/support/RestoresAbilities.php';
require_once WP_PLUGIN_DIR . '/extrachill-users/tests/support/fixtures.php';

/** Uploads real files through /extrachill/v1/media from the artist site. */
class MediaStorageTest extends WP_UnitTestCase {

	use ExtraChill_API_Restores_Abilities;

	/** A 1x1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private int $artist_blog;
	private int $storage_blog;
	private int $user_id;
	private int $artist_id;
	private int $page_id;

	/** Media steps in order, as [step, blog ID, detail]. */
	private array $events = array();

	/** Files WordPress stored, as paths. */
	private array $stored_files = array();

	/** Avatars are stored on Community, which the shared harness does not create. */
	public static function wpSetUpBeforeClass(): void {
		self::assertTrue( ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) ) );
	}

	/** Sign in an artist member whose Link Page is stored on its own site. */
	public function set_up(): void {
		parent::set_up();
		$this->artist_blog  = (int) ec_get_blog_id( 'artist' );
		$this->storage_blog = ec_get_link_page_storage_blog_id();
		$this->assertGreaterThan( 0, $this->storage_blog );
		$this->assertNotSame( $this->artist_blog, $this->storage_blog );

		switch_to_blog( $this->artist_blog );
		$this->user_id   = self::factory()->user->create();
		$this->artist_id = self::factory()->post->create(
			array(
				'post_type'  => 'artist_profile',
				'post_title' => 'Media Artist',
			)
		);
		$this->assertTrue( (bool) ec_add_artist_membership( $this->user_id, $this->artist_id ) );
		wp_set_current_user( $this->user_id );
		$page_id = ec_create_link_page( $this->artist_id );
		$this->assertNotWPError( $page_id );
		$this->page_id = (int) $page_id;
		$this->accept_local_uploads();
		$this->record_events();
	}

	/** Delete stored files and leave the artist site. */
	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->stored_files );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/** The Link Page contexts, with the setting and stored meta each one owns. */
	public static function link_page_contexts(): array {
		return array(
			'profile'    => array( 'link_page_profile', 'profile_image_id', '_link_page_profile_image_id' ),
			'background' => array( 'link_page_background', 'background_image_id', '_link_page_background_image_id' ),
		);
	}

	/**
	 * Uploads are stored and described on the storage site, saved through the settings ability, and keep the old image.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_upload_lands_on_the_storage_site( string $context, string $field, string $meta_key ): void {
		$old          = $this->upload_ok( $context );
		$this->events = array();
		$response     = $this->upload( $context );
		$data         = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$new = $data['attachment_id'];
		$this->assertNotSame( $old, $new );
		$this->assert_on_artist_site();
		$this->assertSame( array( 'upload', $this->storage_blog, 'image.png' ), $this->events[0] );
		$this->assertSame( array( 'insert', $this->storage_blog, $new ), $this->events[1] );
		$this->assertContains( array( 'metadata', $this->storage_blog, $new ), $this->events );
		$this->assertContains( array( 'save', $this->storage_blog, array( 'artist_id' => $this->artist_id, $field => $new ) ), $this->events );
		$this->assertSame( array(), $this->steps( 'delete' ), 'The replaced image may be shared, so it is kept.' );

		$this->assertSame( $new, (int) $this->page_meta( $meta_key ) );
		$this->on_storage(
			function () use ( $old, $new, $data ) {
				$this->assertFileExists( get_attached_file( $new ) );
				$this->assertFileExists( get_attached_file( $old ) );
				$this->assertSame( wp_get_attachment_url( $new ), $data['url'] );
				$this->assertSame( $new, $data['attachment']['id'] );
				$this->assertSame( wp_get_attachment_url( $new ), $data['attachment']['url'] );
			}
		);
	}

	/**
	 * A refused file creates no attachment.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_failed_upload_creates_nothing( string $context, string $field, string $meta_key ): void {
		add_filter( 'wp_handle_upload_prefilter', static fn( $file ) => array( 'error' => 'Failed' ) + $file, 20 );

		$this->assert_failed( $this->upload( $context ), 'upload_failed' );

		$this->assertSame( array( array( 'upload', $this->storage_blog, 'image.png' ) ), $this->events );
		$this->assertSame( '', $this->page_meta( $meta_key ) );
	}

	/**
	 * A failed attachment insert removes the stored file.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_failed_insert_removes_the_file( string $context, string $field, string $meta_key ): void {
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assert_failed( $this->upload( $context ), 'empty_content' );

		$this->assertCount( 1, $this->stored_files );
		$this->assertFileDoesNotExist( $this->stored_files[0] );
		$this->assertSame( array( array( 'upload', $this->storage_blog, 'image.png' ) ), $this->events );
		$this->assertSame( '', $this->page_meta( $meta_key ) );
	}

	/**
	 * A failed save deletes the new image and keeps the current one.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_failed_save_deletes_the_new_image( string $context, string $field, string $meta_key ): void {
		$old          = $this->upload_ok( $context );
		$this->events = array();
		$this->on_image_write( $meta_key, static fn() => false );

		$this->assertTrue( $this->upload( $context )->is_error() );

		$this->assert_new_image_rolled_back( $old, $meta_key );
	}

	/**
	 * An exception during the save becomes an error and leaves the same state as a failed save.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_exception_during_save_deletes_the_new_image( string $context, string $field, string $meta_key ): void {
		$old          = $this->upload_ok( $context );
		$this->events = array();
		$this->on_image_write(
			$meta_key,
			static function () {
				throw new RuntimeException( 'Save failed' );
			}
		);

		$this->assertTrue( $this->upload( $context )->is_error() );

		$this->assert_new_image_rolled_back( $old, $meta_key );
	}

	/** Without the settings ability nothing is assigned, and the new image is removed. */
	public function test_missing_ability_fails_and_removes_the_new_image(): void {
		$this->remove_ability( 'extrachill/save-link-page-settings' );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assert_failed( $this->upload( 'link_page_profile' ), 'ability_not_found' );

		$inserted = $this->steps( 'insert' );
		$this->assertCount( 1, $inserted );
		$this->assertSame( array( array( 'delete', $this->storage_blog, $inserted[0][2] ) ), $this->steps( 'delete' ) );
		$this->assertSame( '', $this->page_meta( '_link_page_profile_image_id' ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $this->artist_id ), 'The route must not write the artist thumbnail itself.' );
	}

	/**
	 * Removal clears the reference through the settings ability and keeps the file.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_delete_clears_the_reference( string $context, string $field, string $meta_key ): void {
		$image        = $this->upload_ok( $context );
		$this->events = array();

		$response = $this->remove( $context );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assert_on_artist_site();
		$this->assertContains( array( 'save', $this->storage_blog, array( 'artist_id' => $this->artist_id, $field => 0 ) ), $this->events );
		$this->assertSame( array(), $this->steps( 'delete' ) );
		$this->assertSame( 0, (int) $this->page_meta( $meta_key ) );
		$this->assertFileExists( $this->on_storage( static fn() => get_attached_file( $image ) ) );
	}

	/**
	 * A failed removal reports the error and keeps the image assigned.
	 *
	 * @dataProvider link_page_contexts
	 */
	public function test_failed_delete_keeps_the_image( string $context, string $field, string $meta_key ): void {
		$image = $this->upload_ok( $context );
		$this->on_image_write( $meta_key, static fn() => false );

		$this->assertTrue( $this->remove( $context )->is_error() );

		$this->assert_on_artist_site();
		$this->assertSame( $image, (int) $this->page_meta( $meta_key ) );
	}

	/** Avatar changes replace the old file and rebuild the Users URL snapshot from the new ID. */
	public function test_avatar_changes_refresh_the_snapshot(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$first = $this->upload_ok( 'user_avatar', $this->user_id );
		$this->assertSame( $first, extrachill_users_get_avatar_snapshot( $this->user_id )['attachment_id'] );

		$second = $this->upload_ok( 'user_avatar', $this->user_id );
		$this->assertSame( $second, (int) get_user_option( 'custom_avatar_id', $this->user_id ) );
		$snapshot = extrachill_users_get_avatar_snapshot( $this->user_id );
		$this->assertSame( $second, $snapshot['attachment_id'] );
		$this->assertSame( wp_get_attachment_url( $second ), $snapshot['urls']['large'] );
		$this->assertNull( get_post( $first ), 'The replaced avatar is deleted.' );

		$this->assertSame( 200, $this->remove( 'user_avatar', $this->user_id )->get_status() );
		$this->assertFalse( get_user_option( 'custom_avatar_id', $this->user_id ) );
		$this->assertSame( '', get_user_meta( $this->user_id, EXTRACHILL_USERS_AVATAR_SNAPSHOT_KEY, true ) );
		$this->assertNull( get_post( $second ), 'The removed avatar is deleted.' );
	}

	/**
	 * Let WordPress store the local test file.
	 *
	 * PHP's is_uploaded_file() only accepts files from an HTTP request, so a file refused for
	 * that alone goes through WordPress' own handler for local files. Other errors stand.
	 */
	private function accept_local_uploads(): void {
		add_filter(
			'wp_handle_upload_overrides',
			static function ( $overrides ) {
				$overrides['upload_error_handler'] = static function ( &$file, $message ) {
					return __( 'Specified file failed upload test.' ) === $message // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core string.
						? wp_handle_sideload( $file, array( 'test_form' => false ) )
						: array( 'error' => $message );
				};
				return $overrides;
			}
		);
	}

	/** Record each media step with the site it ran on. */
	private function record_events(): void {
		$record = function ( string $step, $detail ) {
			$this->events[] = array( $step, get_current_blog_id(), $detail );
		};
		add_filter(
			'wp_handle_upload_prefilter',
			static function ( $file ) use ( $record ) {
				$record( 'upload', $file['name'] );
				return $file;
			}
		);
		add_filter(
			'wp_handle_upload',
			function ( $upload ) {
				$this->stored_files[] = $upload['file'];
				return $upload;
			}
		);
		add_action( 'add_attachment', static fn( $id ) => $record( 'insert', $id ) );
		add_action( 'delete_attachment', static fn( $id ) => $record( 'delete', $id ) );
		add_filter(
			'wp_update_attachment_metadata',
			static function ( $data, $id ) use ( $record ) {
				$record( 'metadata', $id );
				return $data;
			},
			10,
			2
		);
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( $record ) {
				if ( 'extrachill/save-link-page-settings' === $name ) {
					$record( 'save', $input );
				}
			},
			10,
			2
		);
	}

	/** Recorded events for one step. */
	private function steps( string $step ): array {
		return array_values( array_filter( $this->events, static fn( $event ) => $step === $event[0] ) );
	}

	/** Answer the first write of the Link Page image; later writes, such as compensation, go through. */
	private function on_image_write( string $meta_key, callable $answer ): void {
		$done   = false;
		$filter = static function ( $check, $post_id, $key ) use ( $meta_key, $answer, &$done ) {
			if ( $key !== $meta_key || $done ) {
				return $check;
			}
			$done = true;
			return $answer();
		};
		foreach ( array( 'add', 'update', 'delete' ) as $operation ) {
			add_filter( $operation . '_post_metadata', $filter, 10, 3 );
		}
	}

	/** Upload a PNG from the current site. */
	private function upload( string $context, int $target_id = 0 ): WP_REST_Response {
		$path = (string) tempnam( sys_get_temp_dir(), 'ec-media' );
		file_put_contents( $path, base64_decode( self::PNG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test fixture.
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/media' );
		$request->set_body_params(
			array(
				'context'   => $context,
				'target_id' => $target_id ? $target_id : $this->artist_id,
			)
		);
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => 'image.png',
					'type'     => 'image/png',
					'tmp_name' => $path,
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $path ),
				),
			)
		);
		$response = rest_do_request( $request );
		wp_delete_file( $path );
		return $response;
	}

	/** Upload and return the new attachment ID. */
	private function upload_ok( string $context, int $target_id = 0 ): int {
		$response = $this->upload( $context, $target_id );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data()['attachment_id'];
	}

	/** Remove the image assigned to a context. */
	private function remove( string $context, int $target_id = 0 ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', '/extrachill/v1/media' );
		$request->set_query_params(
			array(
				'context'   => $context,
				'target_id' => $target_id ? $target_id : $this->artist_id,
			)
		);
		return rest_do_request( $request );
	}

	/** Run a callback on the Link Page storage site. */
	private function on_storage( callable $callback ) {
		return ec_with_blog( $this->storage_blog, $callback );
	}

	/** Read the Link Page's stored meta. */
	private function page_meta( string $meta_key ) {
		return $this->on_storage( fn() => get_post_meta( $this->page_id, $meta_key, true ) );
	}

	private function assert_on_artist_site(): void {
		$this->assertSame( $this->artist_blog, get_current_blog_id(), 'The caller site must be restored.' );
	}

	private function assert_failed( WP_REST_Response $response, string $code ): void {
		$this->assertTrue( $response->is_error() );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assert_on_artist_site();
	}

	/** The new image is gone from the storage site and the previous one is still assigned. */
	private function assert_new_image_rolled_back( int $old, string $meta_key ): void {
		$this->assert_on_artist_site();
		$new = $this->steps( 'insert' )[0];
		$this->assertSame( $this->storage_blog, $new[1] );
		$this->assertSame( array( array( 'delete', $this->storage_blog, $new[2] ) ), $this->steps( 'delete' ) );
		$this->assertNull( $this->on_storage( static fn() => get_post( $new[2] ) ) );
		$this->assertFileDoesNotExist( end( $this->stored_files ) );
		$this->assertSame( $old, (int) $this->page_meta( $meta_key ) );
		$this->assertFileExists( $this->on_storage( static fn() => get_attached_file( $old ) ) );
	}
}
