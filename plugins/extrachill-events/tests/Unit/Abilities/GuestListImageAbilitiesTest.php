<?php
/**
 * Guest list names from a photo or screenshot (extrachill#2175):
 * authorization, upload checks, phone-number stripping, review-first
 * reads, the hand-off to the bulk-add path, and image deletion.
 *
 * Only the AI read is replaced, through the ability's own reader argument.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\GuestListImageAbilities;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Reads real image uploads onto a real guest list. */
final class GuestListImageAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private int $event;
	private int $host;

	/** @var string[] */
	private array $temp_files = array();

	/** @var array[] Images handed to the AI read: path, MIME type and whether the file was still there. */
	private array $reads = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->event = $this->create_event( array(), '+3 days' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		$this->host = $this->create_user( 'editor' );
		wp_set_current_user( $this->host );
	}

	public function tear_down(): void {
		array_map( 'wp_delete_file', array_filter( $this->temp_files, 'is_file' ) );
		$this->tear_down_events_site();
	}

	/** A real temp file standing in for the PHP upload, with the leading bytes of its type. */
	private function upload( string $name = 'list.jpg', ?int $size = null, int $error = UPLOAD_ERR_OK ): array {
		$signatures = array(
			'jpg'  => "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00",
			'png'  => "\x89PNG\r\n\x1A\n",
			'webp' => "RIFF\x24\x00\x00\x00WEBPVP8 ",
			'heic' => "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic",
			'pdf'  => "%PDF-1.4\n",
		);
		$path       = (string) tempnam( sys_get_temp_dir(), 'ec-gl-image-test' );
		file_put_contents( $path, str_pad( $signatures[ pathinfo( $name, PATHINFO_EXTENSION ) ], 64, "\x00" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->temp_files[] = $path;

		return array(
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $path,
			'error'    => $error,
			'size'     => $size ?? 2048,
		);
	}

	/** Ability whose AI read returns $reply; the test's temp files count as uploads. */
	private function ability( $reply ): GuestListImageAbilities {
		return new GuestListImageAbilities(
			function ( string $path, string $mime ) use ( $reply ) {
				$this->reads[] = array( $path, $mime, is_file( $path ) );
				return $reply;
			},
			fn( string $path ) => in_array( $path, $this->temp_files, true )
		);
	}

	/** Names on the event's list, in the order they were added. */
	private function listed_names(): array {
		return array_column( $this->pass_rows( $this->event ), 'guest_name' );
	}

	public function test_a_path_that_is_not_this_requests_upload_is_never_read_or_deleted(): void {
		$path               = (string) tempnam( sys_get_temp_dir(), 'ec-gl-not-upload' );
		$this->temp_files[] = $path;
		$ability            = new GuestListImageAbilities(
			function () {
				$this->reads[] = true;
				return 'Jane Doe';
			},
			static fn() => false
		);

		$result = $ability->execute(
			array(
				'event_id' => $this->event,
				'image'    => array(
					'name'     => 'list.jpg',
					'tmp_name' => $path,
					'error'    => UPLOAD_ERR_OK,
					'size'     => 10,
				),
			)
		);

		$this->assertSame( 'invalid_guest_list_image', $result->get_error_code() );
		$this->assertSame( array(), $this->reads );
		$this->assertFileExists( $path );
	}

	public function test_only_the_events_hosts_may_use_it(): void {
		$ability = $this->ability( '' );

		$this->assertTrue( $ability->permission( array( 'event_id' => $this->event ) ) );

		wp_set_current_user( $this->create_user() );
		$denied = $ability->permission( array( 'event_id' => $this->event ) );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'event_door_list_forbidden', $denied->get_error_code() );

		$missing = $ability->permission( array( 'event_id' => PHP_INT_MAX ) );
		$this->assertSame( 'event_not_found', $missing->get_error_code() );
	}

	public function test_reading_returns_names_for_review_and_adds_nothing(): void {
		$file   = $this->upload( 'paper-list.png' );
		$result = $this->ability( "Jane Doe\nSam Lee\n" )->execute(
			array(
				'event_id' => $this->event,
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
		$this->assertSame( array(), $this->listed_names(), 'A read never goes straight onto the door.' );
		$this->assertSame( array( array( $file['tmp_name'], 'image/png', true ) ), $this->reads );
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
				'event_id' => $this->event,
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
				'event_id' => $this->event,
				'image'    => $this->upload( 'screenshot.webp' ),
				'add'      => true,
			)
		);

		$this->assertSame( array( 'Jane Doe', 'Sam Lee' ), $result['names'] );
		$this->assertSame( array( 'Jane Doe', 'Sam Lee' ), $this->listed_names() );
		$this->assertSame( array( $this->host, $this->host ), array_column( $this->pass_rows( $this->event ), 'issued_by_user_id' ) );
		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 1, $result['already_listed'] );
		$this->assertSame( 3, $result['count'] );
	}

	public function test_add_with_no_readable_names_adds_nothing(): void {
		$result = $this->ability( "555-123-4567\n\n" )->execute(
			array(
				'event_id' => $this->event,
				'image'    => $this->upload(),
				'add'      => true,
			)
		);

		$this->assertSame( 'guest_names_not_found', $result->get_error_code() );
		$this->assertSame( array(), $this->listed_names() );
	}

	public function test_the_image_is_deleted_after_reading_even_when_the_read_fails(): void {
		$file = $this->upload( 'list.heic' );

		$result = $this->ability( new WP_Error( 'guest_list_image_read_failed', 'nope' ) )->execute(
			array(
				'event_id' => $this->event,
				'image'    => $file,
			)
		);

		$this->assertSame( 'guest_list_image_read_failed', $result->get_error_code() );
		$this->assertContains( $this->reads[0][1], array( 'image/heic', 'image/heif' ) );
		$this->assertFileDoesNotExist( $file['tmp_name'] );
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
					'event_id' => $this->event,
					'image'    => $file,
				)
			);
			$this->assertSame( 'invalid_guest_list_image', $result->get_error_code() );
			$this->assertFileDoesNotExist( $file['tmp_name'], 'A rejected upload is deleted too.' );
		}

		$this->assertSame( array(), $this->reads );
	}
}
