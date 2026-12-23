<?php
/**
 * Venue calendar feed sync: what it imports, and which events it may never touch.
 *
 * A sync that could reach outside its own binding would be able to unpublish a
 * scraped event, publish a submission awaiting review, or change another venue's calendar.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\VenueCalendarFeed;
use ExtraChillEvents\Core\VenueCalendarFeedSync;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Syncs real ICS feeds, answered at the HTTP edge, into real events. */
final class VenueCalendarFeedSyncTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		set_up_before_class as private create_event_dates;
		tear_down_after_class as private drop_event_dates;
	}

	private const FEED = 'https://calendar.example.com/royal/basic.ics';

	/** @var int Bound venue. */
	private int $venue;

	/** @var array Next HTTP response: status code and body. */
	private array $response = array( 200, '' );

	/** @var int Feed requests made. */
	private int $requests = 0;

	/** Create the booking tables: publishing an event checks its venue for booking conflicts. */
	public static function set_up_before_class(): void {
		self::create_event_dates();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		self::assertTrue( BookingSchema::install() );
		restore_current_blog();
	}

	/** Drop the booking tables so other tests keep the default schema. */
	public static function tear_down_after_class(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ec_booking' ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		}
		delete_option( BookingSchema::VERSION_OPTION );
		restore_current_blog();
		self::drop_event_dates();
	}

	/** Bind a venue to a feed and run as a member of the Events team. */
	public function set_up(): void {
		$this->enter_events_site();
		$user_id = $this->create_user( 'administrator' );
		get_user_by( 'id', $user_id )->add_cap( 'access_events_admin' );
		wp_set_current_user( $user_id );

		$this->venue = $this->bind_venue( 'The Royal American' );
		add_filter(
			'pre_http_request',
			function ( $response, array $args, string $url ) {
				if ( self::FEED !== $url ) {
					return new WP_Error( 'blocked', 'Only the feed may be fetched.' );
				}
				++$this->requests;
				return array(
					'headers'  => array(),
					'body'     => $this->response[1],
					'response' => array(
						'code'    => $this->response[0],
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/** Create a venue bound to the feed. Publishing at a venue requires its timezone. */
	private function bind_venue( string $name ): int {
		$venue = $this->create_term( 'venue', $name );
		update_term_meta( $venue, '_venue_timezone', 'America/New_York' );
		$this->assertTrue( VenueCalendarFeed::bind( $venue, self::FEED )['bound'] );
		return $venue;
	}

	/** One show 30 days out, with any extra or replaced ICS lines. */
	private function show( string $uid, array $lines = array() ): string {
		$day    = current_datetime()->modify( '+30 days' )->format( 'Ymd' );
		$lines += array(
			'UID'      => $uid,
			'DTSTAMP'  => gmdate( 'Ymd\THis\Z' ),
			'DTSTART'  => $day . 'T210000',
			'DTEND'    => $day . 'T230000',
			'SUMMARY'  => 'Susto Album Release',
			'LOCATION' => 'Some Other Room',
		);
		$out    = "BEGIN:VEVENT\r\n";
		foreach ( $lines as $name => $value ) {
			$out .= $name . ':' . $value . "\r\n";
		}
		return $out . "END:VEVENT\r\n";
	}

	/** Sync the bound venue from a feed holding these shows. */
	private function sync( string ...$shows ): array {
		$this->response = array( 200, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n" . implode( '', $shows ) . "END:VCALENDAR\r\n" );
		return VenueCalendarFeedSync::sync_venue( $this->venue );
	}

	/** Every stored event ID. */
	private function event_ids(): array {
		return get_posts(
			array(
				'post_type'   => 'data_machine_events',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
	}

	/** Store an event recorded as coming from a source. */
	private function sourced_event( string $source, int $feed_venue, string $status = 'publish', string $start = '+10 days' ): int {
		$event_id = $this->create_event( array( 'post_status' => $status ), $start, array( 'venue' => $this->venue ) );
		update_post_meta( $event_id, '_datamachine_event_source', $source );
		update_post_meta( $event_id, '_datamachine_event_source_id', 'gone-' . $event_id );
		if ( $feed_venue ) {
			update_post_meta( $event_id, VenueCalendarFeedSync::META_FEED_VENUE, $feed_venue );
		}
		return $event_id;
	}

	public function test_new_show_waits_for_review_at_the_bound_venue(): void {
		$result = $this->sync( $this->show( 'uid-1' ) );

		$this->assertSame( 1, $result['created'] );
		$this->assertCount( 1, $this->event_ids() );
		$event_id = $this->event_ids()[0];
		$this->assertSame( 'pending', get_post_status( $event_id ) );
		$this->assertSame( 'Susto Album Release', get_post( $event_id )->post_title );
		$this->assertSame( array( $this->venue ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ), 'The binding picks the venue, not the feed location.' );
		$this->assertSame( 'venue_calendar_feed', get_post_meta( $event_id, '_datamachine_event_source', true ) );
		$this->assertSame( (string) $this->venue, get_post_meta( $event_id, VenueCalendarFeedSync::META_FEED_VENUE, true ) );
		$this->assertNotSame( '', VenueCalendarFeed::get( $this->venue )['last_synced'] );
	}

	public function test_private_held_and_cancelled_entries_are_not_imported(): void {
		$result = $this->sync(
			$this->show( 'private', array( 'CLASS' => 'PRIVATE' ) ),
			$this->show( 'hold', array( 'STATUS' => 'TENTATIVE' ) ),
			$this->show( 'off', array( 'STATUS' => 'CANCELLED' ) )
		);

		$this->assertSame( 3, $result['excluded'] );
		$this->assertSame( array(), $this->event_ids() );
	}

	public function test_a_published_show_is_updated_in_place(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$event_id = $this->event_ids()[0];
		wp_publish_post( $event_id );

		$result = $this->sync(
			$this->show(
				'uid-1',
				array(
					'SUMMARY'     => 'Susto Album Release Party',
					'DESCRIPTION' => 'Now with an opening set.',
				)
			)
		);

		$this->assertSame( 1, $result['updated'] );
		$this->assertSame( array( $event_id ), $this->event_ids() );
		$this->assertSame( 'publish', get_post_status( $event_id ), 'A reviewed show does not go back to the queue.' );
		$this->assertSame( 'Susto Album Release Party', get_post( $event_id )->post_title );
	}

	public function test_a_show_renamed_only_in_the_feed_is_renamed_here(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$event_id = $this->event_ids()[0];
		wp_publish_post( $event_id );

		$result = $this->sync( $this->show( 'uid-1', array( 'SUMMARY' => 'Susto Album Release Party' ) ) );

		$this->assertSame( 1, $result['updated'] );
		$this->assertSame( array( $event_id ), $this->event_ids() );
		$this->assertSame( 'publish', get_post_status( $event_id ) );
		$this->assertSame( 'Susto Album Release Party', get_post( $event_id )->post_title );
	}

	public function test_a_corrected_title_is_kept_until_the_feed_renames_the_show(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$event_id = $this->event_ids()[0];
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
				'post_title'  => 'SUSTO: Album Release',
			)
		);

		$this->sync( $this->show( 'uid-1', array( 'DESCRIPTION' => 'Doors at 8.' ) ) );
		$this->assertStringContainsString( 'Doors at 8.', get_post( $event_id )->post_content );
		$this->assertSame( 'SUSTO: Album Release', get_post( $event_id )->post_title );

		$this->sync(
			$this->show(
				'uid-1',
				array(
					'SUMMARY'     => 'Susto and Friends',
					'DESCRIPTION' => 'Doors at 8.',
				)
			)
		);
		$this->assertSame( 'Susto and Friends', get_post( $event_id )->post_title );
	}

	public function test_blank_feed_fields_are_not_sent_as_values(): void {
		$sent = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$sent ): void {
				if ( 'data-machine-events/upsert-event' === $name ) {
					$sent[] = $input['event'];
				}
			},
			10,
			2
		);
		$this->sync( $this->show( 'uid-1', array( 'DESCRIPTION' => '' ) ) );

		$this->assertCount( 1, $sent );
		$this->assertSame( $this->venue, $sent[0]['venue_term_id'] );
		$this->assertSame( 'The Royal American', $sent[0]['venue'] );
		$this->assertArrayNotHasKey( 'description', $sent[0] );
		$this->assertNotContains( '', $sent[0] );
	}

	public function test_syncing_never_publishes_a_show_awaiting_review(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$this->sync( $this->show( 'uid-1' ) );

		$this->assertCount( 1, $this->event_ids() );
		$this->assertSame( 'pending', get_post_status( $this->event_ids()[0] ) );
	}

	public function test_only_this_feeds_upcoming_published_shows_are_withdrawn(): void {
		$other   = $this->create_term( 'venue', 'Tin Roof' );
		$gone    = $this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $this->venue );
		$kept    = array(
			$this->sourced_event( 'ticketmaster', 0 ),
			$this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $other ),
			$this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $this->venue, 'publish', '-10 days' ),
			$this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $this->venue, 'publish', '' ),
			$this->create_event( array(), '+10 days', array( 'venue' => $this->venue ) ),
		);
		$waiting = $this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $this->venue, 'pending' );

		$result = $this->sync( $this->show( 'uid-1' ) );

		$this->assertSame( 1, $result['cancelled'] );
		$this->assertSame( 'draft', get_post_status( $gone ), 'A withdrawn show is kept as a draft.' );
		$this->assertSame( array_fill( 0, 5, 'publish' ), array_map( 'get_post_status', $kept ) );
		$this->assertSame( 'pending', get_post_status( $waiting ) );
	}

	public function test_a_listed_show_is_not_withdrawn_when_its_update_fails(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$event_id = $this->event_ids()[0];
		wp_publish_post( $event_id );
		delete_term_meta( $this->venue, '_venue_timezone' );

		$result = $this->sync( $this->show( 'uid-1', array( 'SUMMARY' => 'Susto Album Release Party' ) ) );

		$this->assertSame( 1, $result['skipped'], 'Events cannot be published at a venue without a timezone.' );
		$this->assertSame( 0, $result['cancelled'] );
		$this->assertSame( 'publish', get_post_status( $event_id ) );
	}

	public function test_withdrawal_scan_is_bounded(): void {
		$limits = array();
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ) use ( &$limits ): void {
				if ( 'publish' === $query->get( 'post_status' ) && VenueCalendarFeed::SOURCE_NAME === ( $query->get( 'meta_query' )[0]['value'] ?? '' ) ) {
					$limits[] = $query->get( 'posts_per_page' );
				}
			}
		);
		$this->sync( $this->show( 'uid-1' ) );

		$this->assertSame( array( VenueCalendarFeedSync::MAX_TRACKED_EVENTS ), $limits );
	}

	public function test_a_dead_feed_is_parked_after_repeated_failures(): void {
		$published      = $this->sourced_event( VenueCalendarFeed::SOURCE_NAME, $this->venue );
		$this->response = array( 500, '' );

		VenueCalendarFeedSync::sync_venue( $this->venue );
		$this->assertSame( 'active', VenueCalendarFeed::get( $this->venue )['status'], 'One failure does not park a feed.' );
		$this->assertSame( 'The calendar feed returned HTTP 500.', VenueCalendarFeed::get( $this->venue )['last_error'] );

		for ( $i = 1; $i < VenueCalendarFeed::MAX_CONSECUTIVE_FAILURES; $i++ ) {
			VenueCalendarFeedSync::sync_venue( $this->venue );
		}
		$this->assertSame( 'error', VenueCalendarFeed::get( $this->venue )['status'] );
		VenueCalendarFeedSync::sync_venue( $this->venue );
		$this->assertSame( VenueCalendarFeed::MAX_CONSECUTIVE_FAILURES, $this->requests, 'A parked feed is not fetched.' );
		$this->assertSame( 'publish', get_post_status( $published ), 'An unreachable feed withdraws nothing.' );
	}

	public function test_two_venues_sharing_an_entry_keep_separate_events(): void {
		$this->sync( $this->show( 'uid-1' ) );
		$first = $this->event_ids()[0];
		wp_publish_post( $first );

		$royal       = $this->venue;
		$this->venue = $this->bind_venue( 'Tin Roof' );
		$this->sync( $this->show( 'uid-1' ) );
		$this->sync( $this->show( 'uid-1' ) );

		$this->assertSame( array( $royal ), wp_get_object_terms( $first, 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertCount( 2, $this->event_ids() );
		$this->assertSame( array( $this->venue ), wp_get_object_terms( $this->event_ids()[1], 'venue', array( 'fields' => 'ids' ) ) );
	}
}
