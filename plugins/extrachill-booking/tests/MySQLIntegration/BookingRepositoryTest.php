<?php
/**
 * Booking and booking-activity storage on real tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingEventFixtures.php';

/** Proves storage reports bad data, stale versions, races and database failures as distinct errors. */
final class BookingRepositoryTest extends BookingStateTestCase {
	use BookingEventFixtures;

	private const MISSING_ID = 999999;

	private BookingRepository $bookings;
	private BookingActivityRepository $activity;

	public function set_up(): void {
		// Bookings live on the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$this->bookings = new BookingRepository();
		$this->activity = new BookingActivityRepository();
	}

	public function test_json_encoding_failure_never_writes_or_increments(): void {
		$recursive         = array();
		$recursive['self'] =& $recursive;
		$this->assertErrorCode( 'booking_payload_encode_failed', $this->booking( array( 'intake' => $recursive ) ) );
		$this->assertSame( 0, $this->count_rows( BookingSchema::bookings_table() ) );

		$booking = $this->booking();
		$this->assertErrorCode( 'empty_booking_update', $this->bookings->update( $booking['id'], array( 'deal' => $recursive ), 1 ), 'Generic repository updates cannot bypass deal policy.' );
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertErrorCode( 'booking_activity_payload_encode_failed', $this->activity->append( $this->note( $booking['id'], array( 'payload' => $recursive ) ) ) );
		$this->assertSame( 0, $this->count_rows( BookingSchema::activity_table() ) );
	}

	public function test_corrupt_and_unsupported_json_are_explicit_read_errors(): void {
		global $wpdb;
		$booking  = $this->booking();
		$activity = $this->activity->append( $this->note( $booking['id'] ) );
		foreach (
			array(
				'{bad'                          => 'invalid_json',
				'{"version":2,"data":{}}'       => 'version_unsupported',
				'{"version":"1junk","data":{}}' => 'version_unsupported',
			) as $payload => $problem
		) {
			$this->assertSame( 1, $wpdb->update( BookingSchema::activity_table(), array( 'payload' => $payload ), array( 'id' => $activity['id'] ) ) );
			$this->assertErrorCode( 'booking_activity_payload_' . $problem, $this->activity->get( $activity['id'] ), $payload );
			$this->set_booking( $booking['id'], array( 'intake_payload' => $payload ) );
			$this->assertErrorCode( 'booking_payload_' . $problem, $this->bookings->get( $booking['id'] ), $payload );
		}
	}

	/** @group host-sibling-plugins-gap */
	public function test_artist_identity_states_and_profile_only_resolution(): void {
		list( $term_id, $profile_id ) = $this->canonical_artist();
		$unresolved                   = $this->booking();
		$this->assertNull( $unresolved['artist_term_id'] );
		$this->assertNull( $unresolved['artist_profile_id'] );

		$canonical = $this->artist_booking( array( 'artist_term_id' => $term_id ) );
		$this->assertSame( $term_id, $canonical['artist_term_id'] );
		$this->assertStringStartsWith( 'Canonical Artist', $canonical['artist_name'] );

		$profile = $this->artist_booking( array( 'artist_profile_id' => $profile_id ) );
		$this->assertSame( $term_id, $profile['artist_term_id'] );
		$this->assertSame( $profile_id, $profile['artist_profile_id'] );

		$unbound_id = $this->unbound_profile();
		$unbound    = $this->artist_booking( array( 'artist_profile_id' => $unbound_id ) );
		$this->assertNull( $unbound['artist_term_id'] );
		$this->assertSame( $unbound_id, $unbound['artist_profile_id'] );
		$this->assertSame( 'Unbound Artist', $unbound['artist_name'] );
	}

