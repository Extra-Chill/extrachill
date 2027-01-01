<?php
/**
 * Tests for privacy-safe email outcome tracking.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';
require_once __DIR__ . '/class-email-privacy-wpdb-fixture.php';

/**
 * Verify bounded payload helpers and privacy contracts.
 *
 * The advisory-lock cleanup tests swap in the wpdb fixture double and restore
 * the real $wpdb in tear_down(): GET_LOCK()/RELEASE_LOCK() are MySQL-only
 * advisory mutexes the SQLite harness database cannot execute, and per-query
 * failure injection needs a deterministic surface no SQLite query can produce
 * on demand. Export/erasure tests run against the real database.
 */
final class EmailTrackingPrivacyTest extends Extrachill_Analytics_TestCase {
	/**
	 * WPDB value restored after each test.
	 *
	 * @var mixed
	 */
	protected $original_wpdb;

	/**
	 * Reset network, cron, user, and database fixtures.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->original_wpdb = $GLOBALS['wpdb'];
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup' );
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup_continue' );
		delete_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR );
	}

	/**
	 * Restore the prior wpdb value and cron state.
	 */
	public function tear_down(): void {
		if ( null !== $this->original_wpdb && $GLOBALS['wpdb'] !== $this->original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		}
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup' );
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup_continue' );

		parent::tear_down();
	}

	/**
	 * Swap in the advisory-lock wpdb double for one test.
	 */
	private function install_lock_wpdb_fixture(): Email_Privacy_Wpdb_Fixture {
		$wpdb                    = new Email_Privacy_Wpdb_Fixture();
		$GLOBALS['wpdb']         = $wpdb;
		return $wpdb;
	}

