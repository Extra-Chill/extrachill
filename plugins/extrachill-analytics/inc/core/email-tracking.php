<?php
/**
 * Email Send Tracking
 *
 * Logs privacy-safe wp_mail() outcomes as short-lived analytics events.
 * Provides visibility into email delivery across the network — catches
 * silent SMTP failures that would otherwise go unnoticed.
 *
 * Event types:
 * - `email_sent`   — wp_mail() returned true
 * - `email_failed` — wp_mail() returned false or wp_mail_failed fired
 *
 * @package ExtraChill\Analytics
 * @since 0.6.0
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS = 30;
const EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_BATCH_SIZE   = 1000;
const EXTRACHILL_ANALYTICS_EMAIL_PRIVACY_BATCH_SIZE   = 500;
const EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_HOOK         = 'extrachill_analytics_email_cleanup';
const EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_CONTINUE     = 'extrachill_analytics_email_cleanup_continue';
const EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR        = 'extrachill_analytics_email_cleanup_error';

const EXTRACHILL_ANALYTICS_EMAIL_RECIPIENT_HASH_LIMIT  = 10;
const EXTRACHILL_ANALYTICS_EMAIL_RECIPIENT_HASH_LENGTH = 32;

/**
 * Plugins that are part of the mail transport, never the sender.
 *
 * - extrachill-analytics: this logger (its own hook frames).
 * - easy-wp-smtp: the active SMTP mailer.
 * - extrachill-network: the network mail wrapper callers route through.
 */
const EXTRACHILL_ANALYTICS_EMAIL_CONTEXT_SKIP = array( 'extrachill-analytics', 'easy-wp-smtp', 'extrachill-network' );

/**
 * Normalize recipients to unique lowercased addresses, capped for storage.
 *
 * Accepts the wp_mail() recipient argument (array or comma-separated string)
 * and the `Name <addr>` form. Entries without an `@` are dropped.
 *
 * @param mixed $recipients Recipient argument passed to wp_mail() (string or array, untrusted).
 * @return string[] Normalized addresses, at most the recipient hash limit.
 */
function extrachill_analytics_email_recipient_addresses( $recipients ) {
	$items = is_array( $recipients ) ? $recipients : explode( ',', (string) $recipients );
	$addrs = array();

	foreach ( $items as $item ) {
		if ( ! is_scalar( $item ) ) {
			continue;
		}
		$item = (string) $item;
		if ( preg_match( '/<([^<>]*)>/', $item, $matches ) ) {
			$item = $matches[1];
		}
		$item = strtolower( trim( $item ) );
		if ( '' === $item || false === strpos( $item, '@' ) || in_array( $item, $addrs, true ) ) {
			continue;
		}
		$addrs[] = $item;
		if ( count( $addrs ) >= EXTRACHILL_ANALYTICS_EMAIL_RECIPIENT_HASH_LIMIT ) {
			break;
		}
	}

	return $addrs;
}

/**
 * Keyed, truncated hash of one recipient address.
 *
 * Uses the same HMAC key family as the privacy exporter so an address can be
 * matched later without storing it in plaintext.
 *
 * @param string $address Recipient address.
 * @return string 32-character hex hash, or empty string for an empty address.
 */
function extrachill_analytics_email_recipient_hash( $address ) {
	$address = strtolower( trim( (string) $address ) );
	if ( '' === $address ) {
		return '';
	}

	return substr( hash_hmac( 'sha256', $address, wp_salt( 'nonce' ) ), 0, EXTRACHILL_ANALYTICS_EMAIL_RECIPIENT_HASH_LENGTH );
}

/**
 * Hash every recipient of a send for privacy-safe per-recipient lookup.
 *
 * @param string|string[] $recipients Recipient argument passed to wp_mail().
 * @return string[] Recipient hashes, at most the recipient hash limit.
 */
function extrachill_analytics_email_recipient_hashes( $recipients ) {
	return array_values( array_filter( array_map( 'extrachill_analytics_email_recipient_hash', extrachill_analytics_email_recipient_addresses( $recipients ) ) ) );
}

/**
 * SQL LIKE pattern matching a recipient hash inside stored event_data JSON.
 *
 * Hashes are fixed-length hex, so the quoted value can only match a JSON
 * string element equal to the hash. LIKE is used instead of JSON_CONTAINS so
 * the same bounded query runs on MySQL and the SQLite test harness.
 *
 * @param string $hash Recipient hash.
 * @return string Prepared-ready LIKE pattern.
 */
