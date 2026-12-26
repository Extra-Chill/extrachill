<?php
/** Tests for the weekly Local Scene digest. */

namespace ExtraChillEvents\Tests\Unit\Core;

use DateTimeImmutable;
use DateTimeZone;
use ExtraChillEvents\Tests\Support\DigestFixtures;
use WP_Error;
use WP_Query;
use WP_Term;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';

/** Local Scene digest behavior on the Events site. */
class LocalSceneDigestTest extends WP_UnitTestCase {
	use DigestFixtures {
		set_up as private set_up_digest;
	}

	private WP_Term $location;
	private int $fan;

	/** @var array<int,array> Audience requests seen by the producer authorization filter. */
	private array $resolutions = array();

	public function set_up(): void {
		$this->set_up_digest();
		$this->location = $this->city( 'Austin' );
		$this->fan      = $this->create_user( 'subscriber', 'fan@example.com' );
		add_filter(
			'extrachill_users_entity_subscription_producer_authorized',
			function ( $authorized, $producer, $entity, $delivery ) {
				$this->resolutions[] = array(
					'producer' => $producer,
					'delivery' => $delivery,
				) + $entity;
				return $authorized;
			},
			99,
			4
		);
	}

	public function test_specific_entity_mapping_and_producer_authorization_are_bounded(): void {
		$entities = apply_filters( 'extrachill_users_entity_subscription_entities', array( 'location' => 'location' ) );
		$this->assertSame( 'location', $entities['local_scene_digest'] );
		$entity = array(
			'entity_type' => 'local_scene_digest',
			'taxonomy'    => 'location',
		);
		$this->assertTrue( $this->authorized( EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER, $entity ) );
		$this->assertFalse(
			$this->authorized(
				EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER,
				array(
					'entity_type' => 'location',
					'taxonomy'    => 'location',
				)
			)
		);
		$this->assertFalse(
			$this->authorized(
				EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER,
				array(
					'entity_type' => 'artist',
					'taxonomy'    => 'artist',
				)
			)
		);
		$this->assertFalse( $this->authorized( 'other', $entity ) );
	}

	public function test_venue_scope_has_its_own_consent_identity_and_producer(): void {
		$entities = apply_filters( 'extrachill_users_entity_subscription_entities', array() );
		$this->assertSame( 'location', $entities['local_scene_digest'] );
		$this->assertSame( 'venue', $entities['venue_show_updates'] );

		$venue_entity = array(
			'entity_type' => 'venue_show_updates',
			'taxonomy'    => 'venue',
		);
		$city_entity  = array(
			'entity_type' => 'local_scene_digest',
			'taxonomy'    => 'location',
		);
		$this->assertTrue( $this->authorized( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $venue_entity ) );
		$this->assertTrue( $this->authorized( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $venue_entity, 'notification' ) );
		$this->assertFalse( $this->authorized( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $city_entity ), 'The venue producer cannot read city audiences.' );
		$this->assertFalse( $this->authorized( EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER, $venue_entity ), 'The city producer cannot read venue audiences.' );
		$this->assertFalse(
			$this->authorized(
				EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER,
				array(
					'entity_type' => 'venue_show_updates',
					'taxonomy'    => 'location',
				)
			)
		);
		$this->assertFalse( $this->authorized( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $venue_entity, 'sms' ) );
		$this->assertTrue( extrachill_events_authorize_local_scene_digest_producer( true, 'someone-else', $venue_entity, 'email' ), 'Other producers pass through untouched.' );
		$this->assertSame( 'location', extrachill_events_normalize_digest_scope( 'bogus' ) );
		$this->assertSame( 'venue', extrachill_events_normalize_digest_scope( 'venue' ) );
	}

	public function test_venue_candidates_keep_only_single_venue_events_at_that_venue(): void {
		$venue_id = $this->create_venue( 'Lofi Brewing' );
		$cities   = array( $this->location->term_id, $this->city( 'Denver' )->term_id );
		$show_id  = $this->show( 'Show 1', $venue_id, $cities );
		$this->show( 'Show 2', $this->create_venue( 'Elsewhere' ), $cities );
		$this->show( 'Show 3', array( $venue_id, $this->create_venue( 'Co Host' ) ), $cities );

		$result = extrachill_events_local_scene_digest_candidates( get_term( $venue_id ), 7, $evidence, 'venue' );

		$this->assertSame( array( $show_id ), array_column( $result, 'post_id' ), 'Venue scope ignores the city gate but requires exactly this venue.' );
	}

	public function test_venue_run_walks_only_subscribed_venues_and_sends_this_week_at_venue(): void {
		$this->show( 'Lofi Night', $this->create_venue( 'Lofi Brewing' ) );
		$this->show( 'Unfollowed Night', $this->create_venue( 'Unfollowed Hall' ) );
		$this->subscribe( $this->fan, 'lofi-brewing', 'venue' );
		$this->subscribe( $this->fan, 'gone-venue', 'venue' );

		$result = extrachill_events_run_venue_show_updates();

		$this->assertSame( 1, $result['counts']['venues_scanned'], 'Deleted venues are skipped; the taxonomy is never scanned.' );
		$this->assertSame( 1, $result['counts']['venues_with_events'] );
		$this->assertSame( 1, $result['counts']['emails_queued'] );
		$this->assertSame( array( '', 'lofi-brewing', 'lofi-brewing' ), array_column( $this->resolutions, 'slug' ) );
		$this->assertSame( array( 'venue_show_updates' ), array_values( array_unique( array_column( $this->resolutions, 'entity_type' ) ) ) );
		$this->assertSame( array( 'venue' ), array_values( array_unique( array_column( $this->resolutions, 'taxonomy' ) ) ) );
		$this->assertSame( array( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER ), array_values( array_unique( array_column( $this->resolutions, 'producer' ) ) ) );

		$notifications = $this->notifications();
		$this->assertCount( 1, $notifications );
		$this->assertSame( 'venue_weekly_digest', $notifications[0]['type'] );
		$this->assertSame( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $notifications[0]['producer'] );
		$this->assertSame( 'This week at Lofi Brewing', $notifications[0]['title'] );
		$this->assertStringEndsWith( ':lofi-brewing', $notifications[0]['idempotency_key'] );

		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( 'This week at Lofi Brewing', $mail[0]['subject'] );
		$this->assertStringContainsString( 'on at Lofi Brewing this week', $mail[0]['message'] );
		$this->assertStringContainsString( 'utm_source=venue_show_updates', $mail[0]['message'] );
		$this->assertStringContainsString( 'Unsubscribe from Lofi Brewing show updates', $mail[0]['message'] );
		$this->assertStringNotContainsString( 'lofi-brewing', wp_json_encode( $result ) );
	}

