<?php
/**
 * Network entity subscription service.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/db.php';

/**
 * Ensure the network table exists after upgrades.
 *
 * @return void
 */
function extrachill_users_maybe_install_entity_subscriptions_table(): void {

	if ( EXTRACHILL_USERS_ENTITY_SUBSCRIPTIONS_SCHEMA_VERSION === (string) get_site_option( 'extrachill_users_entity_subscriptions_schema_version', '' ) ) {
		return;
	}

	extrachill_users_install_entity_subscriptions_table();
	update_site_option( 'extrachill_users_entity_subscriptions_schema_version', EXTRACHILL_USERS_ENTITY_SUBSCRIPTIONS_SCHEMA_VERSION );
}
add_action( 'init', 'extrachill_users_maybe_install_entity_subscriptions_table' );

/**
 * Normalize and validate an entity identity.
 *
 * Feature plugins register their bounded entity/taxonomy pairs without
 * changing this generic persistence layer.
 *
 * @param string $entity_type Entity type.
 * @param string $taxonomy Taxonomy.
 * @param string $slug Entity slug.
 * @return array|WP_Error
 */
function extrachill_users_normalize_entity_subscription( $entity_type, $taxonomy, $slug ) {

	$entity_type       = sanitize_key( $entity_type );
	$taxonomy          = sanitize_key( $taxonomy );
	$slug              = sanitize_title( $slug );
	$entities          = apply_filters(
		'extrachill_users_entity_subscription_entities',
		array()
	);
	$definition        = $entities[ $entity_type ] ?? null;
	$expected_taxonomy = is_array( $definition ) ? sanitize_key( $definition['taxonomy'] ?? '' ) : sanitize_key( $definition );

	if ( '' === $entity_type || '' === $taxonomy || '' === $slug || '' === $expected_taxonomy || $taxonomy !== $expected_taxonomy ) {
		return new WP_Error( 'invalid_entity_subscription', __( 'A supported entity type, taxonomy, and slug are required.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	return array(
		'entity_type' => $entity_type,
		'taxonomy'    => $taxonomy,
		'slug'        => $slug,
	);
}

/**
 * Determine whether an identity uses the account notification-email preference.
 *
 * Feature-owned purpose identities may opt out without the generic layer
 * knowing which product registered them.
 *
 * @param string $entity_type Entity type.
 * @return bool
 */
function extrachill_users_entity_subscription_uses_notification_email_preference( $entity_type ): bool {
	$entity_type = sanitize_key( $entity_type );
	$entities    = apply_filters(
		'extrachill_users_entity_subscription_entities',
		array()
	);
	$definition  = $entities[ $entity_type ] ?? null;

	return ! is_array( $definition ) || ! array_key_exists( 'uses_notification_email_preference', $definition ) || (bool) $definition['uses_notification_email_preference'];
}

/**
 * Subscribe a user to a canonical entity.
 *
 * @param int    $user_id User ID.
 * @param string $entity_type Entity type.
 * @param string $taxonomy Taxonomy.
 * @param string $slug Entity slug.
 * @return array|WP_Error
 */
function extrachill_users_subscribe_to_entity( $user_id, $entity_type, $taxonomy, $slug ) {

	global $wpdb;

	$user_id = absint( $user_id );
	$entity  = extrachill_users_normalize_entity_subscription( $entity_type, $taxonomy, $slug );
	if ( is_wp_error( $entity ) ) {
		return $entity;
	}
	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		return new WP_Error( 'user_not_found', __( 'User not found.', 'extrachill-users' ), array( 'status' => 404 ) );
	}

	$table    = extrachill_users_entity_subscriptions_table_name();
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$table} (user_id, entity_type, taxonomy, entity_slug, created_at) VALUES (%d, %s, %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$user_id,
			$entity['entity_type'],
			$entity['taxonomy'],
			$entity['slug'],
			current_time( 'mysql', true )
		)
	);
	if ( false === $inserted ) {
		return new WP_Error( 'entity_subscription_insert_failed', __( 'The subscription could not be saved.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	if ( 1 === (int) $inserted ) {
		/**
		 * Fires when a subscription row is newly created.
		 *
		 * Does not fire for an already-existing subscription (INSERT IGNORE
		 * affected zero rows), so listeners can count real opt-ins without
		 * double counting replays. The entity's owning plugin decides what,
		 * if anything, to record.
		 *
		 * @param int   $user_id Subscriber.
		 * @param array $entity  Normalized entity: entity_type, taxonomy, slug.
		 */
		do_action( 'extrachill_users_entity_subscription_created', $user_id, $entity );
	}

	return array_merge( $entity, array( 'subscribed' => true ) );
}

/**
 * Unsubscribe a user from a canonical entity.
 *
 * @param int    $user_id User ID.
 * @param string $entity_type Entity type.
 * @param string $taxonomy Taxonomy.
 * @param string $slug Entity slug.
 * @return array|WP_Error
 */
function extrachill_users_unsubscribe_from_entity( $user_id, $entity_type, $taxonomy, $slug ) {

	global $wpdb;

	$user_id = absint( $user_id );
	$entity  = extrachill_users_normalize_entity_subscription( $entity_type, $taxonomy, $slug );
	if ( is_wp_error( $entity ) ) {
		return $entity;
	}
	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		return new WP_Error( 'user_not_found', __( 'User not found.', 'extrachill-users' ), array( 'status' => 404 ) );
	}

	$table   = extrachill_users_entity_subscriptions_table_name();
	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table} WHERE user_id = %d AND entity_type = %s AND taxonomy = %s AND entity_slug = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$user_id,
			$entity['entity_type'],
			$entity['taxonomy'],
			$entity['slug']
		)
	);
	if ( false === $deleted ) {
		return new WP_Error( 'entity_subscription_delete_failed', __( 'The subscription could not be removed.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	return array_merge( $entity, array( 'subscribed' => false ) );
}

/**
 * Get one user's subscription status.
 *
 * @param int    $user_id User ID.
 * @param string $entity_type Entity type.
 * @param string $taxonomy Taxonomy.
 * @param string $slug Entity slug.
 * @return array|WP_Error
 */
function extrachill_users_entity_subscription_status( $user_id, $entity_type, $taxonomy, $slug ) {

	global $wpdb;

	$user_id = absint( $user_id );
	$entity  = extrachill_users_normalize_entity_subscription( $entity_type, $taxonomy, $slug );
	if ( is_wp_error( $entity ) ) {
		return $entity;
	}

	$table      = extrachill_users_entity_subscriptions_table_name();
	$subscribed = $user_id && (bool) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE user_id = %d AND entity_type = %s AND taxonomy = %s AND entity_slug = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$user_id,
			$entity['entity_type'],
			$entity['taxonomy'],
			$entity['slug']
		)
	);

	return array_merge( $entity, array( 'subscribed' => $subscribed ) );
}