function extrachill_analytics_email_recipient_hash_like( $hash ) {
	global $wpdb;

	return '%"' . $wpdb->esc_like( (string) $hash ) . '"%';
}

/**
 * Count recipients without retaining their addresses.
 *
 * @param string|string[] $recipients Recipient argument passed to wp_mail().
 * @return int Recipient count, capped to keep the analytics dimension bounded.
 */
function extrachill_analytics_email_recipient_count( $recipients ) {
	if ( is_array( $recipients ) ) {
		$count = count( array_filter( $recipients ) );
	} else {
		$parts = preg_split( '/\s*,\s*/', (string) $recipients, -1, PREG_SPLIT_NO_EMPTY );
		$count = is_array( $parts ) ? count( $parts ) : 0;
	}

	return min( 100, $count );
}

/**
 * Normalize an operational context to a bounded non-PII identifier.
 *
 * @param string $context Detected plugin, theme, or core context.
 * @return string Bounded context identifier.
 */
function extrachill_analytics_normalize_email_context( $context ) {
	$context = strtolower( (string) $context );
	$context = preg_replace( '/[^a-z0-9:_-]/', '', $context );

	return substr( $context ? $context : 'unknown', 0, 64 );
}

/**
 * Log successful email sends.
 *
 * Hooks into `wp_mail_succeeded` (WP 5.9+). Falls back to nothing on
 * older versions — the `wp_mail` filter + `wp_mail_failed` pair still
 * catches failures regardless.
 *
 * @param array $mail_data Data about the sent email.
 */
function extrachill_analytics_log_email_sent( $mail_data ) {
	$data       = array(
		'recipient_count'  => extrachill_analytics_email_recipient_count( $mail_data['to'] ?? array() ),
		'recipient_hashes' => extrachill_analytics_email_recipient_hashes( $mail_data['to'] ?? array() ),
		'context'          => extrachill_analytics_normalize_email_context( extrachill_analytics_detect_email_context() ),
	);
	$message_id = extrachill_analytics_ses_sent_id( $mail_data );
	if ( '' !== $message_id ) {
		$data['message_id'] = $message_id;
		$message            = $mail_data['message'] ?? '';
		// Keep the body only in memory until the queued sender consumes the receipt.
		extrachill_analytics_ses_send_receipt(
			array(
				'message_tag'      => $message_id,
				'recipient_hashes' => $data['recipient_hashes'],
				'message'          => is_string( $message ) ? $message : '',
			)
		);
	}
	extrachill_track_analytics_event( EC_ANALYTICS_EVENT_EMAIL_SENT, $data );
}
add_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' );

/**
 * Log failed email sends.
 *
 * WordPress fires `wp_mail_failed` with a WP_Error when PHPMailer
 * throws an exception or SMTP authentication fails.
 *
 * @param WP_Error $error The error object with failure details.
 */
function extrachill_analytics_log_email_failed( $error ) {
	$error_data = $error->get_error_data();
	$recipients = is_array( $error_data ) && isset( $error_data['to'] ) ? $error_data['to'] : array();
	$error_code = sanitize_key( (string) $error->get_error_code() );

	extrachill_track_analytics_event(
		EC_ANALYTICS_EVENT_EMAIL_FAILED,
		array(
			'recipient_count'  => extrachill_analytics_email_recipient_count( $recipients ),
			'recipient_hashes' => extrachill_analytics_email_recipient_hashes( $recipients ),
			'error_code'       => substr( $error_code ? $error_code : 'unknown', 0, 64 ),
			'context'          => extrachill_analytics_normalize_email_context( extrachill_analytics_detect_email_context() ),
		)
	);
}
add_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' );

/**
 * Prune expired email events and remove direct PII fields from legacy rows.
 *
 * Each statement is capped so cleanup cannot lock a production-sized events
 * table for an unbounded period. Repeated daily runs drain any backlog.
 */
function extrachill_analytics_cleanup_email_events() {
	global $wpdb;

	if ( ! is_main_site() ) {
		return false;
	}

	$lock_name = 'extrachill_analytics_email_cleanup_' . get_current_network_id();
	$acquired  = extrachill_analytics_acquire_email_cleanup_lock( $lock_name );
	if ( ! $acquired ) {
		$error = substr( sanitize_text_field( (string) $wpdb->last_error ), 0, 500 );
		if ( $error ) {
			extrachill_analytics_record_email_cleanup_failure( 'lock_acquire', $error );
			extrachill_analytics_schedule_email_cleanup_continuation();
		}
		return false;
	}

	$success = false;
	try {
		$success = extrachill_analytics_run_email_cleanup_batch();
	} finally {
		$released = extrachill_analytics_release_email_cleanup_lock( $lock_name );
		if ( ! $released ) {
			$error = substr( sanitize_text_field( (string) $wpdb->last_error ), 0, 500 );
			extrachill_analytics_record_email_cleanup_failure( 'lock_release', $error ? $error : 'Database connection did not release the advisory lock.' );
			extrachill_analytics_schedule_email_cleanup_continuation();
			$success = false;
		}
	}

	return $success;
}

