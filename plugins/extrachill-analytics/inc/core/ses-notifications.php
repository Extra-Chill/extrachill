<?php
/**
 * Verify AWS SNS envelopes and record privacy-safe SES transport outcomes.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Read network settings, with wp-config taking precedence. */
function extrachill_analytics_ses_setting( string $name ): string {
	$value = defined( $name ) ? constant( $name ) : get_site_option( strtolower( $name ), '' );
	return is_string( $value ) ? $value : '';
}

/** Return a valid configuration set, or an empty string when disabled. */
function extrachill_analytics_ses_configuration_set(): string {
	$set = extrachill_analytics_ses_setting( 'EXTRACHILL_SES_CONFIGURATION_SET' );
	return preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $set ) ? $set : '';
}

/** Add opaque per-send tags without modifying unconfigured mail. */
function extrachill_analytics_ses_mail_headers( array $mail ): array {
	extrachill_analytics_ses_send_receipt();
	$set = extrachill_analytics_ses_configuration_set();
	if ( '' === $set ) {
		return $mail;
	}

	$headers = $mail['headers'] ?? array();
	if ( is_string( $headers ) ) {
		$headers = preg_split( '/\r\n|\n|\r/', $headers, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $headers ) {
			return $mail;
		}
	}
	if ( ! is_array( $headers ) ) {
		return $mail;
	}
	$headers         = array_filter(
		$headers,
		static function ( $line ): bool {
			return ! is_string( $line ) || ! preg_match( '/\A\s*X-SES-(?:CONFIGURATION-SET|MESSAGE-TAGS)\s*:/i', $line );
		}
	);
	$headers[]       = 'X-SES-CONFIGURATION-SET: ' . $set;
	$headers[]       = 'X-SES-MESSAGE-TAGS: ec_message_id=' . bin2hex( random_bytes( 16 ) );
	$mail['headers'] = $headers;
	return $mail;
}
add_filter( 'wp_mail', 'extrachill_analytics_ses_mail_headers', 100 );

/** Read the tag from the same mail arguments passed to wp_mail_succeeded. */
function extrachill_analytics_ses_sent_id( array $mail ): string {
	foreach ( (array) ( $mail['headers'] ?? array() ) as $name => $line ) {
		// WordPress converts custom header lines to a name => value map before sending.
		if ( 'X-SES-MESSAGE-TAGS' === $name && is_string( $line ) ) {
			$line = $name . ': ' . $line;
		}
		if ( is_string( $line ) && preg_match( '/\AX-SES-MESSAGE-TAGS: ec_message_id=([a-f0-9]{32})\z/', $line, $parts ) ) {
			return $parts[1];
		}
	}
	return '';
}

/** Replace or consume the last tagged send receipt in this worker request. */
function extrachill_analytics_ses_send_receipt( array $replacement = array() ): array {
	static $receipt = array();
	$previous       = $receipt;
	$receipt        = $replacement;
	return $previous;
}

/** Replay stored outcomes for this exact tag and recipient after the ledger commits. */
function extrachill_analytics_ses_replay_outcomes( string $tag, string $hash, int $user_id ): void {
	global $wpdb;

	if ( ! preg_match( '/\A[a-f0-9]{32}\z/', $tag ) || ! extrachill_analytics_events_ensure_ready() ) {
		return;
	}
	$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read committed SNS outcomes, including events arriving in another request.
		$wpdb->prepare(
			'SELECT event_data FROM %i WHERE event_type = %s AND created_at >= %s AND event_data LIKE %s ORDER BY id ASC',
			extrachill_analytics_events_table(),
			EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
			gmdate( 'Y-m-d H:i:s', time() - EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS * DAY_IN_SECONDS ),
			'%"message_id":"' . $wpdb->esc_like( $tag ) . '"%'
		)
	);
	foreach ( $rows as $row ) {
		$outcome = json_decode( $row, true );
		if ( ( $outcome['message_id'] ?? null ) === $tag && in_array( $hash, $outcome['recipient_hashes'] ?? array(), true ) ) {
			do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		}
	}
}