/**
 * List one user's canonical entity subscription identities.
 *
 * @param int $user_id User ID.
 * @param int $page Page number.
 * @param int $per_page Results per page, capped at 100.
 * @return array|WP_Error
 */
function extrachill_users_list_entity_subscriptions( $user_id, $page = 1, $per_page = 50 ) {
	global $wpdb;

	$user_id  = absint( $user_id );
	$page     = max( 1, absint( $page ) );
	$per_page = max( 1, min( 100, absint( $per_page ) ) );
	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		return new WP_Error( 'user_not_found', __( 'User not found.', 'extrachill-users' ), array( 'status' => 404 ) );
	}

	$table  = extrachill_users_entity_subscriptions_table_name();
	$offset = ( $page - 1 ) * $per_page;
	$rows   = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT entity_type, taxonomy, entity_slug FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$user_id,
			$per_page,
			$offset
		),
		ARRAY_A
	);
	if ( ! is_array( $rows ) ) {
		return new WP_Error( 'entity_subscriptions_read_failed', __( 'The subscriptions could not be loaded.', 'extrachill-users' ), array( 'status' => 500 ) );
	}
	$total = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$user_id
		)
	);

	return array(
		'subscriptions' => array_map(
			static function ( array $row ): array {
				return array(
					'entity_type' => $row['entity_type'],
					'taxonomy'    => $row['taxonomy'],
					'slug'        => $row['entity_slug'],
				);
			},
			$rows
		),
		'page'          => $page,
		'per_page'      => $per_page,
		'total'         => $total,
		'total_pages'   => (int) ceil( $total / $per_page ),
	);
}

/**
 * Resolve recipients for an authorized producer without exposing an audience.
 *
 * Producers must opt in through the authorization filter with their own stable
 * identifier. The result is intentionally only a de-duplicated ID list.
 *
 * @param string $producer Producer identifier.
 * @param string $entity_type Entity type.
 * @param string $taxonomy Taxonomy.
 * @param string $slug Entity slug.
 * @param string $delivery Delivery channel: notification or email.
 * @return int[]|WP_Error
 */
