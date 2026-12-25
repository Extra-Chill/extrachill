<?php
/**
 * Team dispatch: durable, asynchronous delivery of one notice to the team.
 *
 * A caller queues a notice; a cron job delivers it through the canonical
 * `agents/dispatch-message` ability, or by email when that is unconfigured,
 * unavailable or fails. The queued job is a non-autoloaded option that holds the
 * whole notice, and is deleted only once it is delivered.
 *
 * Jobs are stored and scheduled on the main site, whichever site queues them: it
 * is the only site whose runtime can run the dispatch channels.
 *
 * Channels and the default recipient are network configuration (site option ->
 * filter -> ''). This file never names a chat vendor. See docs/team-dispatch.md.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/** Metadata marker on this helper's dispatches, required by the permission grant. */
const EC_USERS_TEAM_DISPATCH_SOURCE = 'extrachill-users-team-dispatch';

/** Cron hook that delivers one queued job. */
const EC_USERS_TEAM_DISPATCH_HOOK = 'ec_users_team_dispatch_deliver';

/** Option name prefix for queued jobs. */
const EC_USERS_TEAM_DISPATCH_JOB_PREFIX = 'ec_users_team_dispatch_job_';

/**
 * Seconds a worker owns a job. Longer than two transport attempts at their
 * 600-second timeout, so a live worker is never overtaken.
 */
const EC_USERS_TEAM_DISPATCH_LEASE = 1800;

/**
 * Channel that starts an agent session.
 *
 * @return string Channel, or '' when unconfigured.
 */
function ec_users_team_dispatch_channel(): string {
	/**
	 * Filter the agents/dispatch-message channel that starts an agent session.
	 *
	 * @param string $channel Channel, or ''.
	 */
	return trim( (string) apply_filters( 'extrachill_team_dispatch_channel', (string) get_site_option( 'extrachill_team_dispatch_channel', '' ) ) );
}

/**
 * Channel that only posts a notice.
 *
 * @return string Channel, or '' when unconfigured.
 */
function ec_users_team_dispatch_notify_channel(): string {
	/**
	 * Filter the agents/dispatch-message channel that only posts a notice.
	 *
	 * @param string $channel Channel, or ''.
	 */
	return trim( (string) apply_filters( 'extrachill_team_dispatch_notify_channel', (string) get_site_option( 'extrachill_team_dispatch_notify_channel', '' ) ) );
}

/**
 * Default recipient handed to the channel. Opaque to this plugin.
 *
 * @return string Recipient, or '' when unconfigured.
 */
function ec_users_team_dispatch_recipient(): string {
	/**
	 * Filter the recipient of team notices that do not name their own.
	 *
	 * @param string $recipient Recipient, or ''.
	 */
	return trim( (string) apply_filters( 'extrachill_team_dispatch_recipient', (string) get_site_option( 'extrachill_team_dispatch_recipient', '' ) ) );
}

/**
 * Get or set the ID of the job being dispatched right now.
 *
 * @param string|null $set Job ID, '' to clear, or null to read.
 * @return string Current job ID, or ''.
 */
function ec_users_team_dispatch_active_job( ?string $set = null ): string {
	static $active = '';
	if ( null !== $set ) {
		$active = $set;
	}
	return $active;
}

/**
 * Allow agents/dispatch-message for the job this helper is dispatching.
 *
 * The cron job has no logged-in user, so the ability's default gate denies it.
 *
 * @param bool  $allowed Decision so far.
 * @param array $input   Dispatch-message input.
 * @return bool
 */
function ec_users_team_dispatch_grant_permission( $allowed, $input ) {
	if ( $allowed ) {
		return true;
	}

	$active   = ec_users_team_dispatch_active_job();
	$metadata = is_array( $input ) && is_array( $input['metadata'] ?? null ) ? $input['metadata'] : array();

	return '' !== $active
		&& EC_USERS_TEAM_DISPATCH_SOURCE === ( $metadata['source'] ?? '' )
		&& ( $metadata['job_id'] ?? '' ) === $active;
}
add_filter( 'agents_dispatch_message_permission', 'ec_users_team_dispatch_grant_permission', 10, 2 );

/**
 * Make untrusted text safe to place in a team message.
 *
 * Breaks up the characters that mentions and code fences are built from with
 * zero-width spaces, and removes control characters and email addresses.
 *
 * @param string $text Untrusted text.
 * @return string
 */
