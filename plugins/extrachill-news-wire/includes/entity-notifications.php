<?php
/**
 * News Wire entity-subscription notifications.
 *
 * @package ExtraChillNewsWire
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/core/post-types.php';

// Receipt producer ID, not a post type. Keep it so retries deduplicate against existing receipts.
const EC_NEWS_WIRE_NOTIFICATION_PRODUCER         = 'festival_wire';
const EC_NEWS_WIRE_NOTIFICATION_SENT_META        = '_ec_news_wire_notification_sent';
const EC_NEWS_WIRE_LEGACY_NOTIFICATION_SENT_META = '_ec_news_wire_festival_notification_sent';

// Artist subscriptions are not registered in the Users entity service (see #2748).
const EC_NEWS_WIRE_NOTIFICATION_ENTITIES = array( 'festival' => 'festival' );

/**
 * Register the entity identities used on the Wire site with Extra Chill Users.
 *
 * @param array $entities Registered entity definitions.
 * @return array Registered entity definitions.
 */
function ec_news_wire_register_notification_entities( $entities ) {
	return $entities + EC_NEWS_WIRE_NOTIFICATION_ENTITIES;
}
add_filter( 'extrachill_users_entity_subscription_entities', 'ec_news_wire_register_notification_entities' );

/**
 * Authorize this plugin to resolve entity subscription recipients.
 *
 * @param bool   $authorized Whether a previous producer authorized the request.
 * @param string $producer   Producer identifier.
 * @return bool Whether the producer is authorized.
 */
function ec_news_wire_authorize_notification_producer( $authorized, $producer ) {
	return $authorized || EC_NEWS_WIRE_NOTIFICATION_PRODUCER === $producer;
}
add_filter( 'extrachill_users_entity_subscription_producer_authorized', 'ec_news_wire_authorize_notification_producer', 10, 2 );

/**
 * Notify entity subscribers when a News Wire post first publishes.
 *
 * @param string   $new_status New post status.
 * @param string   $old_status Previous post status.
 * @param \WP_Post $post       Published post.
 * @return void
 */
function ec_news_wire_notify_entity_subscribers_on_publish( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status || ! ec_news_wire_is_wire_post_type( $post->post_type ) ) {
		return;
	}

	if ( metadata_exists( 'post', $post->ID, EC_NEWS_WIRE_NOTIFICATION_SENT_META ) || metadata_exists( 'post', $post->ID, EC_NEWS_WIRE_LEGACY_NOTIFICATION_SENT_META ) ) {
		return;
	}

	if ( ! function_exists( 'extrachill_users_entity_subscription_recipients' ) || ! function_exists( 'ec_users_notify_with_receipts' ) ) {
		return;
	}

	$entities = array();
	foreach ( EC_NEWS_WIRE_NOTIFICATION_ENTITIES as $entity_type => $taxonomy ) {
		$slugs = wp_get_post_terms( $post->ID, $taxonomy, array( 'fields' => 'slugs' ) );
		if ( ! is_wp_error( $slugs ) && $slugs ) {
			$entities[ $entity_type ] = $slugs;
		}
	}

	// Claim the publication before delivery; receipts also deduplicate concurrent sends.
	if ( ! $entities || ! add_post_meta( $post->ID, EC_NEWS_WIRE_NOTIFICATION_SENT_META, 1, true ) ) {
		return;
	}

	$recipient_ids = array();
	foreach ( $entities as $entity_type => $slugs ) {
		foreach ( $slugs as $slug ) {
			$recipients = extrachill_users_entity_subscription_recipients(
				EC_NEWS_WIRE_NOTIFICATION_PRODUCER,
				$entity_type,
				EC_NEWS_WIRE_NOTIFICATION_ENTITIES[ $entity_type ],
				$slug
			);

			if ( ! is_wp_error( $recipients ) ) {
				$recipient_ids = array_merge( $recipient_ids, $recipients );
			}
		}
	}

	$recipient_ids = array_values( array_unique( array_filter( $recipient_ids ) ) );
	if ( ! $recipient_ids ) {
		return;
	}

	$receipt = ec_users_notify_with_receipts(
		$recipient_ids,
		array(
			'actor_id'        => (int) $post->post_author,
			'type'            => 'news_wire_update',
			'title'           => sprintf(
				/* translators: %s: News Wire post title. */
				__( 'News Wire update: %s', 'extrachill' ),
				get_the_title( $post->ID )
			),
			'link'            => get_permalink( $post ),
			'item_id'         => $post->ID,
			'producer'        => EC_NEWS_WIRE_NOTIFICATION_PRODUCER,
			'idempotency_key' => 'post:' . (int) $post->ID,
		)
	);

	if ( 0 < $receipt['failed'] ) {
		delete_post_meta( $post->ID, EC_NEWS_WIRE_NOTIFICATION_SENT_META );
	}
}
add_action( 'transition_post_status', 'ec_news_wire_notify_entity_subscribers_on_publish', 10, 3 );