	/** @group host-sibling-plugins-gap */
	public function test_booking_and_attachment_references_block_only_the_canonical_source(): void {
		global $wpdb;
		require_once dirname( __DIR__, 2 ) . '/contract.php';
		$main = (int) ec_get_blog_id( 'main' );
		list( $source, $target ) = ec_with_blog(
			$main,
			static function (): array {
				register_taxonomy( 'artist', 'post' );
				return array( self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) ), self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) ) );
			}
		);
		$codes = static fn( WP_Term $from, WP_Term $to ) => array_column( apply_filters( 'datamachine_term_merge_blockers', array(), $from, $to ), 'code' );
		$this->assertSame( array(), ec_with_blog( $main, static fn() => $codes( $source, $target ) ) );

		$booking = $this->booking();
		$this->set_booking( $booking['id'], array( 'artist_term_id' => $source->term_id ) );
		$this->assertContains( 'artist_booking', ec_with_blog( $main, static fn() => $codes( $source, $target ) ) );

		$attachment = ( new \ExtraChillEvents\Core\BookingAttachmentRepository() )->create(
			array(
				'booking_id'         => $booking['id'],
				'uploader_type'      => 'user',
				'uploader_user_id'   => $this->actor_id,
				'uploader_reference' => 'test',
				'artist_term_id'     => $source->term_id,
				'artist_profile_id'  => null,
				'purpose'            => 'contract',
				'original_filename'  => 'contract.pdf',
				'mime_type'          => 'application/pdf',
				'byte_size'          => 1,
				'content_hash'       => str_repeat( 'a', 64 ),
				'storage_reference'  => 'test-object',
				'idempotency_key'    => 'merge-attachment',
				'request_hash'       => str_repeat( 'b', 64 ),
			)
		);
		$this->assertIsArray( $attachment );
		$this->set_booking( $booking['id'], array( 'artist_term_id' => null ) );
		$this->assertSame( array( 'artist_booking_attachment' ), ec_with_blog( $main, static fn() => $codes( $source, $target ) ) );
		$this->assertSame( array(), ec_with_blog( $main, static fn() => $codes( $target, $source ) ) );
	}

	/** @group host-sibling-plugins-gap */
	public function test_profile_must_be_published_and_bindings_must_be_bidirectional(): void {
		list( $term_id, $profile_id ) = $this->canonical_artist();
		$artist_site                  = (int) ec_get_blog_id( 'artist' );
		foreach ( array( 'draft', 'trash', 'publish' ) as $status ) {
			ec_with_blog(
				$artist_site,
				static fn() => wp_update_post(
					array(
						'ID'          => $profile_id,
						'post_status' => $status,
					)
				)
			);
			$booking = $this->artist_booking( array( 'artist_profile_id' => $profile_id ) );
			if ( 'publish' === $status ) {
				$this->assertSame( $profile_id, $booking['artist_profile_id'] );
			} else {
				$this->assertErrorCode( 'invalid_booking_artist_profile', $booking, $status );
			}
		}

		$both = array(
			'artist_term_id'    => $term_id,
			'artist_profile_id' => $profile_id,
		);
		ec_with_blog( $artist_site, static fn() => delete_post_meta( $profile_id, '_artist_term_id' ) );
		$this->assertErrorCode( 'booking_artist_identity_mismatch', $this->artist_booking( $both ), 'The profile names no term.' );
		ec_with_blog( $artist_site, static fn() => update_post_meta( $profile_id, '_artist_term_id', $term_id + 1 ) );
		$this->assertErrorCode( 'booking_artist_identity_mismatch', $this->artist_booking( $both ), 'The profile names another term.' );
		ec_with_blog( $artist_site, static fn() => update_post_meta( $profile_id, '_artist_term_id', $term_id ) );
		ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => update_term_meta( $term_id, '_artist_profile_id', $profile_id + 1 ) );
		$this->assertErrorCode( 'booking_artist_identity_mismatch', $this->artist_booking( $both ), 'The term names another profile.' );
	}

	/** @group host-sibling-plugins-gap */
	public function test_artist_blog_switches_are_restored_on_success_and_exception(): void {
		$profile_id = $this->canonical_artist()[1];
		$this->assertNotWPError( $this->artist_booking( array( 'artist_profile_id' => $profile_id ) ) );
		$this->assertSame( 7, get_current_blog_id() );

		$read_on = null;
		add_filter(
			'get_post_metadata',
			static function ( $value, $post_id ) use ( $profile_id, &$read_on ) {
				if ( $profile_id === (int) $post_id ) {
					$read_on = get_current_blog_id();
					throw new RuntimeException( 'profile read failed' );
				}
				return $value;
			},
			10,
			2
		);
		try {
			$this->artist_booking( array( 'artist_profile_id' => $profile_id ) );
			$this->fail( 'Expected profile read exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'profile read failed', $exception->getMessage() );
		}
		$this->assertSame( (int) ec_get_blog_id( 'artist' ), $read_on );
		$this->assertSame( 7, get_current_blog_id() );
	}

	public function test_event_handoff_is_null_only_validated_and_idempotent(): void {
		$event_id = $this->canonical_event( '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$other_id = $this->canonical_event( '2030-08-02 20:00:00', '2030-08-02 23:00:00' );
		$booking  = $this->booking();
		$claimed  = $this->bookings->claim_event( $booking['id'], $event_id, 1 );
		$this->assertSame( $event_id, $claimed['event_id'] );
		$this->assertSame( 2, $claimed['version'] );
		$this->assertSame( $claimed, $this->bookings->claim_event( $booking['id'], $event_id, 1 ) );
		$this->assertErrorCode( 'booking_event_already_linked', $this->bookings->claim_event( $booking['id'], $other_id, 2 ) );

		$unclaimed = $this->booking();
		$this->assertErrorCode( 'invalid_booking_event', $this->bookings->claim_event( $unclaimed['id'], self::MISSING_ID, 1 ) );
		$this->assertErrorCode( 'invalid_booking_event', $this->bookings->claim_event( $unclaimed['id'], self::factory()->post->create(), 1 ) );
		$this->assertNull( $this->stored_booking( $unclaimed['id'] )['event_id'] );
		$this->assertErrorCode( 'empty_booking_update', $this->bookings->update( $booking['id'], array( 'event_id' => $event_id ), 2 ) );
	}

	public function test_event_claim_distinguishes_stale_version_and_missing_booking(): void {
		$event_id = $this->canonical_event( '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$booking  = $this->booking();
		$this->assertSame( 2, $this->bookings->update( $booking['id'], array( 'artist_name' => 'Updated' ), 1 )['version'] );
		$this->assertErrorCode( 'booking_version_conflict', $this->bookings->claim_event( $booking['id'], $event_id, 1 ) );

		// The update reads the booking to explain the conflict, then the claim reads it for a winner.
		$read = '/^SELECT \* FROM ' . BookingSchema::bookings_table() . ' WHERE id = /';
		$this->before_query(
			'/^UPDATE ' . BookingSchema::bookings_table() . ' /',
			fn() => $this->before_query( $read, fn() => $this->fail_query( $read ) )
		);
		$this->assertErrorCode( 'booking_read_failed', $this->bookings->claim_event( $booking['id'], $event_id, 1 ) );
		$this->clear_interceptors();
		$this->assertNull( $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertErrorCode( 'booking_not_found', $this->bookings->claim_event( self::MISSING_ID, $event_id, 1 ) );
	}

	public function test_activity_idempotency_is_booking_scoped_and_orphans_are_rejected(): void {
		$one   = $this->booking();
		$two   = $this->booking();
		$input = array(
			'booking_id'      => $one['id'],
			'kind'            => 'inquiry_received',
			'idempotency_key' => 'intake:request-1',
			'payload'         => array( 'source' => 'form' ),
		);
		$first = $this->activity->append( $input );
		$this->assertSame( array( 'source' => 'form' ), $first['payload']['data'] );
		$this->assertSame( $first, $this->activity->append( $input ) );
		$other = $this->activity->append( array_merge( $input, array( 'booking_id' => $two['id'] ) ) );
		$this->assertNotSame( $first['id'], $other['id'] );
		$this->assertErrorCode( 'booking_activity_orphan', $this->activity->append( array_merge( $input, array( 'booking_id' => self::MISSING_ID ) ) ) );
		$this->assertSame( 2, $this->count_rows( BookingSchema::activity_table() ) );
	}

	public function test_activity_duplicate_insert_race_returns_winner_or_read_error(): void {
		global $wpdb;
		$booking    = $this->booking();
		$winner     = null;
		$insert     = '/^INSERT INTO `' . BookingSchema::activity_table() . '`/';
		$suppressed = $wpdb->suppress_errors( true );
		$first      = $this->note( $booking['id'], array( 'idempotency_key' => 'note:race-1' ) );
		$this->before_query(
			$insert,
			function () use ( $first, &$winner ): void {
				$winner = $this->activity->append( $first );
			}
		);
		$result = $this->activity->append( $first );
		$this->assertIsArray( $winner );
		$this->assertSame( $winner, $result );
		$this->assertSame( 'note:race-1', $result['idempotency_key'] );

		$second = $this->note( $booking['id'], array( 'idempotency_key' => 'note:race-2' ) );
		$this->before_query(
			$insert,
			function () use ( $second ): void {
				$this->assertIsArray( $this->activity->append( $second ) );
				$this->fail_query( '/idempotency_key = /' );
			}
		);
		$this->assertErrorCode( 'booking_activity_read_failed', $this->activity->append( $second ) );
		$this->clear_interceptors();
		$wpdb->suppress_errors( $suppressed );
		$this->assertCount( 2, $this->activity->list_for_booking( $booking['id'] ) );
	}

	public function test_activity_reports_read_and_write_failures_distinctly(): void {
		$note = $this->note( $this->booking()['id'] );
		$this->fail_query( '/ FROM ' . BookingSchema::activity_table() . ' /' );
		$this->assertErrorCode( 'booking_activity_read_failed', $this->activity->append( array_merge( $note, array( 'idempotency_key' => 'note:1' ) ) ) );
		$this->clear_interceptors();
		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . '`/' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->activity->append( $note ) );
		$this->clear_interceptors();
		$this->fail_query( '/ FROM ' . BookingSchema::bookings_table() . ' /' );
		$this->assertErrorCode( 'booking_activity_booking_read_failed', $this->activity->append( $note ) );
		$this->clear_interceptors();
		$this->assertSame( 0, $this->count_rows( BookingSchema::activity_table() ) );
	}

	public function test_repository_rejects_invalid_ids_dates_filters_and_normalizes_updates(): void {
		$this->assertErrorCode( 'invalid_booking_id', $this->booking( array( 'venue_term_id' => -$this->venue_id ) ) );
		$this->assertErrorCode(
			'invalid_booking_date_range',
			$this->booking(
				array(
					'requested_start_at' => '2026-08-02 00:00:00',
					'requested_end_at'   => '2026-08-01 00:00:00',
				)
			)
		);
		$this->assertErrorCode( 'invalid_booking_datetime', $this->list_bookings( array( 'requested_start_at' => 'tomorrow' ) ) );

		$booking = $this->booking( array( 'intake' => array( 'draw' => 100 ) ) );
		$updated = $this->bookings->update(
			$booking['id'],
			array(
				'artist_name' => str_repeat( 'x', 300 ),
				'space_key'   => str_repeat( 'y', 80 ),
				'intake'      => array(
					'one' => 1,
					'two' => 2,
				),
			),
			1
		);
		$this->assertSame( str_repeat( 'x', 255 ), $updated['artist_name'] );
		$this->assertNull( $updated['space_key'], 'Generic updates cannot bypass scheduling policy.' );
		$this->assertSame( 'submitted', $updated['status'] );
		$this->assertSame( array( 'draw' => 100 ), $updated['intake']['data'] );
	}

	public function test_repository_list_applies_filters_order_and_bounds(): void {
		$first = $this->booking(
			array(
				'requested_start_at' => '2026-08-01 00:00:00',
				'requested_end_at'   => '2026-08-02 00:00:00',
			)
		);
		$this->booking(
			array(
				'requested_start_at' => '2026-09-01 00:00:00',
				'requested_end_at'   => '2026-09-02 00:00:00',
			),
			'confirmed'
		);
		$latest = $this->booking(
			array(
				'requested_start_at' => '2026-10-01 00:00:00',
				'requested_end_at'   => '2026-10-02 00:00:00',
			)
		);
		$this->set_booking( $latest['id'], array( 'artist_term_id' => 101 ) );

		$submitted = array( 'status' => 'submitted' );
		$this->assertSame( array( $latest['id'], $first['id'] ), $this->listed_ids( $submitted ) );
		$this->assertSame( array( $latest['id'] ), $this->listed_ids( $submitted + array( 'limit' => 1 ) ) );
		$this->assertSame(
			array( $latest['id'] ),
			$this->listed_ids(
				array(
					'artist_term_id'     => 101,
					'requested_start_at' => '2026-09-30 00:00:00',
				)
			)
		);
		$this->assertSame( array( $first['id'] ), $this->listed_ids( array( 'requested_end_at' => '2026-08-31 00:00:00' ) ) );
	}

	public function test_repository_distinguishes_not_found_conflict_and_read_failure(): void {
		$this->assertErrorCode( 'booking_not_found', $this->bookings->update( self::MISSING_ID, array( 'contact_name' => 'Reviewing' ), 1 ) );
		$booking = $this->booking();
		$this->assertSame( 2, $this->bookings->update( $booking['id'], array( 'artist_name' => 'Reviewing' ), 1 )['version'] );
		$this->assertErrorCode( 'booking_version_conflict', $this->bookings->update( $booking['id'], array( 'artist_name' => 'Accepted' ), 1 ) );
		$this->assertSame( 'Reviewing', $this->stored_booking( $booking['id'] )['artist_name'] );

		$this->fail_query( '/ FROM ' . BookingSchema::bookings_table() . ' /' );
		$this->assertErrorCode( 'booking_read_failed', $this->bookings->get( $booking['id'] ) );
		$this->assertErrorCode( 'booking_list_failed', $this->list_bookings() );
	}

	/** A booking that takes its artist name from the canonical identity. */
	private function artist_booking( array $identity ) {
		return $this->booking( array_merge( array( 'artist_name' => '' ), $identity ) );
	}

	/** A published artist profile that no artist term is bound to. */
	private function unbound_profile(): int {
		return ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'  => 'artist_profile',
					'post_title' => 'Unbound Artist',
				)
			)
		);
	}

	private function note( int $booking_id, array $data = array() ): array {
		return array_merge(
			array(
				'booking_id' => $booking_id,
				'kind'       => 'note',
			),
			$data
		);
	}

	private function list_bookings( array $filters = array() ) {
		return $this->bookings->list( array( 'venue_term_id' => $this->venue_id ) + $filters );
	}

	private function listed_ids( array $filters ): array {
		return array_column( $this->list_bookings( $filters ), 'id' );
	}

	private function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB -- Test inspection of a production-owned table name.
	}
}