/**
 * Run one bounded cleanup batch while the caller owns the advisory lock.
 *
 * @return bool Whether all batch operations succeeded.
 */
function extrachill_analytics_run_email_cleanup_batch() {
	global $wpdb;

	$table  = extrachill_analytics_events_table();
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS * DAY_IN_SECONDS ) );

	$expired       = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded maintenance query against the plugin-owned analytics table.
		$wpdb->prepare(
			"DELETE FROM {$table} WHERE event_type IN (%s, %s, %s) AND created_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
			$cutoff,
			EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_BATCH_SIZE
		)
	);
	$expired_error = false === $expired ? (string) $wpdb->last_error : '';

	$scrubbed       = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded maintenance query against the plugin-owned analytics table.
		$wpdb->prepare(
			"UPDATE {$table} SET event_data = JSON_REMOVE(event_data, '$.to', '$.subject', '$.error') WHERE event_type IN (%s, %s) AND JSON_VALID(event_data) = 1 AND (JSON_EXTRACT(event_data, '$.to') IS NOT NULL OR JSON_EXTRACT(event_data, '$.subject') IS NOT NULL OR JSON_EXTRACT(event_data, '$.error') IS NOT NULL) ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_BATCH_SIZE
		)
	);
	$scrubbed_error = false === $scrubbed ? (string) $wpdb->last_error : '';

	// Invalid legacy payloads cannot be safely scrubbed, so remove those rows.
	$invalid       = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded maintenance query against the plugin-owned analytics table.
		$wpdb->prepare(
			"DELETE FROM {$table} WHERE event_type IN (%s, %s) AND JSON_VALID(event_data) = 0 ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_BATCH_SIZE
		)
	);
	$invalid_error = false === $invalid ? (string) $wpdb->last_error : '';

	$results = array(
		'expired_delete' => $expired,
		'legacy_scrub'   => $scrubbed,
		'invalid_delete' => $invalid,
	);
	$failed  = array_search( false, $results, true );
	$errors  = array(
		'expired_delete' => $expired_error,
		'legacy_scrub'   => $scrubbed_error,
		'invalid_delete' => $invalid_error,
	);

	if ( false !== $failed ) {
		$error = substr( sanitize_text_field( $errors[ $failed ] ), 0, 500 );
		update_site_option(
			EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR,
			array(
				'operation'   => $failed,
				'recorded_at' => gmdate( 'Y-m-d H:i:s' ),
				'error'       => $error,
			)
		);
		error_log( sprintf( '[Extra Chill Analytics] Email cleanup failed during %s: %s', $failed, $error ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron failures must be visible to operators.
	} else {
		delete_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR );
	}

	if ( false !== $failed || in_array( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_BATCH_SIZE, $results, true ) ) {
		extrachill_analytics_schedule_email_cleanup_continuation();
	}

	return false === $failed;
}
add_action( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_HOOK, 'extrachill_analytics_cleanup_email_events' );
add_action( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_CONTINUE, 'extrachill_analytics_cleanup_email_events' );

/**
 * Acquire the network-scoped cleanup mutex without waiting.
 *
 * @param string $lock_name Network-scoped advisory lock name.
 * @return bool Whether this database connection acquired the lock.
 */
function extrachill_analytics_acquire_email_cleanup_lock( $lock_name ) {
	global $wpdb;

	$acquired = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-owned advisory mutex.
		$wpdb->prepare(
			'SELECT GET_LOCK(%s, 0)',
			$lock_name
		)
	);

	return '1' === (string) $acquired;
}

/**
 * Release the cleanup mutex owned by this database connection.
 *
 * @param string $lock_name Network-scoped advisory lock name.
 * @return bool Whether this connection released the lock.
 */
function extrachill_analytics_release_email_cleanup_lock( $lock_name ) {
	global $wpdb;

	$released = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-owned advisory mutex.
		$wpdb->prepare(
			'SELECT RELEASE_LOCK(%s)',
			$lock_name
		)
	);

	return '1' === (string) $released;
}