function ec_users_team_dispatch_neutralize( string $text ): string {
	$text = str_replace( array( "\r\n", "\r", "\u{2028}", "\u{2029}" ), "\n", mb_scrub( $text, 'UTF-8' ) );
	// Control characters, bidirectional overrides, and zero-width characters that could hide an address.
	$text = (string) preg_replace( '/[^\P{Cc}\n\t]|[\x{200B}\x{2060}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text );
	$text = ec_users_team_dispatch_redact_emails( $text );

	return str_replace( array( '@', '<', '`' ), array( "@\u{200B}", "<\u{200B}", "`\u{200B}" ), $text );
}

/**
 * Replace email addresses in text.
 *
 * @param string $text Text.
 * @return string
 */
function ec_users_team_dispatch_redact_emails( string $text ): string {
	return (string) preg_replace( '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u', '[email address removed]', mb_scrub( $text, 'UTF-8' ) );
}

/**
 * Wrap untrusted text in a block it cannot close.
 *
 * The code fence can't be closed because the text's backticks are broken up,
 * and the outer markers carry a random ID the author could not have known.
 *
 * @param string $label Trusted label, such as "USER REPORT".
 * @param string $text  Untrusted text.
 * @return string
 */
function ec_users_team_dispatch_untrusted_block( string $label, string $text ): string {
	$id = bin2hex( random_bytes( 8 ) );

	return "--- BEGIN {$label} {$id} ---\n```text\n" . ec_users_team_dispatch_neutralize( $text ) . "\n```\n--- END {$label} {$id} ---";
}

/**
 * Queue one notice for the team.
 *
 * Tried in order until one is delivered: the agent channel (only when
 * `agent_message` is set), the notify-only channel, then email.
 *
 * @param array $notice {
 *     Notice to deliver.
 *
 *     @type string $kind            Short identifier, such as 'docs-feedback'.
 *     @type string $agent_message   Prompt for an agent session. '' to never start one.
 *     @type string $notice_message  Plain notice for the notify-only channel.
 *     @type string $recipient       Recipient for both channels, from configuration and
 *                                   never from user input. Defaults to
 *                                   ec_users_team_dispatch_recipient().
 *     @type string $conversation_id Existing conversation the agent channel continues, from
 *                                   configuration and never from user input. '' to start a
 *                                   new one. The notify-only channel never gets it.
 *     @type array  $email           wp_mail() arguments: to, subject, message, headers.
 *     @type bool   $email_copy      Also send the email after a channel delivery, for
 *                                   details that must stay out of the channel.
 * }
 * @return true|WP_Error True once the notice is stored and scheduled. On an
 *                       error nothing is queued and the caller must deliver it.
 */
function ec_users_queue_team_notice( array $notice ) {
	$email = is_array( $notice['email'] ?? null ) ? $notice['email'] : array();
	if ( empty( $email['to'] ) || empty( $email['message'] ) || '' === (string) ( $notice['notice_message'] ?? '' ) ) {
		return new WP_Error( 'ec_users_team_dispatch_invalid', 'A team notice needs a message and a fallback email.' );
	}

	$agent_message = (string) ( $notice['agent_message'] ?? '' );
	$job_id        = bin2hex( random_bytes( 16 ) );
	$job           = wp_json_encode(
		array(
			'kind'            => (string) ( $notice['kind'] ?? '' ),
			'agent_message'   => $agent_message,
			'notice_message'  => (string) $notice['notice_message'],
			'recipient'       => trim( (string) ( $notice['recipient'] ?? '' ) ),
			'conversation_id' => trim( (string) ( $notice['conversation_id'] ?? '' ) ),
			'email'           => array(
				'to'      => $email['to'],
				'subject' => (string) ( $email['subject'] ?? '' ),
				'message' => (string) $email['message'],
				'headers' => $email['headers'] ?? array(),
			),
			'email_copy'      => ! empty( $notice['email_copy'] ),
			'routes'          => '' === $agent_message ? array( 'notify', 'email' ) : array( 'agent', 'notify', 'email' ),
			'lease_until'     => 0,
			'claim'           => '',
			'email_failures'  => 0,
		)
	);

	return ec_with_blog(
		(int) ec_get_blog_id( 'main' ),
		static function () use ( $job_id, $job ) {
			if ( ! is_string( $job ) || ! add_option( EC_USERS_TEAM_DISPATCH_JOB_PREFIX . $job_id, $job, '', false ) ) {
				return new WP_Error( 'ec_users_team_dispatch_not_stored', 'The team notice could not be stored.' );
			}
			if ( ! ec_users_team_dispatch_schedule( $job_id, time() ) ) {
				delete_option( EC_USERS_TEAM_DISPATCH_JOB_PREFIX . $job_id );
				return new WP_Error( 'ec_users_team_dispatch_not_scheduled', 'The team notice could not be scheduled.' );
			}

			return true;
		}
	);
}

/**
 * Schedule a job's next delivery run, replacing any run already scheduled.
 *
 * @param string $job_id    Job ID.
 * @param int    $timestamp When to run.
 * @return bool
 */
function ec_users_team_dispatch_schedule( string $job_id, int $timestamp ): bool {
	wp_clear_scheduled_hook( EC_USERS_TEAM_DISPATCH_HOOK, array( $job_id ) );
	if ( true === wp_schedule_single_event( $timestamp, EC_USERS_TEAM_DISPATCH_HOOK, array( $job_id ) ) ) {
		return true;
	}
	ec_users_team_dispatch_log( $job_id, 'could not schedule a delivery run' );
	return false;
}

/**
 * Log an operational problem. Never includes notice content.
 *
 * @param string $job_id Job ID.
 * @param string $detail What happened.
 * @return void
 */
function ec_users_team_dispatch_log( string $job_id, string $detail ): void {
	error_log( sprintf( 'ec_users_team_dispatch: job %1$s: %2$s.', $job_id, $detail ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Canonical operational logging surface.
}

/**
 * Read a job's stored JSON straight from the database.
 *
 * @param string $job_id Job ID.
 * @return string Stored JSON, or '' when the job is gone.
 */
function ec_users_team_dispatch_read( string $job_id ): string {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached value could let two workers claim one job.
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", EC_USERS_TEAM_DISPATCH_JOB_PREFIX . $job_id ) );
}

/**
 * Save a job only if nobody changed it since it was read.
 *
 * @param string $job_id Job ID.
 * @param string $stored JSON the caller last read or wrote. Updated on success.
 * @param array  $job    New job state.
 * @return bool Whether this caller's write won.
 */
function ec_users_team_dispatch_save( string $job_id, string &$stored, array $job ): bool {
	global $wpdb;
	$name = EC_USERS_TEAM_DISPATCH_JOB_PREFIX . $job_id;
	$next = (string) wp_json_encode( $job );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap; the Options API has none.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $next, $name, $stored ) );
	wp_cache_delete( $name, 'options' );
	if ( 1 !== $updated ) {
		return false;
	}
	$stored = $next;
	return true;
}

/**
 * Cron callback: deliver one queued job from the current site.
 *
 * Each channel is struck off the job before it is tried, so no later run
 * repeats it. A run that dies partway is picked up when its lease expires and
 * continues with the next route.
 *
 * @param string      $job_id     Job ID.
 * @param object|null $dispatcher Object with `execute( array $input )`. Defaults
 *                                to the registered agents/dispatch-message ability.
 * @return string delivered, retry (email failed; run rescheduled), busy (another
 *                run owns the job), or missing (already delivered).
 */
function ec_users_team_dispatch_deliver( $job_id, $dispatcher = null ): string {
	$job_id = (string) $job_id;
	$stored = ec_users_team_dispatch_read( $job_id );
	$job    = '' === $stored ? null : json_decode( $stored, true );
	if ( ! is_array( $job ) ) {
		return 'missing';
	}
	if ( $job['lease_until'] > time() ) {
		return 'busy';
	}

	$job['lease_until'] = time() + EC_USERS_TEAM_DISPATCH_LEASE;
	$job['claim']       = bin2hex( random_bytes( 8 ) );
	if ( ! ec_users_team_dispatch_save( $job_id, $stored, $job ) ) {
		return 'busy';
	}
	// Picks the job up again if this process dies.
	ec_users_team_dispatch_schedule( $job_id, $job['lease_until'] + MINUTE_IN_SECONDS );

	while ( 'email' !== $job['routes'][0] ) {
		$route = array_shift( $job['routes'] );
		if ( ! ec_users_team_dispatch_save( $job_id, $stored, $job ) ) {
			return 'busy';
		}
		if ( ! ec_users_team_dispatch_send( $job_id, $job, $route, $dispatcher ) ) {
			continue;
		}
		if ( ! $job['email_copy'] ) {
			return ec_users_team_dispatch_finish( $job_id );
		}
		$job['routes'] = array( 'email' );
		if ( ! ec_users_team_dispatch_save( $job_id, $stored, $job ) ) {
			return 'busy';
		}
	}

	if ( ec_users_team_dispatch_send_email( $job_id, $job['email'] ) ) {
		return ec_users_team_dispatch_finish( $job_id );
	}

	// Keep the notice and retry the email, from 10 minutes up to once a day.
	$delay              = min( DAY_IN_SECONDS, 10 * MINUTE_IN_SECONDS * ( 2 ** min( 8, $job['email_failures'] ) ) );
	$job['lease_until'] = 0;
	++$job['email_failures'];
	ec_users_team_dispatch_save( $job_id, $stored, $job );
	ec_users_team_dispatch_schedule( $job_id, time() + $delay );
	ec_users_team_dispatch_log( $job_id, 'email failed; the notice is kept and will be retried' );
	return 'retry';
}
add_action( EC_USERS_TEAM_DISPATCH_HOOK, 'ec_users_team_dispatch_deliver', 10, 1 );

/**
 * Remove a delivered job and its pending recovery run.
 *
 * @param string $job_id Job ID.
 * @return string Always 'delivered'.
 */
function ec_users_team_dispatch_finish( string $job_id ): string {
	delete_option( EC_USERS_TEAM_DISPATCH_JOB_PREFIX . $job_id );
	wp_clear_scheduled_hook( EC_USERS_TEAM_DISPATCH_HOOK, array( $job_id ) );
	return 'delivered';
}

/**
 * Send a job through one agents/dispatch-message channel.
 *
 * @param string      $job_id     Job ID.
 * @param array       $job        Job state.
 * @param string      $route      'agent' or 'notify'.
 * @param object|null $dispatcher Dispatch-message compatible object, or null for the ability.
 * @return bool Whether the channel reported the message as sent.
 */
function ec_users_team_dispatch_send( string $job_id, array $job, string $route, $dispatcher ): bool {
	$channel   = 'agent' === $route ? ec_users_team_dispatch_channel() : ec_users_team_dispatch_notify_channel();
	$recipient = (string) ( $job['recipient'] ?? '' );
	if ( '' === $recipient ) {
		$recipient = ec_users_team_dispatch_recipient();
	}
	if ( '' === $channel || '' === $recipient ) {
		return false;
	}

	if ( null === $dispatcher && function_exists( 'wp_get_ability' ) ) {
		$dispatcher = wp_get_ability( 'agents/dispatch-message' );
	}
	if ( ! is_object( $dispatcher ) || ! method_exists( $dispatcher, 'execute' ) ) {
		ec_users_team_dispatch_log( $job_id, 'agents/dispatch-message is not available' );
		return false;
	}

	// Agents API 0.26 renamed this field from `channel` to `connector`.
	$schema = method_exists( $dispatcher, 'get_input_schema' ) ? $dispatcher->get_input_schema() : array();
	$field  = isset( $schema['properties']['channel'] ) ? 'channel' : 'connector';

	$input = array(
		$field      => $channel,
		'recipient' => $recipient,
		'message'   => 'agent' === $route ? $job['agent_message'] : $job['notice_message'],
		'metadata'  => array(
			'source' => EC_USERS_TEAM_DISPATCH_SOURCE,
			'kind'   => $job['kind'],
			'job_id' => $job_id,
		),
	);
	// A notify-only send posts to the recipient and can't continue a conversation.
	$conversation_id = (string) ( $job['conversation_id'] ?? '' );
	if ( 'agent' === $route && '' !== $conversation_id ) {
		$input['conversation_id'] = $conversation_id;
	}

	ec_users_team_dispatch_active_job( $job_id );
	try {
		$response = $dispatcher->execute( $input );
	} catch ( \Throwable $exception ) {
		$response = new WP_Error( get_class( $exception ), $exception->getMessage() );
	} finally {
		ec_users_team_dispatch_active_job( '' );
	}

	if ( is_array( $response ) && ! empty( $response['sent'] ) ) {
		return true;
	}
	ec_users_team_dispatch_log( $job_id, $route . ' dispatch failed: ' . ( is_wp_error( $response ) ? $response->get_error_code() : 'not sent' ) );
	return false;
}

/**
 * Send a job's email.
 *
 * @param string $job_id Job ID.
 * @param array  $email  wp_mail() arguments.
 * @return bool Whether the mailer accepted it.
 */
function ec_users_team_dispatch_send_email( string $job_id, array $email ): bool {
	try {
		return (bool) wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
	} catch ( \Throwable $exception ) {
		ec_users_team_dispatch_log( $job_id, 'the mailer threw ' . get_class( $exception ) );
		return false;
	}
}
