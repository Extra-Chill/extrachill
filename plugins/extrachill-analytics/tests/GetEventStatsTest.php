<?php
/**
 * Owner-scoped event engagement against stored telemetry.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';
require_once __DIR__ . '/class-platform-contract-fixture.php';
require_once __DIR__ . '/event-stats-membership-fixture.php';

/** Event analytics behavior and ownership. */
final class GetEventStatsTest extends Extrachill_Analytics_TestCase {
	/**
	 * Events blog ID.
	 *
	 * @var int
	 */
	private int $events_blog;

	/**
	 * Venue term ID.
	 *
	 * @var int
	 */
	private int $venue;

	/**
	 * Events-blog artist term ID.
	 *
	 * @var int
	 */
	private int $artist;

	/**
	 * First event post ID.
	 *
	 * @var int
	 */
	private int $event;

	/**
	 * Second event post ID.
	 *
	 * @var int
	 */
	private int $second_event;

	/** Create an events blog with two published events sharing one venue and artist. */
	public function set_up(): void {
		parent::set_up();
		$this->set_request();
		$_SERVER['REQUEST_URI'] = '/';
		$this->events_blog      = (int) ec_get_blog_id( 'events' );
		register_post_type( 'data_machine_events', array( 'public' => true ) );
		register_taxonomy( 'venue', 'data_machine_events' );
		register_taxonomy( 'artist', 'data_machine_events' );
		switch_to_blog( $this->events_blog );
		try {
			$this->venue        = (int) wp_insert_term( 'Test venue', 'venue' )['term_id'];
			$this->artist       = (int) wp_insert_term( 'Test artist', 'artist' )['term_id'];
			$this->event        = $this->create_event( 'first-show' );
			$this->second_event = $this->create_event( 'second-show' );
		} finally {
			restore_current_blog();
		}
	}

	/** Reset registered contracts and fixtures. */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		// The Events site outlives each test, so remove this test's content.
		switch_to_blog( $this->events_blog );
		wp_delete_post( $this->event, true );
		wp_delete_post( $this->second_event, true );
		wp_delete_term( $this->venue, 'venue' );
		wp_delete_term( $this->artist, 'artist' );
		restore_current_blog();
		unregister_taxonomy( 'artist' );
		unregister_taxonomy( 'venue' );
		unregister_post_type( 'data_machine_events' );
		foreach ( array( 'event_stats_venue_members', 'event_stats_artist_members', 'event_stats_artist_identity', 'event_stats_artist_mappings', 'event_stats_mapping_writes', 'event_stats_staff' ) as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		parent::tear_down();
	}