/**
 * Persist and log an operational cleanup failure.
 *
 * @param string $operation Bounded operation identifier.
 * @param string $error     Bounded database error.
 */
function extrachill_analytics_record_email_cleanup_failure( $operation, $error ) {
	update_site_option(
		EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR,
		array(
			'operation'   => $operation,
			'recorded_at' => gmdate( 'Y-m-d H:i:s' ),
			'error'       => substr( sanitize_text_field( $error ), 0, 500 ),
		)
	);
	error_log( sprintf( '[Extra Chill Analytics] Email cleanup failed during %s: %s', $operation, $error ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron failures must be visible to operators.
}

/**
 * Queue the next bounded cleanup batch without duplicating continuations.
 */
function extrachill_analytics_schedule_email_cleanup_continuation() {
	if ( ! wp_next_scheduled( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_CONTINUE ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_CONTINUE );
	}
}

/**
 * Schedule daily email-event privacy cleanup.
 */
function extrachill_analytics_schedule_email_cleanup() {
	if ( is_main_site() && ! wp_next_scheduled( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_HOOK );
	}
}
add_action( 'init', 'extrachill_analytics_schedule_email_cleanup' );

/**
 * Build the bounded WHERE fragment matching a privacy request's email rows.
 *
 * Rows match when they are linked to the account owning the address, or when
 * their `recipient_hashes` contain the address's keyed hash. Queued and system
 * sends store a NULL user_id, so the hash match is what reaches them.
 *
 * @param string $email_address Requested email address.
 * @return array{sql: string, args: array}|null Placeholder fragment and values, or null for an empty address.
 */
function extrachill_analytics_email_privacy_match( $email_address ) {
	$hash = extrachill_analytics_email_recipient_hash( $email_address );
	if ( '' === $hash ) {
		return null;
	}

	$like = extrachill_analytics_email_recipient_hash_like( $hash );
	$user = get_user_by( 'email', $email_address );
	if ( $user ) {
		return array(
			'sql'  => '(user_id = %d OR event_data LIKE %s)',
			'args' => array( (int) $user->ID, $like ),
		);
	}

	return array(
		'sql'  => 'event_data LIKE %s',
		'args' => array( $like ),
	);
}

/**
 * Register the Core personal-data exporter for email events.
 *
 * @param array $exporters Registered exporters.
 * @return array Registered exporters.
 */
function extrachill_analytics_register_email_event_exporter( $exporters ) {
	if ( ! is_main_site() ) {
		return $exporters;
	}

	$exporters['extrachill-email-analytics'] = array(
		'exporter_friendly_name' => __( 'Extra Chill Email Analytics', 'extrachill-analytics' ),
		'callback'               => 'extrachill_analytics_email_event_exporter',
	);

	return $exporters;
}
add_filter( 'wp_privacy_personal_data_exporters', 'extrachill_analytics_register_email_event_exporter' );

/**
 * Export email outcome rows linked to an account or recipient hash for an address.
 *
 * @param string $email_address Requested email address.
 * @param int    $page          Export page, starting at one.
 * @return array Export data and completion state.
 */
function extrachill_analytics_email_event_exporter( $email_address, $page = 1 ) {
	global $wpdb;

	if ( ! is_main_site() ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	$match = extrachill_analytics_email_privacy_match( $email_address );
	if ( null === $match ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	$page          = max( 1, (int) $page );
	$table         = extrachill_analytics_events_table();
	$transient_key = 'extrachill_email_export_' . hash_hmac( 'sha256', strtolower( trim( $email_address ) ), wp_salt( 'nonce' ) );
	$state         = get_site_transient( $transient_key );

	if ( 1 === $page ) {
		$max_id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot boundary for a stable Core privacy export.
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Match fragment carries its own placeholders.
				"SELECT MAX(id) FROM {$table} WHERE {$match['sql']} AND event_type IN (%s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name and placeholder fragment; values are prepared.
				array_merge( $match['args'], array( EC_ANALYTICS_EVENT_EMAIL_SENT, EC_ANALYTICS_EVENT_EMAIL_FAILED, EC_ANALYTICS_EVENT_EMAIL_OUTCOME ) )
			)
		);
		$state  = array(
			'max_id'  => $max_id,
			'cursors' => array( 1 => 0 ),
		);
	}

	if ( ! is_array( $state ) || ! isset( $state['max_id'], $state['cursors'][ $page ] ) ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	$cursor = (int) $state['cursors'][ $page ];
	$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core privacy request requires current plugin-owned rows.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Match fragment carries its own placeholders.
			"SELECT id, blog_id, event_type, event_data, created_at FROM {$table} WHERE {$match['sql']} AND event_type IN (%s, %s, %s) AND id > %d AND id <= %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name and placeholder fragment; values are prepared.
			array_merge(
				$match['args'],
				array(
					EC_ANALYTICS_EVENT_EMAIL_SENT,
					EC_ANALYTICS_EVENT_EMAIL_FAILED,
					EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
					$cursor,
					(int) $state['max_id'],
					EXTRACHILL_ANALYTICS_EMAIL_PRIVACY_BATCH_SIZE,
				)
			)
		)
	);
	$rows   = is_array( $rows ) ? $rows : array();

	$data = array();
	foreach ( $rows as $row ) {
		$event_data = json_decode( $row->event_data, true );
		$event_data = is_array( $event_data ) ? $event_data : array();
		$fields     = array(
			array(
				'name'  => __( 'Delivery result', 'extrachill-analytics' ),
				'value' => match ( $row->event_type ) {
					EC_ANALYTICS_EVENT_EMAIL_SENT => __( 'Sent', 'extrachill-analytics' ),
					EC_ANALYTICS_EVENT_EMAIL_FAILED => __( 'Failed', 'extrachill-analytics' ),
					default => (string) ( $event_data['outcome'] ?? '' ),
				},
			),
			array(
				'name'  => __( 'Recorded at', 'extrachill-analytics' ),
				'value' => $row->created_at,
			),
			array(
				'name'  => __( 'Site ID', 'extrachill-analytics' ),
				'value' => (string) (int) $row->blog_id,
			),
		);

		foreach ( array( 'context', 'recipient_count', 'error_code', 'message_id', 'bounce_type', 'bounce_subtype', 'diagnostic_code', 'outcome_at' ) as $key ) {
			if ( isset( $event_data[ $key ] ) && '' !== (string) $event_data[ $key ] ) {
				$fields[] = array(
					'name'  => ucwords( str_replace( '_', ' ', $key ) ),
					'value' => (string) $event_data[ $key ],
				);
			}
		}

		$data[] = array(
			'group_id'          => 'extrachill-email-analytics',
			'group_label'       => __( 'Extra Chill Email Analytics', 'extrachill-analytics' ),
			'group_description' => __( 'Short-lived operational email delivery outcomes linked to this account or sent to this email address.', 'extrachill-analytics' ),
			'item_id'           => 'email-event-' . (int) $row->id,
			'data'              => $fields,
		);
	}

	$done = count( $rows ) < EXTRACHILL_ANALYTICS_EMAIL_PRIVACY_BATCH_SIZE;
	if ( $done ) {
		delete_site_transient( $transient_key );
	} else {
		$last_row                      = end( $rows );
		$state['cursors'][ $page + 1 ] = (int) $last_row->id;
		set_site_transient( $transient_key, $state, HOUR_IN_SECONDS );
	}

	return array(
		'data' => $data,
		'done' => $done,
	);
}

/**
 * Register the Core personal-data eraser for email events.
 *
 * @param array $erasers Registered erasers.
 * @return array Registered erasers.
 */
function extrachill_analytics_register_email_event_eraser( $erasers ) {
	if ( ! is_main_site() ) {
		return $erasers;
	}

	$erasers['extrachill-email-analytics'] = array(
		'eraser_friendly_name' => __( 'Extra Chill Email Analytics', 'extrachill-analytics' ),
		'callback'             => 'extrachill_analytics_email_event_eraser',
	);

	return $erasers;
}
add_filter( 'wp_privacy_personal_data_erasers', 'extrachill_analytics_register_email_event_eraser' );

/**
 * Erase a bounded batch of email outcome rows linked to an account or recipient hash.
 *
 * The page argument is intentionally not used as an offset because deleting
 * rows shifts subsequent pages; Core repeats the callback until done is true.
 *
 * @param string $email_address Requested email address.
 * @param int    $page          Eraser page supplied by Core.
 * @return array Erasure result.
 */
function extrachill_analytics_email_event_eraser( $email_address, $page = 1 ) {
	global $wpdb;

	$page = (int) $page;
	if ( ! is_main_site() ) {
		return array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	$match = extrachill_analytics_email_privacy_match( $email_address );
	if ( null === $match ) {
		return array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	$table   = extrachill_analytics_events_table();
	$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core erasure must delete plugin-owned personal data.
		$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Match fragment carries its own placeholders.
			"DELETE FROM {$table} WHERE {$match['sql']} AND event_type IN (%s, %s, %s) ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name and placeholder fragment; values are prepared.
			array_merge( $match['args'], array( EC_ANALYTICS_EVENT_EMAIL_SENT, EC_ANALYTICS_EVENT_EMAIL_FAILED, EC_ANALYTICS_EVENT_EMAIL_OUTCOME, EXTRACHILL_ANALYTICS_EMAIL_PRIVACY_BATCH_SIZE ) )
		)
	);

	if ( false === $deleted ) {
		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => array( __( 'Email analytics rows could not be erased.', 'extrachill-analytics' ) ),
			'done'           => true,
		);
	}

	return array(
		'items_removed'  => $deleted > 0,
		'items_retained' => false,
		'messages'       => array(),
		'done'           => $deleted < EXTRACHILL_ANALYTICS_EMAIL_PRIVACY_BATCH_SIZE,
	);
}

