<?php
/** Native two-process hold contention proof for the internal calendar alpha. */

// phpcs:disable WordPress.DB.RestrictedFunctions,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native two-process MySQL proof: a raw mysqli session holds the venue lock independently of $wpdb, and forked contenders coordinate readiness/results via disposable process-local marker files (never user input), matching BookingAdmissionConcurrencyMySQLProof.

require_once __DIR__ . '/BookingMySQLIntegrationTestCase.php';

use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingRepository;

/** Prove overlapping public Ability calls converge to one active hold. */
final class InternalBookingHoldConcurrencyMySQLProof extends BookingMySQLIntegrationTestCase {
	/** Run two native contenders against one venue-space interval. */
	public function test_overlapping_public_hold_abilities_allow_one_winner(): void {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'This proof requires pcntl_fork(), which is unavailable in the managed sandbox (PHP-WASM cannot fork real OS processes). It executes against real MySQL and real pcntl in .github/workflows/booking-hold-concurrency-host-proof.yml — see extrachill-events#881.' );
		}
		$this->register_booking_abilities();
		wp_set_current_user( $this->actor_id );
		$this->assertNotFalse( update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' ) );
		$this->assertTrue( DataMachineEvents\Core\EventDatesTable::table_exists() );
		$this->configure_booking_venue();

		$bookings = array(
			$this->prepare_booking( 'Native Race One' ),
			$this->prepare_booking( 'Native Race Two' ),
		);
		$blocker  = $this->connect_lock_session();
		$lock     = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$escaped  = $blocker->real_escape_string( $lock );
		$this->assertSame( 1, (int) $blocker->query( "SELECT GET_LOCK('{$escaped}', 5)" )->fetch_row()[0] );

		$directory = sys_get_temp_dir() . '/ec-hold-alpha-' . wp_generate_uuid4();
		$this->assertTrue( mkdir( $directory, 0700 ) );
		$pids = array();
		foreach ( $bookings as $index => $booking ) {
			$pid = pcntl_fork();
			$this->assertGreaterThanOrEqual( 0, $pid, 'A native hold contender could not be created.' );
			if ( 0 === $pid ) {
				$this->reconnect_wordpress_database();
				wp_set_current_user( $this->actor_id );
				file_put_contents( $directory . '/ready-' . $index, '1', LOCK_EX );
				$result = wp_get_ability( 'extrachill/create-booking-hold' )->execute(
					array(
						'booking_id'               => $booking['id'],
						'expected_booking_version' => $booking['version'],
					)
				);
				file_put_contents(
					$directory . '/result-' . $index,
					wp_json_encode(
						is_wp_error( $result )
							? array(
								'error' => $result->get_error_code(),
								'data'  => $result->get_error_data(),
							)
							: array( 'hold' => $result )
					),
					LOCK_EX
				);
				exit( 0 );
			}
			$pids[] = $pid;
		}

		$deadline = microtime( true ) + 5;
		while ( ( ! file_exists( $directory . '/ready-0' ) || ! file_exists( $directory . '/ready-1' ) ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		$this->assertFileExists( $directory . '/ready-0' );
		$this->assertFileExists( $directory . '/ready-1' );
		$this->assertSame( 1, (int) $blocker->query( "SELECT RELEASE_LOCK('{$escaped}')" )->fetch_row()[0] );
		$blocker->close();

		foreach ( $pids as $pid ) {
			$status = 0;
			pcntl_waitpid( $pid, $status );
			$this->assertTrue( pcntl_wifexited( $status ) && 0 === pcntl_wexitstatus( $status ), 'A native hold contender did not exit cleanly.' );
		}
		$this->assertFileExists( $directory . '/result-0' );
		$this->assertFileExists( $directory . '/result-1' );
		$results = array(
			json_decode( (string) file_get_contents( $directory . '/result-0' ), true ),
			json_decode( (string) file_get_contents( $directory . '/result-1' ), true ),
		);
		$this->assertCount( 1, array_filter( $results, static fn( array $result ): bool => isset( $result['hold'] ) ) );
		$this->assertCount( 1, array_filter( $results, static fn( array $result ): bool => 'booking_time_conflict' === ( $result['error'] ?? '' ) ) );

		wp_set_current_user( $this->actor_id );
		$holds = wp_get_ability( 'extrachill/list-booking-holds' )->execute(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'active',
				'range_start'   => '2031-07-01 00:00:00',
				'range_end'     => '2031-07-01 03:00:00',
			)
		);
		$this->assertIsArray( $holds, is_wp_error( $holds ) ? $holds->get_error_code() : 'Active holds were not returned.' );
		$this->assertCount( 1, $holds );

		foreach ( glob( $directory . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $directory );
	}

	/** Race scheduled expiry against venue reconciliation and prove one backup promotion. */
	public function test_racing_expiry_and_reconciliation_promote_backup_exactly_once(): void {
		global $wpdb;
		if ( ! function_exists( 'pcntl_fork' ) || ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'This proof requires pcntl_fork() and posix_kill(); it executes against real MySQL in .github/workflows/extrachill-events-booking-hold-concurrency-host-proof.yml.' );
		}
		$this->register_booking_abilities();
		wp_set_current_user( $this->actor_id );
		$this->assertNotFalse( update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' ) );
		$this->configure_booking_venue();
		$first  = $this->prepare_booking( 'Native First Hold' );
		$second = $this->prepare_booking( 'Native Backup Hold' );
		$active = wp_get_ability( 'extrachill/create-booking-hold' )->execute(
			array(
				'booking_id'               => $first['id'],
				'expected_booking_version' => $first['version'],
			)
		);
		$this->assertIsArray( $active, is_wp_error( $active ) ? $active->get_error_code() : 'First hold was not created.' );
		$backup = wp_get_ability( 'extrachill/create-booking-hold' )->execute(
			array(
				'booking_id'               => $second['id'],
				'expected_booking_version' => $second['version'],
				'allow_backup'             => true,
			)
		);
		$this->assertIsArray( $backup, is_wp_error( $backup ) ? $backup->get_error_code() : 'Backup hold was not created.' );
		$this->assertSame( 'backup', $backup['hold']['status'] );
		$holds_table = ExtraChillEvents\Core\BookingSchema::holds_table();
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$holds_table} SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = %d", $active['hold']['id'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture elapses the first hold.
		// WP_UnitTestCase runs with autocommit = 0, so the fixture must be committed or the forked sessions never see an elapsed hold and never contend.
		$this->assertNotFalse( $wpdb->query( 'COMMIT' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Publishes the fixture to independent sessions.

		$blocker = $this->connect_lock_session();
		$this->assertSame( 1, (int) $blocker->query( sprintf( 'SELECT COUNT(*) FROM %s WHERE id = %d AND status = \'active\' AND expires_at <= UTC_TIMESTAMP()', $holds_table, (int) $active['hold']['id'] ) )->fetch_row()[0], 'Independent sessions must observe the elapsed first hold.' );
		$lock    = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$escaped = $blocker->real_escape_string( $lock );
		$this->assertSame( 1, (int) $blocker->query( "SELECT GET_LOCK('{$escaped}', 5)" )->fetch_row()[0] );

		$directory = sys_get_temp_dir() . '/ec-hold-promotion-' . wp_generate_uuid4();
		$this->assertTrue( mkdir( $directory, 0700 ) );
		$pids = array();
		foreach ( array( 'expire', 'reconcile' ) as $index => $contender ) {
			$pid = pcntl_fork();
			$this->assertGreaterThanOrEqual( 0, $pid, 'A native promotion contender could not be created.' );
			if ( 0 === $pid ) {
				$this->open_child_wordpress_database();
				wp_set_current_user( $this->actor_id );
				file_put_contents( $directory . '/ready-' . $index, '1', LOCK_EX );
				$result = 'expire' === $contender
					? ( new BookingHoldRepository() )->expire( (int) $active['hold']['id'] )
					: wp_get_ability( 'extrachill/list-booking-holds' )->execute( array( 'venue_term_id' => $this->venue_id ) );
				file_put_contents( $directory . '/result-' . $index, is_wp_error( $result ) ? $result->get_error_code() : 'ok', LOCK_EX );
				$this->terminate_child();
			}
			$pids[] = $pid;
		}
		$deadline = microtime( true ) + 5;
		while ( ( ! file_exists( $directory . '/ready-0' ) || ! file_exists( $directory . '/ready-1' ) ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		$this->assertFileExists( $directory . '/ready-0' );
		$this->assertFileExists( $directory . '/ready-1' );
		// Both promotion paths must be parked on the venue lock, not finished, while the blocker holds it.
		usleep( 500000 );
		$this->assertFileDoesNotExist( $directory . '/result-0', 'Scheduled expiry did not wait on the venue lock.' );
		$this->assertFileDoesNotExist( $directory . '/result-1', 'Venue reconciliation did not wait on the venue lock.' );
		$this->assertSame( 1, (int) $blocker->query( "SELECT RELEASE_LOCK('{$escaped}')" )->fetch_row()[0] );
		$blocker->close();
		foreach ( $pids as $pid ) {
			$status = 0;
			pcntl_waitpid( $pid, $status );
			$this->assertTrue( pcntl_wifsignaled( $status ) && SIGKILL === pcntl_wtermsig( $status ), 'A native promotion contender did not finish through its teardown-free termination.' );
		}
		$this->assertSame( 'ok', file_get_contents( $directory . '/result-0' ) );
		$this->assertSame( 'ok', file_get_contents( $directory . '/result-1' ) );

		$activity = ExtraChillEvents\Core\BookingSchema::activity_table();
		$promoted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$activity} WHERE booking_id = %d AND kind = 'hold_promoted'", $second['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		$this->assertSame( 1, $promoted, 'Concurrent expiry paths must promote the backup exactly once.' );
		$statuses = $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM {$holds_table} WHERE id IN (%d, %d)", $active['hold']['id'], $backup['hold']['id'] ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		$this->assertSame( 'expired', $statuses[ $active['hold']['id'] ]->status );
		$this->assertSame( 'active', $statuses[ $backup['hold']['id'] ]->status );

		foreach ( glob( $directory . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $directory );
	}

	/** Prove the public hold path consumes DME's real indexed overlap contract. */
	public function test_canonical_event_overlap_blocks_public_hold(): void {
		global $wpdb;
		$this->register_booking_abilities();
		wp_set_current_user( $this->actor_id );
		$this->assertNotFalse( update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' ) );
		$this->configure_booking_venue();
		$booking = $this->prepare_booking( 'Canonical Conflict Probe' );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => DataMachineEvents\Core\Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Canonical Venue Blocker',
			)
		);
		$this->assertNotWPError( wp_set_object_terms( $event_id, array( $this->venue_id ), 'venue' ) );
		$this->assertNotFalse(
			$wpdb->replace(
				DataMachineEvents\Core\EventDatesTable::table_name(),
				array(
					'post_id'        => $event_id,
					'start_datetime' => '2031-06-30 21:00:00',
					'end_datetime'   => '2031-06-30 22:00:00',
					'post_status'    => 'publish',
				),
				array( '%d', '%s', '%s', '%s' )
			)
		);

		$result = wp_get_ability( 'extrachill/create-booking-hold' )->execute(
			array(
				'booking_id'               => $booking['id'],
				'expected_booking_version' => $booking['version'],
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'booking_time_conflict', $result->get_error_code() );
		$this->assertSame( 'canonical_event', $result->get_error_data()['conflict']['conflict_type'] );
		$this->assertSame( $event_id, $result->get_error_data()['conflict']['event_id'] );
	}

	/** Prepare one negotiating booking through public lifecycle Abilities. */
	private function prepare_booking( string $artist_name ): array {
		$booking = ( new BookingRepository() )->create(
			array(
				'venue_term_id' => $this->venue_id,
				'artist_name'   => $artist_name,
				'intake'        => array(),
			)
		);
		$this->assertIsArray( $booking, is_wp_error( $booking ) ? $booking->get_error_code() : 'Booking was not created.' );
		foreach ( array( 'under_review', 'negotiating' ) as $status ) {
			$booking = wp_get_ability( 'extrachill/transition-venue-booking' )->execute(
				array(
					'booking_id'       => $booking['id'],
					'to_status'        => $status,
					'expected_version' => $booking['version'],
					'note'             => 'Native alpha race setup.',
				)
			);
			$this->assertIsArray( $booking, is_wp_error( $booking ) ? $booking->get_error_code() : 'Lifecycle transition failed.' );
		}
		$booking = wp_get_ability( 'extrachill/select-venue-booking-performance' )->execute(
			array(
				'booking_id'       => $booking['id'],
				'expected_version' => $booking['version'],
				'space_key'        => 'main-room',
				'start_at'         => '2031-07-01 00:00:00',
				'end_at'           => '2031-07-01 03:00:00',
			)
		);
		$this->assertIsArray( $booking, is_wp_error( $booking ) ? $booking->get_error_code() : 'Performance selection failed.' );
		return $booking;
	}

	/** Enable one deterministic booking space for this test's venue. */
	private function configure_booking_venue(): void {
		$config = wp_get_ability( 'extrachill/get-venue-booking-config' )->execute( array( 'venue_term_id' => $this->venue_id ) );
		$this->assertIsArray( $config, is_wp_error( $config ) ? $config->get_error_code() : 'Venue config was not returned.' );
		$revision = (int) $config['revision'];
		unset( $config['revision'], $config['updated_by_user_id'], $config['updated_at'] );
		$config['enabled'] = true;
		$config['spaces']  = array(
			array(
				'key'        => 'main-room',
				'name'       => 'Main Room',
				'is_default' => true,
			),
		);
		$config            = wp_get_ability( 'extrachill/update-venue-booking-config' )->execute(
			array(
				'venue_term_id'     => $this->venue_id,
				'expected_revision' => $revision,
				'config'            => $config,
			)
		);
		$this->assertIsArray( $config, is_wp_error( $config ) ? $config->get_error_code() : 'Venue config was not committed.' );
	}

	/** Register booking definitions in Core's public Abilities registry. */
	private function register_booking_abilities(): void {
		if ( ! wp_has_ability( 'extrachill/create-booking-hold' ) ) {
			do_action( 'wp_abilities_api_init' );
		}
		foreach ( array( 'extrachill/get-venue-booking-config', 'extrachill/update-venue-booking-config', 'extrachill/transition-venue-booking', 'extrachill/select-venue-booking-performance', 'extrachill/create-booking-hold', 'extrachill/list-booking-holds' ) as $name ) {
			$this->assertInstanceOf( WP_Ability::class, wp_get_ability( $name ), $name . ' is unavailable.' );
		}
	}

	/**
	 * Give a forked contender its own WordPress session without touching inherited sockets.
	 *
	 * Closing or freeing the inherited parent mysqli handles in the child sends COM_QUIT over the
	 * shared socket and kills the parent's sessions (including the venue-lock blocker), so the
	 * inherited handle is retained and the child later ends without PHP teardown.
	 */
	private function open_child_wordpress_database(): void {
		global $wpdb, $table_prefix;
		$GLOBALS['ec_hold_proof_inherited_wpdb'] = $wpdb;
		$wpdb                                    = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$wpdb->set_prefix( $table_prefix );
	}

	/** End a forked contender without destructors or shutdown handlers closing inherited parent connections. */
	private function terminate_child(): void {
		posix_kill( getmypid(), SIGKILL );
		exit( 1 );
	}

	/** Open an independent MySQL session that controls the venue lock. */
	private function connect_lock_session(): mysqli {
		$connection = mysqli_init();
		$this->assertTrue( mysqli_real_connect( $connection, (string) getenv( 'DB_HOST' ), (string) getenv( 'DB_USER' ), (string) getenv( 'DB_PASSWORD' ), (string) getenv( 'DB_NAME' ), (int) getenv( 'DB_PORT' ) ), (string) mysqli_connect_error() );
		$connection->set_charset( 'utf8mb4' );
		return $connection;
	}
}
