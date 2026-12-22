<?php
/**
 * Festival Topic Notification Capture.
 *
 * @package ExtraChillCommunity
 */

defined( 'ABSPATH' ) || exit;

/**
 * Community's stable entity-subscription producer identifier.
 */
const EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_PRODUCER    = 'extrachill-community';
const EXTRACHILL_COMMUNITY_FESTIVAL_NOTIFICATION_PRODUCER = 'extrachill-community/festival-topics';
const EXTRACHILL_COMMUNITY_ARTIST_NOTIFICATION_PRODUCER   = 'extrachill-community/artist-topics';
const EXTRACHILL_COMMUNITY_FESTIVAL_TOPIC_NOTIFIED_META   = '_extrachill_community_festival_topic_notified';
const EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META     = '_extrachill_community_artist_topic_notified';

/**
 * How long after publication a topic can still alert subscribers, in seconds.
 *
 * Long enough for automatic classification or an author's follow-up edit to tag
 * the topic, short enough that tagging the archive never sends anything.
 */
const EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_WINDOW = 2 * DAY_IN_SECONDS;

/**
 * Authorize Community to resolve private entity notification recipients.
 *
 * @param bool   $authorized Whether the producer is authorized.
 * @param string $producer   Producer identifier.
 * @return bool
 */
function extrachill_community_authorize_topic_notification_producer( $authorized, $producer ) {
	return $authorized || EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_PRODUCER === $producer;
}
add_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_community_authorize_topic_notification_producer', 10, 2 );

/**
 * Whether a post is a public topic published recently enough to alert subscribers.
 *
 * @param int $topic_id Topic post ID.
 * @return bool
 */
function extrachill_community_topic_can_alert_subscribers( $topic_id ) {
	if ( bbp_get_topic_post_type() !== get_post_type( $topic_id ) || bbp_get_public_status_id() !== get_post_status( $topic_id ) ) {
		return false;
	}

	$published = get_post_timestamp( $topic_id );
	return false !== $published && time() - $published <= EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_WINDOW;
}

/**
 * Notify subscribers when a topic is tagged, whoever or whatever tags it.
 *
 * Topics are often tagged after posting, by an edit or by classification. The
 * handlers' own guards keep this to one alert per topic and taxonomy.
 *
 * @param int    $object_id  Object ID.
 * @param array  $terms      Terms passed to wp_set_object_terms().
 * @param int[]  $tt_ids     Term taxonomy IDs now set.
 * @param string $taxonomy   Taxonomy.
 * @param bool   $append     Whether terms were appended.
 * @param int[]  $old_tt_ids Term taxonomy IDs set before; empty when appending.
 * @return void
 */
function extrachill_community_notify_tagged_topic_subscribers( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
	// Saving a topic again with the same terms is not tagging it.
	if ( ! in_array( $taxonomy, array( 'festival', 'artist' ), true ) || ! array_diff( array_map( 'intval', $tt_ids ), array_map( 'intval', $old_tt_ids ) ) ) {
		return;
	}

	if ( 'festival' === $taxonomy ) {
		extrachill_community_notify_festival_topic_subscribers( $object_id );
	} else {
		extrachill_community_notify_artist_topic_subscribers( $object_id );
	}
}
add_action( 'set_object_terms', 'extrachill_community_notify_tagged_topic_subscribers', 30, 6 );

/**
 * Notify festival subscribers once when a recent topic has festival terms.
 *
 * Runs after a new topic is saved and whenever festival terms are added to a topic.
 *
 * @param int $topic_id Topic post ID.
 * @return void
 */
