<?php
/**
 * Email delivery diagnostics abilities.
 *
 * Read-only operator views over the privacy-safe email_sent/email_failed
 * events written by inc/core/email-tracking.php:
 *
 * - extrachill/get-email-delivery-status: is delivery logging wired, recent
 *   volume, cleanup health, and the active mailer (never SMTP credentials).
 * - extrachill/lookup-email-delivery: events whose recipient_hashes contain
 *   the keyed hash of one address. The address itself is never stored.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_ANALYTICS_EMAIL_LOOKUP_DEFAULT_LIMIT = 50;
const EXTRACHILL_ANALYTICS_EMAIL_LOOKUP_MAX_LIMIT     = 200;

/**
 * Permission policy for email delivery diagnostics.
 *
 * @return bool
 */
function extrachill_analytics_can_read_email_delivery() {
	return current_user_can( 'manage_network_options' ) || ( defined( 'WP_CLI' ) && WP_CLI );
}

/**
 * Register the email delivery diagnostics abilities.
 */
function extrachill_analytics_register_email_delivery_abilities() {
	$meta = array(
		'show_in_rest' => false,
		'annotations'  => array(
			'readonly'    => true,
			'idempotent'  => true,
			'destructive' => false,
		),
	);

	wp_register_ability(
		'extrachill/get-email-delivery-status',
		array(
			'label'               => __( 'Get Email Delivery Status', 'extrachill-analytics' ),
			'description'         => __( 'Report whether wp_mail delivery logging is wired (both wp_mail_succeeded and wp_mail_failed analytics callbacks registered), retention, last sent/failed timestamps, network-wide 24h/7d sent/failed counts, the stored cleanup error, and the active mailer. SMTP user and password are never exposed.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Logging state, hooks, retention, recent activity, cleanup error, and mailer summary.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_get_email_delivery_status',
			'permission_callback' => 'extrachill_analytics_can_read_email_delivery',
			'meta'                => $meta,
		)
	);

	wp_register_ability(
		'extrachill/lookup-email-delivery',
		array(
			'label'               => __( 'Lookup Email Delivery', 'extrachill-analytics' ),
			'description'         => __( 'Find email_sent/email_failed events whose recipient hashes match one email address. The address is hashed with the site key and never stored. Only events recorded within the retention window and after recipient hashing shipped are matchable.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'email' => array(
						'type'        => 'string',
						'description' => __( 'Recipient email address to look up.', 'extrachill-analytics' ),
					),
					'since' => array(
						'type'        => 'string',
						'description' => __( 'Optional lower bound (UTC date or datetime, e.g. 2026-12-09 or 2026-12-09 01:00:00).', 'extrachill-analytics' ),
						'default'     => '',
					),
					'limit' => array(
						'type'        => 'integer',
						'description' => __( 'Maximum events to return (1-200).', 'extrachill-analytics' ),
						'default'     => EXTRACHILL_ANALYTICS_EMAIL_LOOKUP_DEFAULT_LIMIT,
					),
				),
				'required'   => array( 'email' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Matching events, newest first: id, blog_id, event_type, context, error_code, created_at.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_lookup_email_delivery',
			'permission_callback' => 'extrachill_analytics_can_read_email_delivery',
			'meta'                => $meta,
		)
	);
}

/**
 * Whether both wp_mail outcome hooks carry the analytics callbacks.
 *
 * @return array{logging_enabled: bool, hooks: array<string, bool>}
 */
function extrachill_analytics_email_logging_hooks() {
	$hooks = array(
		'wp_mail_succeeded' => false !== has_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' ),
		'wp_mail_failed'    => false !== has_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' ),
	);

	return array(
		'logging_enabled' => $hooks['wp_mail_succeeded'] && $hooks['wp_mail_failed'],
		'hooks'           => $hooks,
	);
}

/**
 * Summarize the active mailer without exposing credentials.
 *
 * Only an explicit allowlist of non-secret constants is read.
 *
 * @return array Mailer summary.
 */
function extrachill_analytics_email_mailer_summary() {
	$plugin    = 'easy-wp-smtp/easy-wp-smtp.php';
	$network   = (array) get_site_option( 'active_sitewide_plugins', array() );
	$site      = (array) get_option( 'active_plugins', array() );
	$is_active = isset( $network[ $plugin ] ) || in_array( $plugin, $site, true );

	$constant = static function ( $name ) {
		if ( ! defined( $name ) ) {
			return null;
		}
		$value = constant( $name );
		return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 128 ) : null;
	};

	return array(
		'easy_wp_smtp_active' => $is_active,
		'mailer'              => $constant( 'EASY_WP_SMTP_MAILER' ),
		'smtp_host'           => $constant( 'EASY_WP_SMTP_SMTP_HOST' ),
		'smtp_port'           => $constant( 'EASY_WP_SMTP_SMTP_PORT' ),
		'credentials_defined' => defined( 'EASY_WP_SMTP_SMTP_USER' ) && defined( 'EASY_WP_SMTP_SMTP_PASS' ),
	);
}

