<?php
/**
 * Booking inquiry creation, status transitions and artist binding on real tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Races and row counts use disposable tables directly.

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingEventFixtures.php';

/** Proves lifecycle changes are atomic, optimistic, idempotent and explicit about failure. */
final class BookingLifecycleTest extends BookingStateTestCase {
	use BookingEventFixtures;

	/** Transaction control and lookups by inquiry key, in the order they are sent. */
	private const TRANSACTION_STEPS = '/^(START TRANSACTION|COMMIT|ROLLBACK)$|inquiry_idempotency_key = /';

	private BookingLifecycle $lifecycle;

	public function set_up(): void {
		// Bookings live on the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$this->lifecycle = new BookingLifecycle();
	}

	public function test_lifecycle_statuses_and_every_transition_edge_are_explicit(): void {
		$allowed = array(
			'submitted'    => array( 'needs_info', 'under_review', 'declined', 'withdrawn' ),
			'needs_info'   => array( 'submitted', 'under_review', 'declined', 'withdrawn' ),
			'under_review' => array( 'needs_info', 'negotiating', 'declined', 'withdrawn' ),
			'negotiating'  => array( 'needs_info', 'under_review', 'held', 'confirmed', 'declined', 'withdrawn' ),
			'held'         => array( 'negotiating', 'confirmed', 'declined', 'withdrawn', 'cancelled' ),
			'confirmed'    => array( 'cancelled', 'completed' ),
			'declined'     => array(),
			'withdrawn'    => array(),
			'cancelled'    => array(),
			'completed'    => array(),
		);
		$this->assertSame( array_keys( $allowed ), BookingLifecycle::STATUSES );
		$this->assertSame( BookingRepository::STATUSES, BookingLifecycle::STATUSES );
		foreach ( $allowed as $from => $targets ) {
			foreach ( BookingLifecycle::STATUSES as $to ) {
				$result = $this->lifecycle->validate_transition( array( 'status' => $from ) + $this->confirmable(), $to );
				$code   = is_wp_error( $result ) ? $result->get_error_code() : null;
				if ( in_array( $to, $targets, true ) ) {
					$this->assertNotSame( 'booking_transition_forbidden', $code, "Expected {$from} -> {$to} to be explicit." );
				} else {
					$this->assertSame( 'booking_transition_forbidden', $code, "Expected {$from} -> {$to} to be forbidden." );
				}
			}
		}
	}

	public function test_missing_hold_and_conflict_substrates_fail_closed(): void {
		$booking = array(
			'status'               => 'negotiating',
			'performance_start_at' => null,
			'performance_end_at'   => null,
			'space_key'            => null,
			'deal'                 => null,
		);
		$this->assertErrorCode( 'booking_hold_selection_required', $this->lifecycle->validate_transition( $booking, 'held' ) );
		$this->assertErrorCode( 'booking_confirmation_selection_required', $this->lifecycle->validate_transition( $booking, 'confirmed' ) );
		$selected = array_merge( $booking, $this->confirmable(), array( 'deal' => null ) );
		$this->assertErrorCode( 'booking_confirmation_deal_required', $this->lifecycle->validate_transition( $selected, 'confirmed' ) );
		$this->assertTrue( $this->lifecycle->validate_transition( array_merge( $booking, $this->confirmable() ), 'confirmed' ) );
	}

