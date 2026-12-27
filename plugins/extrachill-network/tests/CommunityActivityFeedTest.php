<?php
/**
 * Community activity adapter: the sidebar widget reads the
 * community-owned projection in-process (#1653, #1835).
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class CommunityActivityFeedTest extends WP_UnitTestCase {

	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	/** URLs requested over HTTP during the test. */
	private array $requests = array();

	protected static function network_site_keys(): array {
		return array( 'community' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->requests[] = $url;
				return new WP_Error( 'unexpected_request', $url );
			},
			10,
			3
		);
	}

	/** No read, hit or miss, may use HTTP. */
	protected function assert_post_conditions() {
		$this->assertSame( array(), $this->requests );
		$this->assert_blog_context( 1, 0, 'Reading the owner cache restores the blog.' );
		parent::assert_post_conditions();
	}

	/** Store a projection in the community blog cache, as its owner would. */
	private function store_projection( array $input, array $envelope ): void {
		$this->on_site(
			'community',
			static fn () => set_transient( ec_owner_projection_key( 'community-recent-activity', $input ), $envelope, HOUR_IN_SECONDS )
		);
	}

	/** Drain events queued on the community blog. */
	private function queued_drains(): array {
		return $this->on_site(
			'community',
			static function (): array {
				$queued = array();
				foreach ( (array) _get_cron_array() as $hooks ) {
					foreach ( $hooks['ec_drain_owner_projections'] ?? array() as $event ) {
						$queued[] = $event['args'];
					}
				}
				return $queued;
			}
		);
	}

	/** The feed as its owner stores it, already merged by date. */
	private function feed(): array {
		$forum  = array(
			'forum'   => array(
				'name'          => 'General',
				'slug'          => 'general',
				'canonical_url' => 'https://community.example.test/forums/general/',
			),
			'artists' => array(),
		);
		$member = static fn ( int $id ): array => array(
			'user_id'      => $id,
			'display_name' => 'User ' . $id,
			'profile_url'  => 'https://community.example.test/u/' . $id,
		);
		$post   = static fn ( string $name, string $kind, string $url ): array => array(
			'post' => array(
				'name'          => $name,
				'kind'          => $kind,
				'canonical_url' => $url,
			),
		);

		return array(
			'schema_version' => '1',
			'items'          => array(
				array(
					'canonical_url' => 'https://community.example.test/topic/twenty/#post-30',
					'title'         => 'Topic Twenty',
					'timestamp'     => '2026-08-03T12:00:00+00:00',
					'activity_type' => 'reply',
					'actor'         => $member( 7 ),
					'relationships' => $forum,
				),
				array(
					'canonical_url' => 'https://events.example.test/e/amanda/#comment-501',
					'title'         => 'Comment on Amanda Russell at The Royal',
					'timestamp'     => '2026-08-02T12:00:00+00:00',
					'activity_type' => 'comment',
					'actor'         => array(
						'user_id'      => 0,
						'display_name' => 'Guest',
						'profile_url'  => null,
					),
					'relationships' => $post( 'Amanda Russell at The Royal', 'event', 'https://events.example.test/e/amanda/' ),
				),
				array(
					'canonical_url' => 'https://community.example.test/topic/twenty/',
					'title'         => 'Topic Twenty',
					'timestamp'     => '2026-08-01T12:00:00+00:00',
					'activity_type' => 'discussion',
					'actor'         => $member( 7 ),
					'relationships' => $forum,
				),
				array(
					'canonical_url' => 'https://example.test/a-review/#comment-77',
					'title'         => 'Comment on A Review',
					'timestamp'     => '2026-07-31T12:00:00+00:00',
					'activity_type' => 'comment',
					'actor'         => $member( 8 ),
					'relationships' => $post( 'A Review', 'article', 'https://example.test/a-review/' ),
				),
				array( 'activity_type' => 'unknown' ),
			),
		);
	}

	private function render( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}

	public function test_a_warm_feed_maps_every_item_type(): void {
		$this->store_projection( array( 'limit' => 5 ), $this->feed() );

		$items = extrachill_get_community_activity_items( 5 );

		$this->assertSame( array(), $this->queued_drains(), 'A warm owner cache schedules no refresh.' );
		$this->assertSame( array( 'Reply', 'Comment', 'Topic', 'Comment' ), array_column( $items, 'type' ), 'Feed order is kept and unknown items are dropped.' );
		$this->assertSame(
			array( 'type', 'username', 'user_profile_url', 'topic_title', 'forum_title', 'date_time', 'forum_url', 'topic_url', 'site_key' ),
			array_keys( $items[1] )
		);
		$this->assertSame( array( 'community', 'events', 'community', 'main' ), array_column( $items, 'site_key' ), 'Items name the site hosting their link.' );
		$this->assertSame( 'Amanda Russell at The Royal', $items[1]['topic_title'] );
		$this->assertSame( 'https://events.example.test/e/amanda/#comment-501', $items[1]['topic_url'] );
		$this->assertSame( '', $items[1]['user_profile_url'], 'Guests have no profile link.' );
		$this->assertSame( '', $items[1]['forum_url'] );
		$this->assertSame( 'General', $items[0]['forum_title'] );
		$this->assertSame( $items, extrachill_get_community_activity_items( 5 ) );
	}

	public function test_a_cold_narrowed_read_queues_its_exact_input(): void {
		$input = array(
			'limit'          => 3,
			'activity_types' => array( 'discussion', 'reply' ),
		);

		$this->assertSame( array(), extrachill_get_community_activity_items( 3, array( 'activity_types' => $input['activity_types'] ) ) );

		$this->assertSame( array( array() ), $this->queued_drains(), 'One argument-less drain on the community blog.' );
		$this->assertSame(
			array(
				ec_owner_projection_key( 'community-recent-activity', $input ) => array(
					'name'  => 'community-recent-activity',
					'input' => $input,
				),
			),
			$this->on_site( 'community', 'ec_owner_projection_pending' )
		);
	}

	public function test_an_unsupported_envelope_renders_the_empty_state(): void {
		$feed                   = $this->feed();
		$feed['schema_version'] = '2';
		$this->store_projection( array( 'limit' => 4 ), $feed );

		$this->assertSame( array(), extrachill_get_community_activity_items( 4 ) );
		$html = $this->render( static fn () => extrachill_render_community_activity( array( 'limit' => 4 ) ) );
		$this->assertStringContainsString( 'No recent activity.', $html );
	}

	public function test_the_sidebar_widget_renders_the_whole_feed(): void {
		$this->store_projection( array( 'limit' => 5 ), $this->feed() );

		$html = $this->render( 'extrachill_network_community_activity_widget' );

		$this->assertSame( 4, substr_count( $html, 'class="community-activity-card sidebar-activity-card"' ) );
		$this->assertStringContainsString( 'Guest commented on <a href="https://events.example.test/e/amanda/#comment-501" id="topic-2">Amanda Russell at The Royal</a>', $html );
		$this->assertStringContainsString( 'replied to <a href="https://community.example.test/topic/twenty/#post-30" id="topic-1">', $html );
		$this->assertStringContainsString( 'posted <a href="https://community.example.test/topic/twenty/" id="topic-3">', $html );
		$this->assertStringContainsString( '<a href="https://community.example.test/u/8">User 8</a> commented on <a href="https://example.test/a-review/#comment-77" id="topic-4">A Review</a>', $html );
	}
}
