<?php
/**
 * Subscription Notification Capture
 *
 * Bridges bbPress topic subscriptions into the Extra Chill notification system.
 *
 * - Auto-subscribes a reply author to the topic (gated on the user preference
 *   provided by extrachill-users), unless the reply form offered the choice.
 * - Notifies all other topic subscribers when a new reply lands through the
 *   receipt-aware network notification service.
 * - Disables bbPress's parallel subscription emails so all email flows through
 *   the existing extrachill-users digest sweep.
 *
 * @package ExtraChillCommunity
 */

if ( ! defined('ABSPATH') ) {
	exit;
}

/**
 * Whether the submitted reply form showed the subscription checkbox.
 *
 * An unticked checkbox is absent from POST, so the form sends a hidden field
 * alongside it. Replies from the app, REST or abilities never carry the field.
 *
 * @return bool
 */
function extrachill_community_reply_subscription_offered() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; bbPress verifies the reply form nonce before saving.
	return isset( $_POST['bbp_topic_subscription_offered'] );
}

/**
 * Whether the reply form's subscription checkbox starts ticked.
 *
 * A new reply starts ticked when the member's Auto-subscribe setting is on or
 * they already follow the topic. A form shown again after an error keeps the
 * submitted choice, and an edit shows the reply author's current subscription.
 *
 * @return bool
 */
function extrachill_community_reply_form_subscribed() {
	if ( bbp_is_reply_form_post_request() && extrachill_community_reply_subscription_offered() ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Redisplays the submitted choice; nothing is saved.
		return ! empty( $_POST['bbp_topic_subscription'] );
	}

	$topic_id = bbp_get_topic_id();

	if ( bbp_is_reply_edit() ) {
		return bbp_is_user_subscribed( bbp_get_reply_author_id(), $topic_id );
	}

	$user_id = bbp_get_current_user_id();

	return ( function_exists( 'ec_users_auto_subscribe_enabled' ) && ec_users_auto_subscribe_enabled( $user_id ) )
		|| bbp_is_user_subscribed( $user_id, $topic_id );
}

/**
 * Capture subscription notifications on a new reply.
 *
 * Runs at priority 11 on `bbp_new_reply`, between the reply-capture handler
 * (priority 10) and the mention-capture handler (priority 12).
 *
 * - Leaves the reply author's subscription alone when the reply form offered the
 *   checkbox: bbPress's `bbp_update_reply_subscription` (priority 10) has already
 *   applied it.
 * - Otherwise auto-subscribes the reply author to the topic when the
 *   `ec_users_auto_subscribe_enabled` preference is ON (default ON). bbPress's
 *   `bbp_add_user_subscription` has an internal duplicate guard, so the call is
 *   safe to repeat.
 * - Notifies every topic subscriber except the topic author (already covered by
 *   the `reply` notification in capture-replies.php) and the reply author
 *   (mirrors bbPress's own recipient shaping in bbp_notify_topic_subscribers).
 *
 * @param int   $reply_id       Reply post ID.
 * @param int   $topic_id       Topic post ID.
 * @param int   $forum_id       Forum ID.
 * @param array $anonymous_data Anonymous user data.
 * @param int   $reply_author   Reply author user ID.
 */
function extrachill_capture_subscription_notifications( $reply_id, $topic_id, $forum_id, $anonymous_data, $reply_author ) {
	if ( ! function_exists( 'ec_users_notify_with_receipts' ) ) {
		return;
	}

	// Bail if bbPress subscriptions are disabled site-wide.
	if ( ! function_exists( 'bbp_is_subscriptions_active' ) || ! bbp_is_subscriptions_active() ) {
		return;
	}

	$reply_id     = (int) $reply_id;
	$topic_id     = (int) $topic_id;
	$reply_author = (int) $reply_author;

	if ( ! $reply_id || ! $topic_id || ! $reply_author ) {
		return;
	}

	// Auto-subscribe the reply author when the preference is enabled, unless they
	// made the choice on the reply form. Default is ON once extrachill-users
	// ships the getter; before then the guard skips.
	if ( ! extrachill_community_reply_subscription_offered() && function_exists( 'ec_users_auto_subscribe_enabled' ) && ec_users_auto_subscribe_enabled( $reply_author ) ) {
		bbp_add_user_subscription( $reply_author, $topic_id );
	}

	// Recipients: topic subscribers minus the topic author (already gets the
	// `reply` notification from capture-replies.php) and the reply author
	// (mirrors bbPress's own recipient shaping in bbp_notify_topic_subscribers).
	$topic_author = (int) get_post_field( 'post_author', $topic_id );

	$subscribers = bbp_get_subscribers( $topic_id );
	if ( empty( $subscribers ) ) {
		return;
	}

	$excluded   = array( $reply_author, $topic_author );
	$recipients = array();

	foreach ( $subscribers as $subscriber_id ) {
		$subscriber_id = (int) $subscriber_id;

		if ( $subscriber_id <= 0 ) {
			continue;
		}

		if ( in_array( $subscriber_id, $excluded, true ) ) {
			continue;
		}

		$recipients[] = $subscriber_id;
	}

	// Subscribers who blocked the reply author are not notified.
	$recipients = extrachill_community_filter_member_blocked_recipients( $recipients, $reply_author );

	if ( empty( $recipients ) ) {
		return;
	}

	$topic_title = get_the_title( $topic_id );
	$reply_link  = bbp_get_reply_url( $reply_id );

	ec_users_notify_with_receipts(
		$recipients,
		array(
			'actor_id'        => $reply_author,
			'type'            => 'subscription',
			'title'           => $topic_title,
			'link'            => $reply_link,
			'item_id'         => $topic_id,
			'producer'        => 'extrachill-community/topic-subscriptions',
			'idempotency_key' => 'reply:' . $reply_id,
		)
	);
}

// Hook into bbPress actions (priority 11 - between reply@10 and mention@12).
add_action( 'bbp_new_reply', 'extrachill_capture_subscription_notifications', 11, 5 );

/**
 * Disable bbPress's native subscription/forum emails.
 *
 * Ensures all notification email flows exclusively through the
 * extrachill-users digest sweep, which is type-agnostic and picks up the new
 * `subscription` notification type automatically.
 *
 * bbPress registers its `bbp_notify_*` callbacks at priority 11 during plugin
 * load. Running the removal on `bbp_init` (priority 99) guarantees it executes
 * after registration, and well before any `bbp_new_reply`/`bbp_new_topic` fire
 * on a front-end POST request.
 */
function extrachill_community_disable_bbp_subscription_emails() {
	remove_action( 'bbp_new_reply', 'bbp_notify_topic_subscribers', 11 );
	remove_action( 'bbp_new_topic', 'bbp_notify_forum_subscribers', 11 );
}
add_action( 'bbp_init', 'extrachill_community_disable_bbp_subscription_emails', 99 );