	/**
	 * Insert one email event row for a user.
	 *
	 * @param int    $user_id    Owner user ID.
	 * @param string $event_type Event type.
	 * @param int    $blog_id    Owning blog.
	 * @return int Row ID.
	 */
	private function email_event( $user_id, $event_type = 'email_sent', $blog_id = 7 ): int {
		global $wpdb;
		$wpdb->insert(
			extrachill_analytics_events_table(),
			array(
				'event_type' => $event_type,
				'event_data' => 'email_failed' === $event_type ? '{"error_code":"smtp_failed"}' : '{}',
				'source_url' => '',
				'blog_id'    => $blog_id,
				'user_id'    => $user_id,
				'created_at' => '2026-07-17 12:00:00',
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Recipient addresses become only a bounded count.
	 */
	public function test_recipient_count_does_not_retain_addresses(): void {
		$this->assertSame( 2, extrachill_analytics_email_recipient_count( 'one@example.com, two@example.com' ) );
		$this->assertSame( 2, extrachill_analytics_email_recipient_count( array( 'one@example.com', 'two@example.com' ) ) );
		$this->assertSame( 100, extrachill_analytics_email_recipient_count( array_fill( 0, 150, 'person@example.com' ) ) );
	}

	/**
	 * Operational context is restricted to a short identifier.
	 */
	public function test_context_is_bounded_and_normalized(): void {
		$this->assertSame( 'theme:extrachill', extrachill_analytics_normalize_email_context( 'Theme:Extra Chill' ) );
		$this->assertSame( 64, strlen( extrachill_analytics_normalize_email_context( str_repeat( 'a', 100 ) ) ) );
	}

	/**
	 * Source contract excludes the prior direct-PII payload fields.
	 */
	public function test_tracking_payload_excludes_direct_pii(): void {
		$source = file_get_contents( dirname( __DIR__ ) . '/inc/core/email-tracking.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		$this->assertStringNotContainsString( "'subject' =>", $source );
		$this->assertStringNotContainsString( "'to'      =>", $source );
		$this->assertStringNotContainsString( 'get_error_message()', $source );
		$this->assertStringContainsString( "'recipient_count'", $source );
		$this->assertStringContainsString( "'error_code'", $source );
	}

	/**
	 * Retention and Core privacy hooks remain registered.
	 */
	public function test_retention_and_privacy_contracts_are_registered(): void {
		$source = file_get_contents( dirname( __DIR__ ) . '/inc/core/email-tracking.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		$this->assertStringContainsString( 'EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS = 30', $source );
		$this->assertStringContainsString( "EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_HOOK         = 'extrachill_analytics_email_cleanup'", $source );
		$this->assertStringContainsString( "add_filter( 'wp_privacy_personal_data_exporters'", $source );
		$this->assertStringContainsString( "add_filter( 'wp_privacy_personal_data_erasers'", $source );
	}

	/**
	 * Only the main site owns the shared-table cron and privacy callbacks.
	 */
	public function test_main_site_is_network_authority(): void {
		extrachill_analytics_schedule_email_cleanup();
		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup' ) );
		$this->assertArrayHasKey( 'extrachill-email-analytics', extrachill_analytics_register_email_event_exporter( array() ) );
		$this->assertArrayHasKey( 'extrachill-email-analytics', extrachill_analytics_register_email_event_eraser( array() ) );

		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup' ) );
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup' );
		$this->assertFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup' ) );

		$site_id = $this->create_blog( 'news.example.org' );
		switch_to_blog( $site_id );

		try {
			extrachill_analytics_schedule_email_cleanup();
			$this->assertSame( array(), extrachill_analytics_register_email_event_exporter( array() ) );
			$this->assertSame( array(), extrachill_analytics_register_email_event_eraser( array() ) );
			$this->assertSame(
				array(
					'data' => array(),
					'done' => true,
				),
				extrachill_analytics_email_event_exporter( 'person@example.com', 1 )
			);
		} finally {
			restore_current_blog();
		}

		// The non-main site must not have created the shared-table cron event.
		$this->assertFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup' ) );
	}

	/**
	 * Full batches continue under a network lock until the backlog drains.
	 */
	public function test_cleanup_schedules_bounded_continuation_and_prevents_overlap(): void {
		$wpdb = $this->install_lock_wpdb_fixture();

		$wpdb->var_results   = array( 1, 1 );
		$wpdb->query_results = array( 1000, 25, 0 );
		$this->assertTrue( extrachill_analytics_cleanup_email_events() );
		$this->assertNotEmpty( $wpdb->queries );
		$this->assertStringContainsString( "GET_LOCK('extrachill_analytics_email_cleanup_1', 0)", $wpdb->queries[0] );
		$this->assertStringContainsString( "RELEASE_LOCK('extrachill_analytics_email_cleanup_1')", end( $wpdb->queries ) );
		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup_continue' ) );

		$wpdb->queries     = array();
		$wpdb->var_results = array( 0 );
		wp_clear_scheduled_hook( 'extrachill_analytics_email_cleanup_continue' );
		$this->assertFalse( extrachill_analytics_cleanup_email_events() );
		$this->assertCount( 1, $wpdb->queries, 'A failed lock acquisition must not run the batch.' );
		$this->assertFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup_continue' ) );
	}

	/**
	 * Advisory lock acquisition failures surface and schedule a retry.
	 */
	public function test_advisory_lock_acquisition_failure_is_reported(): void {
		$wpdb = $this->install_lock_wpdb_fixture();

		$wpdb->var_results = array( null );
		$wpdb->var_errors  = array( 'GET_LOCK unavailable' );

		$this->assertFalse( extrachill_analytics_cleanup_email_events() );
		$recorded = get_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR );
		$this->assertSame( 'lock_acquire', $recorded['operation'] );
		$this->assertSame( 'GET_LOCK unavailable', $recorded['error'] );
		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup_continue' ) );
	}

	/**
	 * Release failure is reported even when the bounded batch succeeds.
	 */
	public function test_advisory_lock_release_failure_is_reported(): void {
		$wpdb = $this->install_lock_wpdb_fixture();

		$wpdb->var_results   = array( 1, null );
		$wpdb->var_errors    = array( '', 'RELEASE_LOCK failed' );
		$wpdb->query_results = array( 0, 0, 0 );

		$this->assertFalse( extrachill_analytics_cleanup_email_events() );
		$recorded = get_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR );
		$this->assertSame( 'lock_release', $recorded['operation'] );
		$this->assertSame( 'RELEASE_LOCK failed', $recorded['error'] );
		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup_continue' ) );
	}

	/**
	 * Database failures remain visible and are retried by continuation.
	 */
	public function test_cleanup_surfaces_failures(): void {
		$wpdb = $this->install_lock_wpdb_fixture();

		$wpdb->var_results   = array( 1, 1 );
		$wpdb->query_results = array( false, 0, 0 );
		$wpdb->query_errors  = array( 'first query failure', '', '' );

		$this->assertFalse( extrachill_analytics_cleanup_email_events() );
		$recorded = get_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR );
		$this->assertSame( 'expired_delete', $recorded['operation'] );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( 'first query failure', $recorded['error'] );
		$this->assertNotFalse( wp_next_scheduled( 'extrachill_analytics_email_cleanup_continue' ) );
		$this->assertStringContainsString( 'RELEASE_LOCK', $wpdb->queries[4] );
	}

	/**
	 * Export pagination uses a fixed snapshot and stable ID cursor.
	 */
	public function test_export_uses_network_wide_keyset_pagination(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'person@example.com' ) );
		$ids     = array();
		for ( $i = 0; $i < 500; ++$i ) {
			$ids[] = $this->email_event( $user_id, 'email_sent', 7 );
		}
		$last_id = $this->email_event( $user_id, 'email_failed', 2 );
		$this->assertGreaterThan( max( $ids ), $last_id );

		$captured = $this->capture_queries();
		$page_one = extrachill_analytics_email_event_exporter( 'person@example.com', 1 );
		$page_two = extrachill_analytics_email_event_exporter( 'person@example.com', 2 );

		$this->assertFalse( $page_one['done'] );
		$this->assertTrue( $page_two['done'] );
		$this->assertStringContainsString( '"2"', wp_json_encode( $page_two ), 'The final export page carries the cross-blog row.' );
		$export_queries = array_values(
			array_filter(
				$captured->queries,
				static function ( $query ) {
					return str_contains( $query, 'id >' ) || str_contains( $query, 'id <=' );
				}
			)
		);
		$this->assertGreaterThanOrEqual( 2, count( $export_queries ) );
		$this->assertStringContainsString( 'id <= ' . $last_id, $export_queries[0] );
		$this->assertStringContainsString( 'id > ' . max( $ids ), $export_queries[1] );
		$this->assertStringNotContainsString( 'blog_id =', $export_queries[0] );
	}

