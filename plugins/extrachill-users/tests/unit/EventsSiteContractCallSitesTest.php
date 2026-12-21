<?php
/**
 * Concert-tracking call sites read Events data through the Events site contract
 * (Extra-Chill/extrachill#2694).
 *
 * Before the contract these branches were wrapped in function_exists() and
 * silently skipped on every blog except Events: the guest digest city was never
 * resolved, and reminder timing fell back to a copied dates-table reader.
 * extrachill-network now loads extrachill-events/contract.php on every blog
 * (the test runtime mounts it at its production path), so each call site must
 * return the real Events value from the main blog.
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

/**
 * Events contract call sites in extrachill-users.
 */
class Test_Events_Site_Contract_Call_Sites extends WP_UnitTestCase {

	private int $events_blog_id;

	protected function setUp(): void {
		parent::setUp();

		$this->events_blog_id = self::factory()->blog->create();
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			register_post_type( 'data_machine_events', array( 'public' => true ) );
		}
		if ( ! taxonomy_exists( 'location' ) ) {
			register_taxonomy( 'location', array( 'data_machine_events' ), array( 'hierarchical' => true ) );
		}

		switch_to_blog( $this->events_blog_id );
		try {
			EventDatesTable::create_table();
		} finally {
			restore_current_blog();
		}
	}

	public function test_network_loads_the_events_contract_on_a_blog_without_extrachill_events(): void {
		$this->assertFalse( class_exists( 'ExtraChillEvents', false ), 'extrachill-events itself must not be active in this runtime.' );
		$this->assertTrue( ec_site_contract_loaded( 'events' ) );
		$this->assertSame( realpath( WP_PLUGIN_DIR . '/extrachill-events/contract.php' ), ec_loaded_site_contracts()['events'] );
		$this->assertTrue( function_exists( 'extrachill_events_get_event_timing' ) );
		$this->assertTrue( function_exists( 'extrachill_events_event_scene_city' ) );
	}

	public function test_reminder_timing_reads_the_events_dates_row_from_the_main_blog(): void {
		$upcoming = $this->event( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), null );
		$ongoing  = $this->event( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$past     = $this->event( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), null );
		$undated  = $this->event( null, null );
		$main     = get_current_blog_id();

		$this->assertNotSame( $main, $this->events_blog_id );
		$this->assertSame( 'upcoming', ec_users_reminder_event_timing( $upcoming, $this->events_blog_id ) );
		$this->assertSame( 'ongoing', ec_users_reminder_event_timing( $ongoing, $this->events_blog_id ) );
		$this->assertSame( 'past', ec_users_reminder_event_timing( $past, $this->events_blog_id ) );
		// Unknown timing never suppresses a live reminder.
		$this->assertSame( 'upcoming', ec_users_reminder_event_timing( $undated, $this->events_blog_id ) );
		$this->assertSame( $main, get_current_blog_id(), 'The caller blog must be restored.' );
	}

	public function test_core_post_reads_are_scoped_to_the_requested_site(): void {
		$user_id = self::factory()->user->create();
		$main    = get_current_blog_id();
		switch_to_blog( $this->events_blog_id );
		try {
			self::factory()->post->create(
				array(
					'post_author'   => $user_id,
					'post_status'   => 'publish',
					'post_date_gmt' => '2025-07-01 19:00:00',
					'post_date'     => '2025-07-01 19:00:00',
				)
			);
			self::factory()->post->create( array( 'post_author' => $user_id, 'post_status' => 'draft' ) );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( 1, ec_site_public_post_count( $this->events_blog_id, $user_id ) );
		$this->assertSame( array( '2025-07-01 19:00:00' ), ec_site_public_post_dates( $this->events_blog_id, $user_id ) );
		$this->assertSame( array(), ec_site_public_post_dates( $main, $user_id ) );
		$this->assertSame( $main, get_current_blog_id() );
	}

	public function test_reminder_and_rating_parse_dates_in_the_events_timezone(): void {
		update_blog_option( $this->events_blog_id, 'timezone_string', 'America/Los_Angeles' );
		$event = $this->event( '2026-07-01 19:00:00', '2026-07-01 22:00:00' );
		$main  = get_current_blog_id();

		$this->assertSame( strtotime( '2026-07-02 02:00:00 UTC' ), ec_users_reminder_event_start_timestamp( $event, $this->events_blog_id ) );
		$rating_end = ec_users_show_rating_event_end( $event, $this->events_blog_id );
		$this->assertNotNull( $rating_end );
		$this->assertSame( strtotime( '2026-07-02 05:00:00 UTC' ), $rating_end['end'] );
		$this->assertSame( 'America/Los_Angeles', $rating_end['timezone']->getName() );
		$this->assertSame( $main, get_current_blog_id() );
	}

	public function test_guest_digest_city_resolves_the_event_city_from_the_main_blog(): void {
		$event = $this->event( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), null );
		$main  = get_current_blog_id();

		switch_to_blog( $this->events_blog_id );
		try {
			$country = self::factory()->term->create( array( 'taxonomy' => 'location', 'name' => 'United States' ) );
			$state   = self::factory()->term->create( array( 'taxonomy' => 'location', 'name' => 'South Carolina', 'parent' => $country ) );
			$city    = self::factory()->term->create( array( 'taxonomy' => 'location', 'name' => 'Charleston', 'slug' => 'charleston', 'parent' => $state ) );
			wp_set_object_terms( $event, array( $state, $city ), 'location' );
		} finally {
			restore_current_blog();
		}

		$this->assertSame(
			array(
				'slug' => 'charleston',
				'name' => 'Charleston',
			),
			ec_users_guest_attendance_digest_city( $event, $this->events_blog_id )
		);
		$this->assertSame( $main, get_current_blog_id(), 'The caller blog must be restored.' );
	}

	public function test_guest_digest_city_is_null_when_the_event_has_no_city_depth_term(): void {
		$event = $this->event( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), null );

		$this->assertNull( ec_users_guest_attendance_digest_city( $event, $this->events_blog_id ) );
	}

	/**
	 * Create an event on the Events blog with an optional dates row.
	 *
	 * @param string|null $start Start datetime (site local), or null for no row.
	 * @param string|null $end   End datetime, or null.
	 */
	private function event( ?string $start, ?string $end ): int {
		switch_to_blog( $this->events_blog_id );
		try {
			$event_id = self::factory()->post->create(
				array(
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
				)
			);
			if ( null !== $start ) {
				EventDatesTable::upsert( $event_id, $start, $end, 'publish' );
			}
			return $event_id;
		} finally {
			restore_current_blog();
		}
	}
}
