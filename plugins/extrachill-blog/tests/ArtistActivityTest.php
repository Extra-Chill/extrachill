<?php
/**
 * The artist archive's activity timeline.
 *
 * Events and Community rows come from projections their owners store in their
 * own blog caches (#1835). A cold cache renders nothing for that source and
 * queues an owner-side refresh; no render makes an HTTP request.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class ArtistActivityTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const EVENTS_INPUT    = array(
		'taxonomy'  => 'artist',
		'term_slug' => 'test-artist',
		'scope'     => 'all',
		'limit'     => 4,
	);
	private const COMMUNITY_INPUT = array(
		'limit'       => 4,
		'artist_slug' => 'test-artist',
	);

	private WP_Term $artist;

	protected static function network_site_keys(): array {
		return array( 'community', 'artist', 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->artist = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'artist',
				'slug'     => 'test-artist',
				'name'     => 'Test Artist',
			)
		);
		// go_to() flushes the object cache, which holds the projections, so it comes first.
		$this->go_to( get_term_link( $this->artist ) );
		$this->assertTrue( is_tax( 'artist', 'test-artist' ) );
	}

	/** No part of the timeline uses HTTP, and every read restores the main blog. */
	protected function assert_post_conditions() {
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		parent::assert_post_conditions();
	}

	public function tear_down() {
		if ( post_type_exists( 'artist_profile' ) ) {
			unregister_post_type( 'artist_profile' );
		}
		$this->tear_down_network_sites();
	}

	private function render_timeline(): string {
		return $this->render( 'extrachill_blog_render_artist_activity' );
	}

	/** Store a projection as its owner does. */
	private function store_projection( string $site_key, string $name, array $input, array $items, string $version = '1' ): void {
		$envelope = array(
			'schema_version' => $version,
			'items'          => $items,
		);
		$this->on_site( $site_key, static fn () => set_transient( ec_owner_projection_key( $name, $input ), $envelope, HOUR_IN_SECONDS ) );
	}

	private function store_events( array $items, string $version = '1' ): void {
		$this->store_projection( 'events', 'events-artist-activity', self::EVENTS_INPUT, $items, $version );
	}

	private function store_community( array $items, string $version = '1' ): void {
		$this->store_projection( 'community', 'community-recent-activity', self::COMMUNITY_INPUT, $items, $version );
	}

	/** Arguments of each drain queued on a site. */
	private function queued_drains( string $site_key ): array {
		return $this->on_site(
			$site_key,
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

	private function pending( string $site_key ): array {
		return $this->on_site( $site_key, 'ec_owner_projection_pending' );
	}

	private function event_item(): array {
		return array(
			'title'         => 'Test Artist at The Royal',
			'permalink'     => 'https://events.extrachill.com/events/royal/',
			'date_iso'      => '2025-09-01T20:00:00+00:00',
			'date_display'  => 'September 1, 2025',
			'venue_name'    => 'The Royal',
			'time_display'  => '8:00 pm',
			'timing'        => 'upcoming',
			'relationships' => array(
				'venue' => array(
					'name' => 'The Royal',
					'slug' => 'the-royal',
					'url'  => 'https://events.extrachill.com/venue/the-royal/',
				),
			),
		);
	}

	private function discussion_item(): array {
		return array(
			'canonical_url' => 'https://community.extrachill.com/t/test-artist-thread/',
			'title'         => 'Test Artist thread',
			'timestamp'     => '2025-08-20T12:00:00+00:00',
			'activity_type' => 'discussion',
			'actor'         => array(
				'user_id'      => 3,
				'display_name' => 'Fan',
				'profile_url'  => null,
			),
			'relationships' => array(
				'forum'   => array(
					'name'          => 'Music',
					'slug'          => 'music',
					'canonical_url' => 'https://community.extrachill.com/forums/music/',
				),
				'artists' => array(),
			),
		);
	}

	private function comment_item( string $kind, string $url ): array {
		return array(
			'canonical_url' => $url . '#comment-77',
			'title'         => 'Comment on Test ' . $kind,
			'timestamp'     => '2025-08-04T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 9,
				'display_name' => 'Commenter',
				'profile_url'  => 'https://community.extrachill.com/u/commenter/',
			),
			'relationships' => array(
				'post' => array(
					'name'          => 'Test ' . $kind,
					'kind'          => $kind,
					'canonical_url' => $url,
				),
			),
		);
	}

	public function test_a_cold_cache_renders_nothing_and_queues_one_refresh_per_owner(): void {
		$inputs = array(
			'events'    => array( 'events-artist-activity', self::EVENTS_INPUT ),
			'community' => array( 'community-recent-activity', self::COMMUNITY_INPUT ),
		);
		foreach ( array( 'first', 'repeated' ) as $render ) {
			$this->assertSame( '', $this->render_timeline(), $render );
			foreach ( $inputs as $site_key => list( $name, $input ) ) {
				$this->assertSame( array( array() ), $this->queued_drains( $site_key ), "$render $site_key" );
				$this->assertSame(
					array( ec_owner_projection_key( $name, $input ) => compact( 'name', 'input' ) ),
					$this->pending( $site_key ),
					"$render $site_key"
				);
			}
		}
	}

	public function test_a_warm_cache_renders_owner_rows_newest_first(): void {
		$this->store_events( array( $this->event_item() ) );
		$this->store_community( array( $this->discussion_item() ) );
		if ( ! post_type_exists( 'artist_profile' ) ) {
			register_post_type( 'artist_profile', array( 'public' => true, 'rewrite' => array( 'slug' => 'artists' ) ) );
		}
		$this->on_site(
			'artist',
			static fn () => self::factory()->post->create(
				array(
					'post_type'     => 'artist_profile',
					'post_name'     => 'test-artist',
					'post_date'     => '2025-08-10 09:00:00',
					'post_date_gmt' => '2025-08-10 09:00:00',
				)
			)
		);
		$profile = ec_get_artist_profile_activity( 'test-artist' );
		$this->assertSame( '2025-08-10T09:00:00+00:00', $profile['modified_gmt'] );

		$queries = array();
		$record  = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $record );
		$html = $this->render_timeline();
		remove_filter( 'query', $record );

		$this->assertStringContainsString( '<a class="entity-pillar-activity-title" href="https://events.extrachill.com/events/royal/">Test Artist at The Royal</a>', $html );
		$this->assertStringContainsString( 'The Royal, 8:00 pm', $html );
		$this->assertStringContainsString( 'venue-badge', $html );
		$this->assertStringContainsString( 'Community discussion', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $profile['link'] ) . '">Artist profile updated</a>', $html );
		$positions = array_map( static fn ( string $title ) => strpos( $html, $title ), array( 'Test Artist at The Royal', 'Test Artist thread', 'Artist profile updated' ) );
		$this->assertNotContains( false, $positions );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions, 'Newest first across owners.' );

		foreach ( array( 'events', 'community' ) as $site_key ) {
			$this->assertSame( array(), $this->queued_drains( $site_key ), "A warm render queues no $site_key refresh." );
			$table = $GLOBALS['wpdb']->get_blog_prefix( (int) ec_get_blog_id( $site_key ) ) . 'posts';
			$this->assertSame( array(), preg_grep( '/\b' . $table . '\b/', $queries ), "Blog never reads $site_key posts." );
		}
	}

	public function test_community_rows_cover_discussions_and_comments(): void {
		$this->store_community(
			array(
				$this->discussion_item(),
				$this->comment_item( 'event', 'https://events.extrachill.com/events/test-show/' ),
				$this->comment_item( 'article', 'https://extrachill.com/test-review/' ),
			)
		);

		$rows = extrachill_blog_get_artist_community_activity( $this->artist );

		$this->assertSame( array( 'Community discussion', 'Event comment', 'Article comment' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( 'Test Artist thread', 'Comment on Test event', 'Comment on Test article' ), array_column( $rows, 'title' ) );
		$this->assertSame( 'https://events.extrachill.com/events/test-show/#comment-77', $rows[1]['url'] );
		$this->assertSame( 'https://extrachill.com/test-review/#comment-77', $rows[2]['url'] );
		$this->assertSame( array(), $rows[1]['relationships'], 'Comment rows carry no Events badges.' );
		$this->assertSame( array(), $this->queued_drains( 'community' ) );
	}

	public function test_community_items_must_match_the_owner_shape_exactly(): void {
		$discussion = $this->discussion_item();
		$comment    = $this->comment_item( 'event', 'https://events.extrachill.com/events/test-show/' );
		$this->assertTrue( extrachill_blog_is_community_activity_item( $discussion ) );
		$this->assertTrue( extrachill_blog_is_community_activity_item( $comment ) );

		$post    = static fn ( array $change ): array => array_replace_recursive( $comment, array( 'relationships' => array( 'post' => $change ) ) );
		$invalid = array(
			'unknown post kind'              => $post( array( 'kind' => 'podcast' ) ),
			'extra post key'                 => $post( array( 'extra' => 'x' ) ),
			'invalid post URL'               => $post( array( 'canonical_url' => 'not a url' ) ),
			'comment with forum'             => array_replace( $comment, array( 'relationships' => $discussion['relationships'] ) ),
			'discussion on a post'           => array_replace( $discussion, array( 'relationships' => $comment['relationships'] ) ),
			'unknown type'                   => array_replace( $comment, array( 'activity_type' => 'mention' ) ),
		);
		foreach ( $invalid as $label => $item ) {
			$this->assertFalse( extrachill_blog_is_community_activity_item( $item ), $label );
		}
	}

	public function test_unusable_owner_values_render_nothing(): void {
		$this->store_events( array( $this->event_item() ), '2' );
		$this->assertSame( '', $this->render_timeline(), 'Unsupported Events schema.' );

		$this->store_community( array( $this->discussion_item() ), '2' );
		$this->assertSame( array(), extrachill_blog_get_artist_community_activity( $this->artist ), 'Unsupported Community schema.' );
		$this->store_community( array() );
		$this->assertSame( array(), extrachill_blog_get_artist_community_activity( $this->artist ), 'Empty.' );
		$this->store_community( array( array( 'title' => 'Incomplete' ) ) );
		$this->assertSame( array(), extrachill_blog_get_artist_community_activity( $this->artist ), 'Malformed.' );
		$this->assertSame( array(), extrachill_blog_get_artist_platform_activity( $this->artist ), 'No published profile.' );
	}

	public function test_rows_need_a_title_and_date(): void {
		$row = extrachill_blog_build_artist_activity_item( 'New show', 'https://events.extrachill.com/show/', '2026-07-14T20:00:00+00:00', 'Events', 'July 14, 2026', 'Example Venue, 8:00 pm', 'upcoming' );
		$this->assertSame( '2026-07-14T20:00:00+00:00', $row['date'] );
		$this->assertSame( 'Example Venue, 8:00 pm', $row['context'] );
		$this->assertSame( 'upcoming', $row['timing'] );
		$this->assertSame( array(), $row['relationships'], 'Rows without relationships gain no badges.' );
		$this->assertNull( extrachill_blog_build_artist_activity_item( '', 'https://extrachill.com/', '2026-07-14', 'Events' ) );
		$this->assertNull( extrachill_blog_build_artist_activity_item( 'Missing date', 'https://extrachill.com/', '', 'Events' ) );
	}

	public function test_event_relationships_render_escaped_badges(): void {
		$relationships = array(
			'venue'    => array(
				'name' => 'The <Venue>',
				'slug' => 'the-venue',
				'url'  => 'https://events.extrachill.com/venue/the-venue?label=a&other="unsafe"',
			),
			'location' => array(
				'name'    => 'Charleston',
				'slug'    => 'charleston',
				'url'     => 'https://events.extrachill.com/location/charleston',
				'display' => 'Charleston & Coast',
			),
			'festival' => array(
				'name' => 'Test Fest',
				'slug' => 'test-fest',
				'url'  => 'https://events.extrachill.com/festival/test-fest',
			),
		);
		$row           = extrachill_blog_build_artist_activity_item( 'Event', 'https://events.extrachill.com/event', '2026-07-14', 'Events', '', '', '', $relationships );
		$this->assertSame( $relationships, $row['relationships'] );
		$badges = extrachill_blog_get_artist_activity_badges( $row['relationships'] );
		$this->assertSame( array( 'The <Venue>', 'Charleston & Coast', 'Test Fest' ), array_column( $badges, 'label' ) );
		$this->assertStringStartsWith( 'taxonomy-badge festival-badge festival-test-fest', $badges[2]['class'] );

		$html = $this->render( static fn () => extrachill_blog_render_artist_activity_badges( $relationships ) );
		$this->assertStringContainsString( 'The &lt;Venue&gt;', $html );
		$this->assertStringContainsString( 'label=a&#038;other=unsafe"', $html );
		$this->assertStringContainsString( 'class="taxonomy-badge venue-badge venue-the-venue', $html );
	}

	public function test_incomplete_relationships_render_no_badge(): void {
		$badges = extrachill_blog_get_artist_activity_badges(
			array(
				'venue'    => null,
				'location' => array(
					'name' => 'Austin',
					'url'  => 'https://events.extrachill.com/location/austin',
				),
				'festival' => array(
					'name' => 'No Link Fest',
					'slug' => 'no-link-fest',
				),
			)
		);
		$this->assertCount( 1, $badges );
		$this->assertSame( 'taxonomy-badge location-badge', $badges[0]['class'] );
		$this->assertSame( array(), extrachill_blog_get_artist_activity_badges( array( 'venue' => 'invalid' ) ) );
	}

	public function test_activity_sorts_newest_first(): void {
		$sorted = extrachill_blog_sort_artist_activity( array( array( 'timestamp' => 100 ), array( 'timestamp' => 300 ), array( 'timestamp' => 200 ) ) );
		$this->assertSame( array( 300, 200, 100 ), array_column( $sorted, 'timestamp' ) );
	}

	public function test_title_styles_do_not_reach_badge_links(): void {
		$css = (string) file_get_contents( EXTRACHILL_BLOG_PLUGIN_DIR . 'assets/css/entity-pillar.css' );
		$this->assertStringNotContainsString( '.entity-pillar-activity-item a', $css );
		$this->assertStringContainsString( '.entity-pillar-activity-title {', $css );
	}
}