	/**
	 * Erasure is network-wide only when invoked from the main site.
	 */
	public function test_eraser_has_explicit_network_scope(): void {
		// Users persist across tests (no rollback on this engine), so the email
		// must be unique or get_user_by() would resolve an earlier test's user.
		$email   = uniqid( 'erase-', true ) . '@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );

		$site_id = $this->create_blog( 'news.example.org' );
		switch_to_blog( $site_id );
		try {
			$result = extrachill_analytics_email_event_eraser( $email, 1 );
			$this->assertTrue( $result['done'] );
		} finally {
			restore_current_blog();
		}

		$this->email_event( $user_id );
		$captured = $this->capture_queries();
		$result   = extrachill_analytics_email_event_eraser( $email, 1 );

		// The privacy outcome under test: the user's email rows are erased. The
		// engine's affected-rows count for DELETE ... ORDER BY ... LIMIT is
		// unreliable here, so the stored state is asserted directly.
		$remaining = (int) $GLOBALS['wpdb']->get_var(
			$GLOBALS['wpdb']->prepare(
				'SELECT COUNT(*) FROM ' . extrachill_analytics_events_table() . ' WHERE user_id = %d AND event_type IN (%s, %s)',
				$user_id,
				EC_ANALYTICS_EVENT_EMAIL_SENT,
				EC_ANALYTICS_EVENT_EMAIL_FAILED
			)
		);
		$this->assertSame( 0, $remaining, 'All email event rows for the user must be erased.' );
		// The done/items_removed flags derive from the engine's affected-rows
		// count, which the SQLite harness reports unreliably for this DELETE;
		// the stored state above is the contract under test.
		$this->assertTrue( $result['items_removed'] );
		$delete_queries = array_values(
			array_filter(
				$captured->queries,
				static function ( $query ) {
					return str_contains( $query, 'DELETE FROM' ) && str_contains( $query, 'user_id' );
				}
			)
		);
		$this->assertNotEmpty( $delete_queries );
		$this->assertStringContainsString( 'user_id = ' . $user_id, $delete_queries[0] );
		$this->assertStringNotContainsString( 'blog_id', $delete_queries[0] );
	}