function extrachill_users_entity_subscription_recipients( $producer, $entity_type, $taxonomy, $slug, $delivery = 'notification' ) {

	global $wpdb;

	$producer = sanitize_key( $producer );
	$delivery = sanitize_key( $delivery );
	$entity   = extrachill_users_normalize_entity_subscription( $entity_type, $taxonomy, $slug );
	if ( is_wp_error( $entity ) ) {
		return $entity;
	}
	if ( '' === $producer || ! apply_filters( 'extrachill_users_entity_subscription_producer_authorized', false, $producer, $entity, $delivery ) ) {
		return new WP_Error( 'entity_subscription_producer_forbidden', __( 'This producer is not authorized to resolve entity subscription recipients.', 'extrachill-users' ), array( 'status' => 403 ) );
	}
	if ( ! in_array( $delivery, array( 'notification', 'email' ), true ) ) {
		return new WP_Error( 'invalid_entity_subscription_delivery', __( 'Unsupported notification delivery.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$table = extrachill_users_entity_subscriptions_table_name();
	$ids   = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT user_id FROM {$table} WHERE entity_type = %s AND taxonomy = %s AND entity_slug = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$entity['entity_type'],
			$entity['taxonomy'],
			$entity['slug']
		)
	);
	$ids   = array_values( array_unique( array_map( 'absint', $ids ) ) );

	if ( 'email' === $delivery && extrachill_users_entity_subscription_uses_notification_email_preference( $entity['entity_type'] ) && function_exists( 'ec_users_notification_emails_enabled' ) ) {
		$ids = array_values( array_filter( $ids, 'ec_users_notification_emails_enabled' ) );
	}

	return $ids;
}

/**
 * List the distinct entity slugs that have at least one subscriber.
 *
 * Lets an authorized producer walk only the entities with an audience (for
 * example the venues someone subscribed to) instead of scanning every term
 * in a large taxonomy. Like recipient resolution, the producer must opt in
 * through `extrachill_users_entity_subscription_producer_authorized`; the
 * authorization sees the entity identity without a slug.
 *
 * @param string $producer    Producer identifier.
 * @param string $entity_type Entity type.
 * @param string $taxonomy    Taxonomy.
 * @return string[]|WP_Error Sorted, de-duplicated slugs.
 */
function extrachill_users_entity_subscription_slugs( $producer, $entity_type, $taxonomy ) {
	global $wpdb;

	$producer    = sanitize_key( $producer );
	$entity_type = sanitize_key( $entity_type );
	$taxonomy    = sanitize_key( $taxonomy );
	$entities    = apply_filters( 'extrachill_users_entity_subscription_entities', array() );
	$definition  = $entities[ $entity_type ] ?? null;
	$expected    = is_array( $definition ) ? sanitize_key( $definition['taxonomy'] ?? '' ) : sanitize_key( $definition );
	if ( '' === $entity_type || '' === $taxonomy || '' === $expected || $taxonomy !== $expected ) {
		return new WP_Error( 'invalid_entity_subscription', __( 'A supported entity type and taxonomy are required.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$entity = array(
		'entity_type' => $entity_type,
		'taxonomy'    => $taxonomy,
		'slug'        => '',
	);
	if ( '' === $producer || ! apply_filters( 'extrachill_users_entity_subscription_producer_authorized', false, $producer, $entity, 'notification' ) ) {
		return new WP_Error( 'entity_subscription_producer_forbidden', __( 'This producer is not authorized to resolve entity subscription recipients.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	$table = extrachill_users_entity_subscriptions_table_name();
	$slugs = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT entity_slug FROM {$table} WHERE entity_type = %s AND taxonomy = %s ORDER BY entity_slug ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$entity_type,
			$taxonomy
		)
	);
	if ( ! is_array( $slugs ) ) {
		return new WP_Error( 'entity_subscriptions_read_failed', __( 'The subscriptions could not be loaded.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	return array_values( array_unique( array_filter( array_map( 'sanitize_title', $slugs ) ) ) );
}

/**
 * Count subscribers per entity slug without exposing an audience.
 *
 * Aggregate demand reader for an authorized producer: returns only
 * slug => subscriber counts (distinct users), never user IDs. Validation and
 * producer authorization mirror extrachill_users_entity_subscription_slugs();
 * the authorization sees the entity identity without a slug and the
 * `notification` delivery channel.
 *
 * When `$since` is given (a UTC MySQL datetime string or a Unix timestamp),
 * `new` holds the per-slug count of subscription rows created at or after it.
 * Without `$since`, `new` is an empty map.
 *
 * @param string          $producer    Producer identifier.
 * @param string          $entity_type Entity type.
 * @param string          $taxonomy    Taxonomy.
 * @param string|int|null $since       Optional UTC lower bound for new subscriptions.
 * @return array{total:array<string,int>,new:array<string,int>}|WP_Error Slug-sorted counts.
 */
function extrachill_users_entity_subscription_counts( $producer, $entity_type, $taxonomy, $since = null ) {
	global $wpdb;

	$producer    = sanitize_key( $producer );
	$entity_type = sanitize_key( $entity_type );
	$taxonomy    = sanitize_key( $taxonomy );
	$entities    = apply_filters( 'extrachill_users_entity_subscription_entities', array() );
	$definition  = $entities[ $entity_type ] ?? null;
	$expected    = is_array( $definition ) ? sanitize_key( $definition['taxonomy'] ?? '' ) : sanitize_key( $definition );
	if ( '' === $entity_type || '' === $taxonomy || '' === $expected || $taxonomy !== $expected ) {
		return new WP_Error( 'invalid_entity_subscription', __( 'A supported entity type and taxonomy are required.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$entity = array(
		'entity_type' => $entity_type,
		'taxonomy'    => $taxonomy,
		'slug'        => '',
	);
	if ( '' === $producer || ! apply_filters( 'extrachill_users_entity_subscription_producer_authorized', false, $producer, $entity, 'notification' ) ) {
		return new WP_Error( 'entity_subscription_producer_forbidden', __( 'This producer is not authorized to read entity subscription counts.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	$since_mysql = null;
	if ( null !== $since && '' !== $since ) {
		$since_mysql = extrachill_users_entity_subscription_normalize_since( $since );
		if ( null === $since_mysql ) {
			return new WP_Error( 'invalid_entity_subscription_since', __( 'The since value must be a UTC datetime or timestamp.', 'extrachill-users' ), array( 'status' => 400 ) );
		}
	}

	$table = extrachill_users_entity_subscriptions_table_name();
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT entity_slug, COUNT(DISTINCT user_id) AS subscribers FROM {$table} WHERE entity_type = %s AND taxonomy = %s GROUP BY entity_slug ORDER BY entity_slug ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
			$entity_type,
			$taxonomy
		),
		ARRAY_A
	);
	if ( ! is_array( $rows ) ) {
		return new WP_Error( 'entity_subscriptions_read_failed', __( 'The subscriptions could not be loaded.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	$new_rows = array();
	if ( null !== $since_mysql ) {
		$new_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT entity_slug, COUNT(DISTINCT user_id) AS subscribers FROM {$table} WHERE entity_type = %s AND taxonomy = %s AND created_at >= %s GROUP BY entity_slug ORDER BY entity_slug ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table helper.
				$entity_type,
				$taxonomy,
				$since_mysql
			),
			ARRAY_A
		);
		if ( ! is_array( $new_rows ) ) {
			return new WP_Error( 'entity_subscriptions_read_failed', __( 'The subscriptions could not be loaded.', 'extrachill-users' ), array( 'status' => 500 ) );
		}
	}

	return array(
		'total' => extrachill_users_entity_subscription_count_map( $rows ),
		'new'   => extrachill_users_entity_subscription_count_map( $new_rows ),
	);
}

/**
 * Normalize a `since` bound to a UTC MySQL datetime.
 *
 * @param mixed $since UTC MySQL datetime string or Unix timestamp; any other type is rejected.
 * @return string|null Null when the value cannot be parsed.
 */
function extrachill_users_entity_subscription_normalize_since( $since ): ?string {
	if ( is_int( $since ) || ( is_string( $since ) && ctype_digit( $since ) ) ) {
		return gmdate( 'Y-m-d H:i:s', (int) $since );
	}
	if ( ! is_string( $since ) ) {
		return null;
	}

	try {
		$date = new DateTimeImmutable( $since, new DateTimeZone( 'UTC' ) );
	} catch ( Exception $e ) {
		return null;
	}

	return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

/**
 * Reduce grouped count rows to a slug-sorted slug => count map.
 *
 * @param array<int, array<string, mixed>> $rows Rows with entity_slug and subscribers.
 * @return array<string, int>
 */
function extrachill_users_entity_subscription_count_map( array $rows ): array {
	$counts = array();
	foreach ( $rows as $row ) {
		$slug = sanitize_title( (string) ( $row['entity_slug'] ?? '' ) );
		if ( '' === $slug ) {
			continue;
		}
		$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + (int) ( $row['subscribers'] ?? 0 );
	}
	ksort( $counts, SORT_STRING );

	return $counts;
}
