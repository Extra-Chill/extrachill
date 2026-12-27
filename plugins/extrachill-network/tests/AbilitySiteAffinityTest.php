<?php
/**
 * Each site publishes its REST-visible ability names; other sites resolve owners from them.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/CrossSiteHttpFixtures.php';
require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/** A registered ability that counts how often the registry is enumerated for publication. */
final class ScanCountingAbility extends WP_Ability {
	public static int $scans = 0;

	public function get_meta_item( string $key, $default_value = null ) {
		self::$scans += 'show_in_rest' === $key ? 1 : 0;
		return parent::get_meta_item( $key, $default_value );
	}
}

/**
 * @group cross-site
 * @group abilities
 */
final class AbilitySiteAffinityTest extends WP_UnitTestCase {
	use CrossSiteHttpFixtures;
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const MAIN   = 'ec_site_abilities_main';
	private const EVENTS = 'ec_site_abilities_events';

	/** Reads of any site's publication. */
	private int $reads = 0;

	/** Publications written. */
	private int $writes = 0;

	/** Every site that owns an ability in the production snapshot. */
	protected static function network_site_keys(): array {
		return array( 'community', 'shop', 'artist', 'events', 'docs', 'wire', 'studio', 'auth' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->intercept_http();
		foreach ( array_keys( ec_get_blog_ids() ) as $site_key ) {
			delete_site_option( 'ec_site_abilities_' . $site_key );
			delete_site_option( 'ec_site_ability_catalog_' . $site_key );
			delete_site_option( 'ec_site_ability_catalog_hash_' . $site_key );
		}
		$this->clear_schedule();

		$this->reads = 0;
		foreach ( array_keys( ec_get_blog_ids() ) as $site_key ) {
			add_filter(
				'pre_site_option_ec_site_abilities_' . $site_key,
				function ( $value ) {
					++$this->reads;
					return $value;
				}
			);
		}
		$this->writes = 0;
		$count        = function ( string $option ): void {
			if ( str_starts_with( $option, 'ec_site_abilities_' ) || str_starts_with( $option, 'ec_site_ability_catalog_' ) ) {
				++$this->writes;
			}
		};
		add_action( 'add_site_option', $count );
		add_action( 'update_site_option', $count );

		$this->register_test_ability( 'external/local', array( 'ability_class' => ScanCountingAbility::class ) );
		$this->register_test_ability( 'external/private', array( 'meta' => array( 'show_in_rest' => false ) ) );
		ScanCountingAbility::$scans = 0;
	}

	public function tear_down() {
		$this->unregister_test_abilities();
		$this->assertSame( array(), $this->http_requests, 'Affinity never uses the network.' );
		$this->tear_down_network_sites();
	}

	private function clear_schedule(): void {
		wp_clear_scheduled_hook( 'ec_publish_site_abilities' );
		wp_clear_scheduled_hook( 'ec_refresh_site_abilities' );
	}

	/** Run one plugin callback of a hook, without the unrelated work Core attaches to it. */
	private function run_hooked( string $hook, string $callback ): void {
		$this->assertNotFalse( has_action( $hook, $callback ), "{$callback} must run on {$hook}." );
		$callback();
	}

	/** Run a callback as if a request had booted on that site, not switched to it. */
	private function booted_on( string $site_key, callable $callback ): void {
		$this->on_site(
			$site_key,
			static function () use ( $callback ): void {
				$stack                         = $GLOBALS['_wp_switched_stack'];
				$GLOBALS['_wp_switched_stack'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				try {
					$callback();
				} finally {
					$GLOBALS['_wp_switched_stack'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				}
			}
		);
	}

	/** Names published by one site, without those other plugins registered. */
	private function published( string $option ): array {
		$names = get_site_option( $option )['names'] ?? array();
		return array_values( array_filter( $names, static fn ( $name ) => str_starts_with( $name, 'external/' ) ) );
	}

	public function test_ordinary_boot_does_no_publication_work(): void {
		$this->run_hooked( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );

		$this->assertSame( 0, ScanCountingAbility::$scans );
		$this->assertSame( 0, $this->reads );
		$this->assertFalse( wp_next_scheduled( 'ec_publish_site_abilities' ) );
		$this->assertSame( array(), ec_get_network_ability_owner_index() );
		$this->assertSame( 0, ScanCountingAbility::$scans, 'An empty store does not trigger discovery.' );
	}

	public function test_admin_visit_publishes_visible_names_once(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->run_hooked( 'admin_init', 'ec_schedule_site_ability_publication' );
		$this->assertSame( 0, ScanCountingAbility::$scans, 'Front-end AJAX does not enumerate abilities.' );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->run_hooked( 'admin_init', 'ec_schedule_site_ability_publication' );
		$this->assertSame( 'ec_every_fifteen_minutes', wp_get_schedule( 'ec_publish_site_abilities' ) );
		$this->assertSame( array( 'external/local' ), $this->published( self::MAIN ) );

		$this->run_hooked( 'admin_init', 'ec_schedule_site_ability_publication' );
		$this->assertSame( 1, ScanCountingAbility::$scans, 'A later visit does not rescan.' );
		$this->assertSame( 3, $this->writes );

		add_filter( 'pre_site_option_ec_site_ability_catalog_main', fn () => $this->fail( 'An unchanged run must not load the catalog.' ) );
		$this->run_hooked( 'ec_refresh_site_abilities', 'ec_publish_site_abilities' );
		$this->assertSame( 2, ScanCountingAbility::$scans );
		$this->assertSame( 3, $this->writes, 'An unchanged run writes neither names nor catalog.' );
	}

	public function test_catalog_matches_the_core_rest_list_without_a_logged_in_publisher(): void {
		$this->register_test_ability(
			'external/empty-properties',
			array(
				'input_schema' => array(
					'type'              => 'object',
					'properties'        => (object) array(),
					'validate_callback' => static fn () => true,
				),
			)
		);

		wp_set_current_user( 0 );
		$this->assertNull( ec_get_site_ability_catalog( 'main' ) );
		ec_publish_site_abilities();
		$this->assertSame( 0, get_current_user_id() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' );
		$request->set_query_params(
			array(
				'category' => 'extrachill-network',
				'_fields'  => 'name,label,description,category,input_schema',
				'per_page' => 100,
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$server   = rest_get_server();
		$response = rest_filter_response_fields( $response, $server, $request );
		$rest     = array_column( $server->response_to_data( $response, false ), null, 'name' );
		$stored   = array_column( json_decode( get_site_option( 'ec_site_ability_catalog_main' ) ), null, 'name' );
		$catalog  = array_column( ec_get_site_ability_catalog( 'main' ), null, 'name' );
		foreach ( array( 'external/local', 'external/empty-properties' ) as $name ) {
			$json = wp_json_encode( $rest[ $name ] );
			$this->assertSame( $json, wp_json_encode( $stored[ $name ] ) );
			$this->assertSame( json_decode( $json, true ), $catalog[ $name ] );
		}
		$this->assertArrayNotHasKey( 'external/private', $catalog );
		$this->assertSame( '{}', wp_json_encode( $stored['external/empty-properties']->input_schema->properties ) );
		$this->assertArrayNotHasKey( 'validate_callback', $catalog['external/empty-properties']['input_schema'] );
	}

	public function test_schema_change_republishes_the_catalog_but_not_names(): void {
		ec_publish_site_abilities();
		$before       = get_site_option( self::MAIN );
		$this->writes = 0;
		$this->unregister_test_abilities();
		$this->register_test_ability( 'external/local', array( 'input_schema' => array( 'type' => 'string' ) ) );
		ec_publish_site_abilities();

		$this->assertSame( 2, $this->writes, 'Only the catalog and its fingerprint are written.' );
		$this->assertSame( $before, get_site_option( self::MAIN ) );
		$catalog = array_column( ec_get_site_ability_catalog( 'main' ), null, 'name' );
		$this->assertSame( array( 'type' => 'string' ), $catalog['external/local']['input_schema'] );
	}

	public function test_two_cron_bootstraps_schedule_one_fifteen_minute_event(): void {
		$hook = 'ec_publish_site_abilities';
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->run_hooked( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );
		$schedule_attempts = did_filter( 'pre_schedule_event' );
		$this->run_hooked( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );
		$this->assertSame( $schedule_attempts, did_filter( 'pre_schedule_event' ), 'The second bootstrap does not try to schedule another event.' );

		$event = wp_get_scheduled_event( $hook );
		$this->assertNotFalse( $event );
		$this->assertSame( 'ec_every_fifteen_minutes', $event->schedule );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, $event->interval );
		$this->assertSame( 1, wp_clear_scheduled_hook( $hook ) );
	}

	public function test_plugin_changes_queue_a_fresh_bootstrap(): void {
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
			$this->clear_schedule();
			$this->run_hooked( $hook, 'ec_queue_site_ability_publication' );

			$this->assertNotFalse( wp_next_scheduled( 'ec_refresh_site_abilities' ), $hook );
			$this->assertFalse( wp_get_schedule( 'ec_refresh_site_abilities' ), "{$hook} schedules one run." );
		}
		$this->assertSame( 0, ScanCountingAbility::$scans, 'This request may still hold the old plugin set.' );
	}

	public function test_cron_schedules_and_publishes_a_site_without_admin_visits(): void {
		ec_publish_site_abilities();
		$this->register_test_ability( 'external/events' );
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->booted_on(
			'events',
			function (): void {
				$this->clear_schedule();
				$this->run_hooked( 'wp_loaded', 'ec_schedule_site_ability_publication_on_cron' );
				$this->assertSame( 'ec_every_fifteen_minutes', wp_get_schedule( 'ec_publish_site_abilities' ) );
				$this->run_hooked( 'ec_publish_site_abilities', 'ec_publish_site_abilities' );
			}
		);

		$this->assertSame( 6, $this->writes );
		$this->assertSame( array( 'external/local' ), $this->published( self::MAIN ), 'Other publications are kept.' );
		$this->assertSame( array( 'external/events', 'external/local' ), $this->published( self::EVENTS ) );
	}

	public function test_switched_context_never_publishes(): void {
		$this->on_site( 'events', static fn () => ec_publish_site_abilities() );

		$this->assertSame( 0, ScanCountingAbility::$scans );
		$this->assertSame( 0, $this->writes );
	}

	public function test_ownership_requires_a_single_active_publisher(): void {
		update_site_option( 'ec_site_abilities_community', array( 'names' => array( 'external/shared' ) ) );
		update_site_option( self::EVENTS, array( 'names' => array( 'external/events', 'external/shared' ) ) );

		$this->assertSame( 'events', ec_get_ability_site_affinity( 'external/events' ) );
		$this->assertNull( ec_get_ability_site_affinity( 'external/shared' ), 'Ambiguous ownership is not guessed.' );
		$this->assertSame( array( 'external/events' => 'events' ), ec_get_network_abilities() );
		$this->assertSame(
			array(
				'community' => true,
				'events'    => true,
			),
			ec_get_network_ability_owner_index()['external/shared']
		);

		update_blog_status( (int) ec_get_blog_id( 'events' ), 'archived', '1' );
		$this->assertSame( array( 'external/shared' => 'community' ), ec_get_network_abilities(), 'An inactive site owns nothing.' );
	}

	public function test_local_registration_wins_without_reading_the_store(): void {
		update_site_option( self::EVENTS, array( 'names' => array( 'external/private' ) ) );
		$this->reads = 0;

		$this->assertNull( ec_get_ability_site_affinity( 'external/private' ), 'Even one hidden from REST.' );
		$this->assertSame( 0, $this->reads );
		ec_get_ability_site_affinity( 'external/unknown' );
		$this->assertGreaterThan( 0, $this->reads, 'Any other name reads the store.' );
	}

	public function test_removed_abilities_lose_their_claims(): void {
		$publish = fn () => $this->run_hooked( 'ec_publish_site_abilities', 'ec_publish_site_abilities' );
		$this->booted_on( 'events', $publish );
		$this->assertArrayHasKey( 'external/local', ec_get_network_ability_owner_index() );

		$this->unregister_test_abilities();
		$this->booted_on( 'events', $publish );

		$this->assertArrayNotHasKey( 'external/local', ec_get_network_ability_owner_index() );
	}

	/**
	 * A null owner in the snapshot does not say whether the name was local or
	 * ambiguous, so those names are not published here.
	 */
	public function test_production_snapshot_resolves_to_the_same_owners(): void {
		$snapshot = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/ability-affinity-snapshot.json' ), true, 512, JSON_THROW_ON_ERROR )['owner'];
		$this->assertCount( 990, $snapshot );
		$owned = array_filter( $snapshot );
		foreach ( array_unique( $owned ) as $site_key ) {
			update_site_option( 'ec_site_abilities_' . $site_key, array( 'names' => array_keys( $owned, $site_key, true ) ) );
		}

		$switches = $this->count_blog_switches(
			function () use ( $snapshot, $owned ): void {
				$this->assertEquals( $owned, ec_get_network_abilities() );
				foreach ( $snapshot as $name => $owner ) {
					// The sandbox registers some of these itself; a local registration wins.
					$this->assertSame( wp_has_ability( $name ) ? null : $owner, ec_get_ability_site_affinity( $name ), $name );
				}
			}
		);

		$this->assertSame( 0, $switches );
		$this->assertSame( 0, ScanCountingAbility::$scans, 'Resolution never enumerates the registry.' );
	}
}