/** Assemble only fields AWS signs, in SNS's prescribed order. */
function extrachill_analytics_sns_canonical( array $envelope ): ?string {
	$type = $envelope['Type'] ?? null;
	if ( 'Notification' === $type ) {
		$fields = array( 'Message', 'MessageId' );
		if ( array_key_exists( 'Subject', $envelope ) ) {
			$fields[] = 'Subject';
		}
		$fields = array_merge( $fields, array( 'Timestamp', 'TopicArn', 'Type' ) );
	} elseif ( in_array( $type, array( 'SubscriptionConfirmation', 'UnsubscribeConfirmation' ), true ) ) {
		$fields = array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
	} else {
		return null;
	}

	$result = '';
	foreach ( $fields as $field ) {
		$value = $envelope[ $field ] ?? null;
		if ( ! is_string( $value ) ) {
			return null;
		}
		$result .= $field . "\n" . $value . "\n";
	}
	return $result;
}

/** Fetch an allowlisted SNS URL without following redirects. */
function extrachill_analytics_sns_get( string $url ): array|WP_Error {
	return wp_safe_remote_get( $url, array(
		'redirection'         => 0,
		'timeout'             => 5,
		'limit_response_size' => 16384,
	) );
}

/** Fetch and cache the certificate by its already allowlisted URL. */
function extrachill_analytics_sns_certificate( string $url ): string {
	$key    = 'ec_sns_cert_' . hash( 'sha256', $url );
	$cached = get_site_transient( $key );
	if ( is_string( $cached ) ) {
		return $cached;
	}
	$response = extrachill_analytics_sns_get( $url );
	$pem      = wp_remote_retrieve_body( $response );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || ! openssl_x509_read( $pem ) ) {
		return '';
	}
	set_site_transient( $key, $pem, HOUR_IN_SECONDS );
	return $pem;
}

