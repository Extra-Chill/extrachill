<?php
/**
 * Account market integration tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/RenderedPageFixtures.php';

/**
 * Verifies the account preference integration and its precedence gates with real accounts, cities and queries.
 */
final class AccountMarketTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** Charleston, a selectable city with coordinates. */
	private WP_Term $city;

	/** @var string|null Request URI before this test. */
	private ?string $request_uri = null;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back unchanged.
		$this->install_user_settings();
		// These run on init for the Events site; the sandbox boots on the main site.
		extrachill_events_router_rewrite_rules();
		extrachill_events_discovery_rewrite_rules();
		$this->city = get_term( $this->create_city( 'Charleston' ), 'location' );
		update_term_meta( $this->city->term_id, '_location_coordinates', '32.7765,-79.9311' );
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_URI'] = $this->request_uri;
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Sign in a new member, optionally with a saved Local Scene. Markets are cached per user, so each case needs its own. */
	private function sign_in( ?WP_Term $scene = null ): int {
		$user_id = $this->create_user();
		if ( $scene ) {
			$this->assertTrue( extrachill_users_set_local_scene( $user_id, $scene->slug ) );
		}
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/** Visit a page of the Events site with a slug, creating it. */
	private function visit_page( string $slug ): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => $slug,
			)
		);
		$this->go_to( add_query_arg( 'page_id', $page_id, home_url( '/' ) ) );
	}

	/** Visit the /all page. */
	private function visit_all_events( array $query = array() ): void {
		$this->go_to( add_query_arg( array( 'ec_events_router' => 'all' ) + $query, home_url( '/' ) ) );
		$this->assertTrue( extrachill_events_is_all_events_page() );
		$this->assertFalse( is_front_page() );
	}

	/** Visit the city archive with the query of a followed URL. */
	private function follow( string $url ): void {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->go_to( add_query_arg( array_map( 'rawurlencode', array( 'location' => $this->city->slug ) + $query ), home_url( '/' ) ) );
	}

	/** Render the city archive's scene panel. */
	private function render_cta(): string {
		return $this->capture( 'extrachill_events_render_archive_scene_cta' );
	}

	/** Give the site pretty permalinks with the network's city URLs and this plugin's routes. */
	private function use_pretty_permalinks(): void {
		global $wp_rewrite;
		$wp_rewrite->init();
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		// Other tests leave a bare location taxonomy behind; end_page_request() puts the registry back.
		unregister_taxonomy( 'location' );
		extrachill_network_register_taxonomies();
		register_taxonomy_for_object_type( 'location', 'data_machine_events' );
		extrachill_events_router_rewrite_rules();
		$wp_rewrite->flush_rules( false );
	}

	/** The query the plugin registers for one top-priority rewrite rule. */
	private function rewrite_query( string $regex ): ?string {
		$this->assertSame( 10, has_action( 'init', 'extrachill_events_router_rewrite_rules' ) );
		$GLOBALS['wp_rewrite']->extra_rules_top = array();
		extrachill_events_router_rewrite_rules();
		return $GLOBALS['wp_rewrite']->extra_rules_top[ $regex ] ?? null;
	}

	/** A main query other than the global one, classified as the blog home and a 404. */
	private function misclassified_main_query( array $vars ): WP_Query {
		$query             = new WP_Query();
		$query->query_vars = $vars;
		$query->is_404     = true;
		$query->is_archive = false;
		$query->is_home    = true;
		return $query;
	}

	/** Assert the parse_query hook marks a router request as an archive on the query it is given. */
	private function assert_router_flags( string $router ): void {
		$this->go_to( home_url( '/' ) );
		$this->assertSame( 10, has_action( 'parse_query', 'extrachill_events_router_query_flags' ) );
		$query    = $this->misclassified_main_query( array( 'ec_events_router' => $router ) );
		$original = $GLOBALS['wp_the_query'];
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Makes the parsed query the main one; restored below.
		$GLOBALS['wp_the_query'] = $query;
		try {
			extrachill_events_router_query_flags( $query );
		} finally {
			$GLOBALS['wp_the_query'] = $original;
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertFalse( $query->is_404 );
		$this->assertTrue( $query->is_archive );
		$this->assertFalse( $query->is_home );
		$this->assertTrue( $GLOBALS['wp_query']->is_home, 'The global query is left alone.' );

		$this->go_to( add_query_arg( 'ec_events_router', $router, home_url( '/' ) ) );
		$this->assertFalse( is_404() );
		$this->assertTrue( is_archive() );
		$this->assertFalse( is_home() );
	}

	public function test_resolves_coordinates_from_user_ability(): void {
		wp_update_term( $this->city->term_id, 'location', array( 'slug' => 'Charleston SC' ) );
		$this->city = get_term( $this->city->term_id, 'location' );
		$this->sign_in( $this->city );

		$this->assertSame(
			array(
				'lat'     => 32.7765,
				'lon'     => -79.9311,
				'slug'    => 'charleston-sc',
				'term_id' => $this->city->term_id,
				'name'    => 'Charleston',
				'label'   => 'Charleston, South Carolina',
				'url'     => get_term_link( $this->city ),
			),
			extrachill_events_get_account_market()
		);
	}

	public function test_fails_open_when_ability_is_unavailable(): void {
		$this->sign_in( $this->city );
		$this->remove_ability( 'extrachill/get-user-settings' );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertNull( extrachill_events_get_account_market() );
	}

	public function test_adds_taxonomy_default_without_mutating_request_globals(): void {
		$this->sign_in( $this->city );
		$this->go_to( home_url( '/' ) );

		$this->assertSame( 10, has_filter( 'data_machine_events_calendar_request_args', 'extrachill_events_calendar_account_market_defaults' ) );
		$result = extrachill_events_calendar_account_market_defaults( array(), array( 'archive_term' => null ) );

		$this->assertSame( array( 'location' => array( $this->city->term_id ) ), $result['tax_filter'] );
		$this->assertSame( array(), $_GET );
	}

	public function test_explicit_geo_and_taxonomy_filters_win(): void {
		$this->sign_in( $this->city );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( extrachill_events_has_explicit_market() );

		$explicit_geo = array(
			'lat' => '40.7',
			'lng' => '-74.0',
		);
		$this->go_to( add_query_arg( $explicit_geo, home_url( '/' ) ) );
		$this->assertTrue( extrachill_events_has_explicit_market() );
		$this->assertSame(
			$explicit_geo,
			extrachill_events_calendar_account_market_defaults( $explicit_geo, array( 'archive_term' => null ) )
		);

		$explicit_taxonomy = array( 'tax_filter' => array( 'location' => array( 42 ) ) );
		$this->go_to( add_query_arg( $explicit_taxonomy, home_url( '/' ) ) );
		$this->assertTrue( extrachill_events_has_explicit_market() );
		$this->assertSame(
			$explicit_taxonomy,
			extrachill_events_calendar_account_market_defaults( $explicit_taxonomy, array( 'archive_term' => null ) )
		);
	}

	public function test_explore_all_suppresses_fallback_without_mutating_preference(): void {
		$user_id = $this->sign_in( $this->city );
		$this->visit_all_events( array( 'explore_all' => '1' ) );
		$request = $_GET;

		$this->assertTrue( extrachill_events_is_exploring_all_markets() );
		$this->assertSame( array(), extrachill_events_calendar_account_market_defaults( array(), array( 'archive_term' => null ) ) );
		$this->assertSame( $this->city->term_id, extrachill_events_get_account_market()['term_id'] );
		$this->assertSame( $this->city->term_id, extrachill_users_get_local_scene( $user_id )['term_id'] );
		$this->assertSame( '1', $_GET['explore_all'] );
		$this->assertSame( $request, $_GET );

		$output = $this->capture( 'extrachill_events_render_account_market_context' );
		$this->assertStringContainsString( 'Exploring all locations', $output );
		$this->assertStringContainsString( 'Use my Local Scene', $output );
	}

	public function test_explore_all_requires_exact_sanitized_flag(): void {
		$this->visit_all_events( array( 'explore_all' => 'true' ) );
		$this->assertFalse( extrachill_events_is_exploring_all_markets() );

		$this->visit_all_events( array( 'explore_all' => array( '1' ) ) );
		$this->assertSame( array( '1' ), $_GET['explore_all'] );
		$this->assertFalse( extrachill_events_is_exploring_all_markets() );
	}

	public function test_near_me_adds_geo_defaults_without_taxonomy_filter(): void {
		$this->sign_in( $this->city );
		$this->visit_page( 'near-me' );

		$result = extrachill_events_calendar_account_market_defaults( array(), array( 'archive_term' => null ) );

		$this->assertSame( 32.7765, $result['lat'] );
		$this->assertSame( -79.9311, $result['lng'] );
		$this->assertArrayNotHasKey( 'tax_filter', $result );
	}

	public function test_anonymous_request_does_not_resolve_account_market(): void {
		wp_set_current_user( 0 );

		$this->assertNull( extrachill_events_get_account_market() );
	}

	public function test_supported_surfaces_are_limited_to_primary_discovery_pages(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( extrachill_events_supports_account_market() );

		$this->visit_all_events();
		$this->assertTrue( extrachill_events_supports_account_market() );

		$this->visit_page( 'near-me' );
		$this->assertTrue( extrachill_events_supports_account_market() );

		$this->visit_page( 'about' );
		$this->assertFalse( extrachill_events_supports_account_market() );
	}

	public function test_my_shows_route_map_uses_account_market_center(): void {
		$this->sign_in( $this->city );
		$this->visit_page( 'my-shows' );

		$this->assertSame(
			array(
				'lat' => 32.7765,
				'lon' => -79.9311,
			),
			ec_events_my_shows_map_account_center( null, array( 'attributes' => array( 'chronologicalRouteMode' => true ) ) )
		);
	}

	public function test_my_shows_center_preserves_stronger_context_and_other_maps(): void {
		$this->sign_in( $this->city );
		$this->visit_page( 'my-shows' );
		$existing = array(
			'lat' => 40.7128,
			'lon' => -74.0060,
		);

		$this->assertSame(
			$existing,
			ec_events_my_shows_map_account_center(
				$existing,
				array( 'attributes' => array( 'chronologicalRouteMode' => true ) )
			)
		);
		$this->assertNull( ec_events_my_shows_map_account_center( null, array() ) );
	}

	public function test_location_directory_is_enabled_by_default(): void {
		$this->assertTrue( extrachill_events_location_directory_enabled() );
	}

	public function test_all_events_pagination_rewrite_routes_upcoming_page_two(): void {
		$this->assertSame( 'index.php?ec_events_router=all&paged=$matches[1]', $this->rewrite_query( '^all/page/([0-9]{1,})/?$' ) );

		$this->use_pretty_permalinks();
		$this->go_to( home_url( '/all/page/2/' ) );
		$this->assertTrue( extrachill_events_is_all_events_page() );
		$this->assertSame( 2, (int) get_query_var( 'paged' ) );
	}

	public function test_venue_settings_rewrite_uses_existing_router_surface(): void {
		$this->assertSame( 'index.php?ec_events_router=venue-settings', $this->rewrite_query( '^venue-settings/?$' ) );

		$this->use_pretty_permalinks();
		$this->go_to( home_url( '/venue-settings/' ) );
		$this->assertTrue( extrachill_events_is_venue_settings_page() );
	}

	public function test_all_events_pagination_rewrite_keeps_past_requests_on_router_page(): void {
		$this->use_pretty_permalinks();
		$this->go_to( home_url( '/all/page/2/?past=1' ) );

		$this->assertTrue( extrachill_events_is_all_events_page() );
		$this->assertSame( 2, (int) get_query_var( 'paged' ) );
		$this->assertSame( '1', $_GET['past'] );
	}

	/** Visit a scoped city page and return its canonical URL. */
	private function scoped_canonical( string $scope, array $query ): string {
		$this->use_pretty_permalinks();
		$this->go_to(
			add_query_arg(
				array(
					'location'    => $this->city->slug,
					'event_scope' => $scope,
				) + $query,
				home_url( '/' )
			)
		);
		$this->assertSame( 10, has_filter( 'extrachill_seo_canonical_url', 'extrachill_events_discovery_canonical' ) );
		return extrachill_events_discovery_canonical( home_url( '/?paged=' . $query['paged'] ) );
	}

	public function test_scoped_query_pagination_preserves_serving_url_identity(): void {
		$canonical = $this->scoped_canonical(
			'this-weekend',
			array(
				'paged'      => '2',
				'past'       => '1',
				'utm_source' => 'newsletter',
			)
		);

		$this->assertSame( home_url( '/location/united-states/south-carolina/charleston/this-weekend?paged=2' ), $canonical );
	}

	public function test_scoped_page_one_canonical_matches_slashless_serving_url(): void {
		$canonical = $this->scoped_canonical(
			'tonight',
			array(
				'paged'  => '1',
				'fbclid' => 'tracking-value',
			)
		);

		$this->assertSame( home_url( '/location/united-states/south-carolina/charleston/tonight' ), $canonical );
	}

	public function test_discovery_canonical_and_open_graph_preserve_other_pages(): void {
		$this->go_to( home_url( '/' ) );
		$og_data = array(
			'og:url'   => 'https://events.example/original/',
			'og:title' => 'Original',
		);

		$this->assertSame( 'https://events.example/original/', extrachill_events_discovery_canonical( 'https://events.example/original/' ) );
		$this->assertSame( $og_data, extrachill_events_discovery_og_data( $og_data ) );
	}

	public function test_router_query_flags_use_the_query_being_parsed(): void {
		$this->assert_router_flags( 'all' );
	}

	public function test_venue_settings_query_uses_router_archive_flags(): void {
		$this->assert_router_flags( 'venue-settings' );
	}

	public function test_router_pages_preempt_core_404_handling(): void {
		$status_code = null;
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$status_code ) {
				$status_code = (int) $code;
				return $header;
			},
			10,
			2
		);

		$this->assertSame( 10, has_filter( 'pre_handle_404', 'extrachill_events_router_pre_handle_404' ) );
		$this->assertTrue( extrachill_events_router_pre_handle_404( false, $this->misclassified_main_query( array( 'ec_events_location_index' => '1' ) ) ) );
		$this->assertSame( 200, $status_code );
	}

	public function test_unrelated_queries_preserve_core_404_handling(): void {
		$this->assertNull( extrachill_events_router_pre_handle_404( null, new WP_Query() ) );
	}

	public function test_active_market_context_escapes_label_and_links_to_account_details(): void {
		global $wpdb;
		$this->sign_in( $this->city );
		// Term APIs strip markup, so store the hostile name directly.
		$wpdb->update( $wpdb->terms, array( 'name' => 'Charleston<script>alert(1)</script>' ), array( 'term_id' => $this->city->term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bypasses the name filters on purpose.
		clean_term_cache( $this->city->term_id, 'location' );
		$this->visit_all_events();

		$output = $this->capture( 'extrachill_events_render_account_market_context' );

		$this->assertStringContainsString( 'Showing events for Charleston', $output );
		$this->assertStringNotContainsString( 'alert(1)', $output );
		$this->assertStringNotContainsString( '<script', $output );
		$this->assertStringNotContainsString( '</script>', $output );
		$this->assertStringContainsString( '/settings#tab-account-details', $output );
		$this->assertStringNotContainsString( '/settings/#', $output );
		$this->assertStringContainsString( 'explore_all=1', $output );
	}

	public function test_logged_in_without_market_and_anonymous_prompts(): void {
		$this->go_to( home_url( '/' ) );
		$this->sign_in();
		$logged_in = $this->capture( static fn() => extrachill_events_render_home_market_router( array() ) );
		$this->assertStringContainsString( 'Set Local Scene', $logged_in );

		wp_set_current_user( 0 );
		$anonymous = $this->capture( static fn() => extrachill_events_render_home_market_router( array() ) );
		$this->assertStringContainsString( 'Search without an account', $anonymous );
		$this->assertStringContainsString( 'Sign in', $anonymous );
	}

	public function test_homepage_promotes_saved_market_as_primary_city_route(): void {
		$this->use_pretty_permalinks();
		$this->sign_in( $this->city );
		$this->go_to( home_url( '/' ) );
		$austin = get_term( $this->create_city( 'Austin', 'Texas' ), 'location' );
		$url    = get_term_link( $this->city );

		$output = $this->capture(
			fn() => extrachill_events_render_home_market_router(
				array(
					array(
						'term_id' => $this->city->term_id,
						'name'    => 'Charleston',
						'label'   => 'Charleston, South Carolina',
						'slug'    => 'charleston',
						'count'   => 883,
						'url'     => $url,
					),
					array(
						'term_id' => $austin->term_id,
						'name'    => 'Austin',
						'label'   => 'Austin, Texas',
						'slug'    => 'austin',
						'count'   => 1458,
						'url'     => get_term_link( $austin ),
					),
				)
			)
		);

		$this->assertStringContainsString( 'Your Local Scene', $output );
		$this->assertMatchesRegularExpression( '/class="taxonomy-badge badge-large location-badge location-charleston[ "]/', $output );
		$this->assertStringContainsString( '>Charleston</a>', $output );
		$this->assertDoesNotMatchRegularExpression( '/<h3>\s*<a[^>]+location-charleston/s', $output );
		$this->assertStringNotContainsString( 'Charleston, South Carolina', $output );
		$this->assertStringContainsString( 'href="' . esc_url( $url . 'tonight' ) . '"', $output );
		$this->assertStringContainsString( 'href="' . esc_url( $url . 'this-weekend' ) . '"', $output );
		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '">City calendar</a>', $output );
		$this->assertStringContainsString( '883 upcoming events', $output );
		$this->assertStringContainsString( 'Austin (1,458)', $output );
		$this->assertStringNotContainsString( 'Austin, Texas', $output );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/near-me' ) ) . '">Shows near me', $output );
		$this->assertStringContainsString( 'Browse all locations', $output );
		$this->assertStringNotContainsString( 'Showing events for', $output );
	}

	public function test_reserved_root_scope_does_not_guess_an_event_permalink(): void {
		$_SERVER['REQUEST_URI'] = '/tonight/';
		$this->assertFalse( extrachill_events_prevent_root_scope_permalink_guess( null ) );
		$_SERVER['REQUEST_URI'] = '/events/tonight-at-the-improv/';
		$this->assertNull( extrachill_events_prevent_root_scope_permalink_guess( null ) );
	}

	public function test_archive_cta_only_renders_for_selectable_city(): void {
		$this->visit_term( 'location', $this->city->parent );
		$this->assertSame( $this->city->parent, get_queried_object_id() );
		$this->assertSame( '', $this->render_cta() );

		$this->visit_term( 'location', $this->city->term_id );
		$output = $this->render_cta();
		$this->assertStringContainsString( 'Get Charleston shows in your inbox', $output );
		$this->assertStringContainsString( esc_url( add_query_arg( 'ec_events_intent_request', '', get_term_link( $this->city ) ) ), $output );
	}

	public function test_archive_cta_prompts_logged_out_once_with_both_affordances(): void {
		$this->visit_term( 'location', $this->city->term_id );
		$output = $this->render_cta();

		// One compact panel, one sign-in ask — never two stacked prompts.
		$this->assertSame( 1, substr_count( $output, '<aside class="events-market-context' ) );
		$this->assertSame( 1, substr_count( $output, 'Sign in' ) );
		$this->assertStringContainsString( 'Sign in for the weekly email', $output );
		$this->assertStringContainsString( 'Save this city', $output );

		// Both underlying capabilities survive the merge as distinct intents.
		$digest_url = $this->intent_redirect_from_output( $output, 'Sign in for the weekly email' );
		$save_url   = $this->intent_redirect_from_output( $output, 'Save this city' );
		foreach (
			array(
				'subscribe_digest' => $digest_url,
				'save_scene'       => $save_url,
			) as $intent => $url
		) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$claims = extrachill_verify( 'events.archive_intent', $query['ec_events_intent'] );
			$this->assertSame( $intent, $claims['intent'] );
		}
	}

	/** Rendered intent links are stable and nofollow; following one mints the signed continuation. */
	public function test_archive_intent_links_are_stable_then_signed_on_follow(): void {
		$this->visit_term( 'location', $this->city->term_id );
		$first = $this->render_cta();
		sleep( 1 );
		$second = $this->render_cta();

		foreach (
			array(
				'subscribe_digest' => 'Sign in for the weekly email',
				'save_scene'       => 'Save this city',
			) as $intent => $anchor
		) {
			$href = $this->intent_href_from_output( $first, $anchor );
			$this->assertSame( $href, $this->intent_href_from_output( $second, $anchor ), 'Two renders must produce byte-identical intent hrefs.' );
			$this->assertSame( add_query_arg( 'ec_events_intent_request', $intent, get_term_link( $this->city ) ), $href );
			$this->assertStringNotContainsString( 'ec_events_intent=', $href );
			$this->assertStringNotContainsString( 'wp-login.php', $href );
			$this->assertMatchesRegularExpression( '/<a rel="nofollow" href="[^"]+">' . preg_quote( $anchor, '/' ) . '/', $first );
		}

		// Logged out: following the stable link ends at login with a valid signed intent.
		$this->follow( '?ec_events_intent_request=save_scene' );
		$target = (string) extrachill_events_resolve_archive_intent_request();
		$this->follow( $this->login_redirect( $target ) );
		$this->assertSame( 'save_scene', extrachill_events_get_archive_auth_intent( $this->city ) );

		// Logged in: skip login and land straight on the signed continuation.
		$this->sign_in();
		$this->follow( '?ec_events_intent_request=subscribe_digest' );
		$target = (string) extrachill_events_resolve_archive_intent_request();
		$this->assertStringStartsWith( get_term_link( $this->city ), $target );
		$this->follow( $target );
		$this->assertSame( 'subscribe_digest', extrachill_events_get_archive_auth_intent( $this->city ) );

		// Not an intent request: nothing to do.
		$this->visit_term( 'location', $this->city->term_id );
		$this->assertNull( extrachill_events_resolve_archive_intent_request() );
	}

	/** Where a login URL returns to. */
	private function login_redirect( string $login_url ): string {
		parse_str( (string) wp_parse_url( $login_url, PHP_URL_QUERY ), $query );
		$this->assertArrayHasKey( 'redirect_to', $query );
		return $query['redirect_to'];
	}

	/** Extract the raw href of one prompt action. */
	private function intent_href_from_output( string $output, string $anchor ): string {
		$this->assertSame(
			1,
			preg_match( '/href="([^"]+)">[^<]*' . preg_quote( $anchor, '/' ) . '/', $output, $matches ),
			"No anchor link found for: $anchor"
		);
		return html_entity_decode( $matches[1] );
	}

	/** Follow one prompt action's stable link and return the signed redirect it mints. */
	private function intent_redirect_from_output( string $output, string $anchor ): string {
		$this->follow( $this->intent_href_from_output( $output, $anchor ) );
		return $this->login_redirect( (string) extrachill_events_resolve_archive_intent_request() );
	}

	public function test_archive_cta_shows_save_form_or_current_confirmation(): void {
		$this->sign_in();
		$this->visit_term( 'location', $this->city->term_id );

		$output = $this->render_cta();
		$this->assertStringContainsString( 'Make this my city', $output );
		$this->assertStringContainsString( 'extrachill_events_scene_nonce', $output );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_archive_cta_confirms_current_scene_without_save_form(): void {
		$this->sign_in( $this->city );
		$this->visit_term( 'location', $this->city->term_id );

		$output = $this->render_cta();
		$this->assertStringContainsString( 'This city is saved to your account.', $output );
		$this->assertStringContainsString( 'data-local-scene-digest-control', $output );
		$this->assertStringContainsString( 'data-local-scene-digest', $output );
		$this->assertStringContainsString( 'Checking your subscription', $output );
		$this->assertStringNotContainsString( 'Make this my city', $output );

		// The aside is the `extrachill/events` subscription-toggle root.
		$this->assertStringContainsString( 'data-wp-interactive="extrachill/events"', $output );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initSubscriptionToggle"', $output );
		$this->assertSame( 1, preg_match( "/data-wp-context='([^']+)'/", $output, $match ) );
		$context = json_decode( html_entity_decode( $match[1] ), true );
		$this->assertSame(
			array(
				'entity_type' => 'local_scene_digest',
				'taxonomy'    => 'location',
				'slug'        => 'charleston',
			),
			$context['input']
		);
		$this->assertFalse( $context['subscribed'] );
		$this->assertTrue( $context['busy'] );
		$this->assertSame( 'Subscribe to email + updates', $context['label'] );
		$this->assertSame( 'Checking your subscription…', $context['status'] );
		$this->assertSame(
			array(
				'on'  => 'Subscribed to email + updates',
				'off' => 'Subscribe to email + updates',
			),
			$context['labels']
		);
		$this->assertSame( 'Weekly email and in-app updates are off.', $context['messages']['off'] );
		$this->assertStringContainsString( 'wp-abilities/v1/abilities/', $context['endpoint'] );
		$this->assertStringContainsString( 'data-wp-text="context.status"', $output );
		$this->assertSame( 1, preg_match( '/<button[^>]*data-local-scene-digest[^>]*>([^<]*)<\/button>/', $output, $button ) );
		$this->assertStringContainsString( 'type="button" disabled aria-pressed="false"', $button[0] );
		$this->assertStringContainsString( 'data-wp-bind--disabled="context.busy"', $button[0] );
		$this->assertStringContainsString( 'data-wp-bind--aria-pressed="context.subscribed"', $button[0] );
		$this->assertStringContainsString( 'data-wp-text="context.label"', $button[0] );
		$this->assertStringContainsString( 'data-wp-on--click="actions.toggleSubscription"', $button[0] );
		$this->assertSame( 'Subscribe to email + updates', $button[1] );
		$this->assertStringNotContainsString( 'data-endpoint=', $output, 'Toggle state lives in the context, not data attributes.' );
	}

	/** Outcome flashes stay inside the single merged panel with the live toggle. */
	public function test_archive_flash_statuses_render_outcome_inside_single_panel(): void {
		$this->sign_in( $this->city );

		$this->follow( '?scene_status=subscribed' );
		$output = $this->render_cta();
		$this->assertSame( 1, substr_count( $output, '<aside class="events-market-context' ) );
		$this->assertStringContainsString( 'Weekly email and in-app updates are on for this city.', $output );

		$this->follow( '?scene_status=scene_saved' );
		$output = $this->render_cta();
		$this->assertStringContainsString( 'The weekly email could not be turned on. Please try subscribing again.', $output );

		$this->follow( '?scene_status=failed' );
		$output = $this->render_cta();
		$this->assertStringContainsString( 'We could not complete that update. Nothing was changed. Please try again.', $output );
		$this->assertStringContainsString( 'data-local-scene-digest-control', $output );
	}

	/** Follow a signed continuation back from login. */
	private function return_from_login( string $intent ): void {
		$this->follow( $this->login_redirect( wp_login_url( extrachill_events_archive_intent_continuation_url( $this->city, $intent ) ) ) );
	}

	/** A valid post-auth subscribe continuation renders one explicit confirmation. */
	public function test_archive_subscribe_intent_renders_accessible_confirmation(): void {
		$this->sign_in();
		$this->return_from_login( 'subscribe_digest' );
		$output = $this->render_cta();

		$this->assertStringContainsString( 'Turn on the weekly email for Charleston?', $output );
		$this->assertStringContainsString( 'Nothing changes until you confirm.', $output );
		$this->assertStringContainsString( 'Confirm: save and subscribe', $output );
		$this->assertStringContainsString( 'autofocus', $output );
		// The confirm affordance posts the digest intent through the merged scene form.
		$this->assertStringContainsString( 'name="extrachill_events_scene_action" value="subscribe_digest"', $output );
		$this->assertStringContainsString( 'name="extrachill_events_scene_nonce"', $output );
		$this->assertSame( 1, substr_count( $output, '<aside class="events-market-context' ) );
	}

	public function test_archive_update_requires_login_and_nonce_and_uses_settings_ability(): void {
		$action = 'extrachill_events_save_scene_' . $this->city->term_id;
		$calls  = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$calls ): void {
				if ( 'extrachill/update-user-settings' === $name ) {
					$calls[] = $input;
				}
			},
			10,
			2
		);

		wp_set_current_user( 0 );
		$this->assertFalse( extrachill_events_update_archive_scene( $this->city, wp_create_nonce( $action ) ) );
		$user_id = $this->sign_in();
		$this->assertFalse( extrachill_events_update_archive_scene( $this->city, 'wrong' ) );
		$this->assertNull( extrachill_users_get_local_scene( $user_id ) );
		$this->assertTrue( extrachill_events_update_archive_scene( $this->city, wp_create_nonce( $action ) ) );
		$this->assertSame( array( array( 'local_scene' => $this->city->slug ) ), $calls );
		$this->assertSame( $this->city->term_id, extrachill_users_get_local_scene( $user_id )['term_id'] );
	}

	/** Signed continuations preserve distinct save and subscription actions. */
	public function test_archive_auth_intents_are_distinct_and_signed(): void {
		foreach ( array( 'save_scene', 'subscribe_digest' ) as $intent ) {
			$this->return_from_login( $intent );
			$this->assertSame( $intent, extrachill_events_get_archive_auth_intent( $this->city ) );
		}
		$this->assertNotSame(
			wp_login_url( extrachill_events_archive_intent_continuation_url( $this->city, 'save_scene' ) ),
			wp_login_url( extrachill_events_archive_intent_continuation_url( $this->city, 'subscribe_digest' ) )
		);
	}

	/** Tampered and expired archive continuations fail closed. */
	public function test_archive_auth_intent_fails_closed_when_tampered_or_expired(): void {
		$this->return_from_login( 'save_scene' );
		$this->assertSame( 'save_scene', extrachill_events_get_archive_auth_intent( $this->city ) );

		$_GET['ec_events_intent'] = 'subscribe_digest';
		$this->assertNull( extrachill_events_get_archive_auth_intent( $this->city ) );
		$_GET['ec_events_intent'] = extrachill_sign(
			'events.archive_intent',
			array(
				'intent' => 'save_scene',
				'term'   => $this->city->slug,
			),
			1
		);
		sleep( 2 );
		$this->assertNull( extrachill_events_get_archive_auth_intent( $this->city ) );
	}

	/** A valid post-auth save continuation renders one explicit confirmation. */
	public function test_archive_save_intent_renders_accessible_confirmation(): void {
		$this->sign_in();
		$this->return_from_login( 'save_scene' );
		$output = $this->render_cta();

		$this->assertStringContainsString( 'You asked to save this city before signing in.', $output );
		$this->assertStringContainsString( 'Confirm: save this city', $output );
		$this->assertStringContainsString( 'autofocus', $output );
		$this->assertStringContainsString( 'role="status"', $output );
		$this->assertStringNotContainsString( 'Make this my city', $output );
	}
}
