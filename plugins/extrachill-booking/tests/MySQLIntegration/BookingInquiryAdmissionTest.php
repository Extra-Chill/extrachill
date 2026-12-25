<?php
/**
 * Inquiry attachment admission tests on real booking tables and private storage.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingAttachmentPolicy;
use ExtraChillEvents\Core\BookingAttachmentReadiness;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingInquiryAdmissionService;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingNotificationService;
use ExtraChillEvents\Core\BookingPrivateFileProviders;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\VenueBookingConfig;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/FaultInjectingPrivateFileProvider.php';

/** Verifies the hidden inquiry ability's complete attachment saga. */
final class BookingInquiryAdmissionTest extends BookingStateTestCase {

	/**
	 * Real private storage with injectable failures.
	 *
	 * @var FaultInjectingPrivateFileProvider
	 */
	private $provider;
	/**
	 * Temporary upload fixture paths.
	 *
	 * @var string[]
	 */
	private $temporary_files = array();

	/** Open an Events site venue for inquiries with files. */
	public function set_up(): void {
		// Admission refuses to run anywhere but the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$this->temporary_files = array();
		$config                = ( new VenueBookingConfig() )->defaults();
		$config['enabled']     = true;
		// Admission, idempotency, and attribution are the subject here, so the
		// form asks nothing beyond the built-in fields.
		$config['intake']['fields'] = array();
		$config['spaces']           = array(
			array(
				'key'        => 'main-room',
				'name'       => 'Main Room',
				'is_default' => true,
			),
		);
		$this->configure( $config );
		$this->accept_purposes( BookingAttachmentPolicy::PURPOSES, 'invited' );
		add_filter( 'upload_size_limit', static fn(): int => 20 * MB_IN_BYTES, 100 );
		add_filter( 'extrachill_events_allow_test_booking_file', '__return_true' );
		$this->provider = new FaultInjectingPrivateFileProvider();
	}

	/** Choose the attachment purposes the venue accepts. */
	private function accept_purposes( array $purposes, string $requirement ): void {
		$this->configure(
			array(
				'attachment_policy' => array(
					'version'  => 1,
					'enabled'  => true,
					'purposes' => array_map(
						static fn( string $purpose ): array => array(
							'key'         => $purpose,
							'requirement' => $requirement,
						),
						$purposes
					),
				),
			)
		);
	}

