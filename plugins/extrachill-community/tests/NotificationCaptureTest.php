<?php
/**
 * Community notification producers: receipt identities, recipients and member blocks.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Fires the real bbPress hooks and reads the stored notification rows. */
class NotificationCaptureTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	/** @var int Topic author. */
	private int $author;

	/** @var int Member whose activity notifies others. */
	private int $actor;

	/** @var int Subscriber. */
	private int $carol;

	/** @var int Subscriber. */
	private int $dave;

	/** @var int Forum ID. */
	private int $forum;

	/** @var int Topic by the topic author. */
	private int $topic;

	/** Create the members and a followed topic. */
	public function set_up(): void {
		$this->set_up_community_site();
		// Registered in production by News Wire, which is not part of this suite.
		add_filter(
			'extrachill_users_entity_subscription_entities',
			static fn( array $entities ) => $entities + array(
				'artist'   => 'artist',
				'festival' => 'festival',
			)
		);
		$this->author = $this->member( 'Topic Author' );
		$this->actor  = $this->member( 'Actor' );
		$this->carol  = $this->member( 'Carol' );
		$this->dave   = $this->member( 'Dave' );
		$this->forum  = $this->create_forum();
		$this->topic  = $this->create_topic( $this->forum, array( 'post_author' => $this->author ) );
		foreach ( array( $this->author, $this->carol, $this->dave ) as $user_id ) {
			bbp_add_user_subscription( $user_id, $this->topic );
		}
		$this->clear_notifications();
	}

	/** Reply, subscription and mention rows carry stable receipt identities. */
	public function test_reply_receipts(): void {
		$this->assertFalse( bbp_is_user_subscribed( $this->actor, $this->topic ) );
		$reply = $this->publish_reply( $this->actor, 'Thanks all' );

		$this->assertRow( $this->notifications( 'reply' ), $this->author, $this->topic, 'extrachill-community/replies', 'reply:' . $reply, bbp_get_reply_url( $reply ) );
		$this->assertSame( $this->sorted( $this->carol, $this->dave ), $this->notified( 'subscription' ) );
		$this->assertRow( array_slice( $this->notifications( 'subscription' ), 0, 1 ), null, $this->topic, 'extrachill-community/topic-subscriptions', 'reply:' . $reply, bbp_get_reply_url( $reply ) );
		$this->assertTrue( bbp_is_user_subscribed( $this->actor, $this->topic ), 'Repliers follow the topic by default.' );
		$this->assertSame( array(), $this->notified( 'mention' ) );
	}

	/** Replying to or mentioning yourself notifies nobody. */
	public function test_own_activity_does_not_notify_the_author(): void {
		$this->publish_reply( $this->author, '@topic-author noting this' );
		$this->assertSame( array(), $this->notified( 'reply' ) );
		$this->assertSame( array(), $this->notified( 'mention' ) );
	}

	/** A mention of the topic author replaces the reply notice for the same reply. */
	public function test_mention_replaces_reply_notice(): void {
		$reply = $this->publish_reply( $this->actor, '@topic-author thanks' );
		$this->assertRow( $this->notifications( 'mention' ), $this->author, $reply, 'extrachill-community/mentions', 'content:' . $reply, bbp_get_reply_url( $reply ) );
		$this->assertSame( array(), $this->notified( 'reply' ) );
	}

	/** Mentions in a new topic use the topic as their context. */
	public function test_topic_mention_receipt(): void {
		$topic = $this->publish_topic( '@topic-author welcome' );
		$this->assertRow( $this->notifications( 'mention' ), $this->author, $topic, 'extrachill-community/mentions', 'content:' . $topic, get_permalink( $topic ) );
	}

	/** Festival and artist topics notify each subscriber once and never the author. */
	public function test_entity_topic_receipts(): void {
		$this->follow( 'festival', $this->actor, $this->carol );
		$this->follow( 'artist', $this->actor, $this->dave );
		$topic = $this->publish_topic( 'Lineup talk', array( 'festival', 'artist' ) );

		$this->assertRow( $this->notifications( 'festival_discussion' ), $this->carol, $topic, 'extrachill-community/festival-topics', 'topic:' . $topic, bbp_get_topic_permalink( $topic ) );
		$this->assertRow( $this->notifications( 'artist_discussion' ), $this->dave, $topic, 'extrachill-community/artist-topics', 'topic:' . $topic, bbp_get_topic_permalink( $topic ) );
		$this->assertNotEmpty( get_post_meta( $topic, EXTRACHILL_COMMUNITY_FESTIVAL_TOPIC_NOTIFIED_META, true ) );
		$this->assertNotEmpty( get_post_meta( $topic, EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META, true ) );
	}

	/** A failed delivery releases the topic's claim so it can be retried. */
	public function test_failed_receipt_releases_the_claim(): void {
		global $wpdb;
		$this->follow( 'artist', $this->dave );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A subscription left behind by a removed account.
			extrachill_users_entity_subscriptions_table_name(),
			array(
				'user_id'     => 999999,
				'entity_type' => 'artist',
				'taxonomy'    => 'artist',
				'entity_slug' => 'artist-slug',
				'created_at'  => current_time( 'mysql', true ),
			)
		);
		$topic = $this->publish_topic( 'Tour news', array( 'artist' ) );
		$this->assertSame( array( $this->dave ), $this->notified( 'artist_discussion' ) );
		$this->assertFalse( metadata_exists( 'post', $topic, EXTRACHILL_COMMUNITY_ARTIST_TOPIC_NOTIFIED_META ) );
	}

	/** The recipient filter drops blockers and preserves order and duplicates. */
	public function test_recipient_filter(): void {
		extrachill_community_set_member_blocked_ids( $this->carol, array( $this->actor ) );
		$ids = array( $this->author, $this->carol, $this->dave, $this->author );
		$this->assertSame( array( $this->author, $this->dave, $this->author ), extrachill_community_filter_member_blocked_recipients( $ids, $this->actor ) );
		$this->assertSame( $ids, extrachill_community_filter_member_blocked_recipients( $ids, 999999 ) );
	}

	/** Members who blocked the replier get nothing from that reply; unblocking restores it. */
	public function test_blocks_suppress_reply_activity(): void {
		$this->publish_reply( $this->actor, '@carol @dave hello' );
		$this->assertSame( array( $this->author ), $this->notified( 'reply' ) );
		$this->assertSame( $this->sorted( $this->carol, $this->dave ), $this->notified( 'subscription' ) );
		$this->assertSame( $this->sorted( $this->carol, $this->dave ), $this->notified( 'mention' ) );

		extrachill_community_set_member_blocked_ids( $this->author, array( $this->actor ) );
		extrachill_community_set_member_blocked_ids( $this->carol, array( 99, $this->actor ) );
		$this->clear_notifications();
		$this->publish_reply( $this->actor, '@topic-author @carol @dave thanks' );
		$this->assertSame( array(), $this->notified( 'reply' ) );
		$this->assertSame( array( $this->dave ), $this->notified( 'subscription' ) );
		$this->assertSame( array( $this->dave ), $this->notified( 'mention' ) );

		extrachill_community_set_member_blocked_ids( $this->author, array() );
		extrachill_community_set_member_blocked_ids( $this->carol, array() );
		$this->clear_notifications();
		$this->publish_reply( $this->actor, 'No mentions this time' );
		$this->assertSame( array( $this->author ), $this->notified( 'reply' ) );
		$this->publish_reply( $this->actor, '@topic-author @carol @dave thanks' );
		$this->assertSame( $this->sorted( $this->author, $this->carol, $this->dave ), $this->notified( 'mention' ) );
	}

	/** Topic mentions and entity subscriptions honor blocks of the topic author. */
	public function test_blocks_suppress_topic_activity(): void {
		$this->follow( 'festival', $this->author, $this->carol, $this->dave );
		$this->follow( 'artist', $this->author, $this->carol, $this->dave );
		extrachill_community_set_member_blocked_ids( $this->carol, array( $this->actor ) );
		extrachill_community_set_member_blocked_ids( $this->dave, array( $this->actor ) );

		$this->publish_topic( '@carol @dave hello', array( 'festival', 'artist' ) );
		$this->assertSame( array(), $this->notified( 'mention' ) );
		$this->assertSame( array( $this->author ), $this->notified( 'festival_discussion' ) );
		$this->assertSame( array( $this->author ), $this->notified( 'artist_discussion' ) );
	}

	/**
	 * Publish a reply to the followed topic the way bbPress does.
	 *
	 * @param int    $user_id Reply author.
	 * @param string $content Content.
	 * @return int Reply ID.
	 */
	private function publish_reply( int $user_id, string $content ): int {
		$reply = $this->create_reply( $this->topic, array( 'post_author' => $user_id, 'post_content' => $content ) );
		do_action( 'bbp_new_reply', $reply, $this->topic, $this->forum, array(), $user_id );
		return $reply;
	}

	/**
	 * Publish a topic by the acting member the way bbPress does.
	 *
	 * @param string   $content    Content.
	 * @param string[] $taxonomies Taxonomies to tag with their "-slug" term.
	 * @return int Topic ID.
	 */
	private function publish_topic( string $content, array $taxonomies = array() ): int {
		$topic = $this->create_topic( $this->forum, array( 'post_author' => $this->actor, 'post_content' => $content ) );
		foreach ( $taxonomies as $taxonomy ) {
			$term = wp_insert_term( ucfirst( $taxonomy ), $taxonomy, array( 'slug' => $taxonomy . '-slug' ) );
			wp_set_object_terms( $topic, array( (int) $term['term_id'] ), $taxonomy );
		}
		do_action( 'bbp_new_topic', $topic, $this->forum, array(), $this->actor );
		return $topic;
	}

	/**
	 * Follow the entity that publish_topic() tags.
	 *
	 * @param string $type        Entity type and taxonomy.
	 * @param int    ...$user_ids Followers.
	 */
	private function follow( string $type, int ...$user_ids ): void {
		foreach ( $user_ids as $user_id ) {
			$this->assertIsArray( extrachill_users_subscribe_to_entity( $user_id, $type, $type, $type . '-slug' ) );
		}
	}

	/**
	 * Assert the only row is the acting member's canonical notification.
	 *
	 * @param array    $rows     Stored rows.
	 * @param int|null $user_id  Recipient, or null when checked separately.
	 * @param int      $item_id  Item the notice refers to.
	 * @param string   $producer Producer.
	 * @param string   $key      Idempotency key.
	 * @param string   $link     Link.
	 */
	private function assertRow( array $rows, ?int $user_id, int $item_id, string $producer, string $key, string $link ): void {
		$this->assertCount( 1, $rows );
		if ( null !== $user_id ) {
			$this->assertSame( $user_id, (int) $rows[0]['user_id'] );
		}
		$this->assertSame( $this->actor, (int) $rows[0]['actor_id'] );
		$this->assertSame( $item_id, (int) $rows[0]['item_id'] );
		$this->assertSame( $producer, $rows[0]['producer'] );
		$this->assertSame( $key, $rows[0]['idempotency_key'] );
		$this->assertSame( esc_url_raw( $link ), $rows[0]['link'] );
		$this->assertNotSame( '', $rows[0]['title'] );
	}
}
