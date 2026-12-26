<?php
/**
 * Private booking attachments on real booking tables and private storage.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.WP.AlternativeFunctions -- Tests age and inspect disposable rows and files directly.

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Abilities\BookingAttachmentAbilities;
use ExtraChillEvents\Core\BookingAttachmentPolicy;
use ExtraChillEvents\Core\BookingAttachmentRepository;
use ExtraChillEvents\Core\BookingAttachmentService;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/FaultInjectingPrivateFileProvider.php';

/** Covers permission, storage, retention, delivery and failure handling of booking files. */
final class BookingAttachmentTest extends BookingStateTestCase {
	private const LONG_AGO = '2020-01-01 00:00:00';

	/**
	 * Real private storage with injectable failures.
	 *
	 * @var FaultInjectingPrivateFileProvider
	 */
	private $provider;
	/** @var string Stored press kit. */
	private $press_kit;
	/** @var string Stored stage plot. */
	private $stage_plot;

	/** Store two private files on the Events site. */
	public function set_up(): void {
		// Claims are scoped to the site that owns them. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . BookingSchema::attachment_deliveries_table() );
		add_filter( 'extrachill_events_booking_private_file_scan', '__return_true' );
		$this->provider   = new FaultInjectingPrivateFileProvider();
		$this->press_kit  = $this->store( 'press-kit.pdf' );
		$this->stage_plot = $this->store( 'stage-plot.pdf' );
	}

	/** Remove stored files and undo a quarantined connection. */
	public function tear_down(): void {
		$this->reconnect_after_quarantine();
		$this->provider->destroy();
		parent::tear_down();
	}

	/** Start the next request on a fresh database connection, as production recovers. */
	private function reconnect_after_quarantine(): void {
		global $wpdb;
		$this->clear_interceptors();
		if ( ! $wpdb->ready ) {
			$this->assertTrue( $wpdb->db_connect() );
		}
		unset( $GLOBALS['extrachill_events_booking_reference_lock_uncertainty'], $GLOBALS['extrachill_events_booking_database_connection_quarantined'] );
	}

	/** Bytes of a small PDF. */
	private function bytes( string $filename ): string {
		return "%PDF-1.4\n% {$filename}\n" . str_repeat( 'x', 1000 ) . "\n%%EOF\n";
	}

	/** Put a PDF into private storage and return its opaque reference. */
	private function store( string $filename, string $purpose = 'epk' ): string {
		$source = tempnam( sys_get_temp_dir(), 'ec-attachment-' );
		file_put_contents( $source, $this->bytes( $filename ) );
		$reference = $this->provider->stage( $source, $filename, $purpose );
		unlink( $source );
		$this->assertIsString( $reference, is_wp_error( $reference ) ? $reference->get_error_code() : '' );
		return $reference;
	}

	private function service( ?callable $authorization = null ): BookingAttachmentService {
		return new BookingAttachmentService( null, null, null, null, $this->provider, $authorization );
	}

	/** Attachment input from an anonymous submitter. */
	private function input( array $booking, array $overrides = array() ): array {
		return array_merge(
			array(
				'booking_id'        => $booking['id'],
				'storage_reference' => $this->press_kit,
				'idempotency_key'   => 'request-1',
				'purpose'           => 'epk',
				'uploader_type'     => 'anonymous',
			),
			$overrides
		);
	}

	/** Attachment input from the venue operator. */
	private function operator_input( array $booking, array $overrides = array() ): array {
		return $this->input(
			$booking,
			array_merge(
				array(
					'uploader_type'    => 'user',
					'uploader_user_id' => $this->actor_id,
				),
				$overrides
			)
		);
	}

	private function attached( array $input ): array {
		$attachment = $this->service()->attach( $input );
		$this->assertIsArray( $attachment, is_wp_error( $attachment ) ? $attachment->get_error_code() : '' );
		return $attachment;
	}

