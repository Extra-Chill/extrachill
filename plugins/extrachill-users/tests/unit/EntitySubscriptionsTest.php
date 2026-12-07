<?php
/**
 * Tests for private, network entity subscriptions.
 *
 * @package ExtraChill\Users
 */

class Test_Entity_Subscriptions extends WP_UnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		extrachill_users_install_entity_subscriptions_table();
		add_filter( 'extrachill_users_entity_subscription_producer_authorized', array( $this, 'authorize_test_producer' ), 10, 4 );
		add_filter( 'extrachill_users_entity_subscription_entities', array( $this, 'register_scoped_test_identities' ) );
	}

	protected function tearDown(): void {
		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', array( $this, 'authorize_test_producer' ), 10 );
		remove_filter( 'extrachill_users_entity_subscription_entities', array( $this, 'register_scoped_test_identities' ) );
		parent::tearDown();
	}

	public function authorize_test_producer( $authorized, $producer ): bool {
		return 'test-producer' === $producer;
	}

	public function register_scoped_test_identities( array $entities ): array {
		$entities['topic']               = 'topic';
		$entities['topic-announcements'] = array(
			'taxonomy'                           => 'topic',
			'uses_notification_email_preference' => false,
		);

		return $entities;
	}

	public function test_subscribe_normalizes_and_deduplicates(): void {
		$user_id = self::factory()->user->create();

		$first  = extrachill_users_subscribe_to_entity( $user_id, 'Topic', 'topic', 'Release Notes' );
		$second = extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );

		$this->assertTrue( $first['subscribed'] );
		$this->assertSame( 'release-notes', $first['slug'] );
		$this->assertTrue( $second['subscribed'] );
		$this->assertSame( array( $user_id ), extrachill_users_entity_subscription_recipients( 'test-producer', 'topic', 'topic', 'release-notes' ) );
	}

	public function test_created_action_fires_only_for_a_new_row(): void {
		$user_id = self::factory()->user->create();
		$fired   = array();
		$capture = static function ( $subscriber, $entity ) use ( &$fired ) {
			$fired[] = array( $subscriber, $entity );
		};
		add_action( 'extrachill_users_entity_subscription_created', $capture, 10, 2 );

		extrachill_users_subscribe_to_entity( $user_id, 'Topic', 'topic', 'Release Notes' );
		extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );
		remove_action( 'extrachill_users_entity_subscription_created', $capture, 10 );

		$this->assertCount( 1, $fired, 'A replayed subscribe must not fire the creation action again.' );
		$this->assertSame( $user_id, $fired[0][0] );
		$this->assertSame( 'topic', $fired[0][1]['entity_type'] );
		$this->assertSame( 'release-notes', $fired[0][1]['slug'] );
	}

	public function test_abilities_include_private_recipient_resolution(): void {
		$subscribe   = wp_get_ability( 'extrachill/entity-subscribe' );
		$unsubscribe = wp_get_ability( 'extrachill/entity-unsubscribe' );

		$this->assertNotNull( $subscribe );
		$this->assertNotNull( $unsubscribe );
		$this->assertNotNull( wp_get_ability( 'extrachill/entity-subscription-status' ) );
		$this->assertNotNull( wp_get_ability( 'extrachill/list-entity-subscriptions' ) );
		$this->assertNotNull( wp_get_ability( 'extrachill/resolve-entity-subscription-recipients' ) );

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$result = $subscribe->execute(
			array(
				'entity_type' => 'topic',
				'taxonomy'    => 'topic',
				'slug'        => 'release-notes',
			)
		);

		$this->assertSame( 'release-notes', $result['slug'] );
		$this->assertTrue( $result['subscribed'] );
	}

	public function test_list_is_self_only_bounded_and_preserves_purpose_identity(): void {
		$user_id       = self::factory()->user->create();
		$other_user_id = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $user_id, 'topic-announcements', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $other_user_id, 'topic', 'topic', 'roadmap' );
		wp_set_current_user( $user_id );

		$result = extrachill_users_ability_list_entity_subscriptions(
			array(
				'page'     => 1,
				'per_page' => 1,
			)
		);

		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 1, $result['per_page'] );
		$this->assertSame( 2, $result['total_pages'] );
		$this->assertContains( $result['subscriptions'][0]['entity_type'], array( 'topic', 'topic-announcements' ) );
	}

	public function test_status_and_unsubscribe_are_self_contained(): void {
		$user_id = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );

		$this->assertTrue( extrachill_users_entity_subscription_status( $user_id, 'topic', 'topic', 'release-notes' )['subscribed'] );
		$this->assertFalse( extrachill_users_unsubscribe_from_entity( $user_id, 'topic', 'topic', 'release-notes' )['subscribed'] );
		$this->assertFalse( extrachill_users_entity_subscription_status( $user_id, 'topic', 'topic', 'release-notes' )['subscribed'] );
	}

	public function test_unsubscribe_is_idempotent_when_no_row_exists(): void {
		$user_id = self::factory()->user->create();

		$first  = extrachill_users_unsubscribe_from_entity( $user_id, 'topic', 'topic', 'release-notes' );
		$second = extrachill_users_unsubscribe_from_entity( $user_id, 'topic', 'topic', 'release-notes' );

		$this->assertFalse( $first['subscribed'] );
		$this->assertFalse( $second['subscribed'] );
	}

	public function test_unsubscribe_returns_error_on_database_failure(): void {
		global $wpdb;

		$user_id = self::factory()->user->create();
		$table   = extrachill_users_entity_subscriptions_table_name();
		$fail    = static function ( string $query ) use ( $table ): string {
			if ( str_contains( $query, "DELETE FROM {$table}" ) ) {
				return 'INVALID ENTITY SUBSCRIPTION DELETE';
			}

			return $query;
		};

		$previous_suppression = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		try {
			$result = extrachill_users_unsubscribe_from_entity( $user_id, 'topic', 'topic', 'release-notes' );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $previous_suppression );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'entity_subscription_delete_failed', $result->get_error_code() );
	}

	public function test_invalid_entity_pair_is_rejected(): void {
		$user_id = self::factory()->user->create();
		$result  = extrachill_users_subscribe_to_entity( $user_id, 'topic', 'category', 'release-notes' );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_entity_subscription', $result->get_error_code() );
	}

	public function test_unregistered_identity_is_rejected(): void {
		$user_id = self::factory()->user->create();
		$result  = extrachill_users_subscribe_to_entity( $user_id, 'unregistered', 'unregistered', 'release-notes' );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_entity_subscription', $result->get_error_code() );
	}

	public function test_recipient_resolution_requires_producer_authorization(): void {
		$user_id = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );

		$denied = extrachill_users_entity_subscription_recipients( 'untrusted', 'topic', 'topic', 'release-notes' );
		$this->assertWPError( $denied );
		$this->assertSame( 'entity_subscription_producer_forbidden', $denied->get_error_code() );
	}

	public function test_counts_are_distinct_per_slug_sorted_and_scoped_to_identity(): void {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $first, 'topic', 'topic', 'roadmap' );
		extrachill_users_subscribe_to_entity( $first, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $second, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $second, 'topic', 'topic', 'Release Notes' );
		extrachill_users_subscribe_to_entity( $second, 'topic-announcements', 'topic', 'release-notes' );

		$counts = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'topic' );

		$this->assertSame(
			array(
				'total' => array(
					'release-notes' => 2,
					'roadmap'       => 1,
				),
				'new'   => array(),
			),
			$counts
		);
		$this->assertSame( array( 'release-notes' ), array_keys( extrachill_users_entity_subscription_counts( 'test-producer', 'topic-announcements', 'topic' )['total'] ) );
	}

	public function test_counts_since_window_reports_new_rows_only(): void {
		global $wpdb;

		$old_user = self::factory()->user->create();
		$new_user = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $old_user, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $new_user, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $old_user, 'topic', 'topic', 'roadmap' );
		$wpdb->update(
			extrachill_users_entity_subscriptions_table_name(),
			array( 'created_at' => '2020-01-01 00:00:00' ),
			array( 'user_id' => $old_user )
		);

		$since     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$by_string = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'topic', $since );
		$by_stamp  = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'topic', time() - DAY_IN_SECONDS );

		$this->assertSame(
			array(
				'release-notes' => 2,
				'roadmap'       => 1,
			),
			$by_string['total']
		);
		$this->assertSame( array( 'release-notes' => 1 ), $by_string['new'] );
		$this->assertSame( $by_string, $by_stamp );

		$invalid = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'topic', 'not a date' );
		$this->assertWPError( $invalid );
		$this->assertSame( 'invalid_entity_subscription_since', $invalid->get_error_code() );
	}

	public function test_counts_require_registered_identity_and_producer_authorization(): void {
		$user_id = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $user_id, 'topic', 'topic', 'release-notes' );
		$deliveries = array();
		$capture    = static function ( $authorized, $producer, $entity, $delivery ) use ( &$deliveries ) {
			$deliveries[] = $delivery;
			return $authorized;
		};
		add_filter( 'extrachill_users_entity_subscription_producer_authorized', $capture, 20, 4 );

		$denied  = extrachill_users_entity_subscription_counts( 'untrusted', 'topic', 'topic' );
		$invalid = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'category' );
		$unknown = extrachill_users_entity_subscription_counts( 'test-producer', 'unregistered', 'unregistered' );
		$allowed = extrachill_users_entity_subscription_counts( 'test-producer', 'topic', 'topic' );
		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', $capture, 20 );

		$this->assertWPError( $denied );
		$this->assertSame( 'entity_subscription_producer_forbidden', $denied->get_error_code() );
		$this->assertWPError( $invalid );
		$this->assertSame( 'invalid_entity_subscription', $invalid->get_error_code() );
		$this->assertWPError( $unknown );
		$this->assertSame( 'invalid_entity_subscription', $unknown->get_error_code() );
		$this->assertSame( array( 'release-notes' => 1 ), $allowed['total'] );
		$this->assertSame( array( 'notification', 'notification' ), $deliveries, 'Authorization must see the notification delivery channel.' );
		$this->assertSame( array( 'total', 'new' ), array_keys( $allowed ), 'Counts must carry only aggregate maps, never an audience.' );
	}

	public function test_direct_email_recipient_resolution_respects_digest_preference(): void {
		$enabled_user  = self::factory()->user->create();
		$disabled_user = self::factory()->user->create();
		extrachill_users_subscribe_to_entity( $enabled_user, 'topic', 'topic', 'release-notes' );
		extrachill_users_subscribe_to_entity( $disabled_user, 'topic', 'topic', 'release-notes' );
		ec_users_set_notification_emails_disabled( $disabled_user, true );

		$this->assertSame( array( $enabled_user, $disabled_user ), extrachill_users_entity_subscription_recipients( 'test-producer', 'topic', 'topic', 'release-notes' ) );
		$this->assertSame( array( $enabled_user ), extrachill_users_entity_subscription_recipients( 'test-producer', 'topic', 'topic', 'release-notes', 'email' ) );
	}
}