	/** Remove stored files and undo a quarantined connection. */
	public function tear_down(): void {
		$this->reconnect_after_quarantine();
		$this->provider->destroy();
		foreach ( $this->temporary_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			}
		}
		parent::tear_down();
	}

	/** Start the next request on a fresh database connection, as production recovers. */
	private function reconnect_after_quarantine(): void {
		global $wpdb;
		if ( ! $wpdb->ready ) {
			$this->assertTrue( $wpdb->db_connect() );
		}
		unset( $GLOBALS['extrachill_events_booking_reference_lock_uncertainty'], $GLOBALS['extrachill_events_booking_database_connection_quarantined'] );
	}

	/** Name of the lock that serializes one inquiry key at this venue. */
	private function inquiry_lock( string $key ): string {
		return BookingInquiryAdmissionService::inquiry_lock_name( $this->venue_id, $key );
	}

	/** Rows of one booking table, oldest first. */
	private function rows( string $table ): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB -- Test inspection of a production-owned table name.
	}

	/** Count recorded activities of one kind. */
	private function count_activities( string $kind ): int {
		return count( array_keys( array_column( $this->rows( BookingSchema::activity_table() ), 'kind' ), $kind, true ) );
	}

	/** Production admission on the injectable storage, with storage governance signed off. */
	private function service( ?BookingAttachmentReadiness $readiness = null ): BookingInquiryAdmissionService {
		return new BookingInquiryAdmissionService( null, null, null, $this->provider, null, null, null, null, null, $readiness ?? new BookingAttachmentReadiness( '__return_true' ) );
	}

	/**
	 * Build valid scalar inquiry input.
	 *
	 * @param array  $files Staged files.
	 * @param string $key   Inquiry idempotency key.
	 */
	private function input( array $files = array(), string $key = 'inquiry-admission' ): array {
		return array(
			'idempotency_key' => $key,
			'venue_term_id'   => $this->venue_id,
			'artist_name'     => 'New Band',
			'requested_space_key' => 'main-room',
			'requested_start_at'  => '2027-01-15 20:00:00',
			'requested_end_at'    => '2027-01-15 23:00:00',
			'intake'          => array(
				'config_revision' => 0,
				'message'         => 'Please consider us.',
				'fields'          => array(),
				'consent'         => array(
					'id'       => 'booking-privacy',
					'version'  => 1,
					'accepted' => true,
				),
			),
			'attachments'     => $files,
		);
	}

	/**
	 * Create one trusted staged-upload fixture.
	 *
	 * @param string $name     Original filename.
	 * @param string $contents File contents.
	 * @param string $purpose  Booking purpose.
	 */
	private function upload( string $name, string $contents, string $purpose ): array {
		$path = tempnam( get_temp_dir(), 'ec-inquiry-' );
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->temporary_files[] = $path;
		return array(
			'name'     => $name,
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $path ),
			'purpose'  => $purpose,
		);
	}

	/**
	 * Create a text upload fixture with an exact byte size.
	 *
	 * @param string $name    Original filename.
	 * @param int    $size    File size.
	 * @param string $purpose Booking purpose.
	 */
	private function sized_upload( string $name, int $size, string $purpose ): array {
		return $this->upload( $name, str_pad( '', $size, "Text for a large press release.\n" ), $purpose );
	}

	/** Verify caller attribution and completed replay. */
	public function test_anonymous_and_authenticated_attribution_are_actual_and_replay_safe(): void {
		$service   = $this->service();
		$submitter = self::factory()->user->create();
		$anonymous = $service->admit( $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ) ), null );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'submitted_at', 'capability' ), array_keys( $anonymous ) );
		$this->assertSame( $anonymous, $service->admit( $this->input( array( $this->temporary_upload( 0, 'press.txt', 'press_release' ) ) ), null ) );
		$this->assertSame( 1, $this->provider->stage_count );

		$this->assertErrorCode( 'venue_action_forbidden', TeamCapabilities::authorize( 'ec_access_venue', $this->venue_id, $submitter ), 'Inquiry submitters are attributed but are not venue operators.' );
		$authenticated = $service->admit( $this->input( array( $this->upload( 'rider.txt', 'rider', 'technical_rider' ) ), 'authenticated-admission' ), $submitter );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'submitted_at' ), array_keys( $authenticated ) );
		$rows = $this->rows( BookingSchema::attachments_table() );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'anonymous', $rows[0]['uploader_type'] );
		$this->assertNull( $rows[0]['uploader_user_id'] );
		$this->assertSame( 'user', $rows[1]['uploader_type'] );
		$this->assertSame( $submitter, (int) $rows[1]['uploader_user_id'] );
	}

	/** Verify admission replay produces one lifecycle source and one outbox request. */
	public function test_exact_replay_has_one_inquiry_and_notification_side_effect(): void {
		$file    = $this->upload( 'press.txt', 'press', 'press_release' );
		$service = $this->service();
		$first   = $service->admit( $this->input( array( $file ), 'combined-side-effects' ) );
		$replay  = $service->admit( $this->input( array( $file ), 'combined-side-effects' ) );

		$this->assertSame( $first, $replay );
		$this->assertSame( 1, $this->provider->stage_count );
		$this->assertSame( 1, $this->count_activities( 'inquiry_submitted' ) );

		$notifications = new BookingNotificationService( null, new BookingActivityRepository() );
		$notifications->reconcile_pending();
		$notifications->reconcile_pending();
		$this->assertSame( 1, $this->count_activities( 'notification_requested' ) );
	}

	/** Verify overlapping exact attempts reuse the lock owner's complete result. */
	public function test_concurrent_exact_attempt_stages_only_one_winner(): void {
		$file    = $this->upload( 'press.txt', 'press', 'press_release' );
		$input   = $this->input( array( $file ), 'concurrent-exact' );
		$service = $this->service();
		$winner  = null;
		$this->before_query( "/GET_LOCK\\('" . $this->inquiry_lock( 'concurrent-exact' ) . '/', function () use ( $service, $input, &$winner ): void {
			$winner = $service->admit( $input );
		} );

		$loser = $service->admit( $input );

		$this->assertSame( $winner, $loser );
		$this->assertSame( 1, $this->provider->stage_count );
		$this->assertCount( 1, $this->provider->stored_references() );
		$this->assertCount( 1, $this->rows( BookingSchema::bookings_table() ) );
		$this->assertCount( 1, $this->rows( BookingSchema::attachments_table() ) );
		$this->assertSame( 1, $this->count_activities( 'inquiry_submitted' ) );
	}

	/** A bounded lock loser replays a completed exact winner instead of failing. */
	public function test_lock_timeout_rechecks_and_replays_completed_exact_winner(): void {
		$input   = $this->input( array(), 'lock-timeout-replay' );
		$service = $this->service();
		$winner  = $service->admit( $input );

		$this->hold_lock_elsewhere( $this->inquiry_lock( 'lock-timeout-replay' ) );
		$this->assertSame( $winner, $service->admit( $input ) );
	}

	/** An unfinished exact winner always produces explicit retry guidance. */
	public function test_lock_timeout_for_pending_exact_winner_is_retryable(): void {
		$input     = $this->input( array(), 'lock-timeout-pending' );
		$lifecycle = new BookingLifecycle();
		$reserved  = $lifecycle->reserve_inquiry( $input, null, array(), wp_generate_uuid4() );
		$this->assertIsArray( $reserved );

		$this->hold_lock_elsewhere( $this->inquiry_lock( 'lock-timeout-pending' ) );
		$error                            = $this->service()->admit( $input );

		$this->assertErrorCode( 'booking_inquiry_processing', $error );
		$this->assertSame( 423, $error->get_error_data()['status'] );
		$this->assertTrue( $error->get_error_data()['retryable'] );
		$this->assertSame( 1, $error->get_error_data()['retry_after'] );
	}

	/** Verify reconciliation cannot observe an inquiry while its bytes are staging. */
	public function test_reconciliation_during_staging_sees_no_notification_source(): void {
		$observed = null;
		$this->provider->after_stage = static function () use ( &$observed ): void {
			$observed = ( new BookingNotificationService() )->reconcile_pending();
		};
		$result = $this->service()->admit( $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ), 'staging-overlap' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 0, $observed['recovered'] );
		$this->assertSame( 1, $this->count_activities( 'inquiry_submitted' ) );
		$this->assertSame( 1, $this->count_activities( 'notification_requested' ) );
	}

	/** Lossy aliases and truncation never enter a second lock domain. */
	public function test_ambiguous_idempotency_aliases_are_rejected_before_locking(): void {
		$service = $this->service();
		$winner  = $service->admit( $this->input( array(), 'foo' ) );
		$locks   = count( $this->lock_names() );

		$markup = $service->admit( $this->input( array(), '<b>foo</b>' ) );
		$long   = $service->admit( $this->input( array(), str_repeat( 'x', 192 ) ) );

		$this->assertIsArray( $winner );
		$this->assertErrorCode( 'booking_idempotency_key_invalid', $markup );
		$this->assertErrorCode( 'booking_idempotency_key_invalid', $long );
		$this->assertGreaterThan( 0, $locks );
		$this->assertSame( $locks, count( $this->lock_names() ) );
		$this->assertCount( 1, $this->rows( BookingSchema::bookings_table() ) );
	}

	/** Operators cannot observe or mutate a reservation while staging overlaps. */
	public function test_operator_overlap_cannot_observe_or_mutate_reservation(): void {
		$observed = array();
		$this->provider->after_stage = function () use ( &$observed ): void {
			$reservation         = $this->rows( BookingSchema::bookings_table() )[0];
			$reservation['id']   = (int) $reservation['id'];
			$repository          = new BookingRepository();
			$observed['get']     = $repository->get( $reservation['id'] );
			$observed['list']    = $repository->list( array( 'venue_term_id' => $this->venue_id ) );
			$observed['mutate']  = ( new BookingLifecycle() )->transition( $reservation['id'], 'under_review', (int) $reservation['version'], $this->actor_id );
			$observed['status']  = $reservation['status'];
		};

		$result = $this->service()->admit( $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ), 'hidden-reservation' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'admission_pending', $observed['status'] );
		$this->assertNull( $observed['get'] );
		$this->assertSame( array(), $observed['list'] );
		$this->assertSame( 'booking_not_found', $observed['mutate']->get_error_code() );
		$booking = $this->rows( BookingSchema::bookings_table() )[0];
		$this->assertSame( 'submitted', $booking['status'] );
		$this->assertNull( $booking['admission_owner_token'] );
	}

	/** Verify attachment bytes are part of exact inquiry idempotency. */
	public function test_changed_attachment_manifest_conflicts_without_restaging(): void {
		$service = $this->service();
		$this->assertIsArray( $service->admit( $this->input( array( $this->upload( 'press.txt', 'first', 'press_release' ) ), 'manifest-conflict' ) ) );
		$changed = $service->admit( $this->input( array( $this->upload( 'press.txt', 'changed', 'press_release' ) ), 'manifest-conflict' ) );

		$this->assertErrorCode( 'booking_idempotency_conflict', $changed );
		$this->assertSame( 1, $this->provider->stage_count );
		$this->assertCount( 1, $this->rows( BookingSchema::attachments_table() ) );
	}

	/** Verify unavailable private storage never falls back to another store. */
	public function test_disabled_private_storage_fails_closed_without_attachment_rows(): void {
		$unavailable = BookingPrivateFileProviders::resolve();
		$this->assertErrorCode( 'booking_private_storage_unavailable', $unavailable, 'Storage is off until it is configured.' );
		$service = new BookingInquiryAdmissionService( null, null, null, $unavailable, null, null, null, null, null, new BookingAttachmentReadiness( '__return_true' ) );
		$error   = $service->admit( $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ), 'storage-disabled' ) );

		$this->assertErrorCode( 'booking_inquiry_unavailable', $error );
		$this->assertNoInquirySideEffects();
	}

	public function test_venue_policy_revision_purpose_requirement_and_governance_fail_closed(): void {
		$stale                              = $this->input( array( $this->upload( 'plot.txt', 'plot', 'stage_plot' ) ), 'stale-policy' );
		$stale['intake']['config_revision'] = 1;
		$this->assertErrorCode( 'booking_config_revision_conflict', $this->service()->admit( $stale ) );

		$this->accept_purposes( array( 'epk' ), 'required' );
		$wrong_purpose = $this->service()->admit( $this->input( array( $this->upload( 'plot.txt', 'plot', 'stage_plot' ) ), 'wrong-purpose' ) );
		$this->assertErrorCode( 'invalid_booking_attachment_purpose', $wrong_purpose );
		$this->assertErrorCode( 'required_booking_attachment_missing', $this->service()->admit( $this->input( array(), 'required-missing' ) ) );

		$this->accept_purposes( array( 'epk' ), 'invited' );
		$governance = $this->service( new BookingAttachmentReadiness() )->admit( $this->input( array( $this->upload( 'kit.txt', 'kit', 'epk' ) ), 'governance-incomplete' ) );
		$this->assertErrorCode( 'booking_inquiry_unavailable', $governance );
		$this->assertNoInquirySideEffects();
	}

	/**
	 * Rebuild an upload record for an existing temporary file.
	 *
	 * @param int    $index   Fixture index.
	 * @param string $name    Original filename.
	 * @param string $purpose Booking purpose.
	 */
	private function temporary_upload( int $index, string $name, string $purpose ): array {
		$path = $this->temporary_files[ $index ];
		return array(
			'name'     => $name,
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $path ),
			'purpose'  => $purpose,
		);
	}

	/** Verify staging failure removes the complete inquiry before retry. */
	public function test_partial_multi_file_failure_resumes_only_missing_slots(): void {
		$files                         = array(
			$this->upload( 'press.txt', 'press', 'press_release' ),
			$this->upload( 'rider.txt', 'rider', 'technical_rider' ),
		);
		$this->provider->fail_stage_at = 2;
		$service                       = $this->service();
		$failed                        = $service->admit( $this->input( $files ) );
		$this->assertErrorCode( 'booking_inquiry_unavailable', $failed );
		$this->assertNoInquirySideEffects();
		$this->assertCount( 1, $this->provider->retired );

		$this->provider->fail_stage_at = 0;
		$replayed                      = $service->admit( $this->input( $files ) );
		$this->assertIsArray( $replayed );
		$this->assertCount( 2, $this->rows( BookingSchema::attachments_table() ) );
		$this->assertSame( 4, $this->provider->stage_count );
	}

	/** Verify a later claim failure compensates every committed side effect. */
	public function test_partial_attachment_failure_compensates_uncommitted_slots_and_resumes(): void {
		$files = array(
			$this->upload( 'press.txt', 'press', 'press_release' ),
			$this->upload( 'rider.txt', 'rider', 'technical_rider' ),
		);
		$this->provider->fail_claim_at = 2;
		$service                       = $this->service();
		$error                         = $service->admit( $this->input( $files, 'partial-claim' ) );
		$this->assertErrorCode( 'booking_inquiry_unavailable', $error );
		$this->assertNoInquirySideEffects();
		$this->assertCount( 2, $this->provider->retired );

		$this->provider->fail_claim_at = 0;
		$this->assertIsArray( $service->admit( $this->input( $files, 'partial-claim' ) ) );
		$this->assertCount( 2, $this->rows( BookingSchema::attachments_table() ) );
		$this->assertSame( 4, $this->provider->stage_count );
	}

	/** Verify confirmed database failures compensate both stores. */
	public function test_known_database_failure_releases_claim_and_retires_staged_object(): void {
		$this->provider->after_stage = fn() => $this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$error                       = $this->service()->admit( $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ) ) );
		$this->assertErrorCode( 'booking_inquiry_unavailable', $error );
		$this->assertCount( 1, $this->provider->released );
		$this->assertCount( 1, $this->provider->retired );
		$this->assertNoInquirySideEffects();
	}

	/** Verify uncertain commits never trigger destructive guesses. */
	public function test_booking_and_attachment_commit_uncertainty_never_guess_or_cleanup(): void {
		$files = array( $this->upload( 'press.txt', 'press', 'press_release' ) );
		$this->lose_next_commit_acknowledgement();
		$booking_error = $this->service()->admit( $this->input( $files, 'booking-commit-uncertain' ) );
		$this->assertReconciliationErrorWithoutLeaks( $booking_error, $files[0]['tmp_name'] );
		$this->assertSame( 0, $this->provider->stage_count, 'Booking uncertainty occurs before staging.' );
		$this->assertCount( 1, $this->rows( BookingSchema::bookings_table() ), 'The reservation that did commit is kept for reconciliation.' );

		$this->provider->after_stage = fn() => $this->lose_next_commit_acknowledgement();
		$attachment_error            = $this->service()->admit( $this->input( $files, 'attachment-commit-uncertain' ) );
		$this->assertReconciliationErrorWithoutLeaks( $attachment_error, $files[0]['tmp_name'] );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertCount( 1, $this->provider->claims );
		$this->assertCount( 1, $this->rows( BookingSchema::attachments_table() ), 'The attachment that did commit is kept for reconciliation.' );
	}

	/** Verify a committed result survives advisory unlock uncertainty and replay. */
	public function test_committed_unlock_uncertainty_replays_without_duplicate_or_cleanup(): void {
		$files                       = array( $this->upload( 'press.txt', 'press', 'press_release' ) );
		$this->provider->after_stage = fn() => $this->before_query(
			"/^SELECT RELEASE_LOCK\\('ec_booking_file_/",
			static function ( string $query ): void {
				$GLOBALS['wpdb']->get_var( $query );
			}
		);
		$error                       = $this->service()->admit( $this->input( $files, 'unlock-uncertain' ) );
		$this->assertReconciliationErrorWithoutLeaks( $error, $files[0]['tmp_name'] );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertFalse( $GLOBALS['wpdb']->ready, 'The connection with an unknown lock is closed.' );

		$this->reconnect_after_quarantine();
		$this->assertCount( 1, $this->rows( BookingSchema::attachments_table() ) );
		$this->provider->after_stage = null;
		$this->assertIsArray( $this->service()->admit( $this->input( $files, 'unlock-uncertain' ) ) );
		$this->assertSame( 1, $this->provider->stage_count );
	}

	/** Verify failed cleanup exposes only a reconciliation marker. */
	public function test_cleanup_uncertainty_is_safe_and_does_not_leak_internal_data(): void {
		$this->provider->fail_retire = true;
		$this->provider->after_stage = fn() => $this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$file                        = $this->upload( 'press.txt', 'press', 'press_release' );
		$error                       = $this->service()->admit( $this->input( array( $file ), 'cleanup-uncertain' ) );
		$this->assertReconciliationErrorWithoutLeaks( $error, $file['tmp_name'] );
	}

	/** Verify all cheap bounds run before persistence or staging. */
	public function test_preflight_rejects_partial_unsupported_oversized_and_excess_files_before_work(): void {
		$partial          = $this->upload( 'press.txt', 'press', 'press_release' );
		$partial['error'] = UPLOAD_ERR_PARTIAL;
		$this->assertErrorCode( 'booking_attachment_upload_failed', $this->service()->admit( $this->input( array( $partial ), 'partial' ) ) );
		$this->assertErrorCode( 'invalid_booking_attachment_type', $this->service()->admit( $this->input( array( $this->upload( 'press.exe', 'press', 'press_release' ) ), 'type' ) ) );
		$oversized = $this->sized_upload( 'press.txt', 21 * 1024 * 1024, 'press_release' );
		$this->assertErrorCode( 'invalid_booking_attachment_size', $this->service()->admit( $this->input( array( $oversized ), 'size' ) ) );
		$aggregate = array_fill( 0, BookingInquiryAdmissionService::MAX_FILES, $this->sized_upload( 'press.txt', 11 * 1024 * 1024, 'press_release' ) );
		$this->assertErrorCode( 'invalid_booking_attachment_aggregate_size', $this->service()->admit( $this->input( $aggregate, 'aggregate' ) ) );
		$too_many = array_fill( 0, BookingInquiryAdmissionService::MAX_FILES + 1, $this->upload( 'press.txt', 'press', 'press_release' ) );
		$this->assertErrorCode( 'invalid_booking_attachment_count', $this->service()->admit( $this->input( $too_many, 'count' ) ) );
		$this->assertSame( 0, $this->provider->stage_count );
		$this->assertNoInquirySideEffects();
	}

	/** Verify current-prefix writes cannot run on the main site. */
	public function test_wrong_site_fails_before_main_prefix_write(): void {
		$input       = $this->input( array( $this->upload( 'press.txt', 'press', 'press_release' ) ) );
		$service     = $this->service();
		$events_site = get_current_blog_id();
		add_filter( 'extrachill_booking_test_events_blog_id', static fn(): int => $events_site );
		$other_site    = self::factory()->blog->create();
		$this->queries = array();
		switch_to_blog( $other_site );
		$error = $service->admit( $input );
		restore_current_blog();
		$this->assertErrorCode( 'booking_inquiry_unavailable', $error );
		$this->assertSame( 0, $this->sent( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i' ), 'Nothing is written on the wrong site.' );
		$this->assertNoInquirySideEffects();
		$this->assertSame( 0, $this->provider->stage_count );
		$this->assertIsArray( $service->admit( $input ), 'The same inquiry is accepted on the Events site.' );
	}

	/**
	 * Assert uncertainty remains actionable without leaking private internals.
	 *
	 * @param WP_Error $error Facade error.
	 * @param string   $path  Private source path.
	 */
	private function assertReconciliationErrorWithoutLeaks( WP_Error $error, string $path ): void {
		$this->assertErrorCode( 'booking_inquiry_reconciliation_required', $error );
		$this->assertSame(
			array(
				'status'                  => 503,
				'retryable'               => true,
				'reconciliation_required' => true,
			),
			$error->get_error_data()
		);
		$encoded = wp_json_encode( array( $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ) );
		$this->assertStringNotContainsString( $path, $encoded );
		$this->assertStringNotContainsString( 'private_staged_object', $encoded );
		$this->assertStringNotContainsString( 'database_error', $encoded );
		$this->assertStringNotContainsString( 'lock_name', $encoded );
		$this->assertStringNotContainsString( 'sha256', $encoded );
		$this->assertStringNotContainsString( 'handoff', $encoded );
	}

	/** Assert known admission failures leave no domain or byte-store residue. */
	private function assertNoInquirySideEffects(): void {
		foreach ( array( BookingSchema::bookings_table(), BookingSchema::activity_table(), BookingSchema::attachments_table() ) as $table ) {
			$this->assertSame( array(), $this->rows( $table ) );
		}
		$this->assertSame( array(), $this->provider->stored_references() );
	}
}
