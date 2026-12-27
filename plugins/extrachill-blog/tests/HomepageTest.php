<?php
/**
 * The homepage router, network bridge URLs, and the Power network explorer.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class HomepageTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	protected static function network_site_keys(): array {
		return array( 'events', 'community', 'wire', 'artist' );
	}

	/** Store tonight's shows where the Events site stores its projection. */
	private function store_shows( array $shows ): void {
		$envelope = array(
			'schema_version' => '1',
			'items'          => $shows,
		);
		$this->on_site( 'events', static fn () => set_transient( ec_owner_projection_key( 'events-tonight', array() ), $envelope, HOUR_IN_SECONDS ) );
	}

	/** One show as the Events site projects it. */
	private function show( string $title, string $city_slug = 'boston', string $start = '+2 hours' ): array {
		return array(
			'title'         => $title,
			'canonical_url' => 'https://events.extrachill.com/events/' . sanitize_title( $title ),
			'timestamp'     => ( new DateTimeImmutable( $start ) )->format( DATE_ATOM ),
			'venue'         => $title . ' Hall',
			'city'          => ucwords( str_replace( '-', ' ', $city_slug ) ),
			'city_slug'     => $city_slug,
		);
	}

	private function render_router(): string {
		$this->load_homepage_queries();
		$html = $this->render(
			static function (): void {
				include EXTRACHILL_BLOG_PLUGIN_DIR . 'inc/home/templates/router.php';
			}
		);
		$this->assertSame( array(), $this->requests, 'The homepage makes no HTTP request.' );
		$this->assertFalse( ms_is_switched() );
		return $html;
	}

	/** Create a story in a category, with a photo unless told otherwise. */
	private function create_story( string $title, string $category, string $date, bool $has_photo = true ): void {
		$term    = term_exists( $category, 'category' );
		$term_id = $term ? (int) $term['term_id'] : self::factory()->category->create( array( 'slug' => $category ) );
		$post_id = self::factory()->post->create(
			array(
				'post_title'    => $title,
				'post_date'     => $date,
				'post_category' => array( $term_id ),
			)
		);
		if ( $has_photo ) {
			$image_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
			update_attached_file( $image_id, sanitize_title( $title ) . '.jpg' );
			set_post_thumbnail( $post_id, $image_id );
		}
	}

	/** Sign in a member whose saved scene is New York City. */
	private function sign_in_new_yorker(): void {
		$this->create_city( 'new-york-city', 'New York City' );
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->assertTrue( extrachill_users_set_local_scene( $user_id, 'new-york-city' ) );
	}

	/** Create a city beneath a region and state on the Events site. */
	private function create_city( string $slug, string $name ): void {
		$this->on_site(
			'events',
			static function () use ( $slug, $name ): void {
				$parent = 0;
				foreach ( array( 'northeast' => 'Northeast', 'new-york' => 'New York', $slug => $name ) as $term_slug => $term_name ) {
					$parent = self::factory()->term->create(
						array(
							'taxonomy' => 'location',
							'slug'     => $term_slug,
							'name'     => $term_name,
							'parent'   => $parent,
						)
					);
				}
			}
		);
	}

	public function test_a_cold_network_still_routes_to_every_part_of_the_platform(): void {
		$html = $this->render_router();

		foreach ( array( 'Shows tonight', 'Community', 'Free tools', 'News' ) as $heading ) {
			$this->assertStringContainsString( $heading, $html );
		}
		$this->assertStringContainsString( 'See what’s coming up on the calendar.', $html );
		$this->assertStringNotContainsString( 'home-stories', $html, 'A site with no illustrated stories shows no empty card.' );
		$paths = array( 'events.extrachill.com/near-me?', 'events.extrachill.com/my-shows?', 'events.extrachill.com/submit?', 'community.extrachill.com/recent?', 'extrachill.link/join?', 'artist.extrachill.com/artists?', 'shop.extrachill.com', 'newsletter.extrachill.com', 'docs.extrachill.com', 'extrachill.com/about/' );
		foreach ( $paths as $path ) {
			$this->assertStringContainsString( $path, $html );
		}
		$this->assertSame( substr_count( $html, '<a ' ), substr_count( $html, 'data-ec-track="home-' ), 'Every link is tracked.' );
		$this->assertSame( substr_count( $html, '<a ' ), substr_count( $html, 'data-ec-track-placement="homepage"' ) );
	}

	public function test_tonight_lists_three_shows_that_have_not_started(): void {
		$this->load_homepage_queries();
		$late              = $this->show( 'Late', 'chicago' );
		$late['timestamp'] = gmdate( 'Y-m-d', strtotime( '+1 day' ) ) . 'T19:30:00-06:00';
		$hour              = $this->show( 'On The Hour', 'austin' );
		$hour['timestamp'] = gmdate( 'Y-m-d', strtotime( '+1 day' ) ) . 'T20:00:00-06:00';
		$this->store_shows( array( $this->show( 'Started', 'miami', '-5 minutes' ), $late, $hour, $this->show( 'Third' ), $this->show( 'Fourth', 'denver' ) ) );

		$shows = extrachill_blog_get_shows_tonight();
		$this->assertSame( array( 'Late', 'On The Hour', 'Third' ), array_column( $shows, 'title' ) );
		$this->assertSame( array( '7:30 PM', '8 PM' ), array_slice( array_column( $shows, 'time' ), 0, 2 ), 'Times are the venue\'s own.' );

		$html = $this->render_router();
		$this->assertStringContainsString( '7:30 PM · Late Hall', $html );
		$this->assertStringContainsString( 'taxonomy-badge location-badge location-chicago', $html );
	}

	public function test_a_members_city_leads_when_it_has_a_show(): void {
		$this->load_homepage_queries();
		$this->sign_in_new_yorker();
		$shows = array( $this->show( 'One' ), $this->show( 'Two', 'austin' ), $this->show( 'Three', 'denver' ) );
		$this->store_shows( $shows );
		$this->assertSame( array( 'One', 'Two', 'Three' ), array_column( extrachill_blog_get_shows_tonight(), 'title' ) );

		$this->store_shows( array_merge( $shows, array( $this->show( 'Local', 'new-york-city' ) ) ) );
		$this->assertSame( array( 'Local', 'One', 'Two' ), array_column( extrachill_blog_get_shows_tonight(), 'title' ) );
	}

	public function test_the_community_card_links_forum_posts_and_article_comments(): void {
		$activity = static fn ( string $title, string $kind, string $url ): array => array(
			'canonical_url' => $url,
			'title'         => 'Comment on ' . $title,
			'timestamp'     => '2026-08-02T12:00:00+00:00',
			'activity_type' => 'comment',
			'actor'         => array(
				'user_id'      => 0,
				'display_name' => 'Guest',
				'profile_url'  => null,
			),
			'relationships' => array(
				'post' => array(
					'name'          => $title,
					'kind'          => $kind,
					'canonical_url' => strtok( $url, '#' ),
				),
			),
		);
		$event_url = 'https://events.extrachill.com/events/amanda/#comment-501';
		$feed      = array(
			'schema_version' => '1',
			'items'          => array(
				$activity( 'Amanda Russell', 'event', $event_url ),
				$activity( 'A Review', 'article', 'https://extrachill.com/a-review/#comment-77' ),
			),
		);
		$this->on_site( 'community', static fn () => set_transient( ec_owner_projection_key( 'community-recent-activity', array( 'limit' => 3 ) ), $feed, HOUR_IN_SECONDS ) );

		$html = $this->render_router();
		$this->assertStringContainsString( 'class="home-row ec-cross-site-link" href="' . esc_url( extrachill_network_bridge_tag_url( $event_url, 'events', 'homepage' ) ) . '"', $html );
		$this->assertStringContainsString( 'class="home-row" href="https://extrachill.com/a-review/#comment-77"', $html, 'Article comments stay on the main site, unbridged.' );
		$this->assertStringContainsString( 'Guest · Comment', $html );
	}

	public function test_stories_are_the_latest_illustrated_interviews_and_reviews(): void {
		$this->create_story( 'Oldest', 'interviews', '2026-01-01 12:00:00' );
		$this->create_story( 'Interview', 'interviews', '2026-01-02 12:00:00' );
		$this->create_story( 'Review', 'live-music-reviews', '2026-01-03 12:00:00' );
		$this->create_story( 'No Photo', 'live-music-reviews', '2026-01-05 12:00:00', false );
		$this->create_story( 'Song Meaning', 'song-meanings', '2026-01-06 12:00:00' );
		$this->create_story( 'Newest', 'interviews', '2026-01-04 12:00:00' );
		$this->load_homepage_queries();

		$this->assertSame( array( 'Newest', 'Review', 'Interview' ), wp_list_pluck( extrachill_blog_get_home_stories(), 'post_title' ) );
		$this->assertSame( 3, substr_count( $this->render_router(), '<img ' ) );
	}

	public function test_the_homepage_hides_the_story_links_bar_and_describes_the_platform(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertSame( array(), extrachill_blog_secondary_header_items( array() ) );
		$this->assertStringContainsString( 'Find live music near you', apply_filters( 'extrachill_seo_meta_description', 'Default' ) );

		$this->go_to( get_permalink( self::factory()->post->create() ) );
		$this->assertCount( 3, extrachill_blog_secondary_header_items( array() ) );
		$this->assertSame( 'Default', apply_filters( 'extrachill_seo_meta_description', 'Default' ) );
	}

	public function test_local_scene_is_the_members_own_canonical_scene(): void {
		$this->load_homepage_queries();
		$this->create_city( 'new-york-city', 'New York City' );
		$this->assertSame( '', extrachill_blog_get_local_scene_slug(), 'Signed out.' );

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->assertSame( '', extrachill_blog_get_local_scene_slug(), 'No scene chosen.' );

		$this->assertTrue( extrachill_users_set_local_scene( $user_id, 'new-york-city' ) );
		$this->assertSame( 'new-york-city', extrachill_blog_get_local_scene_slug() );
	}

	/** The real ability always returns both fields, so this one stands in for a settings response without local_scene. */
	public function test_the_legacy_location_alias_is_not_read(): void {
		$this->load_homepage_queries();
		wp_set_current_user( self::factory()->user->create() );
		$name      = 'extrachill/get-user-settings';
		$category  = wp_get_ability( $name )->get_category();
		$abilities = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
		$registry  = WP_Abilities_Registry::get_instance();
		$original  = $abilities->getValue( $registry );
		$calls     = 0;
		wp_unregister_ability( $name );
		try {
			$registry->register(
				$name,
				array(
					'label'               => $name,
					'description'         => $name,
					'category'            => $category,
					'input_schema'        => array( 'type' => 'array' ),
					'permission_callback' => '__return_true',
					'execute_callback'    => static function () use ( &$calls ): array {
						++$calls;
						return array( 'default_event_location' => array( 'slug' => 'new-york-city' ) );
					},
				)
			);
			$slug = extrachill_blog_get_local_scene_slug();
		} finally {
			$abilities->setValue( $registry, $original );
		}
		$this->assertSame( 1, $calls );
		$this->assertSame( '', $slug );
	}

	public function test_homepage_destinations_use_the_network_bridge_analytics(): void {
		$url = extrachill_blog_bridge_url( 'https://community.extrachill.com', 'community' );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'utm_source'   => 'homepage',
				'utm_medium'   => 'network_bridge',
				'utm_campaign' => 'community',
			),
			$query
		);
	}

	public function test_the_artist_tool_follows_the_members_access(): void {
		$this->load_homepage_queries();
		$tool = static fn (): string => extrachill_blog_get_home_tools()[1]['url'];
		$this->assertSame( 'https://extrachill.link/join', $tool(), 'Signed out.' );

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->assertSame( 'https://extrachill.link/join', $tool(), 'No artist access.' );

		update_user_meta( $user_id, 'user_is_artist', '1' );
		$this->assertStringEndsWith( '/create-artist', $tool() );
	}

	public function test_power_page_is_a_concise_tracked_network_map(): void {
		$power = extrachill_blog_power_manifesto_html();

		$this->assertStringContainsString( 'One independent music scene with many doors.', $power );
		$this->assertStringContainsString( 'Pick a door', $power );
		$this->assertStringContainsString( 'power-network-card ec-cross-site-link', $power );
		$this->assertSame( 6, substr_count( $power, 'data-ec-track="power-' ) );
		$this->assertStringContainsString( 'data-ec-track="power-events"', $power );
		$this->assertStringContainsString( 'data-ec-track="power-open-source"', $power );
		$this->assertSame( 6, substr_count( $power, 'data-ec-track-placement="power-network-map"' ) );
		$this->assertStringContainsString( 'utm_source=power', $power );
		$this->assertStringContainsString( 'News Wire', $power );
		$this->assertStringNotContainsString( 'Festival Wire', $power );
		$this->assertStringNotContainsString( 'What we stand for', $power );
		$this->assertStringNotContainsString( 'Claim your free artist profile', $power );
	}
}
