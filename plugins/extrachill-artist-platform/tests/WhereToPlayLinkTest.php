<?php
/**
 * "Where should you play next?" link on the owner's artist dashboard (extrachill#2332),
 * which opens the artist manager's Where to play tab (extrachill#2336).
 *
 * Covers the Events term slug resolution through the claim binding, the
 * profile-slug fallback, city prefill and omission, the events-site URL
 * fallback when Events is not loaded, the analytics surface, and the theme
 * design-system classes of the rendered link.
 */

require_once __DIR__ . '/support/base-test-case.php';

final class WhereToPlayLinkTest extends EC_Artist_Platform_TestCase {

	/**
	 * Theme classes the link may use, pinned from themes/extrachill/style.css.
	 *
	 * @var string[]
	 */
	private const THEME_CLASSES = array( 'button-3', 'button-small' );

	/** @var int[] Events term IDs created by a test. */
	private $events_terms = array();

	protected function setUp(): void {
		parent::setUp();
		$this->ec_inject_filter(
			'ec_site_url_override',
			static function ( $url, $key = '' ) {
				return 'events' === $key ? 'https://events.example.test' : $url;
			}
		);
	}

	protected function tearDown(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $this->events_terms as $term ) {
			wp_delete_term( $term, 'artist' );
		}
		restore_current_blog();
		$this->events_terms = array();
		parent::tearDown();
	}

	private function events_term( string $name ): array {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		try {
			$created = wp_insert_term( $name, 'artist' );
			$this->assertIsArray( $created );
			$slug = (string) get_term( (int) $created['term_id'], 'artist' )->slug;
		} finally {
			restore_current_blog();
		}
		$this->events_terms[] = (int) $created['term_id'];
		return array(
			'id'   => (int) $created['term_id'],
			'slug' => $slug,
		);
	}

	private function on_artist_blog( callable $callback ) {
		switch_to_blog( $this->artist_blog_id() );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	public function test_bound_events_term_slug_and_city_are_prefilled(): void {
		$bound  = $this->create_bound_artist( 'Wtp Bound Band' );
		$events = $this->events_term( 'Wtp Events Spelling' );
		switch_to_blog( $this->main_blog_id() );
		update_term_meta( $bound['term_id'], EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $events['id'] );
		restore_current_blog();

		$url = $this->on_artist_blog(
			function () use ( $bound ) {
				delete_post_meta( $bound['profile_id'], EXTRACHILL_ARTIST_LOCAL_SCENE_META );
				update_post_meta( $bound['profile_id'], '_local_city', 'Charleston, SC' );
				return extrachill_artist_platform_where_to_play_url( $bound['profile_id'] );
			}
		);

		$expected_base = function_exists( 'extrachill_events_where_to_play_url' )
			? extrachill_events_where_to_play_url( $events['slug'], 'Charleston, SC' )
			: 'https://events.example.test/where-to-play/?artist=' . $events['slug'] . '&city=Charleston%2C%20SC';
		$this->assertSame( $expected_base, $url );
		$this->assertSame( 'wtp-events-spelling', $events['slug'] );
	}

	/**
	 * The Events home city is read from the artist blog through the Events site
	 * contract (extrachill#2694), not skipped behind function_exists().
	 */
	public function test_bound_events_term_prefills_the_events_home_city_from_the_artist_blog(): void {
		$this->assertTrue( function_exists( 'ec_site_contract_loaded' ) && ec_site_contract_loaded( 'events' ), 'extrachill-network loads the Events contract on every blog.' );
		$this->assertFalse( function_exists( 'extrachill_events_where_to_play_url' ), 'extrachill-events itself is not active in this runtime.' );

		$bound  = $this->create_bound_artist( 'Wtp Home City Band' );
		$events = $this->events_term( 'Wtp Home City Events' );
		switch_to_blog( $this->main_blog_id() );
		update_term_meta( $bound['term_id'], EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $events['id'] );
		restore_current_blog();

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		try {
			$country = wp_insert_term( 'Wtp United States', 'location' );
			$state   = wp_insert_term( 'South Carolina', 'location', array( 'parent' => (int) $country['term_id'] ) );
			$city    = wp_insert_term( 'Charleston', 'location', array( 'parent' => (int) $state['term_id'] ) );
			$this->assertIsArray( $city );
			foreach ( array( 1, 2 ) as $n ) {
				$event = self::factory()->post->create(
					array(
						'post_type'   => 'data_machine_events',
						'post_status' => 'publish',
						'post_title'  => 'Wtp show ' . $n,
					)
				);
				wp_set_object_terms( $event, array( $events['id'] ), 'artist' );
				wp_set_object_terms( $event, array( (int) $state['term_id'], (int) $city['term_id'] ), 'location' );
			}
			delete_transient( EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX . $events['id'] );
		} finally {
			restore_current_blog();
		}

		$url = $this->on_artist_blog(
			function () use ( $bound ) {
				update_post_meta( $bound['profile_id'], '_local_city', 'Not The Events City' );
				return extrachill_artist_platform_where_to_play_url( $bound['profile_id'] );
			}
		);

		$this->assertSame( 'https://events.example.test/where-to-play/?artist=' . $events['slug'] . '&city=Charleston%2C%20SC', $url );
	}

	/**
	 * The profile shows CTA builds the Events /submit URL through the contract.
	 */
	public function test_shows_submit_url_is_the_events_submit_page_from_the_artist_blog(): void {
		$expected = get_home_url( (int) ec_get_blog_id( 'events' ), '/submit' );
		$this->assertSame( $expected, $this->on_artist_blog( 'ec_artist_shows_submit_url' ) );
		$this->assertStringNotContainsString( (string) get_home_url( $this->artist_blog_id() ), $expected );
	}

	public function test_profile_slug_is_used_without_an_events_term_and_city_is_omitted(): void {
		$profile = $this->create_artist_profile( 'Wtp Unbound Band', array( 'post_name' => 'wtp-unbound-band' ) );

		$url = $this->on_artist_blog(
			static function () use ( $profile ) {
				return extrachill_artist_platform_where_to_play_url( $profile );
			}
		);

		$this->assertStringEndsWith( '/where-to-play/?artist=wtp-unbound-band', $url );
		$this->assertStringNotContainsString( 'city=', $url );
	}

	public function test_link_markup_carries_the_manage_surface_and_theme_classes(): void {
		$profile = $this->create_artist_profile( 'Wtp Markup Band', array( 'post_name' => 'wtp-markup-band' ) );
		$html    = $this->on_artist_blog(
			static function () use ( $profile ) {
				return extrachill_artist_platform_where_to_play_link( $profile );
			}
		);

		$this->assertStringContainsString( 'data-ec-track="where_to_play_link"', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="artist_platform_manage"', $html );
		$this->assertStringContainsString( '>Where should you play next?</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( extrachill_artist_platform_manager_url( $profile, 'where-to-play' ) ) . '"', $html, 'Opens the artist manager tab (extrachill#2336).' );
		$this->assertDoesNotMatchRegularExpression( '/follower|popularity/i', $html );

		preg_match_all( '/\bclass="([^"]*)"/', $html, $matches );
		$classes = array();
		foreach ( $matches[1] as $value ) {
			$classes = array_merge( $classes, preg_split( '/\s+/', trim( $value ) ) );
		}
		$this->assertNotEmpty( $classes );
		$this->assertSame( array(), array_values( array_diff( array_unique( $classes ), self::THEME_CLASSES ) ) );

		$stylesheet = dirname( __DIR__, 3 ) . '/themes/extrachill/style.css';
		if ( is_readable( $stylesheet ) ) {
			$css = (string) file_get_contents( $stylesheet ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local theme stylesheet.
			foreach ( self::THEME_CLASSES as $class ) {
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css );
			}
		}
	}

	public function test_dashboard_template_renders_the_link(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/home/templates/your-artists.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local template source.
		$this->assertStringContainsString( 'extrachill_artist_platform_where_to_play_link( (int) $artist_id )', $source );
	}
}
