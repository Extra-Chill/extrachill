<?php
/**
 * One event timing definition for every reader (Extra-Chill/extrachill#3147).
 *
 * The Events contract, data-machine-events, concert history, counts and rating
 * prompts must agree on each event, from the main site and the Events site.
 * Runs on the real clock, with an Events timezone far ahead of the main site's.
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

/**
 * Event timing parity across readers and calling sites.
 */
class Test_Event_Timing_Parity extends WP_UnitTestCase {

	private const TIMEZONE = 'Pacific/Kiritimati';

	private int $events_blog_id;

	private int $user_id;

	protected function setUp(): void {
		parent::setUp();

		$this->events_blog_id = self::factory()->blog->create();
		$this->user_id        = self::factory()->user->create();
		add_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		foreach ( array( 'artist', 'venue', 'location' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, 'data_machine_events' );
			}
		}
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			register_post_type( 'data_machine_events', array( 'public' => true ) );
		}

		switch_to_blog( $this->events_blog_id );
		try {
			update_option( 'timezone_string', self::TIMEZONE );
			EventDatesTable::create_table();
		} finally {
			restore_current_blog();
		}
		extrachill_users_install_concert_tracking_table();
	}

	protected function tearDown(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), EC_USERS_SHOW_RATING_PROMPT_GROUP );
		}
		remove_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		parent::tearDown();
	}

	public function filter_events_blog_id(): int {
		return $this->events_blog_id;
	}

	/**
	 * Start and end offsets from now, the expected state, and the calling site.
	 *
	 * @return array<string,array{string,?string,string,bool}>
	 */
	public static function dated_events(): array {
		$cases = array();
		foreach ( array(
			'main site'   => false,
			'Events site' => true,
		) as $site => $on_events ) {
			$cases[ "past from the $site" ]                = array( '-5 hours', '-2 hours', 'past', $on_events );
			$cases[ "ongoing from the $site" ]             = array( '-2 hours', '+3 hours', 'ongoing', $on_events );
			$cases[ "upcoming from the $site" ]            = array( '+2 hours', '+5 hours', 'upcoming', $on_events );
			$cases[ "started, no end from the $site" ]     = array( '-2 hours', null, 'past', $on_events );
			$cases[ "not started, no end from the $site" ] = array( '+2 hours', null, 'upcoming', $on_events );
		}
		return $cases;
	}

	/**
	 * @dataProvider dated_events
	 */
	public function test_every_reader_agrees_on_a_dated_event( string $start, ?string $end, string $expected, bool $on_events ): void {
		$event_id = $this->event( $start, $end );
		$past     = 'past' === $expected ? 1 : 0;

		$this->from(
			$on_events,
			function () use ( $event_id, $expected, $past ): void {
				$this->assertSame( $expected, extrachill_events_get_event_timing( $event_id, $this->events_blog_id ) );
				$this->assertSame( $expected, ec_users_reminder_event_timing( $event_id, $this->events_blog_id ) );

				// Scheduling reads the timing at mark time.
				ec_users_mark_event( $this->user_id, $event_id, $this->events_blog_id );
				if ( function_exists( 'as_next_scheduled_action' ) ) {
					$this->assertSame( ! $past, $this->prompt_is_scheduled( $event_id ) );
				}

				foreach ( array(
					'all'      => 1,
					'past'     => $past,
					'upcoming' => 1 - $past,
				) as $period => $total ) {
					$history = ec_users_get_user_events( $this->user_id, array( 'period' => $period ) );
					$this->assertSame( $total, $history['total'], $period );
					$this->assertSame( $total ? array( $expected ) : array(), wp_list_pluck( $history['shows'], 'timing' ), $period );
				}

				$this->assertSame( $past, ec_users_get_user_past_event_count( $this->user_id ) );
				$this->assertSame( 1, ec_users_get_user_concert_stats( $this->user_id )['total_shows'] );
				$this->assertSame( $past, ec_users_get_user_concert_stats( $this->user_id, array( 'past_only' => true ) )['total_shows'] );

				$rating = ec_users_set_show_rating( $this->user_id, $event_id, $this->events_blog_id, 4 );
				if ( $past ) {
					$this->assertSame( 4, $rating );
				} else {
					$this->assertWPError( $rating );
					$this->assertSame( 'show_not_past', $rating->get_error_code() );
				}
			}
		);

		$this->assertSame( $expected, $this->owner_timing( $event_id ), 'data-machine-events must agree on its own site.' );
	}

	/**
	 * @testWith [false]
	 *           [true]
	 */
	public function test_every_reader_agrees_on_an_event_without_dates( bool $on_events ): void {
		$event_id = $this->event( null, null );

		$this->from(
			$on_events,
			function () use ( $event_id ): void {
				$this->assertSame( 'past', extrachill_events_get_event_timing( $event_id, $this->events_blog_id ) );
				$this->assertSame( 'past', extrachill_events_get_event_timing( PHP_INT_MAX, $this->events_blog_id ) );
				// An unknown event never suppresses a live reminder.
				$this->assertSame( 'upcoming', ec_users_reminder_event_timing( $event_id, $this->events_blog_id ) );

				// History and counts join the dates row, so the show is left out.
				ec_users_mark_event( $this->user_id, $event_id, $this->events_blog_id );
				foreach ( array( 'all', 'past', 'upcoming' ) as $period ) {
					$this->assertSame( 0, ec_users_get_user_events( $this->user_id, array( 'period' => $period ) )['total'], $period );
				}
				$this->assertSame( 0, ec_users_get_user_past_event_count( $this->user_id ) );
				$this->assertSame( 0, ec_users_get_user_concert_stats( $this->user_id )['total_shows'] );

				$this->assertNull( ec_users_show_rating_prompt_fire_at( $event_id, $this->events_blog_id ) );
				if ( function_exists( 'as_next_scheduled_action' ) ) {
					$this->assertFalse( $this->prompt_is_scheduled( $event_id ) );
				}
			}
		);

		$this->assertSame( 'past', $this->owner_timing( $event_id ) );
	}

	/** Rows written before date validation can hold a zero start. */
	public function test_zero_start_keeps_each_readers_answer(): void {
		global $wpdb;

		$event_id = $this->event( null, null );
		$wpdb->insert(
			extrachill_events_table_names( $this->events_blog_id )['dates'],
			array(
				'post_id'        => $event_id,
				'start_datetime' => '0000-00-00 00:00:00',
				'end_datetime'   => $this->local( '+3 hours' ),
			)
		);
		switch_to_blog( $this->events_blog_id );
		EventDatesTable::flush_cache( $event_id );
		restore_current_blog();
		ec_users_mark_event( $this->user_id, $event_id, $this->events_blog_id );

		$this->assertSame( 'ongoing', extrachill_events_get_event_timing( $event_id, $this->events_blog_id ) );
		$this->assertSame( 'ongoing', $this->owner_timing( $event_id ) );
		$this->assertSame( array( 'ongoing' ), wp_list_pluck( ec_users_get_user_events( $this->user_id )['shows'], 'timing' ) );
		$this->assertSame( 'upcoming', ec_users_reminder_event_timing( $event_id, $this->events_blog_id ) );
	}

	public function test_table_names_match_the_events_site_from_any_blog(): void {
		global $wpdb;

		$from_main = extrachill_events_table_names( $this->events_blog_id );
		$this->from(
			true,
			function () use ( $wpdb, $from_main ): void {
				$this->assertSame(
					array(
						'dates'              => EventDatesTable::table_name(),
						'posts'              => $wpdb->posts,
						'term_relationships' => $wpdb->term_relationships,
						'term_taxonomy'      => $wpdb->term_taxonomy,
						'terms'              => $wpdb->terms,
					),
					$from_main
				);
				$this->assertSame( $from_main, extrachill_events_table_names( $this->events_blog_id ) );
			}
		);
	}

	/** Run assertions on the main or Events site and check the site is restored. */
	private function from( bool $on_events, callable $callback ): void {
		$main = get_current_blog_id();
		if ( $on_events ) {
			switch_to_blog( $this->events_blog_id );
		}
		$caller = get_current_blog_id();
		try {
			$callback();
			$this->assertSame( $caller, get_current_blog_id(), 'The calling site must be restored.' );
		} finally {
			if ( $on_events ) {
				restore_current_blog();
			}
		}
		$this->assertSame( $main, get_current_blog_id() );
	}

	private function owner_timing( int $event_id ): string {
		switch_to_blog( $this->events_blog_id );
		try {
			return datamachine_get_event_timing( $event_id );
		} finally {
			restore_current_blog();
		}
	}

	private function prompt_is_scheduled( int $event_id ): bool {
		return false !== as_next_scheduled_action(
			EC_USERS_SHOW_RATING_PROMPT_ACTION,
			ec_users_show_rating_prompt_args( $this->user_id, $event_id, $this->events_blog_id ),
			EC_USERS_SHOW_RATING_PROMPT_GROUP
		);
	}

	private function local( string $offset ): string {
		return ( new DateTimeImmutable( $offset, new DateTimeZone( self::TIMEZONE ) ) )->format( 'Y-m-d H:i:s' );
	}

	/** Create an Events post, with a dates row when a start offset is given. */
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
				EventDatesTable::upsert( $event_id, $this->local( $start ), null === $end ? null : $this->local( $end ), 'publish' );
			}
			return $event_id;
		} finally {
			restore_current_blog();
		}
	}
}
