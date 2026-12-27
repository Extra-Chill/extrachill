<?php
/**
 * Owner-published activity projections (#1835): owners build through their own
 * ability into their own blog cache, and consumers read it in-process.
 *
 * Each test puts an ability with a known result under the owner's name, replacing the
 * real one when the owning plugin is loaded.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class OwnerProjectionsTest extends WP_UnitTestCase {

	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const EVENTS_ABILITY    = 'data-machine-events/events-by-term';
	private const SHOWS_ABILITY     = 'extrachill-events/events-by-artist';
	private const TONIGHT_ABILITY   = 'extrachill-events/events-tonight';
	private const COMMUNITY_ABILITY = 'extrachill/community-recent-public-activity';
	private const WIRE_ABILITY      = 'extrachill-news-wire/get-recent-activity';
	private const EVENTS_INPUT      = array(
		'taxonomy'  => 'artist',
		'term_slug' => 'test-artist',
		'scope'     => 'all',
		'limit'     => 4,
	);

	/** URLs requested over HTTP during the test. */
	private array $requests = array();

	/** Owner ability calls as array( blog ID, ability, input ). */
	private array $executions = array();

	/** What the events ability returns. */
	private $events_result;

	/** What the events-by-artist ability returns. */
	private $shows_result = array(
		'taxonomy'  => 'artist',
		'term_id'   => 901,
		'term_slug' => 'test-artist',
		'found'     => true,
		'upcoming'  => array( array( 'title' => 'Next show' ) ),
		'past'      => array( array( 'title' => 'Last show' ) ),
	);

	/** What the tonight ability returns. */
	private $tonight_result = array(
		'schema_version' => '1',
		'items'          => array( array( 'title' => 'Tonight' ) ),
	);

	/** What the Wire ability returns. */
	private $wire_result;

	protected static function network_site_keys(): array {
		return array( 'community', 'events', 'wire', 'artist' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->register_owner_post_type( 'data_machine_events', array( 'artist' ) );
		$this->register_owner_post_type( 'artist_profile', array(), array( 'rewrite' => array( 'slug' => 'artists' ) ) );
		$this->register_owner_post_type( 'topic' );
		$this->register_owner_post_type( 'reply' );
		$this->register_owner_post_type( 'news_wire' );
		$this->requests      = array();
		$this->executions    = array();
		$this->events_result = array(
			'upcoming' => array( array( 'title' => 'Next show' ) ),
			'past'     => array( array( 'title' => 'Last show' ) ),
		);
		$this->register_owner_ability( self::EVENTS_ABILITY, fn () => $this->events_result );
		$this->register_owner_ability( self::SHOWS_ABILITY, fn () => $this->shows_result );
		$this->register_owner_ability( self::TONIGHT_ABILITY, fn () => $this->tonight_result );
		$this->register_owner_ability(
			self::COMMUNITY_ABILITY,
			static fn ( $input ) => array(
				'schema_version' => '1',
				'items'          => array( array( 'title' => 'Feed ' . wp_json_encode( $input ) ) ),
			)
		);
		$this->wire_result = array(
			'schema_version' => '1',
			'items'          => array( array( 'title' => 'Dispatch' ) ),
		);
		$this->register_owner_ability( self::WIRE_ABILITY, fn () => $this->wire_result );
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

	public function tear_down() {
		wp_unregister_ability( self::EVENTS_ABILITY );
		wp_unregister_ability( self::SHOWS_ABILITY );
		wp_unregister_ability( self::TONIGHT_ABILITY );
		wp_unregister_ability( self::COMMUNITY_ABILITY );
		wp_unregister_ability( self::WIRE_ABILITY );
		$this->tear_down_network_sites();
	}

	/** Nothing in the projection lifecycle uses HTTP. */
	protected function assert_post_conditions() {
		$this->assertSame( array(), $this->requests );
		parent::assert_post_conditions();
	}

	private function register_owner_ability( string $name, callable $result ): void {
		if ( wp_has_ability( $name ) ) {
			wp_unregister_ability( $name );
		}
		$ability = WP_Abilities_Registry::get_instance()->register(
			$name,
			array(
				'label'               => $name,
				'description'         => $name,
				'category'            => 'extrachill-network',
				'input_schema'        => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => function ( $input ) use ( $name, $result ) {
					$this->executions[] = array( get_current_blog_id(), $name, $input );
					return $result( $input );
				},
			)
		);
		$this->assertNotNull( $ability );
	}

	private function events_key( string $slug = 'test-artist' ): string {
		return ec_owner_projection_key( 'events-artist-activity', ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => $slug ) ) );
	}

	private function read_events( string $slug = 'test-artist' ): ?array {
		return ec_get_owner_projection( 'events-artist-activity', array( 'term_slug' => $slug ) );
	}

	/** Queued events for a hook on a site, as array( args, timestamp ). */
	private function queued( string $site_key, string $hook ): array {
		return $this->on_site(
			$site_key,
			static function () use ( $hook ): array {
				$queued = array();
				foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
					foreach ( $hooks[ $hook ] ?? array() as $event ) {
						$queued[] = array( $event['args'], $timestamp );
					}
				}
				return $queued;
			}
		);
	}

	private function pending(): array {
		return $this->on_site( 'events', 'ec_owner_projection_pending' );
	}

	private function pending_slugs(): array {
		$slugs = array_column( array_column( $this->pending(), 'input' ), 'term_slug' );
		sort( $slugs );
		return $slugs;
	}

	/** Forget queued work, as a completed drain would. */
	private function clear_events_queue(): void {
		$this->on_site(
			'events',
			static function (): void {
				delete_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT );
				wp_clear_scheduled_hook( EC_OWNER_PROJECTION_DRAIN_HOOK );
			}
		);
	}

	private function create_event( array $artists ): int {
		$event = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		wp_set_object_terms( $event, $artists, 'artist' );
		return $event;
	}

	public function test_lifecycle_and_change_hooks_are_registered(): void {
		$this->assertFalse( has_action( 'ec_refresh_owner_projection' ), 'The per-key refresh event is gone.' );
		$hooks = array(
			'ec_drain_owner_projections'   => 'ec_drain_owner_projections',
			'ec_rebuild_owner_projection'  => 'ec_rebuild_owner_projection',
			'ec_owner_projection_backstop' => 'ec_owner_projection_backstop',
			'init'                         => 'ec_owner_projection_register_backstop',
			'wp_after_insert_post'         => 'ec_owner_projection_event_saved',
			'before_delete_post'           => 'ec_owner_projection_event_deleted',
			'set_object_terms'             => 'ec_owner_projection_event_terms_set',
			'extrachill_cache_purge_post'  => 'ec_owner_projection_event_offer_changed',
			'added_post_meta'              => 'ec_owner_projection_artist_profile_bound',
			'updated_post_meta'            => 'ec_owner_projection_artist_profile_bound',
			'added_term_meta'              => 'ec_owner_projection_artist_term_bound',
			'updated_term_meta'            => 'ec_owner_projection_artist_term_bound',
			'transition_post_status'       => 'ec_owner_projection_forum_post_transition',
			'wp_insert_comment'            => 'ec_owner_projection_comment_inserted',
			'transition_comment_status'    => 'ec_owner_projection_comment_transition',
			'edit_comment'                 => 'ec_owner_projection_comment_changed',
			'delete_comment'               => 'ec_owner_projection_comment_changed',
		);
		foreach ( $hooks as $hook => $callback ) {
			$this->assertNotFalse( has_action( $hook, $callback ), $hook );
		}
		$this->assertNotFalse( has_action( 'transition_post_status', 'ec_owner_projection_wire_post_transition' ) );
		$this->assertNotFalse( has_action( 'transition_post_status', 'ec_owner_projection_artist_profile_transition' ) );
	}

	public function test_keys_are_stable_per_artist_and_invalid_input_is_refused(): void {
		$this->assertSame( ec_owner_projection_key( 'events-artist-activity', self::EVENTS_INPUT ), $this->events_key() );
		$this->assertNotSame( $this->events_key(), $this->events_key( 'other-artist' ) );
		$this->assertNull( ec_owner_projection_normalize_community_input( array( 'artist_slug' => 'Not Valid!' ) ) );
		$this->assertNull( ec_owner_projection_normalize_community_input( array( 'activity_types' => array( 'mention' ) ) ) );
		$this->assertFalse( ec_schedule_owner_projection_refresh( 'events-artist-activity', array( 'term_slug' => 'Not Valid!' ) ) );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_reads_return_only_valid_owner_envelopes(): void {
		$key   = $this->events_key();
		$store = fn ( array $value ) => $this->on_site( 'events', static fn () => set_transient( $key, $value, HOUR_IN_SECONDS ) );

		$this->assertNull( ec_read_owner_projection( 'events', $key ) );
		$store(
			array(
				'schema_version' => '1',
				'items'          => array( array( 'title' => 'Show' ) ),
			)
		);
		$this->assertSame( array( array( 'title' => 'Show' ) ), ec_read_owner_projection( 'events', $key )['items'] );
		$this->assert_blog_context( 1, 0 );
		$store( array( 'items' => array() ) );
		$this->assertNull( ec_read_owner_projection( 'events', $key ), 'An invalid value reads null.' );
		$this->assertNull( ec_read_owner_projection( 'nowhere', $key ), 'An unknown site reads null.' );
	}

	public function test_a_cold_read_queues_its_key_once(): void {
		$this->assertNull( $this->read_events() );

		$expected = array(
			$this->events_key() => array(
				'name'  => 'events-artist-activity',
				'input' => self::EVENTS_INPUT,
			),
		);
		$this->assertSame( $expected, $this->pending() );
		$this->assertSame( array( array() ), array_column( $this->queued( 'events', 'ec_drain_owner_projections' ), 0 ), 'One argument-less drain on the events blog.' );
		$this->assert_blog_context( 1, 0 );

		$writes = 0;
		add_filter(
			'pre_set_transient_' . EC_OWNER_PROJECTION_PENDING_TRANSIENT,
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$this->assertNull( $this->read_events() );
		$this->assertSame( $expected, $this->pending() );
		$this->assertSame( 0, $writes, 'A repeated miss does not rewrite the pending set.' );
		$this->assertCount( 1, $this->queued( 'events', 'ec_drain_owner_projections' ) );
	}

	public function test_only_a_cold_read_keeps_the_page_out_of_the_page_cache(): void {
		$key = ec_owner_projection_key( 'wire-recent-activity', array( 'limit' => 4 ) );
		$this->on_site( 'wire', static fn () => ec_build_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) ) );
		// Constants outlive a test, so an earlier cold read may have set it already.
		$before = defined( 'DONOTCACHEPAGE' );
		$this->assertNotNull( ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) ) );
		$this->assertSame( $before, defined( 'DONOTCACHEPAGE' ), 'A warm read leaves the page cacheable.' );

		$this->on_site( 'wire', static fn () => delete_transient( $key ) );
		$this->assertNull( ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_a_sweep_is_capped_and_drained_in_batches(): void {
		$this->read_events();
		for ( $i = 0; $i < 260; $i++ ) {
			$this->read_events( 'sweep-' . $i );
		}
		$pending = $this->pending();
		$this->assertCount( 200, $pending );
		$this->assertArrayHasKey( $this->events_key(), $pending );
		$this->assertSame( 'sweep-198', end( $pending )['input']['term_slug'], 'A full set keeps the queued keys and drops new ones.' );
		$this->assertFalse( ec_schedule_owner_projection_refresh( 'events-artist-activity', array( 'term_slug' => 'one-more' ) ) );
		$this->assertCount( 1, $this->queued( 'events', 'ec_drain_owner_projections' ) );

		$this->assertSame( 0, ec_drain_owner_projections(), 'A blog with no pending set drains nothing.' );
		$this->assertSame( array(), $this->executions );

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		// WP-Cron unschedules an event before running it.
		wp_clear_scheduled_hook( EC_OWNER_PROJECTION_DRAIN_HOOK );
		$this->assertSame( 50, ec_drain_owner_projections() );
		$this->assertCount( 50, $this->executions );
		$this->assertSame( self::EVENTS_INPUT, $this->executions[0][2], 'The oldest keys are built first.' );
		$this->assertCount( 150, $this->pending() );
		$this->assertCount( 1, $this->queued( 'events', 'ec_drain_owner_projections' ), 'The drain requeues itself while keys remain.' );

		for ( $run = 0; $run < 3; $run++ ) {
			wp_clear_scheduled_hook( EC_OWNER_PROJECTION_DRAIN_HOOK );
			ec_drain_owner_projections();
		}
		$this->assertCount( 200, $this->executions );
		$this->assertFalse( get_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT ), 'An empty set is deleted.' );
		$this->assertSame( array(), $this->queued( 'events', 'ec_drain_owner_projections' ) );
	}

	public function test_only_the_owner_builds_and_consumers_read_the_result(): void {
		$this->assertNull( ec_build_owner_projection( 'events-artist-activity', self::EVENTS_INPUT ), 'A non-owner blog never builds.' );
		$this->assertSame( array(), $this->executions );

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$built = ec_build_owner_projection( 'events-artist-activity', self::EVENTS_INPUT );
		$this->assertSame(
			array(
				'schema_version' => '1',
				'items'          => array( array( 'title' => 'Next show' ), array( 'title' => 'Last show' ) ),
			),
			$built,
			'Upcoming rows, then past rows.'
		);
		$this->assertSame( array( array( (int) ec_get_blog_id( 'events' ), self::EVENTS_ABILITY, self::EVENTS_INPUT ) ), $this->executions );
		$this->assertSame( $built, get_transient( $this->events_key() ) );
		$this->assertSame( 10800, $this->transient_lifetimes[ $this->events_key() ], 'Projections outlive the hourly backstop.' );
		$this->assertArrayHasKey( $this->events_key(), get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION ) );
		restore_current_blog();

		$this->assertSame( $built, $this->read_events() );
		$this->assertSame( array(), $this->queued( 'events', 'ec_drain_owner_projections' ), 'A warm read schedules nothing.' );
	}

	public function test_a_failed_build_stores_a_brief_empty_envelope(): void {
		$this->events_result = new WP_Error( 'broken', 'Broken' );
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );

		$this->assertSame( array(), ec_build_owner_projection( 'events-artist-activity', array( 'term_slug' => 'broken' ) )['items'] );
		$this->assertSame( 600, $this->transient_lifetimes[ $this->events_key( 'broken' ) ] );
	}

	public function test_event_changes_queue_the_artists_involved(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$event = $this->create_event( array( 'artist-one', 'artist-two' ) );
		$this->clear_events_queue();

		wp_update_post(
			array(
				'ID'         => $event,
				'post_title' => 'Renamed',
			)
		);
		$this->assertSame( array( 'artist-one', 'artist-two' ), $this->pending_slugs() );
		$this->assertCount( 1, $this->queued( 'events', 'ec_drain_owner_projections' ) );

		$post = self::factory()->post->create();
		wp_set_object_terms( $post, array( 'post-artist' ), 'artist' );
		wp_update_post( array( 'ID' => $post ) );
		$this->assertSame( array( 'artist-one', 'artist-two' ), $this->pending_slugs(), 'Other post types are ignored.' );

		$this->clear_events_queue();
		wp_set_object_terms( $event, array( 'artist-two', 'new-artist' ), 'artist' );
		$this->assertSame( array( 'artist-one', 'new-artist' ), $this->pending_slugs(), 'Both sides of an artist change are queued.' );
		$this->assertCount( 1, $this->queued( 'events', 'ec_drain_owner_projections' ) );

		$this->clear_events_queue();
		wp_delete_post( $event, true );
		$this->assertSame( array( 'artist-two', 'new-artist' ), $this->pending_slugs(), 'Deleting an event queues its artists.' );
		$this->assertSame( array(), $this->executions, 'Change requests never build inline.' );
	}

	public function test_event_hooks_only_run_on_the_events_blog(): void {
		$event = $this->create_event( array( 'artist-one' ) );
		wp_update_post( array( 'ID' => $event ) );

		$this->assertSame( array(), $this->pending() );
		$this->assertSame( array(), $this->queued( 'events', 'ec_drain_owner_projections' ) );
	}

	public function test_public_forum_changes_schedule_one_delayed_rebuild(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$reply = self::factory()->post->create(
			array(
				'post_type'   => 'reply',
				'post_status' => 'pending',
			)
		);
		wp_update_post(
			array(
				'ID'          => $reply,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array(), $this->queued( 'community', 'ec_rebuild_owner_projection' ), 'Non-public changes are ignored.' );

		self::factory()->post->create( array( 'post_type' => 'topic' ) );
		$queued = $this->queued( 'community', 'ec_rebuild_owner_projection' );
		$this->assertSame( array( array( 'community-recent-activity' ) ), array_column( $queued, 0 ) );
		$this->assertGreaterThan( time(), $queued[0][1], 'The rebuild is delayed to coalesce bursts.' );
	}

	public function test_approving_a_comment_elsewhere_schedules_the_community_rebuild(): void {
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_approved' => '0',
			)
		);
		$this->assertSame( array(), $this->queued( 'community', 'ec_rebuild_owner_projection' ), 'Unapproved comments are ignored.' );

		wp_set_comment_status( $comment, 'approve' );
		$this->assertSame( array( array( 'community-recent-activity' ) ), array_column( $this->queued( 'community', 'ec_rebuild_owner_projection' ), 0 ) );
		$this->assertSame( array(), $this->queued( 'main', 'ec_rebuild_owner_projection' ) );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_a_community_rebuild_covers_seeds_and_active_artists(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$artist_input = ec_owner_projection_normalize_community_input(
			array(
				'artist_slug' => 'test-artist',
				'limit'       => 4,
			)
		);
		ec_build_owner_projection( 'community-recent-activity', $artist_input );
		$this->executions = array();

		$this->assertSame( 3, ec_rebuild_owner_projection( 'community-recent-activity' ) );
		$this->assertSame( array( array( 'limit' => 5 ), array( 'limit' => 3 ), $artist_input ), array_column( $this->executions, 2 ) );
		$this->assertIsArray( get_transient( ec_owner_projection_key( 'community-recent-activity', array( 'limit' => 5 ) ) ) );
		$this->assertSame( 0, ec_rebuild_owner_projection( 'events-artist-activity' ), 'A blog never rebuilds projections it does not own.' );
	}

	public function test_wire_limits_are_bounded(): void {
		foreach ( array( 0 => 1, 4 => 4, 20 => 20, 21 => 20 ) as $requested => $limit ) {
			$this->assertSame( array( 'limit' => $limit ), ec_owner_projection_normalize_wire_input( array( 'limit' => $requested ) ) );
		}
		$this->assertSame( array( 'limit' => 4 ), ec_owner_projection_normalize_wire_input( array() ) );
	}

	public function test_the_wire_drain_builds_a_cold_read_and_keeps_the_abilitys_envelope(): void {
		$read = static fn () => ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => 6 ) );
		$this->assertNull( $read() );
		$this->assertNull( $read() );
		$this->assertCount( 1, $this->queued( 'wire', EC_OWNER_PROJECTION_DRAIN_HOOK ) );
		$this->assertCount( 1, $this->on_site( 'wire', 'ec_owner_projection_pending' ) );
		$this->assertSame( array(), $this->executions, 'A read never builds.' );

		$this->on_site( 'wire', static fn () => do_action( EC_OWNER_PROJECTION_DRAIN_HOOK ) );
		$this->assertSame( array( array( (int) ec_get_blog_id( 'wire' ), self::WIRE_ABILITY, array( 'limit' => 6 ) ) ), $this->executions );
		$this->assertSame( $this->wire_result, $read() );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_the_wire_backstop_builds_the_homepage_seed(): void {
		$this->on_site( 'wire', static fn () => do_action( EC_OWNER_PROJECTION_BACKSTOP_HOOK ) );
		$this->assertSame( array( array( (int) ec_get_blog_id( 'wire' ), self::WIRE_ABILITY, array( 'limit' => 4 ) ) ), $this->executions );
		$this->assertSame( $this->wire_result, ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) ) );
	}

	public function test_failed_wire_builds_store_a_brief_empty_envelope(): void {
		$key      = ec_owner_projection_key( 'wire-recent-activity', array( 'limit' => 4 ) );
		$failures = array(
			new WP_Error( 'broken', 'Broken' ),
			array( 'items' => array() ),
		);
		foreach ( $failures as $failure ) {
			$this->wire_result = $failure;
			$this->on_site( 'wire', static fn () => ec_build_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) ) );
			$this->assertSame( array(), ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => 4 ) )['items'] );
			$this->assertSame( 600, $this->transient_lifetimes[ $key ] );
			$this->on_site( 'wire', static fn () => delete_transient( $key ) );
			unset( $this->transient_lifetimes[ $key ] );
		}
	}

	public function test_public_wire_changes_schedule_one_delayed_rebuild(): void {
		$queued = fn (): array => $this->queued( 'wire', EC_OWNER_PROJECTION_REBUILD_HOOK );
		self::factory()->post->create( array( 'post_type' => 'news_wire' ) );
		$this->assertSame( array(), $queued(), 'Other sites are ignored.' );

		switch_to_blog( (int) ec_get_blog_id( 'wire' ) );
		self::factory()->post->create();
		$story = self::factory()->post->create(
			array(
				'post_type'   => 'news_wire',
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array(), $queued(), 'Other post types and drafts are ignored.' );

		$changes = array(
			'enters publish'     => array( 'post_status' => 'publish' ),
			'edited in publish'  => array( 'post_title' => 'Corrected' ),
			'leaves publish'     => array( 'post_status' => 'draft' ),
		);
		foreach ( $changes as $label => $change ) {
			wp_update_post( array( 'ID' => $story ) + $change );
			wp_update_post( array( 'ID' => $story ) );
			$events = $queued();
			$this->assertSame( array( array( 'wire-recent-activity' ) ), array_column( $events, 0 ), $label );
			$this->assertGreaterThan( time(), $events[0][1], 'The rebuild is delayed to coalesce bursts.' );
			wp_clear_scheduled_hook( EC_OWNER_PROJECTION_REBUILD_HOOK, array( 'wire-recent-activity' ) );
		}
		$this->assertSame( array(), $this->executions, 'Change requests never build inline.' );
	}

	public function test_only_owner_blogs_schedule_one_hourly_backstop(): void {
		$recurrence = fn ( string $site_key ) => $this->on_site(
			$site_key,
			static function (): array {
				wp_clear_scheduled_hook( EC_OWNER_PROJECTION_BACKSTOP_HOOK );
				ec_owner_projection_register_backstop();
				ec_owner_projection_register_backstop();
				$recurrences = array();
				foreach ( (array) _get_cron_array() as $hooks ) {
					foreach ( $hooks[ EC_OWNER_PROJECTION_BACKSTOP_HOOK ] ?? array() as $event ) {
						$recurrences[] = $event['schedule'];
					}
				}
				return $recurrences;
			}
		);

		$this->assertSame( array(), $recurrence( 'main' ) );
		$this->assertSame( array( 'hourly' ), $recurrence( 'community' ) );
		$this->assertSame( array( 'hourly' ), $recurrence( 'events' ) );
		$this->assertSame( array( 'hourly' ), $recurrence( 'wire' ) );
	}

	public function test_the_events_backstop_rebuilds_active_artists_and_tonight(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( array( 'test-artist', 'broken' ) as $slug ) {
			ec_build_owner_projection( 'events-artist-activity', array( 'term_slug' => $slug ) );
		}
		$this->executions = array();

		$this->assertSame( 3, ec_owner_projection_backstop(), 'Both artists and tonight\'s shows.' );
		$this->assertEqualsCanonicalizing( array( self::EVENTS_ABILITY, self::EVENTS_ABILITY, self::TONIGHT_ABILITY ), array_column( $this->executions, 1 ) );
	}

	public function test_tonights_shows_purge_the_homepage_only_when_they_change(): void {
		require_once WP_PLUGIN_DIR . '/extrachill-cache/inc/cache-store.php';
		$main_id = (int) ec_get_blog_id( 'main' );
		$page    = extrachill_cache_file_path( extrachill_cache_key( extrachill_cache_normalize_url_identity( ec_get_site_url( 'main' ) . '/' ), 'mobile' ), $main_id );
		wp_mkdir_p( dirname( $page ) );
		$rebuild = function () use ( $page ): bool {
			file_put_contents( $page, 'cached' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable cache entry.
			$this->on_site( 'events', static fn () => ec_build_owner_projection( 'events-tonight', array() ) );
			clearstatcache();
			return is_file( $page );
		};

		$this->assertFalse( $rebuild(), 'First build.' );
		$this->assertSame( $this->tonight_result, ec_get_owner_projection( 'events-tonight', array() ) );
		$this->assertTrue( $rebuild(), 'Unchanged.' );
		$this->tonight_result['items'] = array( array( 'title' => 'Later' ) );
		$this->assertFalse( $rebuild(), 'Changed.' );
	}

	public function test_the_registry_keeps_the_most_recent_keys(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		for ( $i = 0; $i < 505; $i++ ) {
			ec_owner_projection_register( 'events-artist-activity', ec_owner_projection_normalize_events_artist_input( array( 'term_slug' => 'artist-' . $i ) ) );
		}

		$registry = get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION );
		$this->assertCount( 500, $registry );
		$this->assertSame( 'artist-5', reset( $registry )['input']['term_slug'] );
		$this->assertSame( 'artist-504', end( $registry )['input']['term_slug'] );
	}

	/** Create a main-site artist term bound to a profile. */
	private function create_bound_artist( string $slug, string $status = 'publish' ): int {
		$term_id    = $this->on_site( 'main', fn () => $this->create_artist_term( $slug, $slug ) );
		$profile_id = $this->create_artist_profile(
			array(
				'post_name'   => $slug,
				'post_status' => $status,
			),
			$term_id
		);
		$this->on_site( 'main', static fn () => update_term_meta( $term_id, '_artist_profile_id', $profile_id ) );
		return $term_id;
	}

	private function shows_key( int $term_id ): string {
		return ec_owner_projection_key( 'events-artist-shows', ec_owner_projection_normalize_artist_shows_input( array( 'artist_term_id' => $term_id ) ) );
	}

	private function build_shows( int $term_id ): ?array {
		return $this->on_site( 'events', static fn () => ec_build_owner_projection( 'events-artist-shows', array( 'artist_term_id' => $term_id ) ) );
	}

	/** Canonical artist terms waiting for a shows build. */
	private function pending_shows(): array {
		$ids = array_column( array_column( $this->pending(), 'input' ), 'artist_term_id' );
		sort( $ids );
		return $ids;
	}

	public function test_artist_shows_accept_only_a_positive_term_id(): void {
		$input = array(
			'artist_term_id' => 12,
			'scope'          => 'all',
			'limit'          => 12,
		);
		$this->assertSame( $input, ec_owner_projection_normalize_artist_shows_input( array( 'artist_term_id' => '12', 'limit' => 50 ) ) );
		foreach ( array( null, '', 0, -3, 'band', array( 4 ) ) as $invalid ) {
			$this->assertNull( ec_owner_projection_normalize_artist_shows_input( array( 'artist_term_id' => $invalid ) ) );
		}
		$this->assertNull( ec_owner_projection_normalize_artist_shows_input( array() ) );
	}

	public function test_artist_shows_store_the_ability_result_as_one_item(): void {
		$read = static fn () => ec_get_owner_projection( 'events-artist-shows', array( 'artist_term_id' => 12 ) );
		$this->assertNull( $read(), 'A cold miss reads null.' );
		$this->assertSame( array( 12 ), $this->pending_shows() );

		$this->on_site( 'events', static fn () => do_action( EC_OWNER_PROJECTION_DRAIN_HOOK ) );
		$this->assertSame( array( $this->shows_result ), $read()['items'] );
		$this->assertSame( 10800, $this->transient_lifetimes[ $this->shows_key( 12 ) ] );
		$this->assertSame( array( array( (int) ec_get_blog_id( 'events' ), self::SHOWS_ABILITY, ec_owner_projection_normalize_artist_shows_input( array( 'artist_term_id' => 12 ) ) ) ), $this->executions );
	}

	public function test_an_artist_without_an_events_term_is_a_full_length_empty_result(): void {
		$results = array(
			21 => new WP_Error( 'artist_mapping_missing', 'None', array( 'status' => 404 ) ),
			22 => array( 'found' => false ) + $this->shows_result,
		);
		foreach ( $results as $term_id => $result ) {
			$this->shows_result = $result;
			$this->clear_events_queue();
			$this->build_shows( $term_id );
			$this->assertSame( 10800, $this->transient_lifetimes[ $this->shows_key( $term_id ) ] );
			for ( $render = 0; $render < 2; $render++ ) {
				$this->assertSame( array(), ec_get_owner_projection( 'events-artist-shows', array( 'artist_term_id' => $term_id ) )['items'] );
			}
			$this->assertSame( array(), $this->pending_shows(), 'A stored empty result is not rebuilt on render.' );
		}
	}

	public function test_other_artist_shows_failures_keep_the_short_window(): void {
		$incomplete = $this->shows_result;
		unset( $incomplete['past'] );
		$failures = array(
			31 => new WP_Error( 'stale_artist_mapping', 'Stale', array( 'status' => 409 ) ),
			32 => new WP_Error( 'broken', 'Broken' ),
			33 => $incomplete,
		);
		foreach ( $failures as $term_id => $failure ) {
			$this->shows_result = $failure;
			$this->assertSame( array(), $this->build_shows( $term_id )['items'] );
			$this->assertSame( 600, $this->transient_lifetimes[ $this->shows_key( $term_id ) ] );
		}
	}

	public function test_the_backstop_seeds_every_published_bound_profile_outside_the_registry(): void {
		$bound = array( $this->create_bound_artist( 'band-one' ), $this->create_bound_artist( 'band-two' ) );
		$this->create_bound_artist( 'draft-band', 'draft' );
		$this->create_artist_profile( array( 'post_name' => 'unbound' ) );

		$this->on_site( 'events', static fn () => ec_build_owner_projection( 'events-artist-activity', self::EVENTS_INPUT ) );
		$registry         = $this->on_site( 'events', static fn () => get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION ) );
		$this->executions = array();
		$this->on_site( 'events', static fn () => do_action( EC_OWNER_PROJECTION_BACKSTOP_HOOK ) );

		$shows = array_values( array_filter( $this->executions, static fn ( $call ) => self::SHOWS_ABILITY === $call[1] ) );
		$this->assertEqualsCanonicalizing( $bound, array_column( array_column( $shows, 2 ), 'artist_term_id' ) );
		$this->assertSame( array( $this->events_key() ), array_keys( $registry ) );
		$this->assertSame( $registry, $this->on_site( 'events', static fn () => get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION ) ), 'Artist shows take no registry places.' );
	}

	public function test_event_changes_queue_the_shows_of_published_artists(): void {
		$one   = $this->create_bound_artist( 'band-one' );
		$two   = $this->create_bound_artist( 'band-two' );
		$draft = $this->create_bound_artist( 'draft-band', 'draft' );
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		// Mapped under another slug; the others match by exact slug.
		$renamed = $this->create_artist_term( 'renamed-band', 'Renamed Band' );
		$this->on_site( 'main', static fn () => update_term_meta( $two, '_extrachill_events_artist_term_id', $renamed ) );
		$event = $this->create_event( array( 'band-one', 'draft-band', 'no-profile' ) );

		$this->clear_events_queue();
		wp_update_post( array( 'ID' => $event ) );
		$this->assertSame( array( $one ), $this->pending_shows() );
		$this->assertNotContains( $draft, $this->pending_shows() );

		$this->clear_events_queue();
		wp_set_object_terms( $event, array( 'renamed-band' ), 'artist' );
		$this->assertSame( array( $one, $two ), $this->pending_shows(), 'Both sides of an artist change.' );

		$this->clear_events_queue();
		do_action( 'extrachill_cache_purge_post', $event );
		$this->assertSame( array( $two ), $this->pending_shows(), 'A ticket offer change.' );
		$this->assertSame( array(), $this->pending_slugs(), 'Offers are not part of the activity projection.' );

		$this->clear_events_queue();
		wp_trash_post( $event );
		$this->assertSame( array( $two ), $this->pending_shows(), 'Trashing.' );

		$this->clear_events_queue();
		wp_delete_post( $event, true );
		$this->assertSame( array( $two ), $this->pending_shows(), 'Deleting.' );
		$this->assertSame( array(), $this->executions, 'Change requests never build inline.' );
	}

	public function test_publishing_or_binding_a_profile_queues_its_shows(): void {
		$term_id = $this->create_bound_artist( 'new-band', 'draft' );
		$this->assertSame( array(), $this->pending_shows(), 'Drafts are ignored.' );

		$profile_id = (int) $this->on_site( 'main', static fn () => get_term_meta( $term_id, '_artist_profile_id', true ) );
		$this->on_site( 'artist', static fn () => wp_publish_post( $profile_id ) );
		$this->assertSame( array( $term_id ), $this->pending_shows(), 'Publishing.' );

		$this->clear_events_queue();
		$unbound = $this->create_artist_profile( array( 'post_name' => 'late-band' ) );
		$this->assertSame( array(), $this->pending_shows(), 'An unbound profile has no artist to queue.' );
		$late = $this->on_site( 'main', fn () => $this->create_artist_term( 'late-band', 'Late Band' ) );
		$this->on_site( 'artist', static fn () => update_post_meta( $unbound, '_artist_term_id', $late ) );
		$this->assertSame( array( $late ), $this->pending_shows(), 'The profile side of a binding.' );

		$this->clear_events_queue();
		$this->on_site( 'main', static fn () => update_term_meta( $late, '_artist_profile_id', $unbound ) );
		$this->assertSame( array( $late ), $this->pending_shows(), 'The term side of a binding.' );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_the_profile_page_is_purged_only_when_its_shows_change(): void {
		$term_id = $this->create_bound_artist( 'cached-band' );
		$url     = ec_get_artist_identity( array( 'term_id' => $term_id ) )['permalink'];
		$blog_id = (int) ec_get_blog_id( 'artist' );
		$key     = extrachill_cache_key( extrachill_cache_normalize_url_identity( $url ) );
		$path    = extrachill_cache_file_path( $key, $blog_id );
		$cache   = static fn () => extrachill_cache_write( $key, 'page', array(), $blog_id );

		$cache();
		$this->assertFileExists( $path );
		$this->shows_result['upcoming'][0]['links'] = new stdClass();
		$this->build_shows( $term_id );
		$this->assertFileDoesNotExist( $path, 'The first stored value.' );

		// The ability returns a new, equal links object every time it runs.
		$cache();
		$this->shows_result['upcoming'][0]['links'] = new stdClass();
		$this->build_shows( $term_id );
		$this->assertFileExists( $path, 'The same value.' );

		$this->shows_result['upcoming'][0]['ticket_offer'] = array( 'state' => 'sold_out' );
		$this->build_shows( $term_id );
		$this->assertFileDoesNotExist( $path, 'A changed value.' );
	}
}