	public function test_venue_run_sends_nothing_without_subscribers_or_shows(): void {
		$quiet = $this->create_venue( 'Quiet' );
		$this->show( 'Unfollowed', $this->create_venue( 'Unfollowed Hall' ) );
		$result = extrachill_events_run_venue_show_updates();
		$this->assertSame( 0, $result['counts']['venues_scanned'] );
		$this->assertSame( 0, $result['counts']['qualified_events'] );

		$this->subscribe( $this->fan, get_term( $quiet )->slug, 'venue' );
		$this->resolutions = array();
		$result            = extrachill_events_run_venue_show_updates();
		$this->assertSame( 1, $result['counts']['venues_scanned'] );
		$this->assertSame( 0, $result['counts']['venues_with_events'] );
		$this->assertSame( array( '' ), array_column( $this->resolutions, 'slug' ), 'Only the venue list is read; no audience is resolved.' );
		$this->assertSame( array(), $this->notifications() );
		$this->assertSame( array(), $this->deliver_queued_mail() );

		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer' );
		$result = extrachill_events_run_venue_show_updates();
		$this->assertTrue( $result['retryable_failure'] );
		$this->assertSame( array( 'venue_query_failed' => 1 ), $result['failures'] );
	}

	public function test_venue_unsubscribe_token_removes_only_venue_consent(): void {
		$this->subscribe( $this->fan, 'lofi-brewing', 'venue' );
		$this->subscribe( $this->fan, 'other-venue', 'venue' );
		$this->subscribe( $this->fan, 'lofi-brewing' );
		$params   = $this->signed_params( 'lofi-brewing', null, 'venue' );
		$verified = extrachill_events_verify_local_scene_digest_unsubscribe( $params );
		$this->assertSame( 'venue', $verified['scope'] );

		$confirm = extrachill_events_local_scene_digest_unsubscribe_page( $params, false );
		$this->assertSame( 'confirm', $confirm['status'] );
		$this->assertStringContainsString( 'venue', $confirm['title'] );
		$this->assertStringContainsString( 'Unsubscribe from this venue', $confirm['action_html'] );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'lofi-brewing', 'venue' ) );

		$done = extrachill_events_local_scene_digest_unsubscribe_page( $params, true );
		$this->assertSame( 'unsubscribed', $done['status'] );
		$this->assertFalse( $this->is_subscribed( $this->fan, 'lofi-brewing', 'venue' ) );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'other-venue', 'venue' ) );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'lofi-brewing' ), 'City consent with the same slug is untouched.' );

		$this->assertSame( 'location', extrachill_events_verify_local_scene_digest_unsubscribe( $this->signed_params( 'austin' ) )['scope'] );
		$forged = array(
			'token' => extrachill_sign(
				'events.digest_unsubscribe',
				array(
					'user_id' => $this->fan,
					'slug'    => 'austin',
					'scope'   => 'artist',
				),
				3600
			),
		);
		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $forged ), 'Unknown scopes never fall back to a city unsubscribe.' );
	}

	public function test_candidates_enforce_venue_local_window_city_status_and_datetime_gates(): void {
		$club     = $this->create_venue( 'Club' );
		$tomorrow = $this->tomorrow( '20:00' );
		$austin   = $this->location->term_id;
		$timed    = array( 'endTime' => '22:00:00' );
		$this->show( 'Same Show!', $club, $austin, $tomorrow, $timed );
		$priority = $this->show( 'Same Show!', $club, $austin, $tomorrow, $timed );
		update_post_meta( $priority, '_extrachill_priority_event', '1' );
		wp_cache_delete( 'extrachill_priority_event_ids', 'extrachill-events' );

		$this->show( 'Two cities', $club, array( $austin, $this->city( 'Denver' )->term_id ), $tomorrow, $timed );
		foreach ( array( 'EventCancelled', 'EventPostponed', 'EventUnknown' ) as $status ) {
			$this->show( $status, $club, $austin, $tomorrow, array( 'eventStatus' => $status ) + $timed );
		}
		$this->show( 'Two venues', array( $club, $this->create_venue( 'Other' ) ), $austin, $tomorrow, $timed );
		$this->show( 'Bad timezone', $this->create_venue( 'Bad Zone', 'Not/A_Timezone' ), $austin, $tomorrow, $timed );
		$this->show( 'Unparseable end', $club, $austin, $tomorrow, array( 'endTime' => 'not-a-time' ) );
		$this->show(
			'Ends before it starts',
			$club,
			$austin,
			$tomorrow,
			array(
				'endDate' => $tomorrow->format( 'Y-m-d' ),
				'endTime' => '19:00:00',
			)
		);
		$this->show( 'Next week', $club, $austin, $tomorrow->modify( '+8 days' ), $timed );
		$this->show( 'No timezone', $this->create_venue( 'No Zone', '' ), $austin, $tomorrow, $timed );
		$draft = $this->show( 'Draft', $club, $austin, $tomorrow, $timed );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);

		$result = extrachill_events_local_scene_digest_candidates( $this->location, 7 );

		$this->assertSame( array( 'Same Show!' ), array_column( $result, 'title' ) );
		$this->assertSame( $priority, $result[0]['post_id'], 'The priority duplicate should win deterministically.' );
		$this->assertSame( 'America/Chicago', $result[0]['datetime']->getTimezone()->getName() );
		$this->assertSame( '22:00', $result[0]['end_datetime']->format( 'H:i' ) );
	}

	public function test_date_only_events_are_kept_for_their_whole_day_and_real_midnight_is_timed(): void {
		$now = $this->freeze_digest_clock();
		$this->show( 'Today', $this->create_venue( 'Hall 1' ), null, $now, array( 'startTime' => null, 'dateOnly' => true ) );
		$this->show( 'Midnight', $this->create_venue( 'Hall 2' ), null, $now->modify( 'tomorrow' ) );
		$this->show( 'Yesterday', $this->create_venue( 'Hall 3' ), null, $now->modify( 'yesterday' ), array( 'startTime' => null, 'dateOnly' => true ) );

		$result = extrachill_events_local_scene_digest_candidates( $this->location, 7 );

		$this->assertSame( array( 'Today', 'Midnight' ), array_column( $result, 'title' ) );
		$this->assertSame( array( true, false ), array_column( $result, 'date_only' ) );

		$html = extrachill_events_render_local_scene_digest_section( 'Austin', $result );
		$this->assertStringContainsString( 'Mon, Jul 15 · Hall 1', $html, 'Date-only events print the date with no time.' );
		$this->assertStringNotContainsString( 'Mon, Jul 15 at', $html );
		$this->assertStringContainsString( 'Tue, Jul 16 at 12:00 AM · Hall 2', $html, 'A real midnight show keeps 12:00 AM.' );
	}

	public function test_candidates_use_venue_local_rolling_boundaries_and_bounded_query(): void {
		$now = $this->freeze_digest_clock();
		add_filter( 'extrachill_local_scene_digest_candidate_cap', static fn(): int => 37 );
		$limits = $this->record_query_limits();
		$this->show( 'Just started', $this->create_venue( 'Club 1' ), null, $now->modify( '-1 second' ) );
		$this->show( 'Starts now', $this->create_venue( 'Club 2' ), null, $now );
		$this->show( 'Last second', $this->create_venue( 'Club 3' ), null, $now->modify( '+7 days -1 second' ) );
		$this->show( 'Too late', $this->create_venue( 'Club 4' ), null, $now->modify( '+7 days' ) );

		$evidence = array();
		$result   = extrachill_events_local_scene_digest_candidates( $this->location, 7, $evidence );

		$this->assertSame( array( 'Starts now', 'Last second' ), array_column( $result, 'title' ) );
		$this->assertSame( array( 38 ), $limits->getArrayCopy() );
		$this->assertFalse( $evidence['truncated'] );
		$this->assertFalse( $evidence['failed'] );
	}

	/** The query starts a UTC day early, so tonight's shows survive once UTC has rolled over. */
	public function test_venue_local_tonight_is_kept_after_the_utc_date_changes(): void {
		$now = $this->freeze_digest_clock( '21:00' );
		$this->assertSame( '2030-07-16', $now->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d' ) );
		$this->show( 'Tonight', $this->create_venue( 'Late Club' ), null, $now->modify( '+1 hour' ) );

		$this->assertSame( array( 'Tonight' ), array_column( extrachill_events_local_scene_digest_candidates( $this->location, 7 ), 'title' ) );
	}

	public function test_candidate_truncation_uses_cap_plus_one_contract_and_slices_before_hydration(): void {
		$now = $this->freeze_digest_clock();
		add_filter( 'extrachill_local_scene_digest_candidate_cap', static fn(): int => 20 );
		$limits = $this->record_query_limits();
		$venue  = $this->create_venue( 'Capped Club' );
		foreach ( range( 1, 21 ) as $number ) {
			$last_id = $this->show( 'Capped ' . $number, $venue, null, $now->modify( '+1 day' ) );
		}
		$evidence = array();

		$result = extrachill_events_local_scene_digest_candidates( $this->location, 7, $evidence );

		$this->assertSame( array( 21 ), $limits->getArrayCopy() );
		$this->assertTrue( $evidence['truncated'] );
		$this->assertCount( 20, $result );
		$this->assertNotContains( $last_id, array_column( $result, 'post_id' ) );
	}

	/** A database error is a failed read, not an empty city. */
	public function test_candidate_query_failure_returns_privacy_safe_evidence(): void {
		global $wpdb;
		$this->show( 'Unreadable' );
		add_filter( 'query', fn( string $sql ): string => $this->reads_candidates( $sql ) ? 'SELECT broken FROM missing_digest_table' : $sql );
		$suppressed = $wpdb->suppress_errors();
		$evidence   = array();

		$this->assertSame( array(), extrachill_events_local_scene_digest_candidates( $this->location, 7, $evidence ) );
		$this->assertSame(
			array(
				'failed'    => true,
				'truncated' => false,
			),
			$evidence
		);

		$run = extrachill_events_run_local_scene_digest();
		$wpdb->suppress_errors( $suppressed );
		$this->assertSame( 1, $run['counts']['candidate_query_failures'] );
		$this->assertSame( 1, $run['counts']['retryable_failures'] );
		$this->assertTrue( $run['retryable_failure'] );
		$this->assertSame( 1, $run['failures']['candidate_query_failed'] );
		$this->assertStringNotContainsString( 'austin', wp_json_encode( $run ) );
	}

	public function test_priority_ordering_going_partition_and_sparse_behavior(): void {
		$base   = $this->tomorrow( '18:00' );
		$events = array(
			$this->event( $this->show( 'One' ), $base, false, false, 4, true ),
			$this->event( $this->show( 'Two' ), $base->modify( '+1 hour' ), true, false, 1, false ),
			$this->event( $this->show( 'Three' ), $base->modify( '+2 hours' ), false, true, 4, true ),
		);
		$ids    = array_column( $events, 'post_id' );
		usort( $events, 'extrachill_events_compare_local_scene_digest_events' );
		$this->assertSame( array( $ids[1], $ids[2], $ids[0] ), array_column( $events, 'post_id' ) );

		$this->assertTrue( ec_users_mark_event( $this->fan, $ids[0], (int) ec_get_blog_id( 'events' ) ) );
		// Attendance lives on the Events site whichever site runs the selection.
		$selected = ec_with_blog( (int) ec_get_blog_id( 'main' ), fn(): array => extrachill_events_select_local_scene_digest_events( $events, $this->fan, 8 ) );
		$this->assertSame( $ids, array_column( $selected, 'post_id' ) );
		$this->assertCount( 3, $selected, 'Sparse scenes send every qualified event.' );

		usort( $events, static fn( array $a, array $b ): int => $b['datetime'] <=> $a['datetime'] );
		$this->assertTrue( ec_users_mark_event( $this->fan, $ids[2], (int) ec_get_blog_id( 'events' ) ) );
		$this->assertSame( array( $ids[0], $ids[2], $ids[1] ), array_column( extrachill_events_select_local_scene_digest_events( $events, $this->fan, 8 ), 'post_id' ), 'Going events lead, ahead of an earlier show.' );
	}

	public function test_dense_selection_caps_repeated_venues_and_performers_when_alternatives_exist(): void {
		$base   = $this->tomorrow( '18:00' );
		$events = array();
		foreach ( range( 1, 10 ) as $id ) {
			$event                   = $this->event( $id, $base->modify( '+' . $id . ' hours' ) );
			$event['venue_id']       = $id <= 4 ? 1 : $id;
			$event['performer_keys'] = array( $id <= 4 ? 'term:1' : 'term:' . $id );
			$events[]                = $event;
		}

		$selected = extrachill_events_select_local_scene_digest_events( $events, $this->fan, 8 );
		$this->assertCount( 8, $selected );
		$this->assertCount( 2, array_filter( $selected, static fn( $event ) => 1 === $event['venue_id'] ) );
		$this->assertCount( 2, array_filter( $selected, static fn( $event ) => in_array( 'term:1', $event['performer_keys'], true ) ) );
	}

	public function test_receipt_replay_never_queues_a_second_email(): void {
		$first  = $this->deliver();
		$replay = $this->deliver();

		$this->assertSame( 'inserted', $first['status'] );
		$this->assertTrue( $first['email_queued'] );
		$this->assertSame( 'existing', $replay['status'] );
		$this->assertFalse( $replay['email_queued'] );
		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'More This Week', $mail[0]['message'] );
		$notifications = $this->notifications();
		$this->assertCount( 1, $notifications, 'Successful delivery and replay must retain the receipt.' );
		$this->assertSame( '1', $notifications[0]['producer_owns_email'] );
	}

	public function test_master_suppressed_delivery_retains_suppressed_notification_without_queueing(): void {
		$result = $this->deliver( false );

		$this->assertSame( 'inserted', $result['status'] );
		$this->assertFalse( $result['email_queued'] );
		$this->assertFalse( $result['email_failed'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$notifications = $this->notifications();
		$this->assertCount( 1, $notifications );
		$this->assertSame( '1', $notifications[0]['producer_owns_email'] );
	}

	/** @dataProvider provide_queue_failures */
	public function test_queue_errors_and_non_array_results_fail_closed( $queue_result ): void {
		$other = $this->create_user();
		$this->deliver( false, $other );
		$others_receipt = $this->notifications();
		$this->answer_mail_queue( $queue_result );

		foreach ( array( 'first attempt', 'retry' ) as $attempt ) {
			$failed = $this->deliver();
			$this->assertFalse( $failed['email_queued'], $attempt );
			$this->assertTrue( $failed['email_failed'], $attempt );
			$this->assertTrue( $failed['receipt_released'], $attempt );
			$this->assertTrue( $failed['retryable_failure'], $attempt );
			$this->assertSame( 'inserted', $failed['status'], $attempt );
			$this->assertSame( 'email_enqueue_failed', $failed['reason'], $attempt );
			$this->assertSame( $others_receipt, $this->notifications(), 'Only the exact receipt is released.' );
		}

		$this->restore_mail_queue();
		$this->assertTrue( $this->deliver()['email_queued'], 'A released receipt can be claimed again.' );
		$this->assertCount( 1, $this->deliver_queued_mail() );
	}

	public static function provide_queue_failures(): array {
		return array(
			'error'         => array( new WP_Error( 'queue_failed' ) ),
			'not an array'  => array( false ),
			'not a success' => array( array( 'success' => false ) ),
		);
	}

	public function test_email_preflight_failure_releases_exact_receipt_without_queueing(): void {
		global $wpdb;
		$this->deliver( false, $this->create_user() );
		$others_receipt = $this->notifications();
		$wpdb->update( $wpdb->users, array( 'user_email' => 'not-an-address' ), array( 'ID' => $this->fan ) );
		clean_user_cache( $this->fan );

		foreach ( range( 1, 2 ) as $attempt ) {
			$result = $this->deliver();
			$this->assertTrue( $result['email_failed'], "Attempt $attempt" );
			$this->assertFalse( $result['email_queued'] );
			$this->assertTrue( $result['receipt_released'] );
			$this->assertFalse( $result['retryable_failure'] );
			$this->assertSame( 'email_enqueue_failed', $result['reason'] );
			$this->assertSame( $others_receipt, $this->notifications() );
		}
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	/** A receipt read before its email fails can no longer be released, so the task must not retry. */
	public function test_release_failure_keeps_notification_status_and_reports_email_failure(): void {
		$this->answer_mail_queue( new WP_Error( 'queue_failed' ), fn() => ec_users_mark_notifications_read( $this->fan ) );
		$result = $this->deliver();

		$this->assertSame( 'inserted', $result['status'] );
		$this->assertTrue( $result['email_failed'] );
		$this->assertFalse( $result['receipt_released'] );
		$this->assertFalse( $result['retryable_failure'] );
		$this->assertSame( 'email_receipt_release_failed', $result['reason'] );
		$this->assertCount( 1, $this->notifications() );
	}

	public function test_receipt_errors_are_propagated_as_stable_privacy_safe_reasons(): void {
		global $wpdb;
		$break_insert = static fn( $sql ) => str_starts_with( $sql, 'INSERT IGNORE INTO ' . extrachill_users_notifications_table_name() ) ? 'INSERT INTO missing_digest_table VALUES (1)' : $sql;
		add_filter( 'query', $break_insert );
		$suppressed = $wpdb->suppress_errors();
		$known      = $this->deliver();
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break_insert );
		$this->assertSame( 'failed', $known['status'] );
		$this->assertSame( 'notification_insert_failed', $known['reason'] );

		// The same weekly key claimed without email ownership is an error this producer has no stable name for.
		$this->deliver( false );
		$wpdb->update( extrachill_users_notifications_table_name(), array( 'producer_owns_email' => 0 ), array( 'user_id' => $this->fan ) );
		$unknown = $this->deliver();
		$this->assertSame( 'failed', $unknown['status'] );
		$this->assertSame( 'notification_receipt_failed', $unknown['reason'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_aggregate_counts_separate_notification_success_from_email_admission_failure(): void {
		$this->show( 'Qualified Show' );
		$this->subscribe( $this->fan, 'austin' );
		$this->answer_mail_queue( new WP_Error( 'queue_failed' ) );
		$cap = static fn(): int => 20;
		add_filter( 'extrachill_local_scene_digest_candidate_cap', $cap );
		$venue  = $this->create_venue( 'Extra Club' );
		$extras = array();
		foreach ( range( 1, 20 ) as $number ) {
			$extras[] = $this->show( 'Extra Show ' . $number, $venue, null, $this->tomorrow( '21:00' ) );
		}

		$result = extrachill_events_run_local_scene_digest();

		$this->assertSame( 1, $result['counts']['notifications_inserted'] );
		$this->assertSame( 0, $result['counts']['notification_failures'] );
		$this->assertSame( 0, $result['counts']['emails_queued'] );
		$this->assertSame( 1, $result['counts']['email_failures'] );
		$this->assertSame( 1, $result['counts']['notifications_released'] );
		$this->assertSame( 1, $result['counts']['retryable_failures'] );
		$this->assertTrue( $result['retryable_failure'] );
		$this->assertSame( 1, $result['failures']['email_enqueue_failed'] );
		$this->assertSame( 1, $result['counts']['candidate_queries_truncated'] );
		$this->assertSame( 1, $result['failures']['candidate_query_truncated'] );
		$this->assertSame( array(), $this->notifications() );

		foreach ( $extras as $extra ) {
			wp_delete_post( $extra, true );
		}
		remove_filter( 'extrachill_local_scene_digest_candidate_cap', $cap );
		$this->restore_mail_queue();
		ec_users_set_notification_emails_disabled( $this->fan, true );
		$master_suppressed = extrachill_events_run_local_scene_digest();
		$this->assertSame( 1, $master_suppressed['counts']['notifications_inserted'] );
		$this->assertSame( 0, $master_suppressed['counts']['emails_queued'] );
		$this->assertSame( 0, $master_suppressed['counts']['email_failures'] );
		$this->assertSame( 0, $master_suppressed['counts']['notifications_released'] );
		$this->assertEmpty( $master_suppressed['failures'] );
		$this->assertFalse( $master_suppressed['retryable_failure'] );
		$receipts = $this->notifications();
		$this->assertCount( 1, $receipts );

		ec_users_set_notification_emails_disabled( $this->fan, false );
		$replay = extrachill_events_run_local_scene_digest();
		$this->assertSame( 1, $replay['counts']['notifications_existing'] );
		$this->assertSame( 0, $replay['counts']['emails_queued'] );
		$this->assertSame( 0, $replay['counts']['email_failures'] );
		$this->assertSame( 0, $replay['counts']['notifications_released'] );
		$this->assertEmpty( $replay['failures'] );
		$this->assertFalse( $replay['retryable_failure'] );
		$this->assertSame( $receipts, $this->notifications() );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_dry_run_previews_qualified_recipients_without_mutation(): void {
		$this->show( 'Qualified Show' );
		$this->subscribe( $this->fan, 'austin' );

		$result = extrachill_events_run_local_scene_digest( array( 'dry_run' => true ) );

		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( 1, $result['counts']['qualified_events'] );
		$this->assertSame( 1, $result['counts']['recipients'] );
		$this->assertSame( 0, $result['counts']['notifications_inserted'] );
		$this->assertSame( 0, $result['counts']['emails_queued'] );
		$this->assertSame( array(), $this->notifications() );
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'austin' ) );
	}

	public function test_runner_marks_location_and_recipient_resolution_failures_retryable(): void {
		$this->show( 'Qualified Show' );
		$this->subscribe( $this->fan, 'austin' );
		$fail_terms = static fn( $terms, $query ) => array( 'location' ) === (array) $query->query_vars['taxonomy'] ? new WP_Error( 'terms_failed' ) : $terms;
		add_filter( 'terms_pre_query', $fail_terms, 10, 2 );
		$location_failure = extrachill_events_run_local_scene_digest();
		remove_filter( 'terms_pre_query', $fail_terms );
		$this->assertTrue( $location_failure['retryable_failure'] );
		$this->assertSame( 1, $location_failure['counts']['retryable_failures'] );
		$this->assertSame( 1, $location_failure['failures']['location_query_failed'] );

		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer' );
		$recipient_failure = extrachill_events_run_local_scene_digest();
		$this->assertTrue( $recipient_failure['retryable_failure'] );
		$this->assertSame( 1, $recipient_failure['counts']['retryable_failures'] );
		$this->assertSame( 1, $recipient_failure['failures']['recipient_resolution_failed'] );
	}

	public function test_end_of_day_placeholder_end_time_is_dropped_but_real_late_ends_are_kept(): void {
		$tomorrow = $this->tomorrow( '20:00' );
		$day      = $tomorrow->format( 'Y-m-d' );
		$next_day = $tomorrow->modify( '+1 day' )->format( 'Y-m-d' );
		$rows     = array(
			'Short placeholder'   => array( 'endTime' => '23:59' ),
			'Dated placeholder'   => array(
				'endTime' => '23:59:00',
				'endDate' => $day,
			),
			'Seconds placeholder' => array( 'endTime' => '23:59:59' ),
			'Late end'            => array( 'endTime' => '23:30:00' ),
			'After midnight'      => array(
				'endTime' => '02:00:00',
				'endDate' => $next_day,
			),
			'Multi-day'           => array(
				'endTime' => '23:59:00',
				'endDate' => $next_day,
			),
		);
		foreach ( $rows as $title => $end ) {
			$this->show( $title, $this->create_venue( $title . ' Club' ), null, $tomorrow, $end );
		}

		$candidates = extrachill_events_local_scene_digest_candidates( $this->location, 7 );
		$ends       = array_map( static fn( $end ) => $end?->format( 'Y-m-d H:i' ), array_column( $candidates, 'end_datetime', 'title' ) );

		$this->assertSame(
			array(
				'Short placeholder'   => null,
				'Dated placeholder'   => null,
				'Seconds placeholder' => null,
				'Late end'            => $day . ' 23:30',
				'After midnight'      => $next_day . ' 02:00',
				'Multi-day'           => $next_day . ' 23:59',
			),
			$ends,
			'Placeholder ends must not drop the event, and a multi-day 23:59 end is a real end.'
		);

		$html = extrachill_events_render_local_scene_digest_section( 'Picks', $candidates );
		$this->assertSame( 1, substr_count( $html, '11:59 PM' ), 'Only the real multi-day end prints 11:59 PM.' );
	}

	public function test_selection_reads_chronologically_after_priority_and_diversity_caps(): void {
		$base   = $this->tomorrow( '18:00' );
		$ids    = array();
		$events = array();
		foreach ( range( 1, 10 ) as $number ) {
			$ids[ $number ]          = $this->show( 'Show ' . $number );
			$event                   = $this->event( $ids[ $number ], $base->modify( '+' . ( 11 - $number ) . ' hours' ), false, false, 11 - $number );
			$event['venue_id']       = $number <= 4 ? 1 : $number + 1;
			$event['performer_keys'] = array( 'term:' . $number );
			$events[]                = $event;
		}
		usort( $events, 'extrachill_events_compare_local_scene_digest_events' );
		$this->assertTrue( ec_users_mark_event( $this->fan, $ids[9], (int) ec_get_blog_id( 'events' ) ) );

		$selected = extrachill_events_select_local_scene_digest_events( $events, $this->fan, 6 );

		$this->assertCount( 6, $selected );
		$this->assertSame( $ids[9], $selected[0]['post_id'], 'Going events lead the selection.' );
		$this->assertCount( 2, array_filter( $selected, static fn( $event ) => 1 === $event['venue_id'] ), 'Caps still decide membership.' );
		$times  = array_map( static fn( $event ) => $event['datetime']->getTimestamp(), array_slice( $selected, 1 ) );
		$sorted = $times;
		sort( $sorted );
		$this->assertSame( $sorted, $times, 'More This Week reads in start-time order.' );

		$all = extrachill_events_select_local_scene_digest_events( array_slice( $events, 0, 3 ), $this->fan, 8 );
		$this->assertSame( array( $ids[3], $ids[2], $ids[1] ), array_column( $all, 'post_id' ), 'Sparse scenes also read in start-time order, not priority order.' );
	}

	public function test_austin_times_render_in_venue_timezone_with_explicit_end(): void {
		$start                 = new DateTimeImmutable( '2030-07-15 20:00:00', new DateTimeZone( 'America/Chicago' ) );
		$event                 = $this->event( 1, $start );
		$event['end_datetime'] = $start->modify( '+2 hours' );
		$html                  = extrachill_events_render_local_scene_digest_section( 'Austin', array( $event ) );
		$this->assertStringContainsString( 'Mon, Jul 15 at 8:00 PM - 10:00 PM', $html );
	}

	public function test_date_only_event_renders_date_without_time(): void {
		$start              = new DateTimeImmutable( '2030-07-15 00:00:00', new DateTimeZone( 'America/Chicago' ) );
		$event              = $this->event( 1, $start );
		$event['date_only'] = true;
		$html               = extrachill_events_render_local_scene_digest_section( 'Austin', array( $event ) );
		$this->assertStringContainsString( 'Mon, Jul 15 · Venue 1', $html );
		$this->assertStringNotContainsString( '12:00 AM', $html );

		$midnight = $this->event( 2, $start );
		$html     = extrachill_events_render_local_scene_digest_section( 'Austin', array( $midnight ) );
		$this->assertStringContainsString( 'Mon, Jul 15 at 12:00 AM', $html );
	}

	public function test_empty_scene_does_nothing_and_evidence_stays_privacy_safe(): void {
		$this->subscribe( $this->fan, 'austin' );
		$empty = extrachill_events_run_local_scene_digest();
		$this->assertSame( 0, $empty['counts']['recipients'] );
		$this->assertSame( array(), $this->resolutions, 'Empty scenes do not resolve or deliver to an audience.' );
		$this->assertSame( array(), $this->notifications() );

		$this->show( 'Show 8' );
		$this->city( 'Denver' );
		$this->set_local_scene( $this->fan, 'denver' );

		$result = extrachill_events_run_local_scene_digest();
		$this->assertSame( 1, $result['counts']['recipients'] );
		$this->assertArrayNotHasKey( 'scene_mismatches', $result['counts'], 'Profile Local Scene no longer gates delivery (#1569).' );
		$this->assertSame( array( 'local_scene_digest', 'local_scene_digest' ), array_column( $this->resolutions, 'entity_type' ) );
		$this->assertSame( array( 'location', 'location' ), array_column( $this->resolutions, 'taxonomy' ) );
		$evidence = wp_json_encode( $result );
		$this->assertStringNotContainsString( 'austin', $evidence );
		$this->assertStringNotContainsString( 'denver', $evidence );
		$this->assertStringNotContainsString( 'fan@example.com', $evidence );
	}

	/**
	 * #1569: an email-only signup for Austin on an account whose Local Scene is
	 * Denver still receives Austin's digest; the subscription is the consent.
	 */
	public function test_guest_subscriber_with_different_local_scene_receives_subscribed_city_digest(): void {
		$this->show( 'Show 8' );
		$this->subscribe( $this->fan, 'austin' );
		$this->city( 'Denver' );
		$this->set_local_scene( $this->fan, 'denver' );

		$result = extrachill_events_run_local_scene_digest();

		$this->assertSame( 1, $result['counts']['recipients'] );
		$this->assertSame( 1, $result['counts']['notifications_inserted'] );
		$this->assertSame( 1, $result['counts']['emails_queued'] );
		$notifications = $this->notifications();
		$this->assertCount( 1, $notifications );
		$this->assertSame( (string) $this->fan, $notifications[0]['user_id'] );
		$this->assertStringEndsWith( ':austin', $notifications[0]['idempotency_key'] );
		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( array( 'fan@example.com' ), (array) $mail[0]['to'] );
		$this->assertStringContainsString( 'happening in Austin this week', $mail[0]['message'] );
		$this->assertStringContainsString( 'Upcoming shows picked for you in Austin.', $mail[0]['message'] );
		$this->assertStringNotContainsString( 'Denver', $mail[0]['message'] );
	}

	/**
	 * #1569: a member who subscribed to Austin and later changed or cleared
	 * their Local Scene keeps receiving Austin, matching Settings → Subscriptions.
	 */
	public function test_member_who_changed_or_cleared_local_scene_keeps_subscribed_city(): void {
		$this->show( 'Show 8' );
		$this->city( 'Chicago' );
		$cleared = $this->create_user( 'subscriber', 'cleared@example.com' );
		foreach ( array( $this->fan, $cleared ) as $user_id ) {
			$this->set_local_scene( $user_id, 'austin' );
			$this->subscribe( $user_id, 'austin' );
		}
		$this->set_local_scene( $this->fan, 'chicago' );
		$this->set_local_scene( $cleared, '' );

		$result = extrachill_events_run_local_scene_digest();

		$this->assertSame( 2, $result['counts']['recipients'] );
		$this->assertSame( 2, $result['counts']['notifications_inserted'] );
		$this->assertSame( 2, $result['counts']['emails_queued'] );
		$this->assertEqualsCanonicalizing( array( 'fan@example.com', 'cleared@example.com' ), $this->recipients( $this->deliver_queued_mail() ) );
		foreach ( $this->notifications() as $notification ) {
			$this->assertStringEndsWith( ':austin', $notification['idempotency_key'] );
		}
	}

	/** A user subscribed to two cities gets each city's own digest once, however often they subscribed. */
	public function test_multiple_subscriptions_send_once_per_city_without_duplicates(): void {
		$denver = $this->city( 'Denver' );
		$this->show( 'Show 8' );
		$this->show( 'Show 9', null, $denver->term_id );
		foreach ( array( 'austin', 'austin', 'denver' ) as $slug ) {
			$this->subscribe( $this->fan, $slug );
		}

		$result = extrachill_events_run_local_scene_digest();

		$this->assertSame( 2, $result['counts']['recipients'] );
		$this->assertSame( 2, $result['counts']['notifications_inserted'] );
		$this->assertSame( 2, $result['counts']['emails_queued'] );
		$keys = array_map( static fn( $notification ) => substr( strrchr( $notification['idempotency_key'], ':' ), 1 ), $this->notifications() );
		$this->assertSame( array( 'austin', 'denver' ), $keys );
		$mail = $this->deliver_queued_mail();
		$this->assertCount( 2, $mail );
		$this->assertStringContainsString( 'happening in Austin', $mail[0]['message'] );
		$this->assertStringContainsString( 'happening in Denver', $mail[1]['message'] );
		$this->assertStringContainsString( 'Show 9', $mail[1]['message'] );
		$this->assertStringNotContainsString( 'Show 8', $mail[1]['message'] );
	}

	/**
	 * The Email notifications master toggle still gates the email: with it
	 * off, the user is absent from the email audience and only the in-app
	 * update is recorded, whatever their Local Scene.
	 */
	public function test_master_email_toggle_off_sends_no_email_for_subscribed_city(): void {
		$this->show( 'Show 8' );
		$this->subscribe( $this->fan, 'austin' );
		$this->city( 'Denver' );
		$this->set_local_scene( $this->fan, 'denver' );
		ec_users_set_notification_emails_disabled( $this->fan, true );

		$result = extrachill_events_run_local_scene_digest();

		$this->assertSame( 1, $result['counts']['notifications_inserted'] );
		$this->assertSame( 0, $result['counts']['emails_queued'] );
		$this->assertSame( 0, $result['counts']['email_failures'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertCount( 1, $this->notifications() );
		$this->assertSame( array( 'notification', 'email' ), array_column( $this->resolutions, 'delivery' ) );
	}

	public function test_unsubscribe_get_is_scanner_safe_and_post_is_location_scoped(): void {
		$this->subscribe( $this->fan, 'austin' );
		$this->subscribe( $this->fan, 'denver' );
		$expires      = time() + 60;
		$valid        = $this->signed_params( 'austin', $expires );
		$confirmation = extrachill_events_local_scene_digest_unsubscribe_confirmation( $valid );
		$this->assertSame( false, $confirmation['confirmed'] );
		$this->assertStringContainsString( 'method="post"', $confirmation['html'] );
		$this->assertStringContainsString( 'name="token" value="' . $valid['token'] . '"', $confirmation['html'] );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'austin' ), 'Signed GET must never mutate consent.' );

		$this->assertSame( array( 'unsubscribed' => true ), extrachill_events_local_scene_digest_unsubscribe( $valid ) );
		$this->assertFalse( $this->is_subscribed( $this->fan, 'austin' ) );

		$tampered = $this->tampered_params( 'denver', 'austin' );
		$this->assertWPError( extrachill_events_local_scene_digest_unsubscribe_confirmation( $tampered ) );
		$this->assertWPError( extrachill_events_local_scene_digest_unsubscribe( $tampered ) );
		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $this->signed_params( 'denver', $expires ), $expires + 1 ) );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'denver' ), 'Only the signed city is removed.' );
		$page = extrachill_events_build_local_scene_digest_unsubscribe_page( "You're unsubscribed", 'Only this scene changed.' );
		$this->assertStringContainsString( 'noindex,nofollow', $page );
		$this->assertStringContainsString( 'Only this scene changed.', $page );
	}

	public function test_signed_unsubscribe_accepts_only_its_own_valid_token(): void {
		$params = $this->signed_params( 'austin' );
		$this->assertSame( array( 'token' ), array_keys( $params ) );
		$verified = extrachill_events_verify_local_scene_digest_unsubscribe( $params );
		$this->assertSame( $this->fan, $verified['user_id'] );
		$this->assertSame( 'austin', $verified['slug'] );
		$this->assertStringContainsString( 'name="token"', extrachill_events_build_local_scene_digest_unsubscribe_form( $verified ) );
		$this->assertSame( array( 'user_id', 'slug', 'token', 'scope' ), array_keys( $verified ) );
		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $this->tampered_params( 'denver', 'austin' ) ) );
		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $params, time() + 30 * DAY_IN_SECONDS + 1 ) );
		$wrong = array(
			'token' => extrachill_sign(
				'events.guest_digest_confirm',
				array(
					'user_id' => $this->fan,
					'slug'    => 'austin',
				),
				3600
			),
		);
		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $wrong ) );
	}

	/** The ability answers a correctly signed old link with the invalid page, on GET and POST. */
	public function test_old_style_unsubscribe_links_are_rejected(): void {
		$this->subscribe( $this->fan, 'austin' );
		$expires = time() + 60;
		$old     = array(
			'user'      => $this->fan,
			'location'  => 'austin',
			'expires'   => $expires,
			'signature' => hash_hmac( 'sha256', $this->fan . '|austin|' . $expires, wp_salt( 'auth' ) ),
		);

		$this->assertWPError( extrachill_events_verify_local_scene_digest_unsubscribe( $old ) );
		foreach ( array( false, true ) as $confirm ) {
			$page = wp_get_ability( 'extrachill/unsubscribe-local-scene-digest' )->execute( $old + array( 'confirm' => $confirm ) );
			$this->assertNotWPError( $page, 'Fields an older API release forwards must not fail validation.' );
			$this->assertSame( 'invalid', $page['status'] );
			$this->assertSame( '', $page['action_html'] );
		}
		$this->assertTrue( $this->is_subscribed( $this->fan, 'austin' ) );
	}

	public function test_unsubscribe_page_maps_each_outcome_without_get_mutation(): void {
		$this->subscribe( $this->fan, 'austin' );
		$valid = $this->signed_params( 'austin' );

		$confirm = extrachill_events_local_scene_digest_unsubscribe_page( $valid, false );
		$this->assertSame( 'confirm', $confirm['status'] );
		$this->assertStringContainsString( 'method="post"', $confirm['action_html'] );
		$this->assertStringContainsString( $confirm['action_html'], $confirm['html'] );
		$this->assertStringContainsString( 'noindex,nofollow', $confirm['html'] );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'austin' ), 'The confirmation page must never mutate consent.' );

		$done = extrachill_events_local_scene_digest_unsubscribe_page( $valid, true );
		$this->assertSame( 'unsubscribed', $done['status'] );
		$this->assertSame( '', $done['action_html'] );
		$this->assertFalse( $this->is_subscribed( $this->fan, 'austin' ) );

		$this->subscribe( $this->fan, 'austin' );
		$tampered = $this->tampered_params( 'austin', 'denver' );
		$this->assertSame( 'invalid', extrachill_events_local_scene_digest_unsubscribe_page( $tampered, false )['status'] );
		$this->assertSame( 'invalid', extrachill_events_local_scene_digest_unsubscribe_page( $tampered, true )['status'] );
		$this->assertTrue( $this->is_subscribed( $this->fan, 'austin' ) );
	}

	/** Ask the registered authorization filter whether a producer may read an audience. */
	private function authorized( string $producer, array $entity, string $delivery = 'email' ): bool {
		return (bool) apply_filters( 'extrachill_users_entity_subscription_producer_authorized', false, $producer, $entity, $delivery );
	}

	/** Create a city and return its term. */
	private function city( string $name ): WP_Term {
		return get_term( $this->create_city( $name, 'State of ' . $name ) );
	}

	/** Save a member's profile Local Scene; an empty slug clears it. */
	private function set_local_scene( int $user_id, string $slug ): void {
		$this->assertTrue( extrachill_users_set_local_scene( $user_id, $slug ) );
	}

	/** Venue-local time tomorrow. */
	private function tomorrow( string $time ): DateTimeImmutable {
		return new DateTimeImmutable( 'tomorrow ' . $time, new DateTimeZone( 'America/Chicago' ) );
	}

	/** Run digests as if it were this time on Monday, July 15, 2030 in Chicago. */
	private function freeze_digest_clock( string $time = '12:00' ): DateTimeImmutable {
		$now = new DateTimeImmutable( '2030-07-15 ' . $time, new DateTimeZone( 'America/Chicago' ) );
		add_filter( 'extrachill_local_scene_digest_now', static fn(): int => $now->getTimestamp() );
		return $now;
	}

	/** Record how many events each event query asks for. */
	private function record_query_limits(): \ArrayObject {
		$limits = new \ArrayObject();
		add_filter(
			'query',
			function ( string $sql ) use ( $limits ): string {
				if ( $this->reads_candidates( $sql ) && preg_match( '/LIMIT (?:0, )?(\d+)/', $sql, $limit ) ) {
					$limits->append( (int) $limit[1] );
				}
				return $sql;
			}
		);
		return $limits;
	}

	/**
	 * Whether SQL is the candidate read, however Data Machine Events builds it.
	 *
	 * @param string $sql Query about to run.
	 */
	private function reads_candidates( string $sql ): bool {
		global $wpdb;
		return 0 === stripos( ltrim( $sql ), 'SELECT' )
			&& str_contains( $sql, \DataMachineEvents\Core\EventDatesTable::table_name() )
			&& str_contains( $sql, $wpdb->posts );
	}

	/**
	 * Publish a show, by default at its own venue in Austin tomorrow night.
	 *
	 * @param string                 $title  Event title.
	 * @param int|int[]|null         $venues Venue term IDs.
	 * @param int|int[]|null         $cities City term IDs.
	 * @param DateTimeImmutable|null $start  Venue-local start.
	 * @param array                  $attrs  Event Details overrides.
	 */
	private function show( string $title, $venues = null, $cities = null, ?DateTimeImmutable $start = null, array $attrs = array() ): int {
		return $this->create_show(
			$title,
			array(
				'venue'    => $venues ?? $this->create_venue( $title . ' Hall' ),
				'location' => $cities ?? $this->location->term_id,
			),
			$start ?? $this->tomorrow( '20:00' ),
			$attrs
		);
	}

	/** Deliver one Austin digest. */
	private function deliver( bool $email = true, ?int $user_id = null ): array {
		return extrachill_events_deliver_local_scene_digest( $user_id ?? $this->fan, $this->location, array( $this->event( 1, $this->tomorrow( '20:00' ) ) ), $email );
	}

	/** Stored notification rows, oldest first. */
	private function notifications(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', extrachill_users_notifications_table_name() ), ARRAY_A );
	}

	/** Addresses a list of messages went to. */
	private function recipients( array $mail ): array {
		return array_merge( ...array_map( static fn( array $message ): array => (array) $message['to'], $mail ) );
	}

	/** Build a qualified event row. */
	private function event( int $id, DateTimeImmutable $date, bool $priority_event = false, bool $priority_venue = false, int $completeness = 0, bool $has_price = false ): array {
		return array(
			'post_id'        => $id,
			'title'          => 'Show ' . $id,
			'url'            => 'https://events.example.com/event/' . $id . '/',
			'datetime'       => $date,
			'end_datetime'   => null,
			'venue_id'       => $id,
			'venue_name'     => 'Venue ' . $id,
			'performer_keys' => array( 'term:' . $id ),
			'price'          => $has_price ? 'Free' : '',
			'priority_event' => $priority_event,
			'priority_venue' => $priority_venue,
			'completeness'   => $completeness,
			'has_price'      => $has_price,
		);
	}

	/** Query parameters of a signed unsubscribe link. */
	private function signed_params( string $slug, ?int $expires = null, string $scope = 'location' ): array {
		$params = array();
		wp_parse_str( (string) wp_parse_url( extrachill_events_local_scene_digest_unsubscribe_url( $this->fan, $slug, $expires, $scope ), PHP_URL_QUERY ), $params );
		return $params;
	}

	/** Claims for one city carrying the signature of another city's token. */
	private function tampered_params( string $slug, string $signed_slug ): array {
		list( $claims )      = explode( '.', $this->signed_params( $slug )['token'] );
		list( , $signature ) = explode( '.', $this->signed_params( $signed_slug )['token'] );
		return array( 'token' => $claims . '.' . $signature );
	}
}