/**
 * Map one source file path to an email sender context.
 *
 * Pure: depends only on the path. Handles the classic
 * `wp-content/plugins/<slug>/` layout and the Homeboy release layout
 * `wp-content/plugins/.homeboy-releases/<slug>/<ts>/<slug>/` (any hidden
 * directory under plugins is treated as a release container whose next
 * segment is the slug). Transport plugins in the skip list return ''.
 *
 * @param string $file Absolute or relative source file path.
 * @return string Plugin slug, `theme:<slug>`, `mu-plugin`, or '' when the frame is not a sender.
 */
function extrachill_analytics_email_context_from_path( $file ) {
	$file = str_replace( '\\', '/', (string) $file );

	if ( preg_match( '#(?:^|/)wp-content/plugins/(.+)$#', $file, $matches ) ) {
		$segments = explode( '/', $matches[1] );
		$slug     = $segments[0];
		if ( '' !== $slug && '.' === $slug[0] ) {
			$slug = isset( $segments[1], $segments[2] ) ? $segments[1] : '';
		}
		$slug = preg_replace( '/\.php$/', '', $slug );

		if ( '' === $slug || in_array( $slug, EXTRACHILL_ANALYTICS_EMAIL_CONTEXT_SKIP, true ) ) {
			return '';
		}

		return $slug;
	}

	if ( preg_match( '#(?:^|/)wp-content/themes/([^/]+)/#', $file, $matches ) ) {
		return 'theme:' . $matches[1];
	}

	if ( preg_match( '#(?:^|/)wp-content/mu-plugins/#', $file ) ) {
		return 'mu-plugin';
	}

	return '';
}