	/**
	 * Create a published event in the venue and artist terms.
	 *
	 * @param string $slug Post slug.
	 * @return int
	 */
	private function create_event( string $slug ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'     => 'data_machine_events',
				'post_name'     => $slug,
				'post_date'     => '2025-12-01 00:00:00',
				'post_date_gmt' => '2025-12-01 00:00:00',
			)
		);
		wp_set_object_terms( $id, array( $this->venue ), 'venue' );
		wp_set_object_terms( $id, array( $this->artist ), 'artist' );
		return $id;
	}

	/**
	 * Insert one telemetry row as it would be stored by the writer.
	 *
	 * @param string   $type   Event type.
	 * @param array    $data   Event data.
	 * @param string   $source Source URL.
	 * @param string   $date   Created date.
	 * @param int|null $blog   Blog ID; defaults to the events blog.
	 */
	private function record( string $type, array $data, string $source = '', string $date = '2026-01-08', ?int $blog = null ): void {
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixture rows.
				extrachill_analytics_events_table(),
				array(
					'event_type' => $type,
					'event_data' => wp_json_encode( $data ),
					'source_url' => $source,
					'visitor_id' => 'fixture-visitor-not-for-output',
					'created_at' => $date . ' 00:00:00',
					'blog_id'    => $blog ?? $this->events_blog,
				)
			)
		);
	}

	/** Aggregates count only scoped human rows and public-safe buckets. */
	public function test_scope_aggregates_and_filters_stored_rows(): void {
		$GLOBALS['event_stats_staff'] = self::factory()->user->create();
		wp_set_current_user( $GLOBALS['event_stats_staff'] );
		$permalink = static function ( $url, $post ) {
			return 'https://events.example.org/events/' . $post->post_name . '/';
		};
		add_filter( 'post_type_link', $permalink, 10, 2 );
		try {
			$view = array(
				'post_id'       => $this->event,
				'referrer_host' => 'news.example.org',
				'utm_source'    => 'newsletter',
			);
			$this->record( 'pageview', $view );
			$this->record(
				'pageview',
				array(
					'post_id'       => $this->second_event,
					'referrer_host' => '192.0.2.1',
					'utm_source'    => '/private/path',
				)
			);
			$this->record( 'pageview', $view, '', '2026-01-08', 1 );
			$this->record( 'pageview', $view, '', '2026-01-01' );
			$this->record( 'pageview', $view, '', '2026-01-09' );
			$this->record( 'pageview', $view + array( 'is_bot' => true ) );
			foreach ( array( 'Get Tickets', 'Going', 'Add to Calendar', 'Event Link', 'More Info', 'Unrelated' ) as $label ) {
				$this->record(
					'cta_click',
					array(
						'label'  => $label,
						'is_bot' => false,
					),
					'/events/first-show/'
				);
			}
			$this->record(
				'cta_click',
				array(
					'label'  => 'Get Tickets',
					'is_bot' => true,
				),
				'/events/first-show/'
			);
			foreach ( array( 'copy_link', 'toggle', 'native_cancelled' ) as $destination ) {
				$this->record( 'share_click', array( 'destination' => $destination ), 'https://events.example.org/events/first-show/' );
			}
			$this->record(
				'share_click',
				array(
					'destination' => 'native',
					'is_bot'      => true,
				),
				'/events/first-show/'
			);
			$this->record( 'share_click', array( 'destination' => 'copy_link' ), '/events/unrelated-show/' );

			$report = wp_get_ability( 'extrachill/get-event-stats' )->execute(
				array(
					'venue_id'   => $this->venue,
					'start_date' => '2026-01-08',
					'end_date'   => '2026-01-08',
				)
			);
			$this->assertIsArray( $report, is_wp_error( $report ) ? $report->get_error_message() . ' ' . $GLOBALS['wpdb']->last_error : '' );
			$this->assertSame( 2, $report['totals']['page_views'] );
			$this->assertSame( 1, $report['totals']['unique_visitors'], 'Deduplicate across events, not just within each page.' );
			$this->assertSame(
				array(
					'get_tickets'     => 1,
					'going'           => 1,
					'add_to_calendar' => 1,
					'event_link'      => 2,
				),
				$report['totals']['cta_clicks']
			);
			$this->assertSame( array( 'copy_link' => 1 ), $report['events'][ $this->event ]['share_clicks'] );
			$this->assertSame( array( 'news.example.org' => 1 ), $report['totals']['top_referrers'] );
			$this->assertSame( array( 'newsletter' => 1 ), $report['totals']['top_utm_sources'] );
			$this->assertSame( 1, $report['events'][ $this->second_event ]['page_views'] );
			$this->assertSame(
				array(
					'page_views'   => 3,
					'cta_clicks'   => 5,
					'share_clicks' => 1,
				),
				$report['all_time']
			);
			$this->assertStringNotContainsString( 'fixture-visitor-not-for-output', wp_json_encode( $report ) );
			$this->assertStringNotContainsString( '/private/path', wp_json_encode( $report ) );
		} finally {
			remove_filter( 'post_type_link', $permalink, 10 );
		}
	}

	/** Each relationship grants only its own scopes. */
	public function test_permission_matrix_keeps_term_scopes_separate(): void {
		$admin         = self::factory()->user->create();
		$venue_member  = self::factory()->user->create();
		$artist_member = self::factory()->user->create();
		$submitter     = self::factory()->user->create();
		$email_owner   = self::factory()->user->create();
		$stranger      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		$GLOBALS['event_stats_venue_members'][ $this->venue ][ $venue_member ] = array(
			'status'   => 'active',
			'is_owner' => false,
		);

		$GLOBALS['event_stats_artist_identity'] = array(
			'profile_id'    => 900,
			'term_id'       => 901,
			'binding_valid' => true,
		);

		$GLOBALS['event_stats_artist_members'][ $artist_member ] = array( 900 );
		$GLOBALS['event_stats_artist_mappings'][901]             = array( 'term_id' => $this->artist );
		switch_to_blog( $this->events_blog );
		try {
			update_post_meta( $this->event, '_datamachine_submitted_by', $submitter );
			update_post_meta( $this->second_event, '_datamachine_submitter_email', strtoupper( get_userdata( $email_owner )->user_email ) );
		} finally {
			restore_current_blog();
		}

		$scopes = array(
			'event_id' => $this->event,
			'venue_id' => $this->venue,
			'artist'   => 901,
		);
		$matrix = array(
			$admin         => array( 'event_id', 'venue_id', 'artist' ),
			$venue_member  => array( 'event_id', 'venue_id' ),
			$artist_member => array( 'event_id', 'artist' ),
			$submitter     => array( 'event_id' ),
			$stranger      => array(),
			0              => array(),
		);
		try {
			foreach ( $matrix as $user => $allowed ) {
				wp_set_current_user( $user );
				foreach ( $scopes as $key => $id ) {
					$result = extrachill_analytics_ability_get_event_stats( array( $key => $id ) );
					$this->assertSame( in_array( $key, $allowed, true ), is_array( $result ), "User {$user}, scope {$key}: " . ( is_wp_error( $result ) ? $result->get_error_message() . ' ' . $GLOBALS['wpdb']->last_error : '' ) );
					$this->assertSame( 1, get_current_blog_id() );
				}
			}
			wp_set_current_user( $email_owner );
			$this->assertIsArray( extrachill_analytics_ability_get_event_stats( array( 'event_id' => $this->second_event ) ) );
			$this->assertWPError( extrachill_analytics_ability_get_event_stats( array( 'event_id' => $this->event ) ) );
			$this->assertNotContains( true, $GLOBALS['event_stats_mapping_writes'] );
		} finally {
			revoke_super_admin( $admin );
		}
	}
}