function extrachill_community_notify_festival_topic_subscribers( $topic_id ) {
	if ( ! function_exists( 'extrachill_users_entity_subscription_recipients' ) || ! function_exists( 'ec_users_notify_with_receipts' ) ) {
		return;
	}

	$topic_id = (int) $topic_id;
	if ( $topic_id <= 0 ) {
		return;
	}
	if ( ! extrachill_community_topic_can_alert_subscribers( $topic_id ) || get_post_meta( $topic_id, EXTRACHILL_COMMUNITY_FESTIVAL_TOPIC_NOTIFIED_META, true ) ) {
		return;
	}

	$terms = get_the_terms( $topic_id, 'festival' );
	if ( empty( $terms ) || is_wp_error( $terms ) ) {
		return;
	}

	$recipients = array();
	foreach ( $terms as $term ) {
		$ids = extrachill_users_entity_subscription_recipients(
			EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_PRODUCER,
			'festival',
			'festival',
			$term->slug,
			'email'
		);

		if ( is_wp_error( $ids ) ) {
			continue;
		}

		$recipients = array_merge( $recipients, $ids );
	}

	$author_id  = (int) get_post_field( 'post_author', $topic_id );
	$recipients = array_values(
		array_diff(
			array_unique( array_map( 'absint', $recipients ) ),
			array( $author_id, 0 )
		)
	);
	// Subscribers who blocked the topic author are not notified.
	$recipients = extrachill_community_filter_member_blocked_recipients( $recipients, $author_id );
	if ( empty( $recipients ) ) {
		return;
	}

	// Claim before delivery so concurrent bbPress hooks cannot duplicate notices.
	// Release the claim only when the receipt explicitly reports a failure.
	if ( ! add_post_meta( $topic_id, EXTRACHILL_COMMUNITY_FESTIVAL_TOPIC_NOTIFIED_META, current_time( 'mysql', true ), true ) ) {
		return;
	}

	$receipt = ec_users_notify_with_receipts(
		$recipients,
		array(
			'actor_id'        => $author_id,
			'type'            => 'festival_discussion',
			'title'           => get_the_title( $topic_id ),
			'link'            => function_exists( 'bbp_get_topic_permalink' ) ? bbp_get_topic_permalink( $topic_id ) : get_permalink( $topic_id ),
			'item_id'         => $topic_id,
			'producer'        => EXTRACHILL_COMMUNITY_FESTIVAL_NOTIFICATION_PRODUCER,
			'idempotency_key' => 'topic:' . $topic_id,
		)
	);

	if ( 0 < $receipt['failed'] ) {
		delete_post_meta( $topic_id, EXTRACHILL_COMMUNITY_FESTIVAL_TOPIC_NOTIFIED_META );
	}
}
add_action( 'bbp_new_topic', 'extrachill_community_notify_festival_topic_subscribers', 30 );

/**
 * Notify artist subscribers once when a recent topic has artist terms.
 *
 * Runs after a new topic is saved and whenever artist terms are added to a topic.
 *
 * @param int $topic_id Topic post ID.
 * @return void
 */
function extrachill_community_notify_artist_topic_subscribers( $topic_id ) {
	if ( ! function_exists( 'extrachill_users_entity_subscription_recipients' ) || ! function_exists( 'ec_users_notify_with_receipts' ) ) {
		return;
	}

	$topic_id = (int) $topic_id;
	if ( $topic_id <= 0 ) {
		return;
	}
	if ( ! extrachill_community_topic_can_alert_subscribers( $topic_id ) || get_post_meta( $topic_id, EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META, true ) ) {
		return;
	}

	$terms = get_the_terms( $topic_id, 'artist' );
	if ( empty( $terms ) || is_wp_error( $terms ) ) {
		return;
	}

	$recipients = array();
	foreach ( $terms as $term ) {
		$ids = extrachill_users_entity_subscription_recipients(
			EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_PRODUCER,
			'artist',
			'artist',
			$term->slug
		);

		if ( is_wp_error( $ids ) ) {
			continue;
		}

		$recipients = array_merge( $recipients, $ids );
	}

	$author_id  = (int) get_post_field( 'post_author', $topic_id );
	$recipients = array_values(
		array_diff(
			array_unique( array_map( 'absint', $recipients ) ),
			array( $author_id, 0 )
		)
	);
	// Subscribers who blocked the topic author are not notified.
	$recipients = extrachill_community_filter_member_blocked_recipients( $recipients, $author_id );
	if ( empty( $recipients ) ) {
		return;
	}

	// Claim before delivery so concurrent bbPress hooks cannot duplicate notices.
	// Release the claim only when the receipt explicitly reports a failure.
	if ( ! add_post_meta( $topic_id, EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META, current_time( 'mysql', true ), true ) ) {
		return;
	}

	$receipt = ec_users_notify_with_receipts(
		$recipients,
		array(
			'actor_id'        => $author_id,
			'type'            => 'artist_discussion',
			'title'           => get_the_title( $topic_id ),
			'link'            => function_exists( 'bbp_get_topic_permalink' ) ? bbp_get_topic_permalink( $topic_id ) : get_permalink( $topic_id ),
			'item_id'         => $topic_id,
			'producer'        => EXTRACHILL_COMMUNITY_ARTIST_NOTIFICATION_PRODUCER,
			'idempotency_key' => 'topic:' . $topic_id,
		)
	);

	if ( 0 < $receipt['failed'] ) {
		delete_post_meta( $topic_id, EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META );
	}
}
add_action( 'bbp_new_topic', 'extrachill_community_notify_artist_topic_subscribers', 30 );