/**
 * Resolve a stack-frame file through plugin_basename() when it is a plugin file.
 *
 * Core registers the realpaths of symlinked plugins, so plugin_basename()
 * maps a release-directory realpath back to `<slug>/...`. Files outside the
 * plugin directories are returned unchanged for the path fallback.
 *
 * @param string $file Stack-frame file path.
 * @return string Path suitable for extrachill_analytics_email_context_from_path().
 */
function extrachill_analytics_email_frame_path( $file ) {
	$file = wp_normalize_path( (string) $file );

	if ( defined( 'WPMU_PLUGIN_DIR' ) && 0 === strpos( $file, wp_normalize_path( WPMU_PLUGIN_DIR ) . '/' ) ) {
		return $file;
	}

	$basename = plugin_basename( $file );
	if ( '' !== $basename && trim( $file, '/' ) !== $basename ) {
		return 'wp-content/plugins/' . $basename;
	}

	return $file;
}

/**
 * Detect which plugin/system triggered the email.
 *
 * Walks the call stack to find the originating plugin or theme, skipping the
 * mail transport (see EXTRACHILL_ANALYTICS_EMAIL_CONTEXT_SKIP).
 *
 * @return string Context identifier (e.g., 'extrachill-contact', 'data-machine', 'theme:extrachill', 'WordPress').
 */
function extrachill_analytics_detect_email_context() {
	$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace

	foreach ( $trace as $frame ) {
		if ( empty( $frame['file'] ) ) {
			continue;
		}

		$context = extrachill_analytics_email_context_from_path( extrachill_analytics_email_frame_path( $frame['file'] ) );
		if ( '' === $context ) {
			// plugin_basename() may not know a release realpath; fall back to the raw path.
			$context = extrachill_analytics_email_context_from_path( $frame['file'] );
		}
		if ( '' !== $context ) {
			return $context;
		}
	}

	return 'WordPress';
}
