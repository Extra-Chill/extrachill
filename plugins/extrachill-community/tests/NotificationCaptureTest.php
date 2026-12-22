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

	/** The reply form's ticked box subscribes the author, even with Auto-subscribe off. */
	public function test_ticked_reply_form_subscribes_the_author(): void {
		ec_users_set_auto_subscribe_disabled( $this->actor, true );
		$this->submit_reply_form( true );
		$this->assertTrue( bbp_is_user_subscribed( $this->actor, $this->topic ) );
	}

	/** The reply form's unticked box wins over Auto-subscribe, and other subscribers still hear about the reply. */
	public function test_unticked_reply_form_leaves_the_author_unsubscribed(): void {
		$this->assertTrue( ec_users_auto_subscribe_enabled( $this->actor ) );
		$this->submit_reply_form( false );
		$this->assertFalse( bbp_is_user_subscribed( $this->actor, $this->topic ) );
		$this->assertSame( $this->sorted( $this->carol, $this->dave ), $this->notified( 'subscription' ) );

		bbp_add_user_subscription( $this->actor, $this->topic );
		$this->submit_reply_form( false );
		$this->assertFalse( bbp_is_user_subscribed( $this->actor, $this->topic ), 'Unticking also ends an existing subscription.' );
	}

	/** Without the form, the Auto-subscribe setting decides. */
	public function test_reply_without_the_form_follows_the_setting(): void {
		ec_users_set_auto_subscribe_disabled( $this->actor, true );
		$this->publish_reply( $this->actor, 'From the app' );
		$this->assertFalse( bbp_is_user_subscribed( $this->actor, $this->topic ) );
		$this->assertSame( $this->sorted( $this->carol, $this->dave ), $this->notified( 'subscription' ) );

		ec_users_set_auto_subscribe_disabled( $this->actor, false );
		$this->publish_reply( $this->actor, 'From the app again' );
		$this->assertTrue( bbp_is_user_subscribed( $this->actor, $this->topic ) );
	}

	/** The box starts from the setting, keeps an existing subscription and survives a failed submission. */
	public function test_reply_form_box_default(): void {
		$this->assertTrue( $this->reply_form_box_ticked() );

		ec_users_set_auto_subscribe_disabled( $this->actor, true );
		$this->assertFalse( $this->reply_form_box_ticked() );
		bbp_add_user_subscription( $this->actor, $this->topic );
		$this->assertTrue( $this->reply_form_box_ticked() );

		$this->assertFalse( $this->reply_form_box_ticked( array( 'bbp_topic_subscription_offered' => '1' ) ) );
	}

	/** bbPress's own subscription emails stay off. */
	public function test_native_subscription_emails_are_disabled(): void {
		$this->assertFalse( has_action( 'bbp_new_reply', 'bbp_notify_topic_subscribers' ) );
		$this->assertFalse( has_action( 'bbp_new_topic', 'bbp_notify_forum_subscribers' ) );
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

	/** Tags added after posting alert subscribers once per taxonomy, whatever is tagged later. */
	public function test_tags_added_after_posting_alert_once(): void {
		$this->follow( 'festival', $this->actor, $this->carol );
		$this->follow( 'artist', $this->dave );
		$topic = $this->publish_topic( 'Lineup talk' );
		$this->assertSame( array(), $this->notified( 'festival_discussion' ) );

		$this->tag( $topic, 'festival' );
		$this->assertRow( $this->notifications( 'festival_discussion' ), $this->carol, $topic, 'extrachill-community/festival-topics', 'topic:' . $topic, bbp_get_topic_permalink( $topic ) );
		$this->assertSame( array(), $this->notified( 'artist_discussion' ) );
		$this->tag( $topic, 'artist' );
		$this->assertRow( $this->notifications( 'artist_discussion' ), $this->dave, $topic, 'extrachill-community/artist-topics', 'topic:' . $topic, bbp_get_topic_permalink( $topic ) );

		// A new follower of a second tag shows the guard, not the receipt, stops the repeat.
		$this->clear_notifications();
		foreach ( array( 'festival', 'artist' ) as $taxonomy ) {
			$this->assertIsArray( extrachill_users_subscribe_to_entity( $this->author, $taxonomy, $taxonomy, $taxonomy . '-second' ) );
			$this->tag( $topic, $taxonomy, $taxonomy . '-second' );
			$this->assertSame( array(), $this->notified( $taxonomy . '_discussion' ) );
		}
	}

	/** Saving unchanged tags does not alert someone who followed after the topic was tagged. */
	public function test_saving_the_same_tags_does_not_alert(): void {
		$topic = $this->publish_topic( 'Lineup talk', array( 'festival' ) );
		$this->follow( 'festival', $this->carol );
		$this->tag( $topic, 'festival' );
		$this->assertSame( array(), $this->notified( 'festival_discussion' ) );
	}

	/** Only topics inside the publication window alert. */
	public function test_tagging_an_old_topic_does_not_alert(): void {
		$this->follow( 'festival', $this->carol );
		$this->follow( 'artist', $this->carol );
		$ages = array(
			'old'    => EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_WINDOW + HOUR_IN_SECONDS,
			'recent' => EXTRACHILL_COMMUNITY_TOPIC_NOTIFICATION_WINDOW - HOUR_IN_SECONDS,
		);
		foreach ( $ages as $age => $seconds ) {
			$topic = $this->create_topic( $this->forum, array( 'post_author' => $this->actor, 'post_date' => wp_date( 'Y-m-d H:i:s', time() - $seconds ) ) );
			foreach ( array( 'festival', 'artist' ) as $taxonomy ) {
				$this->tag( $topic, $taxonomy );
				$this->assertSame( 'old' === $age ? array() : array( $this->carol ), $this->notified( $taxonomy . '_discussion' ), $age );
			}
		}
	}

	/** Topics that are not public, and other post types, never alert. */
	public function test_tagging_unpublished_or_other_content_does_not_alert(): void {
		$this->follow( 'festival', $this->carol );
		$this->follow( 'artist', $this->carol );
		$posts = array( self::factory()->post->create( array( 'post_author' => $this->actor ) ) );
		foreach ( array( 'draft', 'pending', 'spam', 'trash' ) as $status ) {
			$posts[] = $this->create_topic( $this->forum, array( 'post_author' => $this->actor, 'post_status' => $status ) );
		}
		foreach ( $posts as $post ) {
			$this->tag( $post, 'festival' );
			$this->tag( $post, 'artist' );
		}
		$this->assertSame( array(), $this->notified( 'festival_discussion' ) );
		$this->assertSame( array(), $this->notified( 'artist_discussion' ) );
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
	 * Render the acting member's reply form and report whether its box is ticked.
	 *
	 * @param array $post Fields of a rejected submission the form is shown again for.
	 */
	private function reply_form_box_ticked( array $post = array() ): bool {
		wp_set_current_user( $this->actor );
		$this->go_to( get_permalink( $this->topic ) );
		if ( $post ) {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['HTTP_HOST']      = wp_parse_url( home_url(), PHP_URL_HOST );
			$_POST                     = $post + array(
				'action'   => 'bbp-new-reply',
				'_wpnonce' => wp_create_nonce( 'bbp-new-reply' ),
			);
			$_REQUEST                  = $_POST;
			$this->assertTrue( bbp_is_reply_form_post_request() );
		}
		$form    = new WP_HTML_Tag_Processor( self::render( static fn() => bbp_get_template_part( 'form', 'reply' ) ) );
		$offered = false;
		$ticked  = null;
		while ( $form->next_tag( 'input' ) ) {
			if ( 'bbp_topic_subscription_offered' === $form->get_attribute( 'name' ) ) {
				$offered = 'hidden' === $form->get_attribute( 'type' );
			} elseif ( 'bbp_topic_subscription' === $form->get_attribute( 'name' ) ) {
				$ticked = null !== $form->get_attribute( 'checked' );
			}
		}
		$this->assertTrue( $offered, 'The form says it offered the choice.' );
		$this->assertNotNull( $ticked, 'The form shows the box.' );
		return $ticked;
	}

	/**
	 * Publish the acting member's reply with the fields the reply form posts.
	 *
	 * @param bool $ticked Whether the subscription box is ticked.
	 */
	private function submit_reply_form( bool $ticked ): void {
		$_POST = array( 'bbp_topic_subscription_offered' => '1' ) + ( $ticked ? array( 'bbp_topic_subscription' => 'bbp_subscribe' ) : array() );
		$this->publish_reply( $this->actor, 'From the form' );
		$_POST = array();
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
			$this->tag( $topic, $taxonomy );
		}
		do_action( 'bbp_new_topic', $topic, $this->forum, array(), $this->actor );
		return $topic;
	}

	/**
	 * Set a post's only term in a taxonomy, creating the term when needed.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug; defaults to the one follow() uses.
	 */
	private function tag( int $post_id, string $taxonomy, string $slug = '' ): void {
		$slug = '' !== $slug ? $slug : $taxonomy . '-slug';
		$term = get_term_by( 'slug', $slug, $taxonomy );
		$id   = $term ? $term->term_id : wp_insert_term( $slug, $taxonomy, array( 'slug' => $slug ) )['term_id'];
		$this->assertIsArray( wp_set_object_terms( $post_id, array( (int) $id ), $taxonomy ) );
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