/**
 * Execute extrachill/get-email-delivery-status.
 *
 * @return array Status report.
 */
function extrachill_analytics_ability_get_email_delivery_status() {
	global $wpdb;

	$table   = extrachill_analytics_events_table();
	$now     = time();
	$cut_24h = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
	$cut_7d  = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );

	$counts = array(
		'sent_24h'       => 0,
		'failed_24h'     => 0,
		'sent_7d'        => 0,
		'failed_7d'      => 0,
		'delivered_24h'  => 0,
		'delivered_7d'   => 0,
		'bounced_24h'    => 0,
		'bounced_7d'     => 0,
		'complained_24h' => 0,
		'complained_7d'  => 0,
	);
	$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator health read against the plugin-owned table.
		$wpdb->prepare(
			"SELECT event_type, COUNT(*) AS total_7d, SUM(CASE WHEN created_at >= %s THEN 1 ELSE 0 END) AS total_24h FROM {$table} WHERE event_type IN (%s, %s) AND created_at >= %s GROUP BY event_type", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
			$cut_24h,
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			$cut_7d
		)
	);
	foreach ( (array) $rows as $row ) {
		$prefix = EC_ANALYTICS_EVENT_EMAIL_SENT === $row->event_type ? 'sent' : 'failed';

		$counts[ $prefix . '_24h' ] = (int) $row->total_24h;
		$counts[ $prefix . '_7d' ]  = (int) $row->total_7d;
	}

	foreach ( array( 'delivered', 'bounced', 'complained' ) as $outcome ) {
		$row                         = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator health read against the plugin-owned table.
			$wpdb->prepare(
				'SELECT COUNT(*) AS total_7d, SUM(CASE WHEN created_at >= %s THEN 1 ELSE 0 END) AS total_24h FROM %i WHERE event_type = %s AND created_at >= %s AND event_data LIKE %s',
				$cut_24h,
				$table,
				EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
				$cut_7d,
				'%"outcome":"' . $wpdb->esc_like( $outcome ) . '"%'
			)
		);
		$counts[ $outcome . '_24h' ] = (int) ( $row->total_24h ?? 0 );
		$counts[ $outcome . '_7d' ]  = (int) ( $row->total_7d ?? 0 );
	}

	$last = array();
	foreach ( array(
		'last_sent_at'   => EC_ANALYTICS_EVENT_EMAIL_SENT,
		'last_failed_at' => EC_ANALYTICS_EVENT_EMAIL_FAILED,
	) as $key => $event_type ) {
		$value        = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator health read against the plugin-owned table.
			$wpdb->prepare(
				"SELECT MAX(created_at) FROM {$table} WHERE event_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
				$event_type
			)
		);
		$last[ $key ] = $value ? (string) $value : null;
	}

	$cleanup_error = get_site_option( EXTRACHILL_ANALYTICS_EMAIL_CLEANUP_ERROR, null );
	$hooks         = extrachill_analytics_email_logging_hooks();

	return array(
		'success'         => true,
		'logging_enabled' => $hooks['logging_enabled'],
		'hooks'           => $hooks['hooks'],
		'retention_days'  => EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS,
		'last_sent_at'    => $last['last_sent_at'],
		'last_failed_at'  => $last['last_failed_at'],
		'counts'          => $counts,
		'cleanup_error'   => is_array( $cleanup_error ) ? $cleanup_error : null,
		'mailer'          => extrachill_analytics_email_mailer_summary(),
	);
}

