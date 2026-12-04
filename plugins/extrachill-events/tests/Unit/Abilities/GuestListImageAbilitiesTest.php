<?php
/**
 * Guest list names from a photo or screenshot (extrachill#2175):
 * authorization, upload checks, phone-number stripping, review-first
 * reads, the hand-off to the bulk-add path, and image deletion.
 *
 * Pure-PHP unit test. The AI read is mocked by injecting a reader into
 * GuestListImageAbilities; the bulk-add path is doubled to capture what it
 * is handed. Runs in its own host process (guest-list-image-unit) because
 * it doubles extrachill_events_add_guest_list_names() and
 * extrachill_events_user_can_manage_event().
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- File intentionally pairs WP function shims with the test case class.

use ExtraChillEvents\Abilities\GuestListImageAbilities;

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return in_array( (int) $post_id, $GLOBALS['guest_list_image_test']['events'], true )
			? (object) array(
				'ID'        => (int) $post_id,
				'post_type' => 'data_machine_events',
			)
			: null;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) $GLOBALS['guest_list_image_test']['user'];
	}
}

if ( ! function_exists( 'extrachill_events_user_can_manage_event' ) ) {
	function extrachill_events_user_can_manage_event( $user_id, $event_id ) {
		return in_array( (int) $user_id, $GLOBALS['guest_list_image_test']['managers'], true );
	}
}

if ( ! function_exists( 'wp_check_filetype_and_ext' ) ) {
	function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
		$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
		foreach ( (array) $mimes as $exts => $mime ) {
			if ( in_array( $ext, explode( '|', $exts ), true ) ) {
				return array(
					'ext'  => $ext,
					'type' => $mime,
				);
			}
		}
		return array(
			'ext'  => false,
			'type' => false,
		);
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $file ) {
		$GLOBALS['guest_list_image_test']['deleted'][] = $file;
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test double for wp_delete_file().
		}
	}
}

if ( ! function_exists( 'extrachill_events_add_guest_list_names' ) ) {
	function extrachill_events_add_guest_list_names( int $event_id, string $text, string $format, int $host_user_id ) {
		$GLOBALS['guest_list_image_test']['bulk'][] = array( $event_id, $text, $format, $host_user_id );
		return array(
			'added'          => 2,
			'already_listed' => 1,
			'not_added'      => 0,
			'names'          => array( 'Jane Doe', 'Sam Lee' ),
		);
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/RsvpPassAbilities.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/GuestListImageAbilities.php';

final class GuestListImageAbilitiesTest extends PHPUnit\Framework\TestCase {

	private const EVENT_ID = 414996;

	/** @var string[] */
	private array $temp_files = array();

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['guest_list_image_test'] = array(
			'events'   => array( self::EVENT_ID ),
			'managers' => array( 7 ),
			'user'     => 7,
			'deleted'  => array(),
			'bulk'     => array(),
			'reads'    => array(),
		);
	}

	protected function tearDown(): void {
		foreach ( $this->temp_files as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		unset( $GLOBALS['guest_list_image_test'] );
		parent::tearDown();
	}

	/** A real temp file standing in for the PHP upload. */
	private function upload( string $name = 'list.jpg', ?int $size = null, int $error = UPLOAD_ERR_OK ): array {
		$path = (string) tempnam( sys_get_temp_dir(), 'ec-gl-image-test' );
		file_put_contents( $path, 'image bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->temp_files[] = $path;

		return array(
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $path,
			'error'    => $error,
			'size'     => $size ?? 2048,
		);
	}

	/** Ability with a mocked AI read that returns $reply; the test's temp files count as uploads. */
	private function ability( $reply ): GuestListImageAbilities {
		return new GuestListImageAbilities(
			static function ( string $path, string $mime ) use ( $reply ) {
				$GLOBALS['guest_list_image_test']['reads'][] = array( $path, $mime, is_file( $path ) );
				return $reply;
			},
			fn( string $path ) => in_array( $path, $this->temp_files, true )
		);
	}

	public function test_a_path_that_is_not_this_requests_upload_is_never_read_or_deleted(): void {
		$path               = (string) tempnam( sys_get_temp_dir(), 'ec-gl-not-upload' );
		$this->temp_files[] = $path;
		$ability            = new GuestListImageAbilities(
			static function () {
				$GLOBALS['guest_list_image_test']['reads'][] = true;
				return 'Jane Doe';
			},
			static fn() => false
		);

		$result = $ability->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => array(
					'name'     => 'list.jpg',
					'tmp_name' => $path,
					'error'    => UPLOAD_ERR_OK,
					'size'     => 10,
				),
			)
		);

		$this->assertSame( 'invalid_guest_list_image', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['guest_list_image_test']['reads'] );
		$this->assertFileExists( $path );
		$this->assertSame( array(), $GLOBALS['guest_list_image_test']['deleted'] );
	}

	public function test_only_the_events_hosts_may_use_it(): void {
		$ability = $this->ability( '' );

		$this->assertTrue( $ability->permission( array( 'event_id' => self::EVENT_ID ) ) );

		$GLOBALS['guest_list_image_test']['user'] = 9;
		$denied                                   = $ability->permission( array( 'event_id' => self::EVENT_ID ) );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'event_door_list_forbidden', $denied->get_error_code() );

		$missing = $ability->permission( array( 'event_id' => 123 ) );
		$this->assertSame( 'event_not_found', $missing->get_error_code() );
	}

	public function test_reading_returns_names_for_review_and_adds_nothing(): void {
		$file   = $this->upload( 'paper-list.png' );
		$result = $this->ability( "Jane Doe\nSam Lee\n" )->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => $file,
			)
		);

		$this->assertSame(
			array(
				'names' => "Jane Doe\nSam Lee",
				'count' => 2,
			),
			$result
		);
		$this->assertSame( array(), $GLOBALS['guest_list_image_test']['bulk'], 'A read never goes straight onto the door.' );
		$this->assertSame( array( array( $file['tmp_name'], 'image/png', true ) ), $GLOBALS['guest_list_image_test']['reads'] );
	}

	public function test_phone_numbers_and_other_text_are_stripped(): void {
		$reply = implode(
			"\n",
			array(
				'Jane Doe 843-555-1234',
				'Sam Lee (843) 555 1234',
				'Ana Ruiz +18435551234',
				'1. Chris Gardner',
				'- Lee Park sam@example.com',
				'843.555.1234',
				'+1 843 555 1234',
				'https://example.com/tickets',
				'',
				'Jake +1 843-555-9999',
			)
		);

		$result = $this->ability( $reply )->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => $this->upload(),
			)
		);

		$this->assertSame( "Jane Doe\nSam Lee\nAna Ruiz\nChris Gardner\nLee Park\nJake\nJake +1", $result['names'] );
		$this->assertDoesNotMatchRegularExpression( '/\d{3}/', $result['names'] );
		$this->assertStringNotContainsString( '@', $result['names'] );
	}

	public function test_several_tickets_become_plus_one_names(): void {
		$names = GuestListImageAbilities::clean_names( "Tommy Lee +2\nRae +1" );

		$this->assertSame( array( 'Tommy Lee', 'Tommy Lee +1', 'Tommy Lee +2', 'Rae', 'Rae +1' ), $names );
	}

	public function test_add_hands_the_cleaned_names_to_the_bulk_add_path(): void {
		$result = $this->ability( "Jane Doe 843-555-1234\nSam Lee\nJane Doe" )->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => $this->upload( 'screenshot.webp' ),
				'add'      => true,
			)
		);

		$this->assertSame( array( array( self::EVENT_ID, "Jane Doe\nSam Lee\nJane Doe", 'text', 7 ) ), $GLOBALS['guest_list_image_test']['bulk'] );
		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 1, $result['already_listed'] );
		$this->assertSame( 3, $result['count'] );
	}

	public function test_add_with_no_readable_names_adds_nothing(): void {
		$result = $this->ability( "555-123-4567\n\n" )->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => $this->upload(),
				'add'      => true,
			)
		);

		$this->assertSame( 'guest_names_not_found', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['guest_list_image_test']['bulk'] );
	}

	public function test_the_image_is_deleted_after_reading_even_when_the_read_fails(): void {
		$file = $this->upload( 'list.heic' );

		$result = $this->ability( new WP_Error( 'guest_list_image_read_failed', 'nope' ) )->execute(
			array(
				'event_id' => self::EVENT_ID,
				'image'    => $file,
			)
		);

		$this->assertSame( 'guest_list_image_read_failed', $result->get_error_code() );
		$this->assertSame( 'image/heic', $GLOBALS['guest_list_image_test']['reads'][0][1] );
		$this->assertFileDoesNotExist( $file['tmp_name'] );
		$this->assertContains( $file['tmp_name'], $GLOBALS['guest_list_image_test']['deleted'] );
	}

	public function test_bad_uploads_are_rejected_before_any_read(): void {
		$cases = array(
			$this->upload( 'list.pdf' ),
			$this->upload( 'list.jpg', GuestListImageAbilities::MAX_BYTES + 1 ),
			$this->upload( 'list.jpg', null, UPLOAD_ERR_PARTIAL ),
		);

		foreach ( $cases as $file ) {
			$result = $this->ability( 'Jane Doe' )->execute(
				array(
					'event_id' => self::EVENT_ID,
					'image'    => $file,
				)
			);
			$this->assertSame( 'invalid_guest_list_image', $result->get_error_code() );
			$this->assertFileDoesNotExist( $file['tmp_name'], 'A rejected upload is deleted too.' );
		}

		$this->assertSame( array(), $GLOBALS['guest_list_image_test']['reads'] );
	}
}
