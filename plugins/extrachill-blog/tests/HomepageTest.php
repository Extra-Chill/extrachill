<?php
/**
 * Homepage event markets, network bridge URLs, and the Power network explorer.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class HomepageTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	/** Market rows as the Events warmer stores them, busiest first. */
	private function markets( int $total = 8 ): array {
		return array_map(
			static fn ( int $index ): array => array(
				'term_id' => 100 + $index,
				'name'    => 'Market ' . $index,
				'slug'    => 'market-' . $index,
				'count'   => 50 - $index,
				'url'     => 'https://events.extrachill.com/location/market-' . $index . '/',
			),
			range( 1, $total )
		);
	}

	/** Store the bulk list as the Events warmer does. */
	private function warm_markets( array $markets ): void {
		$this->on_site( 'events', static fn () => set_transient( 'ec_upcoming_counts_location', $markets, 6 * HOUR_IN_SECONDS ) );
	}

	/** Read the homepage's markets, without HTTP and leaving the main blog current. */
	private function read_markets(): array {
		$this->requests = array();
		$rows           = extrachill_blog_get_location_event_counts();
		$this->assertSame( array(), $this->requests );
		$this->assertFalse( ms_is_switched() );
		return $rows;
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

	public function test_a_preferred_market_leads_eight_rows_without_duplicates(): void {
		$this->load_homepage_queries();
		$markets = $this->markets();

		$result = extrachill_blog_prioritize_event_market( $markets, $markets[2] );
		$this->assertSame( array( 3, 1, 2, 4, 5, 6, 7, 8 ), array_map( static fn ( $row ) => (int) substr( $row['slug'], 7 ), $result ) );

		$outside = array(
			'slug'  => 'preferred-market',
			'name'  => 'Preferred Market',
			'count' => 2,
		);
		$this->assertSame( array_merge( array( $outside ), array_slice( $markets, 0, 7 ) ), extrachill_blog_prioritize_event_market( $markets, $outside ), 'It replaces the eighth row.' );
		$this->assertSame( $markets, extrachill_blog_prioritize_event_market( $markets, array() ), 'No preference.' );
	}

	public function test_the_top_eight_warm_markets_are_read_in_order(): void {
		$this->load_homepage_queries();
		$markets = $this->markets( 12 );
		$this->warm_markets( $markets );

		$this->assertSame( array_slice( $markets, 0, 8 ), $this->read_markets() );

		$this->warm_markets( array_reverse( $markets ) );
		$this->assertSame( 'market-12', $this->read_markets()[0]['slug'], 'Blog keeps no copy of its own.' );
	}

	public function test_a_preferred_market_inside_the_top_eight_moves_to_the_front(): void {
		$this->load_homepage_queries();
		$this->sign_in_new_yorker();
		$markets            = $this->markets( 12 );
		$markets[4]['slug'] = 'new-york-city';
		$this->warm_markets( $markets );

		$expected = array_merge( array( $markets[4] ), array_slice( $markets, 0, 4 ), array_slice( $markets, 5, 3 ) );
		$this->assertSame( $expected, $this->read_markets() );
	}

	public function test_a_preferred_market_outside_the_top_eight_replaces_the_eighth(): void {
		$this->load_homepage_queries();
		$this->sign_in_new_yorker();
		$markets = $this->markets( 12 );
		$this->warm_markets( $markets );
		$this->assertSame( array_slice( $markets, 0, 8 ), $this->read_markets(), 'A scene with no upcoming events changes nothing.' );

		$markets[10]['slug'] = 'new-york-city';
		$this->warm_markets( $markets );
		$this->assertSame( array_merge( array( $markets[10] ), array_slice( $markets, 0, 7 ) ), $this->read_markets() );
	}

	public function test_cold_or_empty_market_counts_return_no_rows(): void {
		$this->load_homepage_queries();
		$this->sign_in_new_yorker();
		$this->assertSame( array(), $this->read_markets(), 'Cold.' );

		$this->warm_markets( array() );
		$this->assertSame( array(), $this->read_markets(), 'Warm, with no upcoming events.' );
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

	public function test_member_cards_follow_the_members_profile_and_artist_access(): void {
		$this->load_homepage_queries();
		$user_id = self::factory()->user->create( array( 'user_nicename' => 'scene-regular' ) );
		wp_set_current_user( $user_id );
		$cards = fn (): string => $this->render(
			static function (): void {
				foreach ( array( 'hero', 'section-community', 'section-artist-platform' ) as $template ) {
					include EXTRACHILL_BLOG_PLUGIN_DIR . "inc/home/templates/{$template}.php";
				}
			}
		);

		$profile = esc_url( extrachill_blog_bridge_url( extrachill_get_user_profile_url( $user_id ), 'community' ) );
		$html    = $cards();
		$this->assertStringContainsString( 'scene-regular', $profile );
		$this->assertStringContainsString( '<a class="hero-profile-link ec-cross-site-link" href="' . $profile . '">scene-regular</a>', $html );
		$this->assertStringContainsString( '<a href="' . $profile . '" class="button-secondary button-medium ec-cross-site-link">Your Profile</a>', $html );
		$this->assertStringContainsString( 'Join the Platform', $html );

		update_user_meta( $user_id, 'user_is_artist', '1' );
		$html = $cards();
		$this->assertStringContainsString( 'Create Artist Profile', $html );
		$this->assertStringNotContainsString( 'Join the Platform', $html );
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
