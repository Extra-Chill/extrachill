<?php
/**
 * Festival followers get one stored notification when a Wire story first publishes.
 *
 * @package ExtraChillNewsWire
 */

class EntityNotificationsTest extends WP_UnitTestCase {

	private int $author;

	public function set_up() {
		parent::set_up();
		$this->author = self::factory()->user->create();
		foreach ( array( 'Big Fest', 'Small Fest' ) as $name ) {
			self::factory()->term->create(
				array(
					'taxonomy' => 'festival',
					'name'     => $name,
				)
			);
		}
	}

	/** Create a user who follows these festivals. */
	private function create_follower( string ...$festivals ): int {
		$user_id = self::factory()->user->create();
		foreach ( $festivals as $slug ) {
			$this->assertNotWPError( extrachill_users_subscribe_to_entity( $user_id, 'festival', 'festival', $slug ) );
		}
		return $user_id;
	}

	/** Create an unpublished story with these term slugs by taxonomy. */
	private function create_draft( array $terms, array $args = array() ): int {
		$post_id = self::factory()->post->create(
			$args + array(
				'post_type'   => 'news_wire',
				'post_status' => 'draft',
				'post_title'  => 'The Festival Update',
				'post_author' => $this->author,
			)
		);
		foreach ( $terms as $taxonomy => $slugs ) {
			$this->assertNotWPError( wp_set_object_terms( $post_id, $slugs, $taxonomy ) );
		}
		return $post_id;
	}

	private function set_status( int $post_id, string $status ): void {
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
		$this->assertSame( $status, get_post_status( $post_id ) );
	}