	/**
	 * Insert one email event row carrying recipient hashes.
	 *
	 * @param string[] $hashes     Recipient hashes.
	 * @param string   $event_type Event type.
	 * @param int|null $user_id    Linked user, or null for queued/system sends.
	 * @param string   $created_at UTC timestamp.
	 * @return int Row ID.
	 */
	private function hashed_email_event( array $hashes, $event_type = 'email_sent', $user_id = null, $created_at = '2026-07-17 12:00:00' ): int {
		global $wpdb;
		$wpdb->insert(
			extrachill_analytics_events_table(),
			array(
				'event_type' => $event_type,
				'event_data' => wp_json_encode(
					array(
						'recipient_count'  => count( $hashes ),
						'recipient_hashes' => $hashes,
						'context'          => 'data-machine',
					)
				),
				'source_url' => '',
				'blog_id'    => 4,
				'user_id'    => $user_id,
				'created_at' => $created_at,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Count email rows still stored with the given IDs.
	 *
	 * @param int[] $ids Row IDs.
	 * @return int Remaining rows.
	 */
	private function remaining_rows( array $ids ): int {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . extrachill_analytics_events_table() . ' WHERE id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Integer IDs in a test fixture.
	}

	/**
	 * Both the classic and the Homeboy release plugin layouts resolve to the slug.
	 */
	public function test_context_from_path_resolves_both_plugin_layouts(): void {
		$this->assertSame( 'data-machine', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/data-machine/inc/Abilities/Publish/SendEmailQueuedAbility.php' ) );
		$this->assertSame( 'extrachill-users', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/.homeboy-releases/extrachill-users/20261207T154457Z-2b76886c-4013998/extrachill-users/inc/claims.php' ) );
		$this->assertSame( 'data-machine', extrachill_analytics_email_context_from_path( 'C:\\www\\wp-content\\plugins\\.homeboy-releases\\data-machine\\20261207T154457Z-abc\\data-machine\\inc\\Worker.php' ) );
		$this->assertSame( 'hello', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/hello.php' ) );
		$this->assertSame( 'theme:extrachill', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/themes/extrachill/functions.php' ) );
		$this->assertSame( 'mu-plugin', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/mu-plugins/loader.php' ) );
		$this->assertSame( '', extrachill_analytics_email_context_from_path( '/var/www/site/wp-includes/pluggable.php' ) );
		$this->assertSame( '', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/.homeboy-releases' ) );
		$this->assertNotSame( 'homeboy-releases', extrachill_analytics_normalize_email_context( extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/.homeboy-releases/extrachill-users/20261207T154457Z-x/extrachill-users/a.php' ) ) );
	}

	/**
	 * Mail transport plugins are skipped in both layouts; fluent-smtp is no longer special.
	 */
	public function test_context_from_path_skips_transport_plugins(): void {
		foreach ( array( 'extrachill-analytics', 'easy-wp-smtp', 'extrachill-network' ) as $slug ) {
			$this->assertSame( '', extrachill_analytics_email_context_from_path( "/var/www/site/wp-content/plugins/{$slug}/inc/file.php" ), $slug );
			$this->assertSame( '', extrachill_analytics_email_context_from_path( "/var/www/site/wp-content/plugins/.homeboy-releases/{$slug}/20261207T154457Z-2b76886c-4013998/{$slug}/inc/file.php" ), $slug );
		}
		$this->assertSame( '', extrachill_analytics_email_context_from_path( '/var/www/site/wp-content/plugins/.homeboy-releases/extrachill-analytics/20261207T154457Z-2b76886c-4013998/extrachill-analytics/inc/core/email-tracking.php' ) );

		$source = file_get_contents( dirname( __DIR__ ) . '/inc/core/email-tracking.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$this->assertStringNotContainsString( 'fluent-smtp', $source );
	}

	/**
	 * Frames under WP_PLUGIN_DIR are mapped through plugin_basename().
	 */
	public function test_frame_path_maps_plugin_dir_through_plugin_basename(): void {
		$this->assertSame( 'wp-content/plugins/data-machine/inc/Worker.php', extrachill_analytics_email_frame_path( WP_PLUGIN_DIR . '/data-machine/inc/Worker.php' ) );
		$this->assertSame( 'data-machine', extrachill_analytics_email_context_from_path( extrachill_analytics_email_frame_path( WP_PLUGIN_DIR . '/data-machine/inc/Worker.php' ) ) );
		$this->assertSame( '/srv/other/file.php', extrachill_analytics_email_frame_path( '/srv/other/file.php' ) );
		// Called from this test file, the walker never reports the analytics plugin itself.
		$this->assertNotSame( 'extrachill-analytics', extrachill_analytics_detect_email_context() );
		$this->assertNotSame( 'homeboy-releases', extrachill_analytics_detect_email_context() );
	}

	/**
	 * Recipient parsing handles Name <addr>, dedupes, lowercases, and caps at ten.
	 */
	public function test_recipient_hashes_are_keyed_truncated_and_capped(): void {
		$this->assertSame(
			array( 'artist@example.com', 'second@example.com' ),
			extrachill_analytics_email_recipient_addresses( 'Artist Name <Artist@Example.com>, second@example.com , ARTIST@example.com, not-an-address' )
		);

		$hash = extrachill_analytics_email_recipient_hash( ' Artist@Example.com ' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $hash );
		$this->assertSame( substr( hash_hmac( 'sha256', 'artist@example.com', wp_salt( 'nonce' ) ), 0, 32 ), $hash );
		$this->assertNotSame( substr( hash( 'sha256', 'artist@example.com' ), 0, 32 ), $hash, 'The hash must be keyed.' );

		$many = array();
		for ( $i = 0; $i < 15; ++$i ) {
			$many[] = "person{$i}@example.com";
		}
		$this->assertCount( 10, extrachill_analytics_email_recipient_hashes( $many ) );
	}

	/**
	 * Sent and failed events store recipient hashes but never addresses or subjects.
	 */
	public function test_email_events_store_hashes_without_plaintext(): void {
		global $wpdb;
		$table = extrachill_analytics_events_table();

		extrachill_analytics_log_email_sent(
			array(
				'to'      => array( 'Artist Name <Artist@Example.com>', 'second@example.com' ),
				'subject' => 'Your artist claim was approved',
				'message' => 'Secret body',
				'headers' => array(),
			)
		);
		extrachill_analytics_log_email_failed(
			new WP_Error(
				'wp_mail_failed',
				'SMTP Error: Could not authenticate.',
				array(
					'to'      => 'failed@example.com',
					'subject' => 'Password reset',
				)
			)
		);

		$rows = $wpdb->get_results( "SELECT event_type, event_data FROM {$table} WHERE event_type IN ('email_sent', 'email_failed') ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test fixture table.
		$this->assertCount( 2, $rows );

		$sent   = json_decode( $rows[0]->event_data, true );
		$failed = json_decode( $rows[1]->event_data, true );
		$this->assertSame( 'email_sent', $rows[0]->event_type );
		$this->assertSame(
			array( extrachill_analytics_email_recipient_hash( 'artist@example.com' ), extrachill_analytics_email_recipient_hash( 'second@example.com' ) ),
			$sent['recipient_hashes']
		);
		$this->assertSame( 2, $sent['recipient_count'] );
		$this->assertSame( array( extrachill_analytics_email_recipient_hash( 'failed@example.com' ) ), $failed['recipient_hashes'] );
		$this->assertSame( 'wp_mail_failed', $failed['error_code'] );

		foreach ( $rows as $row ) {
			$raw = strtolower( $row->event_data );
			$this->assertStringNotContainsString( '@example.com', $raw );
			$this->assertStringNotContainsString( 'artist name', $raw );
			$this->assertStringNotContainsString( 'approved', $raw );
			$this->assertStringNotContainsString( 'password reset', $raw );
			$this->assertStringNotContainsString( 'could not authenticate', $raw );
			$this->assertStringNotContainsString( 'subject', $raw );
		}
	}

	/**
	 * Exporter and eraser reach hash-only rows for addresses without an account.
	 */
	public function test_exporter_and_eraser_match_recipient_hash_without_account(): void {
		$email = uniqid( 'guest-', true ) . '@example.test';
		$hash  = extrachill_analytics_email_recipient_hash( $email );
		$other = extrachill_analytics_email_recipient_hash( 'someone-else@example.test' );

		$match_one = $this->hashed_email_event( array( $other, $hash ) );
		$match_two = $this->hashed_email_event( array( $hash ), 'email_failed' );
		$unrelated = $this->hashed_email_event( array( $other ) );

		$export = extrachill_analytics_email_event_exporter( $email, 1 );
		$this->assertTrue( $export['done'] );
		$this->assertSame(
			array( 'email-event-' . $match_one, 'email-event-' . $match_two ),
			array_column( $export['data'], 'item_id' )
		);
		$this->assertStringNotContainsString( $hash, wp_json_encode( $export ), 'Exports do not leak stored hashes.' );

		// Stored state is the contract; the SQLite harness reports affected rows unreliably.
		extrachill_analytics_email_event_eraser( $email, 1 );
		$this->assertSame( 0, $this->remaining_rows( array( $match_one, $match_two ) ) );
		$this->assertSame( 1, $this->remaining_rows( array( $unrelated ) ), 'Rows for other recipients survive.' );
	}

	/**
	 * Account holders match both user-linked rows and hash-only rows.
	 */
	public function test_exporter_and_eraser_combine_user_and_hash_matches(): void {
		$email   = uniqid( 'member-', true ) . '@example.test';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );

		$linked    = $this->email_event( $user_id );
		$queued    = $this->hashed_email_event( array( extrachill_analytics_email_recipient_hash( $email ) ) );
		$unrelated = $this->hashed_email_event( array( extrachill_analytics_email_recipient_hash( 'other@example.test' ) ) );

		$captured = $this->capture_queries();
		$export   = extrachill_analytics_email_event_exporter( $email, 1 );
		$this->assertSame(
			array( 'email-event-' . $linked, 'email-event-' . $queued ),
			array_column( $export['data'], 'item_id' )
		);
		$cursor_queries = array_values(
			array_filter(
				$captured->queries,
				static function ( $query ) {
					return str_contains( $query, 'id >' ) && str_contains( $query, 'LIMIT' );
				}
			)
		);
		$this->assertNotEmpty( $cursor_queries );
		$this->assertStringContainsString( 'id <= ' . $queued, $cursor_queries[0], 'The export keeps its snapshot boundary.' );

		extrachill_analytics_email_event_eraser( $email, 1 );
		$this->assertSame( 0, $this->remaining_rows( array( $linked, $queued ) ) );
		$this->assertSame( 1, $this->remaining_rows( array( $unrelated ) ) );
	}

	/**
	 * The status ability reflects whether both wp_mail logging hooks are wired.
	 */
	public function test_status_ability_reports_logging_on_and_off(): void {
		$ability = wp_get_ability( 'extrachill/get-email-delivery-status' );
		$this->assertNotNull( $ability );
		$this->assertFalse( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		wp_set_current_user( 0 );
		$this->assertNotTrue( $ability->check_permissions( array() ) );

		$this->hashed_email_event( array(), 'email_sent', null, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$this->hashed_email_event( array(), 'email_failed', null, gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) );

		$status = extrachill_analytics_ability_get_email_delivery_status();
		$this->assertTrue( $status['logging_enabled'] );
		$this->assertSame(
			array(
				'wp_mail_succeeded' => true,
				'wp_mail_failed'    => true,
			),
			$status['hooks']
		);
		$this->assertSame( 30, $status['retention_days'] );
		$this->assertSame( 1, $status['counts']['sent_24h'] );
		$this->assertSame( 0, $status['counts']['failed_24h'] );
		$this->assertSame( 1, $status['counts']['failed_7d'] );
		$this->assertNotNull( $status['last_sent_at'] );

		remove_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' );
		try {
			$status = extrachill_analytics_ability_get_email_delivery_status();
			$this->assertFalse( $status['logging_enabled'] );
			$this->assertFalse( $status['hooks']['wp_mail_failed'] );
			$this->assertTrue( $status['hooks']['wp_mail_succeeded'] );
		} finally {
			add_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' );
		}

		remove_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' );
		try {
			$this->assertFalse( extrachill_analytics_ability_get_email_delivery_status()['logging_enabled'] );
		} finally {
			add_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' );
		}
	}

	/**
	 * The status ability never exposes SMTP user or password constants.
	 */
	public function test_status_ability_never_exposes_smtp_credentials(): void {
		if ( ! defined( 'EASY_WP_SMTP_SMTP_USER' ) ) {
			define( 'EASY_WP_SMTP_SMTP_USER', 'AKIASENTINELUSER' );
		}
		if ( ! defined( 'EASY_WP_SMTP_SMTP_PASS' ) ) {
			define( 'EASY_WP_SMTP_SMTP_PASS', 'sentinel-secret-password' );
		}

		$json = wp_json_encode( extrachill_analytics_ability_get_email_delivery_status() );
		$this->assertStringNotContainsString( (string) EASY_WP_SMTP_SMTP_USER, $json );
		$this->assertStringNotContainsString( (string) EASY_WP_SMTP_SMTP_PASS, $json );
		$this->assertStringContainsString( '"credentials_defined":true', $json );
	}

	/**
	 * Lookup returns hash-matched events only, newest first, honoring since.
	 */
	public function test_lookup_ability_matches_by_recipient_hash(): void {
		$this->assertNotNull( wp_get_ability( 'extrachill/lookup-email-delivery' ) );

		$hash  = extrachill_analytics_email_recipient_hash( 'claimant@example.com' );
		$old   = $this->hashed_email_event( array( $hash ), 'email_sent', null, '2026-12-01 00:00:00' );
		$new   = $this->hashed_email_event( array( $hash ), 'email_failed', null, '2026-12-09 01:06:56' );
		$other = $this->hashed_email_event( array( extrachill_analytics_email_recipient_hash( 'other@example.com' ) ), 'email_sent', null, '2026-12-09 02:00:00' );

		$result = extrachill_analytics_ability_lookup_email_delivery( array( 'email' => ' Claimant@Example.com ' ) );
		$this->assertSame( array( $new, $old ), array_column( $result['events'], 'id' ) );
		$this->assertNotContains( $other, array_column( $result['events'], 'id' ) );
		$this->assertSame( 'data-machine', $result['events'][0]['context'] );
		$this->assertSame( 4, $result['events'][0]['blog_id'] );
		$this->assertSame( array( 'id', 'blog_id', 'event_type', 'context', 'error_code', 'created_at', 'outcome', 'bounce_type', 'bounce_subtype', 'diagnostic_code', 'outcome_at', 'message_id' ), array_keys( $result['events'][0] ) );

		$since = extrachill_analytics_ability_lookup_email_delivery(
			array(
				'email' => 'claimant@example.com',
				'since' => '2026-12-09',
			)
		);
		$this->assertSame( array( $new ), array_column( $since['events'], 'id' ) );

		$this->assertWPError( extrachill_analytics_ability_lookup_email_delivery( array( 'email' => 'not-an-email' ) ) );
		$this->assertWPError(
			extrachill_analytics_ability_lookup_email_delivery(
				array(
					'email' => 'claimant@example.com',
					'since' => 'nonsense date',
				)
			)
		);
	}
}