	/** Rows of one booking table, oldest first. */
	private function rows( string $table ): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A );
	}

	private function attachment_rows(): array {
		return $this->rows( BookingSchema::attachments_table() );
	}

	private function state( int $attachment_id ): string {
		return ( new BookingAttachmentRepository() )->get( $attachment_id )['state'];
	}

	private function set_attachment( int $attachment_id, array $columns ): void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->update( BookingSchema::attachments_table(), $columns, array( 'id' => $attachment_id ) ) );
	}

	/** Delete an attachment and let its retention period pass. */
	private function delete_long_ago( array $attachment ): void {
		$this->assertSame( 'deleted', $this->service()->delete( $attachment['booking_id'], $attachment['id'], $this->actor_id )['state'] );
		$this->set_attachment( $attachment['id'], array( 'retired_at' => self::LONG_AGO ) );
	}

	/** Cleanup policy without a legal hold. */
	private function cleanup_policy(): array {
		return array(
			'actor_id'            => $this->actor_id,
			'retention_days'      => 1,
			'legal_hold_callback' => '__return_false',
		);
	}

	private function reconcile_policy( bool $repair ): array {
		return array(
			'actor_id'    => $this->actor_id,
			'minimum_age' => HOUR_IN_SECONDS,
			'repair'      => $repair,
		);
	}

	private function open( array $attachment, array $descriptor, ?BookingAttachmentService $service = null ) {
		return ( $service ?? $this->service() )->open_download_stream( $attachment['booking_id'], $attachment['id'], $descriptor['stream_token'], $this->actor_id, $descriptor['correlation_id'] );
	}

	/** Issue a download and read it to the end. */
	private function download( array $attachment ): array {
		$descriptor = $this->service()->download_descriptor( $attachment['booking_id'], $attachment['id'], $this->actor_id );
		$this->assertIsArray( $descriptor, is_wp_error( $descriptor ) ? $descriptor->get_error_code() : '' );
		$stream = $this->open( $attachment, $descriptor );
		$this->assertIsResource( $stream );
		$this->assertSame( $this->bytes( $attachment['original_filename'] ), stream_get_contents( $stream ) );
		fclose( $stream );
		return $descriptor;
	}

	private function record_outcome( array $attachment, array $descriptor, string $outcome, int $bytes ) {
		return $this->service()->record_delivery_outcome( $attachment['booking_id'], $attachment['id'], $descriptor['correlation_id'], $outcome, $bytes, $this->actor_id );
	}

	/** Membership, booking and file locks in the order production took them. */
	private function lock_sequence(): array {
		$locks = array();
		foreach ( $this->queries as $query ) {
			if ( 1 === preg_match( '/FROM ' . TeamMembershipRepository::table() . ' WHERE .*team_id = (\d+).* FOR UPDATE$/', $query, $match ) ) {
				$locks[] = 'membership:' . $match[1];
			} elseif ( 1 === preg_match( '/FROM ' . BookingSchema::bookings_table() . ' WHERE id = (\d+) FOR UPDATE$/', $query, $match ) ) {
				$locks[] = 'booking:' . $match[1];
			} elseif ( 1 === preg_match( "/^SELECT GET_LOCK\('ec_booking_file_/", $query ) ) {
				$locks[] = 'reference';
			}
		}
		return $locks;
	}

	/** Every file lock taken was released again. */
	private function assertFileLocksReleased(): void {
		$locks = preg_grep( '/^ec_booking_file_/', $this->lock_names() );
		$this->assertNotEmpty( $locks );
		foreach ( $locks as $lock ) {
			$this->assertTrue( $this->lock_is_free( $lock ) );
		}
	}

	/** Closing the connection gave the file lock up, without production claiming to have released it. */
	private function assertLockGivenUpByDisconnect(): void {
		global $wpdb;
		$locks = $this->lock_names();
		$this->assertCount( 1, $locks );
		$this->assertSame( array(), $this->lock_names( 'RELEASE_LOCK' ), 'A quarantined connection must not claim an explicit advisory unlock.' );
		$this->reconnect_after_quarantine();
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $locks[0] ) ) );
	}

	public function test_anonymous_attribution_and_idempotent_retry_do_not_duplicate_rows(): void {
		$booking = $this->booking();
		$first   = $this->attached( $this->input( $booking ) );
		$retry   = $this->attached( $this->input( $booking ) );
		$this->assertSame( $first['id'], $retry['id'] );
		$this->assertSame( 'anonymous', $first['uploader_type'] );
		$this->assertNull( $first['uploader_user_id'] );
		$rows = $this->attachment_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->press_kit, $rows[0]['storage_reference'] );
		$this->assertSame( hash( 'sha256', $this->bytes( 'press-kit.pdf' ) ), $rows[0]['content_hash'] );
		$this->assertSame( (string) strlen( $this->bytes( 'press-kit.pdf' ) ), $rows[0]['byte_size'] );
		$this->assertCount( 1, array_keys( $this->activity_kinds( $booking['id'] ), 'attachment_added', true ) );
		$this->assertSame( array(), $this->provider->released );
	}

	public function test_cross_booking_reuse_fails_closed_without_canonical_artist_authority(): void {
		$this->attached( $this->operator_input( $this->booking() ) );
		$this->assertErrorCode( 'booking_attachment_artist_unresolved', $this->service()->attach( $this->operator_input( $this->booking(), array( 'idempotency_key' => 'request-2' ) ) ) );
		$this->assertErrorCode( 'booking_attachment_artist_unresolved', $this->service()->attach( $this->input( $this->booking(), array( 'idempotency_key' => 'request-3' ) ) ) );
		$this->assertCount( 1, $this->attachment_rows() );
	}

	public function test_policy_rejects_mime_size_filename_and_tax_documents_and_releases_claims(): void {
		$booking = $this->booking();
		$cases   = array(
			'invalid_booking_attachment_type'     => array( 'mime_type' => 'image/jpeg' ),
			'invalid_booking_attachment_size'     => array( 'byte_size' => BookingAttachmentPolicy::MAX_BYTES + 1 ),
			'invalid_booking_attachment_filename' => array( 'filename' => '../press kit.pdf' ),
			'booking_tax_document_denied'         => array( 'filename' => 'artist-w-9.pdf' ),
		);
		foreach ( $cases as $code => $reported ) {
			$this->provider->reported_metadata = $reported;
			$this->assertErrorCode( $code, $this->service()->attach( $this->input( $booking, array( 'idempotency_key' => $code ) ) ) );
		}
		$this->assertCount( 4, $this->provider->released );
		$this->assertSame( array( 'abandoned' ), array_values( array_unique( array_column( $this->provider->record( $this->press_kit )['claims'], 'state' ) ) ) );
		$this->assertSame( array(), $this->attachment_rows() );
	}

	/** Private storage has no public-upload fallback and references cannot be paths or URLs. */
	public function test_storage_is_unavailable_by_default_and_reference_shape_rejects_paths(): void {
		$booking = $this->booking();
		$this->assertErrorCode( 'booking_private_storage_unavailable', ( new BookingAttachmentService() )->attach( $this->input( $booking ) ) );
		$this->assertErrorCode( 'invalid_booking_attachment_reference', $this->service()->attach( $this->input( $booking, array( 'storage_reference' => '/uploads/private/file.pdf' ) ) ) );
		$this->assertSame( array(), $this->provider->claims );
		$this->assertSame( array(), $this->attachment_rows() );
	}

	public function test_cross_booking_access_fails_and_presenter_never_leaks_private_reference(): void {
		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$one         = $this->booking();
		$two         = $this->booking( array( 'venue_term_id' => $other_venue ) );
		$attachment  = $this->attached( $this->input( $one ) );
		$this->assertErrorCode( 'booking_attachment_not_found', $this->service()->download_descriptor( $two['id'], $attachment['id'] ) );

		$abilities = new BookingAttachmentAbilities( null, null, $this->service() );
		$this->assertTrue( $abilities->can_access_booking( array( 'booking_id' => $one['id'] ) ) );
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->can_access_booking( array( 'booking_id' => $two['id'] ) ) );
		$presented = $abilities->present( $attachment );
		$this->assertArrayNotHasKey( 'storage_reference', $presented );
		$this->assertArrayNotHasKey( 'content_hash', $presented );
	}

	public function test_replacement_and_deletion_preserve_audit_evidence_and_rollback_on_activity_failure(): void {
		$booking = $this->booking();
		$service = $this->service();
		$first   = $this->attached( $this->operator_input( $booking ) );
		$second  = $service->replace(
			$this->operator_input(
				$booking,
				array(
					'attachment_id'     => $first['id'],
					'storage_reference' => $this->stage_plot,
					'idempotency_key'   => 'replacement-1',
				)
			)
		);
		$this->assertIsArray( $second );
		$this->assertSame( 'replaced', $this->state( $first['id'] ) );
		$this->assertSame( $first['id'], $second['replaces_attachment_id'] );
		$this->assertSame( 'deleted', $service->delete( $booking['id'], $second['id'], $this->actor_id )['state'] );
		$this->assertCount( 2, $this->provider->stored_references(), 'Retired files stay stored until retention cleanup.' );

		$third = $this->attached(
			$this->operator_input(
				$booking,
				array(
					'storage_reference' => $this->store( 'rider.pdf' ),
					'idempotency_key'   => 'third',
				)
			)
		);
		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$this->assertErrorCode( 'booking_activity_write_failed', $service->delete( $booking['id'], $third['id'], $this->actor_id ) );
		$this->assertSame( 'active', $this->state( $third['id'] ) );
	}

	public function test_cleanup_skips_active_reuse_and_contract_audit_hold_then_purges_orphans(): void {
		$booking  = $this->booking();
		$evidence = $this->store( 'evidence.pdf', 'other_private_evidence' );
		$file     = $this->attached(
			$this->input(
				$booking,
				array(
					'purpose'           => 'other_private_evidence',
					'storage_reference' => $evidence,
				)
			)
		);
		$this->delete_long_ago( $file );
		$this->assertSame( 1, $this->service()->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertSame( array( $evidence ), $this->provider->retired );
		$this->assertNotContains( $evidence, $this->provider->stored_references() );
		$this->assertSame( 'purged', $this->state( $file['id'] ) );

		$signed   = $this->store( 'contract.pdf', 'contract' );
		$contract = $this->attached(
			$this->input(
				$booking,
				array(
					'storage_reference' => $signed,
					'idempotency_key'   => 'contract',
					'purpose'           => 'contract',
				)
			)
		);
		$this->delete_long_ago( $contract );
		$this->set_booking( $booking['id'], array( 'status' => 'confirmed' ) );
		$this->assertSame( 0, $this->service()->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertSame( 'deleted', $this->state( $contract['id'] ) );
		$this->assertContains( $signed, $this->provider->stored_references() );
	}

	public function test_cleanup_requires_policy_and_database_uncertainty_fails_closed(): void {
		$this->assertErrorCode( 'booking_attachment_cleanup_policy_required', $this->service()->cleanup() );
		$this->fail_query( '/^SELECT \* FROM ' . BookingSchema::attachments_table() . '/' );
		$this->assertErrorCode( 'booking_attachment_cleanup_read_failed', $this->service()->cleanup( $this->cleanup_policy() ) );
		$this->assertSame( array(), $this->provider->retired );
	}

	public function test_cleanup_reference_read_failure_never_retires_bytes(): void {
		$this->delete_long_ago( $this->attached( $this->input( $this->booking() ) ) );
		$this->fail_query( '/WHERE storage_reference = /' );
		$this->assertErrorCode( 'booking_attachment_reference_read_failed', $this->service()->cleanup( $this->cleanup_policy() ) );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertContains( $this->press_kit, $this->provider->stored_references() );
	}

	public function test_revoked_membership_is_rechecked_under_lock(): void {
		$booking = $this->booking();
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertSame( array(), $this->provider->claims );
		$this->assertCount( 0, $this->provider->released );
		$this->assertSame( array(), $this->attachment_rows() );
	}

	public function test_authorization_uses_the_membership_rows_locked_by_the_transaction(): void {
		$booking       = $this->booking();
		// Other tests commit memberships, so this venue ID can already have rows of its own.
		$memberships   = array_map( 'intval', $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT id FROM ' . TeamMembershipRepository::table() . " WHERE team_type = 'venue' AND team_id = %d ORDER BY id ASC", $this->venue_id ) ) );
		$calls         = array();
		$this->queries = array();
		$result        = $this->service(
			static function ( string $capability, int $venue_id, ?int $user_id = null, ?array $locked = null ) use ( &$calls ) {
				$calls[] = $locked;
				return TeamCapabilities::authorize( $capability, $venue_id, $user_id, $locked );
			}
		)->attach( $this->operator_input( $booking ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertCount( 1, $calls );
		$this->assertNotEmpty( $memberships );
		$this->assertSame( $memberships, array_map( 'intval', array_column( $calls[0], 'id' ) ) );
		$this->assertSame( 1, $this->sent( '/FROM ' . TeamMembershipRepository::table() . '/' ), 'Authorization must not perform an unlocked membership reread.' );
	}

	public function test_failed_claim_compensation_is_never_silently_ignored(): void {
		$this->provider->reported_metadata = array( 'mime_type' => 'image/jpeg' );
		$this->provider->fail_release      = true;
		$error                             = $this->assertErrorCode( 'booking_attachment_claim_compensation_failed', $this->service()->attach( $this->input( $this->booking() ) ) );
		$this->assertSame( 'invalid_booking_attachment_type', $error->get_error_data()['cause'] );
	}

	public function test_partial_retirement_leaves_recoverable_purging_state(): void {
		$file = $this->attached( $this->input( $this->booking() ) );
		$this->delete_long_ago( $file );
		$this->provider->fail_retire = true;
		$this->assertErrorCode( 'simulated_retirement_failure', $this->service()->cleanup( $this->cleanup_policy() ) );
		$this->assertSame( 'purging', $this->state( $file['id'] ) );

		$this->provider->fail_retire = false;
		$this->set_attachment( $file['id'], array( 'retired_at' => self::LONG_AGO ) );
		$this->assertSame( 1, $this->service()->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertNotContains( $this->press_kit, $this->provider->stored_references() );
	}

	public function test_cleanup_rechecks_active_references_inside_reference_lock(): void {
		$file = $this->attached( $this->input( $this->booking() ) );
		$this->delete_long_ago( $file );
		$this->before_query(
			'/WHERE storage_reference = .* FOR UPDATE$/',
			function () use ( $file ): void {
				global $wpdb;
				$row = array_merge(
					$file,
					array(
						'public_id'       => wp_generate_uuid4(),
						'idempotency_key' => 'concurrent-active',
						'state'           => 'active',
					)
				);
				unset( $row['id'] );
				$this->assertSame( 1, $wpdb->insert( BookingSchema::attachments_table(), $row ) );
			}
		);
		$this->assertSame( 0, $this->service()->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertCount( 2, $this->attachment_rows() );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertContains( $this->press_kit, $this->provider->stored_references() );
	}

	public function test_cleanup_phase_two_restores_state_when_booking_gains_retention_hold(): void {
		$booking = $this->booking();
		$file    = $this->attached(
			$this->input(
				$booking,
				array(
					'purpose'           => 'other_private_evidence',
					'storage_reference' => $this->store( 'evidence.pdf', 'other_private_evidence' ),
				)
			)
		);
		$this->delete_long_ago( $file );
		$this->before_query( '/^SELECT RELEASE_LOCK/', fn() => $this->set_booking( $booking['id'], array( 'status' => 'confirmed' ) ) );
		$this->assertSame( 0, $this->service()->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertSame( 'confirmed', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 'deleted', $this->state( $file['id'] ) );
		$this->assertSame( array(), $this->provider->retired );
	}

	public function test_cleanup_phase_two_restores_state_when_policy_read_fails(): void {
		$file = $this->attached( $this->input( $this->booking() ) );
		$this->delete_long_ago( $file );
		$reads  = 0;
		$policy = array_merge(
			$this->cleanup_policy(),
			array(
				'legal_hold_callback' => static function () use ( &$reads ) {
					return ++$reads > 1 ? new WP_Error( 'simulated_legal_hold_read_failure' ) : false;
				},
			)
		);
		$this->assertErrorCode( 'simulated_legal_hold_read_failure', $this->service()->cleanup( $policy ) );
		$this->assertSame( 'deleted', $this->state( $file['id'] ) );
		$this->assertSame( array(), $this->provider->retired );
	}

	public function test_download_handoff_reauthorizes_membership_and_consumes_once(): void {
		$attachment = $this->attached( $this->operator_input( $this->booking() ) );
		$descriptor = $this->service()->download_descriptor( $attachment['booking_id'], $attachment['id'], $this->actor_id );
		$this->assertStringNotContainsString( $attachment['storage_reference'], $descriptor['stream_token'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9-]{36}$/', $descriptor['correlation_id'] );

		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertErrorCode( 'venue_action_forbidden', $this->open( $attachment, $descriptor ) );
		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$stream = $this->open( $attachment, $descriptor );
		$this->assertIsResource( $stream );
		$this->assertSame( $this->bytes( 'press-kit.pdf' ), stream_get_contents( $stream ) );
		fclose( $stream );
		$this->assertErrorCode( 'booking_private_stream_invalid', $this->open( $attachment, $descriptor ) );
	}

	public function test_delivery_outcomes_reject_forged_out_of_order_and_conflicting_duplicates(): void {
		$booking    = $this->booking();
		$attachment = $this->attached( $this->operator_input( $booking ) );
		$other      = $this->attached(
			$this->operator_input(
				$booking,
				array(
					'storage_reference' => $this->stage_plot,
					'idempotency_key'   => 'forged-target',
				)
			)
		);
		$size       = $attachment['byte_size'];
		$descriptor = $this->service()->download_descriptor( $booking['id'], $attachment['id'], $this->actor_id );

		$this->assertErrorCode( 'booking_attachment_delivery_not_consumed', $this->record_outcome( $attachment, $descriptor, 'completed', $size ) );
		$this->assertErrorCode( 'booking_attachment_delivery_invalid', $this->record_outcome( $other, $descriptor, 'completed', $other['byte_size'] ) );

		$stream = $this->open( $attachment, $descriptor );
		$this->assertIsResource( $stream );
		fclose( $stream );
		$this->assertErrorCode( 'booking_attachment_delivery_bytes_incomplete', $this->record_outcome( $attachment, $descriptor, 'completed', 0 ) );
		$this->assertErrorCode( 'booking_attachment_delivery_bytes_incomplete', $this->record_outcome( $attachment, $descriptor, 'completed', $size - 1 ) );
		$first = $this->record_outcome( $attachment, $descriptor, 'completed', $size );
		$this->assertIsArray( $first );
		$this->assertSame( $first, $this->record_outcome( $attachment, $descriptor, 'completed', $size ) );
		$this->assertErrorCode( 'booking_attachment_delivery_outcome_conflict', $this->record_outcome( $attachment, $descriptor, 'partial', 5 ) );
	}

	public function test_delivery_outcome_rechecks_revoked_actor_after_stream_consumption(): void {
		$attachment = $this->attached( $this->operator_input( $this->booking() ) );
		$descriptor = $this->download( $attachment );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertErrorCode( 'venue_action_forbidden', $this->record_outcome( $attachment, $descriptor, 'completed', $attachment['byte_size'] ) );
	}

	public function test_interrupted_partial_and_api_exception_outcomes_are_terminal(): void {
		$attachment = $this->attached( $this->operator_input( $this->booking() ) );
		foreach ( array( array( 'interrupted', 0 ), array( 'partial', 128 ), array( 'failed', 0 ) ) as list( $outcome, $bytes ) ) {
			$result = $this->record_outcome( $attachment, $this->download( $attachment ), $outcome, $bytes );
			$this->assertSame( 'terminal', $result['state'] );
			$this->assertSame( $outcome, $result['outcome'] );
			$this->assertSame( $bytes, $result['bytes_sent'] );
		}
	}

	public function test_stale_delivery_reconciliation_and_retention_are_explicit_and_private(): void {
		global $wpdb;
		$service    = $this->service();
		$attachment = $this->attached( $this->operator_input( $this->booking() ) );
		$issued     = $service->download_descriptor( $attachment['booking_id'], $attachment['id'], $this->actor_id );
		$consumed   = $this->download( $attachment );
		$this->assertNotSame( $issued['correlation_id'], $consumed['correlation_id'] );
		$table = BookingSchema::attachment_deliveries_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET updated_at = %s", self::LONG_AGO ) );

		$this->assertErrorCode( 'booking_attachment_delivery_reconciliation_policy_required', $service->reconcile_delivery_outcomes() );
		$this->assertCount( 2, $service->reconcile_delivery_outcomes( $this->reconcile_policy( false ) )['items'] );
		$this->assertSame( array( 'issued', 'consumed' ), array_column( $this->rows( $table ), 'state' ), 'A dry run changes nothing.' );
		$repaired = $service->reconcile_delivery_outcomes( $this->reconcile_policy( true ) );
		$this->assertSame( 2, $repaired['repaired'] );
		$this->assertSame( array( 'interrupted' ), array_values( array_unique( array_column( $repaired['items'], 'outcome' ) ) ) );
		$this->assertStringNotContainsString( $this->press_kit, wp_json_encode( $repaired ) );
		$this->assertStringNotContainsString( 'stream_token', wp_json_encode( $repaired ) );

		$diagnostics = $service->delivery_diagnostics( $attachment['booking_id'], $this->actor_id );
		$this->assertCount( 2, $diagnostics );
		foreach ( array( 'id', 'booking_id', 'attachment_id', 'actor_id' ) as $private_key ) {
			$this->assertArrayNotHasKey( $private_key, $diagnostics[0] );
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET terminal_at = %s", self::LONG_AGO ) );
		$this->assertErrorCode( 'booking_attachment_delivery_retention_policy_required', $service->cleanup_delivery_outcomes() );
		$cleaned = $service->cleanup_delivery_outcomes(
			array(
				'actor_id'       => $this->actor_id,
				'retention_days' => 30,
			)
		);
		$this->assertSame( 2, $cleaned['deleted'] );
		$this->assertSame( array(), $this->rows( $table ) );
	}

	public function test_download_activity_contains_correlation_without_private_references(): void {
		$attachment = $this->attached( $this->operator_input( $this->booking() ) );
		$descriptor = $this->download( $attachment );
		$this->assertIsArray( $this->record_outcome( $attachment, $descriptor, 'completed', $attachment['byte_size'] ) );

		$activity = wp_json_encode( $this->rows( BookingSchema::activity_table() ) );
		$this->assertStringContainsString( $descriptor['correlation_id'], $activity );
		foreach ( array( $this->press_kit, $descriptor['stream_token'], $attachment['content_hash'], 'stream_token', 'content_hash', 'ec-booking-private', 'claim_key' ) as $private_value ) {
			$this->assertStringNotContainsString( $private_value, $activity );
		}
	}

	public function test_delivery_abilities_are_hidden_bounded_and_idempotent(): void {
		$record  = wp_get_ability( 'extrachill/record-booking-attachment-delivery' );
		$inspect = wp_get_ability( 'extrachill/inspect-booking-attachment-deliveries' );
		$this->assertNotNull( $record );
		$this->assertNotNull( $inspect );

		$this->assertFalse( $record->get_meta()['show_in_rest'] );
		$this->assertTrue( $record->get_meta()['annotations']['idempotent'] );
		$this->assertSame( array( 'completed', 'failed', 'interrupted', 'partial' ), $record->get_input_schema()['properties']['outcome']['enum'] );
		$this->assertFalse( $record->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $inspect->get_meta()['show_in_rest'] );
		$this->assertTrue( $inspect->get_meta()['annotations']['readonly'] );
		$this->assertSame( 'array', $inspect->get_output_schema()['type'] );
	}

	public function test_global_lock_order_and_site_scoped_claim_identity_are_deterministic(): void {
		$booking       = $this->booking();
		$this->queries = array();
		$this->attached( $this->operator_input( $booking ) );
		$this->assertSame( array( "membership:{$this->venue_id}", "booking:{$booking['id']}", 'reference' ), $this->lock_sequence() );
		$this->assertStringStartsWith( "site:7:table:{$GLOBALS['wpdb']->base_prefix}7_ec_booking_attachments:booking:{$booking['id']}:request:", $this->provider->claims[0][1] );
		$this->assertFileLocksReleased();
	}

	public function test_delete_download_and_cleanup_keep_the_same_global_lock_order(): void {
		$booking = $this->booking();
		$service = $this->service();
		$file    = $this->attached( $this->operator_input( $booking ) );
		$order   = array( "membership:{$this->venue_id}", "booking:{$booking['id']}", 'reference' );

		$this->queries = array();
		$this->assertIsArray( $service->download_descriptor( $booking['id'], $file['id'], $this->actor_id ) );
		$this->assertSame( $order, $this->lock_sequence() );

		$this->queries = array();
		$this->delete_long_ago( $file );
		$this->assertSame( $order, $this->lock_sequence() );

		$this->queries = array();
		$this->assertSame( 1, $service->cleanup( $this->cleanup_policy() )['purged'] );
		$this->assertSame( array_merge( $order, $order ), $this->lock_sequence() );
		$this->assertFileLocksReleased();
	}

	public function test_throwable_rolls_back_transaction_and_releases_reference_lock(): void {
		$booking                        = $this->booking();
		$this->provider->throw_on_claim = true;
		$this->queries                  = array();
		$this->assertErrorCode( 'booking_attachment_transaction_exception', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertSame( 1, $this->sent( '/^START TRANSACTION$/' ) );
		$this->assertSame( 1, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertSame( 0, $this->sent( '/^COMMIT$/' ) );
		$this->assertFileLocksReleased();
	}

	public function test_uncertain_commit_attempts_rollback_and_releases_reference_lock(): void {
		$booking       = $this->booking();
		$this->queries = array();
		$this->fail_query( '/^COMMIT$/' );
		$error = $this->assertErrorCode( 'booking_attachment_transaction_commit_uncertain', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertTrue( $error->get_error_data()['rollback_confirmed'] );
		$this->assertSame( 1, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertSame( array(), $this->attachment_rows() );
		$this->assertFileLocksReleased();
	}

	public function test_rollback_uncertainty_disconnects_and_quarantines_without_explicit_unlock(): void {
		$booking                        = $this->booking();
		$this->provider->throw_on_claim = true;
		$this->queries                  = array();
		$this->fail_query( '/^ROLLBACK$/' );
		$error = $this->assertErrorCode( 'booking_attachment_transaction_rollback_failed', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertTrue( $error->get_error_data()['connection_quarantined'] );
		$this->assertTrue( $error->get_error_data()['disconnect_confirmed'] );
		$this->assertFalse( $GLOBALS['wpdb']->ready );
		$this->assertSame( 1, $this->service()->reference_lock_uncertainty()['count'] );

		$this->assertErrorCode( 'booking_attachment_database_connection_quarantined', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertLockGivenUpByDisconnect();
	}

	public function test_commit_and_rollback_uncertainty_disconnects_without_compensating_claim(): void {
		$booking       = $this->booking();
		$this->queries = array();
		$this->fail_query( '/^(COMMIT|ROLLBACK)$/' );
		$error = $this->assertErrorCode( 'booking_attachment_transaction_commit_uncertain', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertTrue( $error->get_error_data()['connection_quarantined'] );
		$this->assertSame( array( 'active' ), array_column( $this->provider->record( $this->press_kit )['claims'], 'state' ), 'Uncertain cross-store claims require reconciliation, not compensation.' );
		$this->assertSame( array(), $this->provider->released );
		$this->assertLockGivenUpByDisconnect();
		$this->assertSame( array(), $this->attachment_rows(), 'Disconnecting rolls back uncommitted metadata.' );
	}

	public function test_committed_unlock_uncertainty_quarantines_connection_for_different_reference(): void {
		$booking       = $this->booking();
		$this->queries = array();
		$this->before_query(
			"/^SELECT RELEASE_LOCK\\('ec_booking_file_/",
			static function ( string $query ): void {
				$GLOBALS['wpdb']->get_var( $query );
			}
		);
		$error = $this->assertErrorCode( 'booking_attachment_reference_unlock_uncertain', $this->service()->attach( $this->operator_input( $booking ) ) );
		$this->assertTrue( $error->get_error_data()['committed'] );
		$this->assertTrue( $this->service()->reference_lock_uncertainty()['connection_quarantined'] );
		$this->assertFalse( $GLOBALS['wpdb']->ready );

		$retry = $this->assertErrorCode(
			'booking_attachment_database_connection_quarantined',
			$this->service()->attach(
				$this->operator_input(
					$booking,
					array(
						'storage_reference' => $this->stage_plot,
						'idempotency_key'   => 'different-reference-after-uncertainty',
					)
				)
			)
		);
		$this->assertTrue( $retry->get_error_data()['connection_quarantined'] );
		$this->assertCount( 1, $this->lock_names() );
		$this->assertSame( array( 'active' ), array_column( $this->provider->record( $this->press_kit )['claims'], 'state' ) );
		$this->assertSame( array(), $this->provider->released );

		$this->reconnect_after_quarantine();
		$this->assertCount( 1, $this->attachment_rows() );
	}

	/** Claim a stored file for a request that then crashed long ago. */
	private function crashed_claim( string $reference, string $claim_key ): void {
		$this->assertIsArray( $this->provider->claim( $reference, $claim_key, 'epk' ) );
		$this->provider->rewrite_record(
			$reference,
			static function ( array $record ) use ( $claim_key ): array {
				$record['claims'][ $claim_key ]['updated_at'] = self::LONG_AGO;
				return $record;
			}
		);
	}

	/** A claim key whose place in the reconciliation order starts with a chosen prefix. */
	private function claim_key_sorted_at( string $reference, int $booking_id, string $prefix ): string {
		for ( $attempt = 0; ; ++$attempt ) {
			$key = $this->service()->claim_key( $booking_id, 'attempt-' . $attempt );
			if ( str_starts_with( hash( 'sha256', $reference . "\0" . $key ), $prefix ) ) {
				return $key;
			}
		}
	}

	public function test_reconciliation_marks_crash_orphan_abandoned_without_deleting_bytes(): void {
		$booking   = $this->booking();
		$claim_key = "site:7:table:{$GLOBALS['wpdb']->base_prefix}7_ec_booking_attachments:booking:{$booking['id']}:request:" . hash( 'sha256', 'crashed-request' );
		$this->crashed_claim( $this->press_kit, $claim_key );

		$this->assertCount( 1, $this->service()->reconcile( $this->reconcile_policy( false ) )['orphan_claims'] );
		$this->assertSame( 'active', $this->provider->record( $this->press_kit )['claims'][ $claim_key ]['state'] );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertSame( 1, $this->service()->reconcile( $this->reconcile_policy( true ) )['repaired_claims'] );
		$this->assertSame( 'abandoned', $this->provider->record( $this->press_kit )['claims'][ $claim_key ]['state'] );
		$this->assertSame( array(), $this->provider->retired );
		$this->assertContains( $this->press_kit, $this->provider->stored_references() );
	}

	public function test_reconciliation_completes_replacement_after_process_crash(): void {
		$booking = $this->booking();
		$prior   = $this->attached( $this->operator_input( $booking ) );
		$new     = $this->attached(
			$this->operator_input(
				$booking,
				array(
					'storage_reference'      => $this->stage_plot,
					'idempotency_key'        => 'crashed-replacement',
					'replaces_attachment_id' => $prior['id'],
				)
			)
		);
		$this->set_attachment( $new['id'], array( 'created_at' => self::LONG_AGO ) );
		$this->assertCount( 1, $this->service()->reconcile( $this->reconcile_policy( false ) )['incomplete_replacements'] );
		$this->assertSame( 'active', $this->state( $prior['id'] ) );
		$this->assertSame( 1, $this->service()->reconcile( $this->reconcile_policy( true ) )['repaired_replacements'] );
		$this->assertSame( 'replaced', $this->state( $prior['id'] ) );
		$this->assertSame( 'active', $this->state( $new['id'] ) );
	}

	public function test_reconciliation_counts_uncertain_claims_and_continues_later_candidates(): void {
		$booking = $this->booking();
		$this->crashed_claim( $this->press_kit, $this->claim_key_sorted_at( $this->press_kit, $booking['id'] + 999, '00' ) );
		$this->crashed_claim( $this->stage_plot, $this->claim_key_sorted_at( $this->stage_plot, $booking['id'], '01' ) );
		foreach ( array( 'damaged-one.pdf', 'damaged-two.pdf' ) as $filename ) {
			$this->provider->rewrite_record( $this->store( $filename ), static fn( array $record ): array => array_merge( $record, array( 'content_hash' => str_repeat( '0', 64 ) ) ) );
		}
		// More recent claims than one page holds, all sorted after the two crashed ones.
		$busy   = $this->store( 'busy.pdf' );
		$claims = array();
		for ( $request = 0; count( $claims ) < 249; ++$request ) {
			$key = $this->service()->claim_key( $booking['id'], 'recent-' . $request );
			if ( ! str_starts_with( hash( 'sha256', $busy . "\0" . $key ), '0' ) ) {
				$claims[ $key ] = array(
					'state'      => 'active',
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				);
			}
		}
		$this->provider->rewrite_record( $busy, static fn( array $record ): array => array_merge( $record, array( 'claims' => $claims ) ) );

		$report = $this->service()->reconcile( $this->reconcile_policy( false ) );
		$this->assertSame( 3, $report['uncertain_claims'], 'Two unreadable records and one claim for a missing booking.' );
		$this->assertCount( 1, $report['orphan_claims'] );
		$this->assertTrue( $report['truncated']['claims'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $report['continuation']['claims'] );
		foreach ( $this->provider->stored_references() as $reference ) {
			$this->assertStringNotContainsString( $reference, wp_json_encode( $report['continuation'] ) );
		}
	}

	/**
	 * Store old active attachments for one booking.
	 *
	 * @param int   $booking_id Booking ID.
	 * @param array $replaces   Replaced attachment ID, or null, keyed by attachment ID.
	 */
	private function insert_old_attachments( int $booking_id, array $replaces ): void {
		global $wpdb;
		$values = array();
		foreach ( $replaces as $id => $prior ) {
			$values[] = $wpdb->prepare( "(%d, %s, %d, 'user', %d, 'epk', 'press-kit.pdf', 'application/pdf', 1, %s, %s, %s, %s, ", $id, wp_generate_uuid4(), $booking_id, $this->actor_id, str_repeat( 'a', 64 ), 'reference-' . $id, 'request-' . $id, str_repeat( 'b', 64 ) )
				. ( null === $prior ? 'NULL' : (int) $prior ) . $wpdb->prepare( ', %s, %s)', self::LONG_AGO, self::LONG_AGO );
		}
		$this->assertSame( count( $replaces ), $wpdb->query( 'INSERT INTO ' . BookingSchema::attachments_table() . ' (id, public_id, booking_id, uploader_type, uploader_user_id, purpose, original_filename, mime_type, byte_size, content_hash, storage_reference, idempotency_key, request_hash, replaces_attachment_id, created_at, updated_at) VALUES ' . implode( ',', $values ) ) );
	}

	public function test_reconciliation_reports_replacement_truncation(): void {
		$ids = range( 1, 251 );
		$this->insert_old_attachments( $this->booking()['id'], array_combine( $ids, array_map( static fn( int $id ): int => 1000 + $id, $ids ) ) );
		$report = $this->service()->reconcile( $this->reconcile_policy( false ) );
		$this->assertTrue( $report['truncated']['replacements'] );
		$this->assertSame( 250, $report['uncertain_replacements'] );
		$this->assertSame( 250, $report['continuation']['replacements'] );

		$next = $this->service()->reconcile( array_merge( $this->reconcile_policy( false ), array( 'continuation' => $report['continuation'] ) ) );
		$this->assertFalse( $next['truncated']['replacements'] );
		$this->assertSame( 1, $next['uncertain_replacements'] );
		$this->assertNull( $next['continuation']['replacements'] );
	}

	public function test_replacement_reconciliation_advances_past_repaired_first_page(): void {
		$booking_id = $this->booking()['id'];
		$this->insert_old_attachments( $booking_id, array_fill_keys( range( 1, 251 ), null ) );
		$this->insert_old_attachments( $booking_id, array_combine( range( 1001, 1251 ), range( 1, 251 ) ) );

		$first = $this->service()->reconcile( $this->reconcile_policy( true ) );
		$this->assertSame( 250, $first['repaired_replacements'] );
		$this->assertTrue( $first['truncated']['replacements'] );
		$this->assertSame( 1250, $first['continuation']['replacements'] );
		$this->assertSame( 'active', $this->state( 251 ) );

		$second = $this->service()->reconcile( array_merge( $this->reconcile_policy( true ), array( 'continuation' => $first['continuation'] ) ) );
		$this->assertSame( 1, $second['repaired_replacements'] );
		$this->assertFalse( $second['truncated']['replacements'] );
		$this->assertNull( $second['continuation']['replacements'] );
		$this->assertSame( 'replaced', $this->state( 251 ) );
	}
}