	/** Every stored notification for a post, by recipient. */
	private function notifications( int $post_id ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE item_id = %d ORDER BY user_id', extrachill_users_notifications_table_name(), $post_id ),
			ARRAY_A
		);
	}

	private function recipients( int $post_id ): array {
		return array_map( 'intval', array_column( $this->notifications( $post_id ), 'user_id' ) );
	}

	private function is_claimed( int $post_id ): bool {
		return metadata_exists( 'post', $post_id, '_ec_news_wire_notification_sent' );
	}

	/** Count how often followers are looked up from now on. */
	private function count_lookups( int &$lookups ): void {
		add_filter(
			'extrachill_users_entity_subscription_producer_authorized',
			static function ( $authorized ) use ( &$lookups ) {
				++$lookups;
				return $authorized;
			}
		);
	}

	public function test_only_the_wire_producer_may_look_up_followers(): void {
		$follower = $this->create_follower( 'big-fest' );

		$this->assertSame( array( $follower ), extrachill_users_entity_subscription_recipients( 'festival_wire', 'festival', 'festival', 'big-fest' ) );
		$refused = extrachill_users_entity_subscription_recipients( 'other-producer', 'festival', 'festival', 'big-fest' );
		$this->assertWPError( $refused );
		$this->assertSame( 'entity_subscription_producer_forbidden', $refused->get_error_code() );
	}

	public function test_first_publish_notifies_each_follower_once(): void {
		$big   = $this->create_follower( 'big-fest' );
		$both  = $this->create_follower( 'big-fest', 'small-fest' );
		$small = $this->create_follower( 'small-fest' );
		$this->create_follower();
		$story = $this->create_draft( array( 'festival' => array( 'big-fest', 'small-fest' ) ) );

		$this->set_status( $story, 'pending' );
		$this->assertSame( array(), $this->notifications( $story ), 'Review does not notify.' );
		$this->assertFalse( $this->is_claimed( $story ) );

		$this->set_status( $story, 'publish' );
		$this->assertSame( array( $big, $both, $small ), $this->recipients( $story ) );
		$this->assertTrue( $this->is_claimed( $story ) );
		foreach ( $this->notifications( $story ) as $row ) {
			$this->assertSame( 'news_wire_update', $row['type'] );
			$this->assertSame( 'News Wire update: The Festival Update', $row['title'] );
			$this->assertSame( get_permalink( $story ), $row['link'] );
			$this->assertSame( $this->author, (int) $row['actor_id'] );
			$this->assertSame( 'festival_wire', $row['producer'], 'Receipts already stored use this name.' );
			$this->assertSame( 'post:' . $story, $row['idempotency_key'] );
		}

		// Neither an edit nor a second publish looks anyone up again.
		$late    = $this->create_follower( 'big-fest' );
		$lookups = 0;
		$this->count_lookups( $lookups );
		$this->set_status( $story, 'publish' );
		$this->set_status( $story, 'pending' );
		$this->set_status( $story, 'publish' );
		$this->assertSame( 0, $lookups );
		$this->assertNotContains( $late, $this->recipients( $story ) );
	}

	public function test_a_story_notified_before_the_migration_is_skipped(): void {
		$this->create_follower( 'big-fest' );
		$story = $this->create_draft( array( 'festival' => array( 'big-fest' ) ) );
		add_post_meta( $story, '_ec_news_wire_festival_notification_sent', '1' );
		$lookups = 0;
		$this->count_lookups( $lookups );

		$this->set_status( $story, 'publish' );

		$this->assertSame( 0, $lookups );
		$this->assertSame( array(), $this->notifications( $story ) );
	}

	public function test_only_festivals_notify_not_artists(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => 'artist',
				'name'     => 'An Artist',
			)
		);
		$follower    = $this->create_follower( 'big-fest' );
		$artist_only = $this->create_draft( array( 'artist' => array( 'an-artist' ) ) );
		$mixed       = $this->create_draft(
			array(
				'artist'   => array( 'an-artist' ),
				'festival' => array( 'big-fest' ),
			)
		);
		$lookups = 0;
		$this->count_lookups( $lookups );

		$this->set_status( $artist_only, 'publish' );
		$this->assertSame( array(), $this->notifications( $artist_only ) );
		$this->assertFalse( $this->is_claimed( $artist_only ), 'The story can still notify once it has a festival.' );

		$this->set_status( $mixed, 'publish' );
		$this->assertSame( array( $follower ), $this->recipients( $mixed ) );
		$this->assertSame( 1, $lookups );
	}

	public function test_other_post_types_do_not_notify(): void {
		$this->create_follower( 'big-fest' );
		$post = $this->create_draft( array( 'festival' => array( 'big-fest' ) ), array( 'post_type' => 'post' ) );

		$this->set_status( $post, 'publish' );

		$this->assertSame( array(), $this->notifications( $post ) );
		$this->assertFalse( $this->is_claimed( $post ) );
	}

	public function test_a_failed_delivery_can_be_retried_without_duplicates(): void {
		$first  = $this->create_follower( 'big-fest' );
		$second = $this->create_follower( 'big-fest' );
		$story  = $this->create_draft( array( 'festival' => array( 'big-fest' ) ) );

		// The database refuses the second follower's row.
		$inserts = 0;
		$refuse  = static function ( $query ) use ( &$inserts ) {
			$is_insert = str_starts_with( $query, 'INSERT IGNORE INTO ' . extrachill_users_notifications_table_name() );
			return $is_insert && 2 === ++$inserts ? '' : $query;
		};
		add_filter( 'query', $refuse );
		$this->set_status( $story, 'publish' );
		remove_filter( 'query', $refuse );
		$this->assertSame( 2, $inserts );
		$delivered = $this->notifications( $story );
		$this->assertSame( array( $first ), $this->recipients( $story ) );
		$this->assertFalse( $this->is_claimed( $story ) );

		$this->set_status( $story, 'draft' );
		$this->set_status( $story, 'publish' );
		$this->assertSame( array( $first, $second ), $this->recipients( $story ) );
		$this->assertSame( $delivered[0], $this->notifications( $story )[0], 'The first follower keeps the same receipt.' );
		$this->assertTrue( $this->is_claimed( $story ) );
	}
}