	public function test_inquiry_creation_is_atomic_anonymous_and_race_idempotent(): void {
		global $wpdb;
		$input = $this->input( 'request-298', array( 'intake' => array( 'draw' => 100 ) ) );
		$first = $this->lifecycle->create_inquiry( $input );
		$this->assertSame( 'submitted', $first['status'] );
		$this->assertNull( $first['submitter_user_id'] );
		$this->assertSame( $first['id'], $this->lifecycle->create_inquiry( $input )['id'] );
		$this->assertSame( $first['id'], $this->lifecycle->create_inquiry( array_reverse( $input, true ) )['id'] );
		$this->assertIdempotencyConflict( $this->lifecycle->create_inquiry( array_merge( $input, array( 'artist_name' => 'Different Band' ) ) ) );
		$this->assertStoredRows( 1, 2 );

		// Another request with the key commits after this one's lookup but before its transaction.
		$suppressed = $wpdb->suppress_errors( true );
		$raced      = array_merge( $input, array( 'idempotency_key' => 'request-race' ) );
		$winner     = $this->win_race( $raced );
		$this->queries = array();
		$race       = $this->lifecycle->create_inquiry( $raced );
		$this->assertIsArray( $race );
		$this->assertSame( $winner()['id'], $race['id'] );
		$this->assertLoserReadsOnlyAfterRollback();
		$this->assertStoredRows( 2, 4 );
		$this->assertIdempotencyConflict( $this->lifecycle->create_inquiry( array_merge( $raced, array( 'contact_email' => 'other@example.com' ) ) ) );

		$mismatch = array_merge( $input, array( 'idempotency_key' => 'request-race-mismatch' ) );
		$winner   = $this->win_race( array_merge( $mismatch, array( 'artist_name' => 'Winning Band' ) ) );
		$this->assertIdempotencyConflict( $this->lifecycle->create_inquiry( $mismatch ) );
		$this->assertSame( 'Winning Band', $winner()['artist_name'] );
		$wpdb->suppress_errors( $suppressed );
		$this->assertIdempotencyConflict( $this->lifecycle->create_inquiry( $input, $this->actor_id ), 'Authenticated actor identity must be part of the fingerprint.' );
		$this->assertStoredRows( 3, 6 );

		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->lifecycle->create_inquiry( array_merge( $input, array( 'idempotency_key' => 'request-fails' ) ) ) );
		$this->assertStoredRows( 3, 6 );
	}

	public function test_public_inquiry_accepts_the_live_venue_answer_shape(): void {
		$revision = $this->accept_public_inquiries(
			1,
			array(
				$this->field( 'played_area_before', 'select', true, array( 'options' => array( 'Yes', 'No' ) ) ),
				$this->field( 'listen_link', 'url', true ),
				$this->field( 'socials_link', 'url', false ),
			)
		);
		$fields   = array(
			'played_area_before' => 'Yes',
			'listen_link'        => 'https://example.com/listen',
			'socials_link'       => '',
		);
		$created  = $this->lifecycle->create_inquiry( $this->public_input( 'live-answer-shape', $revision, $fields ) );
		$this->assertIsArray( $created );
		$this->assertSame( $fields, $this->stored_booking( $created['id'] )['intake']['data']['fields'] );
	}

	public function test_public_inquiry_validates_config_revision_consent_and_fields(): void {
		$revision = $this->accept_public_inquiries( 3, array( $this->field( 'draw', 'text', true ) ) );
		$created  = $this->lifecycle->create_inquiry( $this->public_input( 'public-intake', $revision, array( 'draw' => '125' ) ) );
		$this->assertIsArray( $created );
		$this->assertSame( '125', $this->stored_booking( $created['id'] )['intake']['data']['fields']['draw'] );
		$this->assertErrorCode( 'booking_config_revision_conflict', $this->lifecycle->create_inquiry( $this->public_input( 'public-stale', $revision - 1, array( 'draw' => '125' ) ) ) );
		$this->assertErrorCode( 'booking_inquiry_field_required', $this->lifecycle->create_inquiry( $this->public_input( 'public-missing', $revision, array( 'draw' => '' ) ) ) );
		$unconsented                                    = $this->public_input( 'public-unconsented', $revision, array( 'draw' => '125' ) );
		$unconsented['intake']['consent']['accepted'] = false;
		$this->assertErrorCode( 'booking_inquiry_consent_invalid', $this->lifecycle->create_inquiry( $unconsented ) );
		$this->assertStoredRows( 1, 2 );
	}

	public function test_public_intake_supports_conditional_details_and_validated_link_lists(): void {
		$condition = array(
			'field' => 'event_type',
			'value' => 'Other',
		);
		$revision  = $this->accept_public_inquiries(
			4,
			array(
				$this->field( 'event_type', 'select', true, array( 'options' => array( 'Concert', 'Market', 'Other' ) ) ),
				$this->field( 'other_event', 'text', true, array( 'visible_when' => $condition ) ),
				$this->field( 'press_links', 'url', false ),
			)
		);
		$fields    = array(
			'event_type'  => 'Concert',
			'other_event' => '',
			'press_links' => 'https://example.com/press',
		);
		$concert   = $this->lifecycle->create_inquiry( $this->public_input( 'conditional-concert', $revision, $fields ) );
		$this->assertIsArray( $concert );
		$this->assertSame( $fields, $this->stored_booking( $concert['id'] )['intake']['data']['fields'] );

		$fields['event_type'] = 'Other';
		$this->assertErrorCode( 'booking_inquiry_field_required', $this->lifecycle->create_inquiry( $this->public_input( 'conditional-other', $revision, $fields ) ) );
		$fields['other_event'] = 'Listening party';
		// WordPress completes a bare word to http://word, so each of these has a scheme and host.
		foreach ( array( 'not-a-url', 'http://not-a-url', 'not a url', 'see band.example page', 'mailto:band@example.com' ) as $link ) {
			$fields['press_links'] = $link;
			$this->assertErrorCode( 'booking_inquiry_field_invalid', $this->lifecycle->create_inquiry( $this->public_input( 'conditional-other', $revision, $fields ) ), $link );
		}
		$fields['press_links'] = 'band.example/press';
		$created               = $this->lifecycle->create_inquiry( $this->public_input( 'conditional-other', $revision, $fields ) );
		$this->assertIsArray( $created );
		$this->assertSame( 'http://band.example/press', $this->stored_booking( $created['id'] )['intake']['data']['fields']['press_links'] );
	}

	public function test_failed_idempotent_insert_without_winner_preserves_database_error(): void {
		$this->queries = array();
		$this->fail_query( '/^INSERT INTO `' . BookingSchema::bookings_table() . '`/' );
		$error = $this->assertErrorCode( 'booking_create_failed', $this->lifecycle->create_inquiry( $this->input( 'no-winner' ) ) );
		$this->assertSame( array( 'database_error' ), array_keys( $error->get_error_data() ) );
		$this->assertStringContainsString( 'ec_table_that_does_not_exist', $error->get_error_data()['database_error'] );
		$this->assertLoserReadsOnlyAfterRollback();
		$this->assertStoredRows( 0, 0 );
	}

	public function test_inquiry_admission_requires_enabled_config_but_retry_survives_disable(): void {
		global $wpdb;
		$venue_lock = "/^SELECT term_id FROM {$wpdb->terms} .*FOR UPDATE$/";
		$input      = $this->input( 'enabled-request' );
		$created    = $this->lifecycle->create_inquiry( $input );
		$this->assertIsArray( $created );
		$this->assertSame( 1, $this->sent( $venue_lock ) );

		$this->configure( array( 'enabled' => false ) );
		$this->assertSame( $created['id'], $this->lifecycle->create_inquiry( $input )['id'] );
		$this->assertSame( 1, $this->sent( $venue_lock ), 'Matching retries must resolve before admission locking.' );
		$this->assertErrorCode( 'booking_inquiry_admission_disabled', $this->lifecycle->create_inquiry( $this->input( 'disabled-request' ) ) );

		// Another request disables booking after this one cached the open settings.
		$this->configure( array( 'enabled' => true ) );
		$disabled = array( 'enabled' => false ) + get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true );
		$this->before_query(
			$venue_lock,
			fn() => $this->assertSame(
				1,
				$wpdb->update(
					$wpdb->termmeta,
					array( 'meta_value' => maybe_serialize( $disabled ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bypasses this request's cache on purpose.
					array(
						'term_id'  => $this->venue_id,
						'meta_key' => VenueBookingConfig::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One disposable row.
					)
				)
			)
		);
		$this->assertErrorCode( 'booking_inquiry_admission_disabled', $this->lifecycle->create_inquiry( $this->input( 'disabled-during-lock' ) ) );

		$this->fail_query( $venue_lock );
		$this->assertErrorCode( 'booking_inquiry_venue_lock_failed', $this->lifecycle->create_inquiry( $this->input( 'lock-failure' ) ) );
		$this->assertStoredRows( 1, 2 );
	}

	public function test_inquiry_config_read_failure_rolls_back_after_venue_lock(): void {
		global $wpdb;
		$this->queries = array();
		$this->fail_query( "/ FROM {$wpdb->termmeta} /" );
		$this->assertErrorCode( 'booking_inquiry_config_read_failed', $this->lifecycle->create_inquiry( $this->input( 'read-failure' ) ) );
		$this->assertSame( 1, $this->sent( "/^SELECT term_id FROM {$wpdb->terms} .*FOR UPDATE$/" ) );
		$this->assertSame( 1, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertStoredRows( 0, 0 );
	}

	public function test_transition_is_atomic_and_optimistic(): void {
		$booking   = $this->booking();
		$reviewing = $this->lifecycle->transition( $booking['id'], 'under_review', 1, $this->actor_id, 'Review started' );
		$this->assertSame( 'under_review', $reviewing['status'] );
		$this->assertSame( 2, $reviewing['version'] );
		$this->assertErrorCode( 'booking_version_conflict', $this->lifecycle->transition( $booking['id'], 'needs_info', 1, $this->actor_id ) );

		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->lifecycle->transition( $booking['id'], 'negotiating', 2, $this->actor_id ) );
		$this->clear_interceptors();
		$this->assertSame( $reviewing, $this->stored_booking( $booking['id'] ) );
		$this->assertSame( array( 'status_changed' ), $this->activity_kinds( $booking['id'] ) );
	}

	public function test_transaction_lock_reauthorizes_the_actor(): void {
		$booking = $this->booking();
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->lifecycle->transition( $booking['id'], 'under_review', 1, $this->actor_id ) );
		$this->assertSame( $booking, $this->stored_booking( $booking['id'] ) );
		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$this->assertSame( 2, $this->lifecycle->transition( $booking['id'], 'under_review', 1, $this->actor_id )['version'] );
	}

	/** @group host-sibling-plugins-gap */
	public function test_artist_binding_is_atomic_and_never_replaced_implicitly(): void {
		list( $term_id, $profile_id ) = $this->canonical_artist();
		$other_profile_id             = $this->canonical_artist( 'Other Artist' )[1];
		$booking                      = $this->booking();
		$bound                        = $this->lifecycle->bind_artist( $booking['id'], $term_id, $profile_id, 1, $this->actor_id );
		$this->assertIsArray( $bound );
		$this->assertSame( $term_id, $bound['artist_term_id'] );
		$this->assertSame( $profile_id, $bound['artist_profile_id'] );
		$this->assertStringStartsWith( 'Canonical Artist', $bound['artist_name'] );
		$this->assertSame( 2, $bound['version'] );
		$this->assertErrorCode( 'booking_artist_already_bound', $this->lifecycle->bind_artist( $booking['id'], null, $other_profile_id, 2, $this->actor_id ) );
		$this->assertSame( $bound, $this->stored_booking( $booking['id'] ) );
		$activity = ( new BookingActivityRepository() )->list_for_booking( $booking['id'] );
		$this->assertSame( array( 'artist_bound' ), array_column( $activity, 'kind' ) );
		$this->assertSame( $this->actor_id, $activity[0]['actor_id'] );

		$term_only = $this->booking( array( 'artist_term_id' => $term_id ) );
		$this->assertNull( $term_only['artist_profile_id'] );
		$completed = $this->lifecycle->bind_artist( $term_only['id'], null, $profile_id, 1, $this->actor_id );
		$this->assertSame( $term_id, $completed['artist_term_id'] );
		$this->assertSame( $profile_id, $completed['artist_profile_id'] );
	}

	public function test_transaction_control_failures_are_explicit(): void {
		$input = $this->input( 'transaction-test' );
		$this->fail_query( '/^START TRANSACTION$/', 1 );
		$this->assertErrorCode( 'booking_transaction_start_failed', $this->lifecycle->create_inquiry( $input ) );
		$this->assertStoredRows( 0, 0 );

		$this->queries = array();
		$this->fail_query( '/^COMMIT$/', 1 );
		$this->assertErrorCode( 'booking_transaction_commit_uncertain', $this->lifecycle->create_inquiry( $input ) );
		$this->assertSame( 0, $this->sent( '/^ROLLBACK$/' ) );

		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$this->fail_query( '/^ROLLBACK$/' );
		$error = $this->assertErrorCode( 'booking_transaction_rollback_failed', $this->lifecycle->create_inquiry( $this->input( 'rollback-test' ) ) );
		$this->assertSame( 'booking_activity_write_failed', $error->get_error_data()['cause'] );
	}

	/** Inquiry input from a caller that predates the public form. */
	private function input( string $key, array $data = array() ): array {
		return array_merge(
			array(
				'idempotency_key' => $key,
				'venue_term_id'   => $this->venue_id,
				'artist_name'     => 'New Band',
				'intake'          => array(),
			),
			$data
		);
	}

	/** Inquiry input as the public form sends it. */
	private function public_input( string $key, int $revision, array $fields ): array {
		return $this->input(
			$key,
			array(
				'intake' => array(
					'config_revision' => $revision,
					'message'         => 'A complete performance proposal.',
					'fields'          => $fields,
					'consent'         => array(
						'id'       => 'booking-privacy',
						'version'  => 1,
						'accepted' => true,
					),
				),
			)
		);
	}

	private function field( string $key, string $type, bool $required, array $extra = array() ): array {
		return array_merge(
			array(
				'key'      => $key,
				'label'    => 'Question ' . $key,
				'type'     => $type,
				'required' => $required,
				'options'  => array(),
			),
			$extra
		);
	}

	/** Store open booking settings that ask these questions, and return their revision. */
	private function accept_public_inquiries( int $revision, array $fields ): int {
		$service                    = new VenueBookingConfig();
		$config                     = $service->defaults();
		$config['enabled']          = true;
		$config['revision']         = $revision;
		$config['intake']['fields'] = $fields;
		$config                     = $service->normalize( $config );
		$this->assertIsArray( $config );
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $config );
		return $config['revision'];
	}

	/** Everything a booking needs before it can be confirmed. */
	private function confirmable(): array {
		return array(
			'performance_start_at' => '2026-08-01 20:00:00',
			'performance_end_at'   => '2026-08-01 23:00:00',
			'space_key'            => 'main-room',
			'deal'                 => array(
				'version' => 1,
				'data'    => $this->deal( array( 'guarantee_cents' => 0 ) ),
			),
		);
	}

	/** Let another request create an inquiry just before the next transaction; returns its reader. */
	private function win_race( array $input ): Closure {
		$winner = null;
		$this->before_query(
			'/^START TRANSACTION$/',
			static function () use ( $input, &$winner ): void {
				$winner = ( new BookingLifecycle() )->create_inquiry( $input );
			}
		);
		return static function () use ( &$winner ) {
			return $winner;
		};
	}

	/** The failed insert is rolled back before the key is looked up again. */
	private function assertLoserReadsOnlyAfterRollback(): void {
		$steps = array_map(
			static fn( string $query ): string => str_starts_with( $query, 'SELECT' ) ? 'lookup' : $query,
			array_values( preg_grep( self::TRANSACTION_STEPS, $this->queries ) )
		);
		$this->assertSame( array( 'lookup', 'START TRANSACTION', 'ROLLBACK', 'lookup' ), array_slice( $steps, 0, 4 ) );
	}

	private function assertIdempotencyConflict( $result, string $message = '' ): void {
		$this->assertSame( array( 'status' => 409 ), $this->assertErrorCode( 'booking_idempotency_conflict', $result, $message )->get_error_data() );
	}

	private function assertStoredRows( int $bookings, int $activities ): void {
		global $wpdb;
		$this->assertSame( $bookings, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . BookingSchema::bookings_table() ) );
		$this->assertSame( $activities, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . BookingSchema::activity_table() ) );
	}
}