/**
 * Normalize a lookup lower bound to a UTC MySQL datetime.
 *
 * @param string $since Date or datetime input.
 * @return string|null Normalized datetime, '' when empty, null when invalid.
 */
function extrachill_analytics_email_lookup_since( $since ) {
	$since = trim( (string) $since );
	if ( '' === $since ) {
		return '';
	}
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ) {
		$since .= ' 00:00:00';
	}
	$time = strtotime( $since . ' UTC' );

	return false === $time ? null : gmdate( 'Y-m-d H:i:s', $time );
}

/**
 * Execute extrachill/lookup-email-delivery.
 *
 * @param array $input Ability input.
 * @return array|WP_Error Matching events.
 */
function extrachill_analytics_ability_lookup_email_delivery( $input ) {
	global $wpdb;

	$email = isset( $input['email'] ) ? strtolower( trim( (string) $input['email'] ) ) : '';
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( 'A valid email address is required.', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$since = extrachill_analytics_email_lookup_since( $input['since'] ?? '' );
	if ( null === $since ) {
		return new WP_Error( 'invalid_since', __( 'since must be a date (Y-m-d) or datetime (Y-m-d H:i:s).', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$limit = isset( $input['limit'] ) ? (int) $input['limit'] : EXTRACHILL_ANALYTICS_EMAIL_LOOKUP_DEFAULT_LIMIT;
	$limit = max( 1, min( EXTRACHILL_ANALYTICS_EMAIL_LOOKUP_MAX_LIMIT, $limit ) );

	$table = extrachill_analytics_events_table();
	$like  = extrachill_analytics_email_recipient_hash_like( extrachill_analytics_email_recipient_hash( $email ) );
	$floor = '' === $since ? '1970-01-01 00:00:00' : $since;

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator lookup against the plugin-owned table.
		$wpdb->prepare(
			"SELECT id, blog_id, event_type, event_data, created_at FROM {$table} WHERE event_type IN (%s, %s, %s) AND created_at >= %s AND event_data LIKE %s ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared.
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
			$floor,
			$like,
			$limit
		)
	);

	$events = array();
	foreach ( (array) $rows as $row ) {
		$data     = json_decode( (string) $row->event_data, true );
		$data     = is_array( $data ) ? $data : array();
		$events[] = array(
			'id'              => (int) $row->id,
			'blog_id'         => (int) $row->blog_id,
			'event_type'      => (string) $row->event_type,
			'context'         => isset( $data['context'] ) ? (string) $data['context'] : '',
			'error_code'      => isset( $data['error_code'] ) ? (string) $data['error_code'] : '',
			'created_at'      => (string) $row->created_at,
			'outcome'         => (string) ( $data['outcome'] ?? '' ),
			'bounce_type'     => (string) ( $data['bounce_type'] ?? '' ),
			'bounce_subtype'  => (string) ( $data['bounce_subtype'] ?? '' ),
			'diagnostic_code' => (string) ( $data['diagnostic_code'] ?? '' ),
			'outcome_at'      => (string) ( $data['outcome_at'] ?? '' ),
			'message_id'      => (string) ( $data['message_id'] ?? '' ),
		);
	}

	return array(
		'success'        => true,
		'since'          => $since,
		'limit'          => $limit,
		'count'          => count( $events ),
		'retention_days' => EXTRACHILL_ANALYTICS_EMAIL_EVENT_RETENTION_DAYS,
		'events'         => $events,
	);
}