/** Register the route-only ingest ability. The signature is its authorization. */
function extrachill_analytics_register_ses_ingest_ability(): void {
	wp_register_ability(
		'extrachill/ingest-ses-notification',
		array(
			'label'               => __( 'Ingest SES Notification', 'extrachill-analytics' ),
			'description'         => __( 'Verify a signed SNS envelope and ingest its SES outcome.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'body' => array( 'type' => 'string' ) ),
				'required'   => array( 'body' ),
			),
			'execute_callback'    => 'extrachill_analytics_ingest_ses_notification',
			'permission_callback' => '__return_true',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}

/** Shared forbidden response for untrusted envelopes. */
function extrachill_analytics_sns_forbidden(): WP_Error {
	return new WP_Error( 'ses_notification_forbidden', __( 'SNS verification failed.', 'extrachill-analytics' ), array( 'status' => 403 ) );
}

/** Authenticate the raw request before processing its SNS message. */
function extrachill_analytics_ingest_ses_notification( array $input ): array|WP_Error {
	$body = $input['body'] ?? null;
	if ( ! is_string( $body ) || strlen( $body ) > 512 * 1024 ) {
		return new WP_Error( 'ses_notification_size', __( 'Invalid SNS body size.', 'extrachill-analytics' ), array( 'status' => 413 ) );
	}

	$topic    = extrachill_analytics_ses_setting( 'EXTRACHILL_SES_TOPIC_ARN' );
	$envelope = json_decode( $body, true, 32 );
	if ( ! is_array( $envelope ) || ! preg_match( '/\Aarn:aws:sns:([a-z]{2}(?:-[a-z]+)+-\d+):\d{12}:[A-Za-z0-9_-]+\z/', $topic, $parts ) ) {
		return extrachill_analytics_sns_forbidden();
	}
	$arn = $envelope['TopicArn'] ?? null;
	if ( ! is_string( $arn ) || ! hash_equals( $topic, $arn ) ) {
		return extrachill_analytics_sns_forbidden();
	}

	$origin    = 'https://sns.' . $parts[1] . '.amazonaws.com';
	$url       = $envelope['SigningCertURL'] ?? null;
	$version   = $envelope['SignatureVersion'] ?? null;
	$signature = $envelope['Signature'] ?? null;
	$id        = $envelope['MessageId'] ?? null;
	$canonical = extrachill_analytics_sns_canonical( $envelope );
	if ( ! is_string( $url ) || ! preg_match( '~\A' . preg_quote( $origin, '~' ) . '/SimpleNotificationService-[a-fA-F0-9]+\.pem\z~', $url ) ||
		! is_string( $id ) || ! wp_is_uuid( $id ) || null === $canonical || ! in_array( $version, array( '1', '2' ), true ) || ! is_string( $signature ) ) {
		return extrachill_analytics_sns_forbidden();
	}
	$signature = base64_decode( $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SNS transmits the detached signature in base64.
	if ( false === $signature || '' === $signature ) {
		return extrachill_analytics_sns_forbidden();
	}

	$certificate = extrachill_analytics_sns_certificate( $url );
	if ( '' === $certificate ) {
		return new WP_Error( 'ses_certificate_unavailable', __( 'SNS certificate unavailable.', 'extrachill-analytics' ), array( 'status' => 503 ) );
	}
	if ( 1 !== openssl_verify( $canonical, $signature, $certificate, '1' === $version ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256 ) ) {
		return extrachill_analytics_sns_forbidden();
	}

	if ( 'SubscriptionConfirmation' === $envelope['Type'] ) {
		$subscribe = $envelope['SubscribeURL'] ?? null;
		$token     = $envelope['Token'] ?? null;
		if ( ! is_string( $subscribe ) || ! str_starts_with( $subscribe, $origin . '/?' ) || ! is_string( $token ) || '' === $token ) {
			return extrachill_analytics_sns_forbidden();
		}
		// Rebuild from signed fields: never forward arbitrary URL parameters.
		$response = extrachill_analytics_sns_get( $origin . '/?Action=ConfirmSubscription&TopicArn=' . rawurlencode( $arn ) . '&Token=' . rawurlencode( $token ) );
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'ses_confirmation_unavailable', __( 'SNS confirmation failed.', 'extrachill-analytics' ), array( 'status' => 503 ) );
		}
		return array( 'status' => 'confirmed' );
	}

	if ( 'Notification' !== $envelope['Type'] ) {
		return array( 'status' => 'ignored' );
	}
	$message  = $envelope['Message'] ?? null;
	$payload  = is_string( $message ) ? json_decode( $message, true, 32 ) : null;
	$accounts = array();
	$outcome  = is_array( $payload ) ? extrachill_analytics_ses_outcome( $payload, $accounts ) : null;
	return null === $outcome ? array( 'status' => 'ignored' ) : extrachill_analytics_store_ses_outcome( strtolower( $id ), $outcome, array_keys( $accounts ) );
}

/** Convert SES payloads to one bounded outcome with no plaintext addresses. */
function extrachill_analytics_ses_outcome( array $payload, array &$accounts ): ?array {
	$type = $payload['eventType'] ?? $payload['notificationType'] ?? null;
	if ( ! in_array( $type, array( 'Delivery', 'Bounce', 'Complaint' ), true ) ) {
		return null;
	}
	$detail = $payload[ strtolower( $type ) ] ?? null;
	$mail   = $payload['mail'] ?? null;
	if ( ! is_array( $detail ) || ! is_array( $mail ) ) {
		return null;
	}

	$recipients = $detail['recipients'] ?? $detail['bouncedRecipients'] ?? $detail['complainedRecipients'] ?? null;
	if ( ! is_array( $recipients ) ) {
		return null;
	}
	$addresses = array();
	$codes     = array();
	foreach ( $recipients as $recipient ) {
		$address = is_array( $recipient ) ? ( $recipient['emailAddress'] ?? null ) : $recipient;
		if ( ! is_string( $address ) || ! str_contains( $address, '@' ) ) {
			continue;
		}
		$addresses[] = $address;
		$account     = get_user_by( 'email', $address );
		if ( $account ) {
			$accounts[ (int) $account->ID ] = true;
		}
		$diagnostic = is_array( $recipient ) ? ( $recipient['diagnosticCode'] ?? '' ) : ( $detail['smtpResponse'] ?? '' );
		// Retain only SMTP reply codes, not any free text (including addresses).
		if ( is_string( $diagnostic ) && preg_match( '/\A(?:smtp;\s*)?([245][0-9]{2}(?: [245]\.[0-9]{1,3}\.[0-9]{1,3})?)(?:\s|\z)/i', $diagnostic, $match ) ) {
			$codes[] = $match[1];
		}
		if ( count( $addresses ) >= EXTRACHILL_ANALYTICS_EMAIL_RECIPIENT_HASH_LIMIT ) {
			break;
		}
	}
	if ( ! $addresses ) {
		return null;
	}
	$tags      = $mail['tags'] ?? null;
	$id        = is_array( $tags ) && is_array( $tags['ec_message_id'] ?? null ) ? ( $tags['ec_message_id'][0] ?? null ) : null;
	$timestamp = $detail['timestamp'] ?? null;
	$time      = is_string( $timestamp ) ? strtotime( $timestamp ) : false;
	$sent      = $mail['timestamp'] ?? null;
	$sent      = is_string( $sent ) ? strtotime( $sent ) : false;
	$bounce    = $detail['bounceType'] ?? '';
	$subtype   = $detail['bounceSubType'] ?? '';

	return array(
		'outcome'          => array(
			'Delivery'  => 'delivered',
			'Bounce'    => 'bounced',
			'Complaint' => 'complained',
		)[ $type ],
		'recipient_hashes' => extrachill_analytics_email_recipient_hashes( $addresses ),
		'message_id'       => is_string( $id ) && preg_match( '/\A[a-f0-9]{32}\z/', $id ) ? $id : '',
		'bounce_type'      => in_array( $bounce, array( 'Permanent', 'Transient', 'Undetermined' ), true ) ? $bounce : '',
		'bounce_subtype'   => is_string( $subtype ) && preg_match( '/\A[A-Za-z]{1,40}\z/', $subtype ) ? $subtype : '',
		'diagnostic_code'  => implode( ', ', array_unique( $codes ) ),
		'outcome_at'       => false === $time ? '' : gmdate( 'c', $time ),
		'sent_at'          => false === $sent ? null : $sent,
	);
}

/** Serialize concurrent outcome writes and their ledger updates. */
function extrachill_analytics_store_ses_outcome( string $id, array $outcome, array $user_ids ): array|WP_Error {
	global $wpdb;

	$lock  = 'ec_sns_' . md5( extrachill_analytics_events_table() );
	$error = new WP_Error( 'ses_storage_unavailable', __( 'SES outcome storage unavailable.', 'extrachill-analytics' ), array( 'status' => 503 ) );
	if ( ! extrachill_analytics_events_ensure_ready() || ! extrachill_analytics_acquire_email_cleanup_lock( $lock ) ) {
		return $error;
	}
	try {
		$table = extrachill_analytics_events_table();
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check fresh deduplication state under the lock.
			$wpdb->prepare(
				'SELECT id FROM %i WHERE event_type = %s AND event_data LIKE %s LIMIT 1',
				$table,
				EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
				'%"sns_message_id":"' . $wpdb->esc_like( $id ) . '"%'
			)
		);
		if ( $wpdb->last_error ) {
			return $error;
		}
		if ( null !== $found ) {
			return array( 'status' => 'duplicate' );
		}
		$outcome['sns_message_id'] = $id;
		// Do not associate a server notification with the caller's session or visitor cookie.
		if ( false === $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Store the verified, redacted event in the plugin-owned table.
			$table,
			array(
				'event_type' => EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
				'event_data' => wp_json_encode( $outcome ),
				'source_url' => '',
				'blog_id'    => get_current_blog_id(),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		) ) {
			return $error;
		}
		do_action( 'extrachill_analytics_email_outcome', $outcome, $user_ids );
		return array( 'status' => 'stored' );
	} finally {
		extrachill_analytics_release_email_cleanup_lock( $lock );
	}
}
