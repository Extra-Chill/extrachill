<?php
/**
 * Guest event submission email hold and confirmation tests.
 *
 * @package ExtraChillEvents\Tests
 */

/** Exercise the private hold with real options, signing and ability dispatch. */
class EventSubmissionEmailTest extends WP_UnitTestCase {

	private array $mail     = array();
	private array $calls    = array();
	private array $counts   = array();
	private array $original = array();

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
		add_filter( 'extrachill_rate_limit_store', array( $this, 'counter_store' ) );
		$this->original = wp_get_abilities();
		if ( isset( $this->original['extrachill/submit-event'] ) ) {
			wp_unregister_ability( 'extrachill/submit-event' );
		}
		WP_Abilities_Registry::get_instance()->register(
			'extrachill/submit-event',
			array(
				'label'               => 'Test submission',
				'description'         => 'Capture confirmed submissions.',
				'category'            => 'extrachill-events',
				'input_schema'        => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => array( $this, 'capture_submission' ),
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ) );
		remove_filter( 'extrachill_rate_limit_store', array( $this, 'counter_store' ) );
		wp_set_current_user( 0 );
		$property = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
		$property->setValue( WP_Abilities_Registry::get_instance(), $this->original );
		parent::tear_down();
	}

	public function capture_mail( $result, array $mail ): bool {
		$this->mail[] = $mail;
		return true;
	}

	public function counter_store(): callable {
		return function ( $key ) {
			$this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			return $this->counts[ $key ];
		};
	}

	public function capture_submission( array $input ): array {
		$path          = $input['flyer']['tmp_name'] ?? null;
		$this->calls[] = array(
			'input'    => $input,
			'actor'    => get_current_user_id(),
			'restored' => $path && Extrachill_Events_Held_Flyer::is_restored( $path ),
			'bytes'    => $path ? file_get_contents( $path ) : null, // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the restored test file.
		);
		return array( 'accepted' => true );
	}

	private function valid_input(): array {
		return array(
			'contact_name'  => 'Test Person',
			'contact_email' => 'guest@example.test',
			'event_title'   => 'Test show',
			'event_date'    => '2026-08-01',
		);
	}

	public function test_hold_is_inert_until_post_and_link_is_single_use(): void {
		$this->assertSame( array( 'sent' => true ), extrachill_events_hold_submission( $this->valid_input(), null ) );
		$this->assertCount( 1, $this->mail );
		$this->assertFalse( email_exists( 'guest@example.test' ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( 1, preg_match( '/ec_confirm_show=([A-Za-z0-9_.-]+)/', $this->mail[0]['message'], $matches ) );
		$token = $matches[1];
		$this->assertSame( 'invalid_submission_link', extrachill_events_confirm_held_submission( $token . 'a', true )->get_error_code() );
		$this->assertTrue( extrachill_events_confirm_held_submission( $token, false ) );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( array(), $this->calls );
		$this->assertFalse( email_exists( 'guest@example.test' ) );
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$this->assertSame( array( 'accepted' => true ), extrachill_events_confirm_held_submission( $token, true ) );
		$this->assertSame( 0, $this->calls[0]['actor'] );
		$this->assertSame( $user, get_current_user_id() );
		$this->assertSame( $this->valid_input(), $this->calls[0]['input'] );
		$this->assertSame( 'invalid_submission_link', extrachill_events_confirm_held_submission( $token, true )->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_validates_before_sending_and_limits_normalized_recipient(): void {
		$input = $this->valid_input();
		$this->assertSame( 'invalid_event_date', extrachill_events_hold_submission( array_replace( $input, array( 'event_date' => '2026-02-30' ) ), null )->get_error_code() );
		$this->assertSame( 'invalid_flyer', extrachill_events_hold_submission( $input, array( 'error' => UPLOAD_ERR_INI_SIZE ) )->get_error_code() );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( array( 'sent' => true ), extrachill_events_hold_submission( $input, null ) );
		$input['contact_email'] = 'GUEST@EXAMPLE.TEST';
		$this->assertSame( array( 'sent' => true ), extrachill_events_hold_submission( $input, null ) );
		$this->assertSame( 'submission_email_rate_limited', extrachill_events_hold_submission( $input, null )->get_error_code() );
		$this->assertCount( 2, $this->mail );
	}

	public function test_hold_accepts_a_1500_character_multibyte_correction(): void {
		$input = array(
			'contact_email'       => 'guest@example.test',
			'correction_event_id' => self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) ),
			'correction_problem'  => 'The listing is missing part of the description.',
			'correction_detail'   => str_repeat( '音', 1500 ),
		);

		$this->assertSame( array( 'sent' => true ), extrachill_events_hold_submission( $input, null ) );
		$this->assertCount( 1, $this->mail );
	}

	public function test_held_flyer_survives_until_post_and_expired_bytes_are_swept(): void {
		$file = tmpfile();
		$this->assertIsResource( $file );
		$path = stream_get_meta_data( $file )['uri'];
		$pdf  = '%PDF-1.4 test flyer';
		fwrite( $file, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local test fixture only.
		$flyer = extrachill_events_read_held_flyer_file( $path, 'flyer.pdf' );
		$this->assertSame( 'invalid_flyer', extrachill_events_read_held_flyer_file( $path, 'flyer.png' )->get_error_code() );
		ftruncate( $file, 2 * MB_IN_BYTES + 1 );
		clearstatcache( true, $path );
		$this->assertSame( 'invalid_flyer', extrachill_events_read_held_flyer_file( $path, 'flyer.pdf' )->get_error_code() );
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local test fixture only.
		$this->assertIsArray( $flyer );
		$live    = 'ec_held_show_' . ( time() + 60 ) . '_' . wp_generate_uuid4();
		$expired = 'ec_held_show_' . ( time() - 60 ) . '_' . wp_generate_uuid4();
		$record  = array(
			'input' => $this->valid_input(),
			'flyer' => $flyer,
		);
		add_option( $live, $record, '', false );
		add_option( $expired, $record, '', false );
		$purpose = EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PURPOSE;
		// Even a valid signature cannot extend the hold's expiry.
		$this->assertSame( 'invalid_submission_link', extrachill_events_confirm_held_submission( extrachill_sign( $purpose, array( 'key' => $expired ), 60 ), true )->get_error_code() );
		extrachill_events_cleanup_held_submissions();
		$this->assertFalse( get_option( $expired ) );
		$this->assertSame( $record, get_option( $live ) );
		$token = extrachill_sign( $purpose, array( 'key' => $live ), 60 );
		$this->assertNull( extrachill_verify( $purpose, $token, time() + 120 ) );
		$this->assertTrue( extrachill_events_confirm_held_submission( $token, false ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'accepted' => true ), extrachill_events_confirm_held_submission( $token, true ) );
		$this->assertSame( $pdf, $this->calls[0]['bytes'] );
		$this->assertTrue( $this->calls[0]['restored'] );
		$this->assertFileDoesNotExist( $this->calls[0]['input']['flyer']['tmp_name'] );
		$this->assertFalse( get_option( $live ) );
	}
}
