<?php
/**
 * The single-post network bridge and its geographic holdout.
 *
 * Artist and festival cards come first; location and venue cards only fill a
 * vacant Events or Community slot. Every card is resolved by Network from
 * content on the destination sites.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class NetworkBridgeTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const EXPERIMENT       = 'geo-bridge-holdout';
	private const SURFACE          = 'single-post-bridge';
	private const SCRIPT           = 'extrachill-blog-geographic-bridge';
	private const ASSIGNMENT       = 'extrachill-experiment-assignment';
	private const INERT_CANDIDATE  = 'hidden inert aria-hidden="true"';
	private const TERM_NAMES   = array(
		'artist'   => 'Kid Lake',
		'festival' => 'High Water',
		'location' => 'Charleston',
		'venue'    => 'The Royal',
	);
	private const OWNER_POST_TYPES = array(
		'artist'    => 'artist_profile',
		'community' => 'topic',
		'wire'      => 'festival_wire',
	);

	/** Every site an artist lookup reads: a query on a missing site rolls back the test's content. */
	protected static function network_site_keys(): array {
		return array( 'community', 'shop', 'artist', 'events', 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		// Every test registers and enqueues its own assets.
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		foreach ( self::OWNER_POST_TYPES as $post_type ) {
			register_post_type( $post_type, array( 'public' => true ) );
		}
	}

	public function tear_down() {
		foreach ( self::OWNER_POST_TYPES as $post_type ) {
			unregister_post_type( $post_type );
		}
		$this->tear_down_network_sites();
	}

	/**
	 * Visit a new post with one term per taxonomy, after publishing its destinations.
	 *
	 * @param string[] $taxonomies   Taxonomies the post has a term in.
	 * @param array[]  $destinations Taxonomies with matching content, by site key.
	 */
	private function visit_post( array $taxonomies, array $destinations ): int {
		foreach ( self::OWNER_POST_TYPES as $site_key => $post_type ) {
			foreach ( $destinations[ $site_key ] ?? array() as $taxonomy ) {
				$this->on_site( $site_key, fn () => $this->create_post( array( $taxonomy ), $post_type ) );
			}
		}
		$post_id = $this->create_post( $taxonomies );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular( 'post' ) );
		do_action( 'wp_enqueue_scripts' );

		// go_to() flushes the object cache, which holds the counts Events publishes.
		foreach ( self::TERM_NAMES as $taxonomy => $name ) {
			$rows = array();
			if ( in_array( $taxonomy, $destinations['events'] ?? array(), true ) ) {
				$rows[] = array(
					'term_id' => 1,
					'name'    => $name,
					'slug'    => sanitize_title( $name ),
					'count'   => 1,
					'url'     => "https://events.extrachill.com/{$taxonomy}/" . sanitize_title( $name ) . '/',
				);
			}
			extrachill_events_cache_upcoming_term_counts( $taxonomy, $rows, (int) ec_get_blog_id( 'events' ) );
		}
		$this->transient_lifetimes = array();
		return $post_id;
	}

	/** Create a post on the current site with the shared term of each taxonomy. */
	private function create_post( array $taxonomies, string $post_type = 'post' ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'  => $post_type,
				'post_title' => 'artist_profile' === $post_type ? self::TERM_NAMES['artist'] : 'About the scene',
			)
		);
		foreach ( $taxonomies as $taxonomy ) {
			wp_set_object_terms( $post_id, self::TERM_NAMES[ $taxonomy ], $taxonomy );
		}
		return $post_id;
	}

	/** The current post's cards, as site key => term name in slot order. */
	private function cards(): array {
		$cards = extrachill_blog_network_bridge_cards( extrachill_blog_network_bridge_args() );
		$sites = array_column( $cards, 'site_key' );
		$this->assertSame( array_unique( $sites ), $sites, 'One card per destination.' );
		$this->assertSame( array(), $this->requests, 'Resolved without HTTP.' );
		return array_column( $cards, 'term_name', 'site_key' );
	}

	/** Whether the geographic pass resolved and cached cards. */
	private function resolved_geography(): bool {
		foreach ( array_keys( $this->transient_lifetimes ) as $name ) {
			if ( str_starts_with( $name, 'ec_blog_network_bridge_geographic_' ) ) {
				return true;
			}
		}
		return false;
	}

	private function set_lifecycle( string $state ): void {
		update_site_option(
			EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION,
			array(
				self::EXPERIMENT => array(
					'definition_version' => 1,
					'state'              => $state,
				),
			)
		);
	}

	private function render_bridge(): string {
		return $this->render( 'extrachill_blog_network_bridge' );
	}

	private function is_eligible( int $post_id, string $surface = self::SURFACE ): bool {
		return extrachill_experiment_is_active( self::EXPERIMENT, $surface, array( 'post_id' => (string) $post_id ) );
	}

	public function test_geography_fills_only_a_vacant_slot(): void {
		$this->visit_post(
			array( 'artist', 'location' ),
			array(
				'events'    => array( 'artist', 'location' ),
				'community' => array( 'location' ),
				'wire'      => array( 'location' ),
			)
		);
		$this->assertSame(
			array(
				'events'    => 'Kid Lake',
				'community' => 'Charleston',
			),
			$this->cards(),
			'The artist keeps Events, and geography never reaches the Wire.'
		);
	}

	public function test_geography_is_not_resolved_when_its_slots_are_taken(): void {
		$post_id = $this->visit_post(
			array( 'artist', 'location' ),
			array(
				'events'    => array( 'artist', 'location' ),
				'community' => array( 'artist', 'location' ),
			)
		);
		$this->assertSame(
			array(
				'events'    => 'Kid Lake',
				'community' => 'Kid Lake',
			),
			$this->cards()
		);
		$this->assertNotEmpty( $this->transient_lifetimes );
		$this->assertFalse( $this->resolved_geography() );

		$this->set_lifecycle( 'active' );
		$this->assertFalse( $this->is_eligible( $post_id ), 'No vacant slot to experiment with.' );
	}

	public function test_geography_stands_in_when_no_primary_entity_resolves(): void {
		$this->visit_post(
			array( 'artist', 'location' ),
			array(
				'events'    => array( 'location' ),
				'community' => array( 'location' ),
			)
		);
		$this->assertSame(
			array(
				'events'    => 'Charleston',
				'community' => 'Charleston',
			),
			$this->cards()
		);
		$this->assertTrue( $this->resolved_geography(), 'Cached under its own prefix.' );
	}

	public function test_a_venue_fills_a_vacant_events_slot(): void {
		$this->visit_post( array( 'venue' ), array( 'events' => array( 'venue' ) ) );
		$this->assertSame( array( 'events' => 'The Royal' ), $this->cards() );
	}

	public function test_mixed_terms_keep_the_slot_order(): void {
		$this->visit_post(
			array( 'artist', 'festival', 'location' ),
			array(
				'artist'    => array( 'artist' ),
				'wire'      => array( 'festival', 'location' ),
				'events'    => array( 'location' ),
				'community' => array( 'location' ),
			)
		);
		$this->assertSame(
			array(
				'artist'    => 'Kid Lake',
				'events'    => 'Charleston',
				'wire'      => 'High Water',
				'community' => 'Charleston',
			),
			$this->cards()
		);
	}

	public function test_a_post_without_destinations_renders_nothing(): void {
		$this->visit_post( array( 'artist', 'location' ), array() );
		$this->assertSame( array(), $this->cards() );
		$this->assertSame( '', $this->render_bridge() );
	}

	public static function idle_states(): array {
		return array(
			'default'   => array( '' ),
			'paused'    => array( 'paused' ),
			'completed' => array( 'completed' ),
		);
	}

	/** @dataProvider idle_states */
	public function test_an_idle_experiment_leaves_the_normal_bridge( string $state ): void {
		$this->visit_post( array( 'location' ), array( 'events' => array( 'location' ) ) );
		if ( '' !== $state ) {
			$this->set_lifecycle( $state );
		}
		$html = $this->render_bridge();

		$this->assertStringContainsString( 'Charleston', $html );
		$this->assertStringNotContainsString( 'data-ec-experiment-', $html );
		$this->assertStringNotContainsString( self::INERT_CANDIDATE, $html );
		$this->assertFalse( wp_script_is( self::SCRIPT ) );
		// Asking Network for the attributes enqueues this script.
		$this->assertFalse( wp_script_is( self::ASSIGNMENT ) );
	}

	public function test_an_active_experiment_renders_inert_control_markup(): void {
		$post_id = $this->visit_post( array( 'location' ), array( 'events' => array( 'location' ) ) );
		$this->set_lifecycle( 'active' );
		$html = $this->render_bridge();

		$this->assertStringContainsString( 'network-bridge-links ec-cross-site-links', $html );
		$this->assertStringContainsString( 'button-tertiary button-small ec-cross-site-link network-bridge-link', $html );
		$this->assertTrue( wp_style_is( 'extrachill-network-bridge' ) );
		$this->assertStringContainsString( 'utm_medium=network_bridge', $html );
		$this->assertSame( 1, substr_count( $html, 'data-ec-experiment-key="geo-bridge-holdout"' ) );
		$this->assertStringContainsString( 'data-ec-experiment-variant="control"', $html );
		$this->assertStringContainsString( self::INERT_CANDIDATE, $html );
		$this->assertMatchesRegularExpression( '~^\s*<div class="network-bridge-section related-tax-section"[^>]* hidden>~', $html, 'Geography alone is hidden in control.' );
		$this->assertTrue( wp_script_is( self::SCRIPT ) );
		$this->assertTrue( wp_script_is( self::ASSIGNMENT ) );
		$this->assertSame( array( self::ASSIGNMENT ), wp_scripts()->registered[ self::SCRIPT ]->deps );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( $html, $this->render_bridge(), 'Cached markup is the same for every visitor.' );
		$this->assertStringContainsString( esc_attr( wp_json_encode( array( 'post_id' => $post_id ) ) ), $html );
	}

	public function test_network_accepts_the_holdout_definition(): void {
		$this->assertSame( array( self::EXPERIMENT ), array_keys( extrachill_blog_register_bridge_experiment( array() ) ) );

		$definition = extrachill_get_normalized_experiment_definitions()[ self::EXPERIMENT ];
		$this->assertSame( self::EXPERIMENT, $definition['key'] );
		$this->assertSame( 1, $definition['definition_version'] );
		$this->assertSame( 'weighted_random', $definition['assignment_policy'] );
		$this->assertSame( 'inactive', $definition['default_state'] );
		$this->assertSame(
			array(
				'control'   => 50,
				'treatment' => 50,
			),
			$definition['variants']
		);
		$this->assertSame( array( self::SURFACE ), $definition['surfaces'] );
	}

	public function test_only_published_posts_on_the_bridge_surface_are_eligible(): void {
		$post_id = $this->visit_post( array( 'location' ), array( 'events' => array( 'location' ) ) );
		$this->set_lifecycle( 'active' );
		$this->assertTrue( $this->is_eligible( $post_id ) );
		$this->assertFalse( $this->is_eligible( $post_id, 'other-surface' ) );
		$this->assertFalse( extrachill_blog_geographic_bridge_experiment_eligible( array( 'post_id' => (string) $post_id ), 'other-surface' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertFalse( $this->is_eligible( $post_id ) );
	}

	public function test_a_missing_assignment_script_drops_only_geography(): void {
		$this->visit_post(
			array( 'artist', 'location' ),
			array(
				'artist' => array( 'artist' ),
				'events' => array( 'location' ),
			)
		);
		$this->set_lifecycle( 'active' );
		$this->assertStringContainsString( 'Charleston', $this->render_bridge() );

		wp_deregister_script( self::ASSIGNMENT );
		$html = $this->render_bridge();
		$this->assertStringContainsString( 'Kid Lake', $html );
		$this->assertStringNotContainsString( 'Charleston', $html );
		$this->assertStringNotContainsString( 'data-ec-experiment-', $html );
	}

	public function test_an_unusable_experiment_leaves_geography_empty(): void {
		$this->visit_post( array( 'location' ), array( 'events' => array( 'location' ) ) );
		$this->set_lifecycle( 'active' );
		$this->assertNotSame( '', $this->render_bridge() );

		add_filter(
			'extrachill_experiment_definitions',
			static function ( array $definitions ): array {
				$definitions[ self::EXPERIMENT ]['surfaces'] = array( 'other-surface' );
				return $definitions;
			},
			20
		);
		$this->assertTrue( extrachill_experiment_is_active( self::EXPERIMENT ) );
		$this->assertSame( '', $this->render_bridge() );
	}

	/** Assignment, storage and reporting belong to Network and Analytics. */
	public function test_the_bridge_has_no_experiment_substrate_of_its_own(): void {
		$source = file_get_contents( EXTRACHILL_BLOG_PLUGIN_DIR . 'inc/single/network-bridge.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source inspection.
		foreach ( array( 'get_site_option(', 'update_site_option(', 'update_option(', 'set_transient(', 'wp_cache_add(', 'wp_cache_set(', 'random_int(', 'mt_rand(', 'hash_hmac(', '$_COOKIE', 'EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION', 'extrachill_analytics', 'experiment_report', "extrachill_experiment_assignment'", "extrachill_experiment_exposure'" ) as $substrate ) {
			$this->assertStringNotContainsString( $substrate, $source );
		}
	}
}
