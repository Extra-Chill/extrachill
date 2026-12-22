<?php
/**
 * Ticket offer, issuance and dispute tests on the Events site.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventDatesTable;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Abilities\TicketTypes;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Sells tickets for one show with room for three through the real pass table, mail queue and service grants. */
final class TicketAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private int $venue;

	/** The show on sale: published, three days out, sold by the venue. */
	private int $event;

	/** A second published show without tickets. */
	private int $other;

	/** Signed-in user without any team or role authority. */
	private int $user;

	/** Manages the venue's money. */
	private WP_User $owner;

	/** @var array|WP_Error What Shop answers about a seller's payments. */
	private $shop_status = array( 'can_receive_payments' => true );

	/** Bound service request, or null outside one. */
	private ?WP_REST_Request $request = null;

	/** @var array Requests bound before this test. */
	private array $bound_requests = array();

	/** @var string[] Named locks held right now. */
	private array $held_locks = array();

	/** Whether a production transaction is open right now. */
	private bool $in_transaction = false;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->bound_requests = $GLOBALS['ec_cross_site_active_rest_requests'] ?? array();
		$this->venue          = $this->create_term( 'venue', 'Lo-Fi' );
		$this->owner          = get_userdata( $this->create_user( 'subscriber', 'owner@example.com' ) );
		$this->user           = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->owner->ID, true );
		$this->event = $this->create_event(
			array(
				'post_title' => 'Test show',
				'post_name'  => 'test-show',
			),
			'+3 days'
		);
		$this->other = $this->create_event( array( 'post_title' => 'Test show' ) );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_CAPACITY_META, 3 );
		update_post_meta( $this->event, TicketAbilities::META_KEY, $this->offer_settings() );
		wp_set_current_user( $this->user );
		$this->capture_queued_mail();
		$this->answer_site_requests( fn() => $this->shop_status );
		add_filter( 'query', array( $this, 'track_storage' ), 5 );
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'track_storage' ), 5 );
		$GLOBALS['ec_cross_site_active_rest_requests'] = $this->bound_requests;
		$this->tear_down_events_site();
	}

	/**
	 * Follow the locks and transaction production holds; replay lookups must run under both locks.
	 *
	 * @param string $query SQL about to run.
	 */
	public function track_storage( $query ) {
		if ( preg_match( "/^SELECT (GET|RELEASE)_LOCK\('([^']+)'/", $query, $match ) ) {
			$this->held_locks = 'GET' === $match[1]
				? array_merge( $this->held_locks, array( $match[2] ) )
				: array_values( array_diff( $this->held_locks, array( $match[2] ) ) );
		} elseif ( in_array( $query, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			$this->in_transaction = 'START TRANSACTION' === $query;
		} elseif ( str_starts_with( $query, 'SELECT' ) && str_contains( $query, 'WHERE idempotency_key =' ) ) {
			$this->assertCount( 2, $this->held_locks, 'Replay lookup must hold both locks.' );
		}
		return $query;
	}

	/** Stored offer settings: on sale for $15, sold by the venue. */
	private function offer_settings(): array {
		return array(
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1500,
			'ticket_quantity'    => 0,
			'ticket_seller'      => array(
				'type' => 'venue',
				'id'   => $this->venue,
			),
		);
	}

	/** Change stored offer settings without the ability's checks. */
	private function update_offer( array $changes ): void {
		update_post_meta( $this->event, TicketAbilities::META_KEY, array_merge( get_post_meta( $this->event, TicketAbilities::META_KEY, true ), $changes ) );
	}

	/** Move the show in time: upcoming, ongoing or past. */
	private function set_timing( string $timing ): void {
		$offsets = array(
			'upcoming' => array( '+3 days', '+3 days 2 hours' ),
			'ongoing'  => array( '-1 hour', '+2 hours' ),
			'past'     => array( '-3 days', '-3 days 2 hours' ),
		)[ $timing ];
		$this->assertTrue( EventDatesTable::upsert( $this->event, current_datetime()->modify( $offsets[0] )->format( 'Y-m-d H:i:s' ), current_datetime()->modify( $offsets[1] )->format( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( $timing, datamachine_get_event_timing( $this->event ) );
	}

	/** Store the show's event details with a schema.org status, as an import does. */
	private function import_status( string $status ): void {
		wp_update_post(
			array(
				'ID'           => $this->event,
				'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode(
					array(
						'startDate'   => current_datetime()->modify( '+3 days' )->format( 'Y-m-d' ),
						'startTime'   => '18:00',
						'eventStatus' => $status,
					),
					JSON_UNESCAPED_SLASHES
				) . ' /-->',
			)
		);
	}

	/** Change one stored pass of the show, by its position. */
	private function set_pass( int $index, array $fields ): void {
		$this->update_pass( $this->pass_rows( $this->event )[ $index ]['code'], $fields );
	}

	private function issue( $quantity = 2, $key = 'key', $order = 'cs_123' ) {
		return RsvpPassesTable::issue_tickets( $this->event, $quantity, 3, 0, 'Guest', $key, $order, 'pi_123' );
	}

	/** Checkout input for a paid order. */
	private function order( array $changes = array() ): array {
		return $changes + array(
			'event'             => $this->event,
			'quantity'          => 2,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
	}

	/**
	 * Run as a request Shop signed for one ticket ability.
	 *
	 * @param array $claims Verified claims to change.
	 */
	private function service_context( string $ability = 'issue-ticket-passes', string $method = 'POST', array $claims = array() ): void {
		add_filter( 'extrachill_events_ticket_service_assertion_keys', array( $this, 'service_keys' ) );
		$this->request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/extrachill/' . $ability . '/run' );
		ec_cross_site_set_verified_service_context(
			$this->request,
			$claims + array(
				'service_id'     => 'extrachill.events.tickets',
				'scope'          => 'extrachill/events:tickets',
				'source_site_id' => (int) ec_get_blog_id( 'shop' ),
				'target_site_id' => (int) ec_get_blog_id( 'events' ),
				'target_host'    => (string) wp_parse_url( ec_get_site_url( 'events' ), PHP_URL_HOST ),
			)
		);
		$GLOBALS['ec_cross_site_active_rest_requests'] = array( $this->request );
	}

	/** Shared secret for the ticket service. */
	public function service_keys(): array {
		return array( 'test-key' => str_repeat( 's', 32 ) );
	}

	/** Entity subscriptions stored for a user. */
	private function subscriptions( int $user_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT entity_type, taxonomy, entity_slug FROM %i WHERE user_id = %d', extrachill_users_entity_subscriptions_table_name(), $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads back stored state.
	}

	/** Publish the actor's own submission as the second show. */
	private function submit_other_show(): void {
		wp_update_post(
			array(
				'ID'          => $this->other,
				'post_author' => $this->user,
			)
		);
		update_post_meta( $this->other, '_datamachine_submitted_by', $this->user );
		$this->assertNotWPError( ec_feature_set_tier( 'shop', 'public' ) );
	}

	public function test_venue_subscription_requires_explicit_consent_and_a_venue_seller(): void {
		extrachill_users_install_entity_subscriptions_table();
		$venue    = array(
			'type' => 'venue',
			'id'   => $this->venue,
		);
		$promoter = array(
			'type' => 'promoter',
			'id'   => $this->venue,
		);
		extrachill_events_ticket_subscribe_venue( $venue, $this->user, false );
		extrachill_events_ticket_subscribe_venue( $promoter, $this->user, true );
		$this->assertSame( array(), $this->subscriptions( $this->user ) );
		extrachill_events_ticket_subscribe_venue( $venue, $this->user, true );
		$this->assertSame(
			array(
				array(
					'entity_type' => 'venue_show_updates',
					'taxonomy'    => 'venue',
					'entity_slug' => 'lo-fi',
				),
			),
			$this->subscriptions( $this->user )
		);
	}

	public function test_ticket_metadata_changes_purge_only_the_event(): void {
		$page   = self::factory()->post->create();
		$purged = array();
		add_action(
			'extrachill_cache_purge_post',
			static function ( $post_id ) use ( &$purged ): void {
				$purged[] = $post_id;
			}
		);
		foreach ( array( TicketAbilities::META_KEY, TicketAbilities::CANCELLED_META ) as $key ) {
			delete_post_meta( $this->event, $key );
			$purged = array();
			add_post_meta( $this->event, $key, '1' );
			update_post_meta( $this->event, $key, '2' );
			delete_post_meta( $this->event, $key );
			$this->assertSame( array_fill( 0, 3, $this->event ), $purged, "Added, updated, deleted: $key" );
		}
		$purged = array();
		update_post_meta( $this->event, '_unrelated', '1' );
		update_post_meta( $page, TicketAbilities::META_KEY, array( 'tickets_enabled' => true ) );
		$this->assertSame( array(), $purged );
	}

	public function test_offer_purge_reaches_artist_profiles_and_link_pages(): void {
		$events_blog = (int) ec_get_blog_id( 'events' );
		$artist_blog = (int) ec_get_blog_id( 'artist' );
		$local       = $this->create_term( 'artist', 'Band' );
		wp_set_object_terms( $this->event, $local, 'artist' );
		wp_set_object_terms( $this->event, $this->venue, 'venue' );
		$bound   = $this->create_artist( 'Band' );
		$unbound = $this->create_artist( 'Other' );

		// Two canonical artists claim the Events artist; only the first is bound both ways.
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$terms = array();
		foreach ( array( $bound, $unbound ) as $profile_id ) {
			$term_id = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
			update_term_meta( $term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $local );
			update_term_meta( $term_id, '_artist_profile_id', $profile_id );
			$terms[] = $term_id;
		}
		restore_current_blog();
		switch_to_blog( $artist_blog );
		update_post_meta( $bound, '_artist_term_id', $terms[0] );
		restore_current_blog();
		$pages = array();
		foreach ( array( "post:{$artist_blog}:artist_profile:{$bound}", "term:{$events_blog}:venue:{$this->venue}" ) as $index => $reference ) {
			$pages[] = ec_with_link_page_storage_blog(
				static function () use ( $reference, $index ) {
					$page_id = self::factory()->post->create(
						array(
							'post_type'  => 'ec_link_page',
							'post_title' => "Links $index",
						)
					);
					update_post_meta( $page_id, EC_LINK_PAGE_OWNER_META_KEY, $reference );
					return $page_id;
				}
			);
		}
		$cached = array();
		foreach ( array( $bound, $unbound ) as $profile_id ) {
			ec_forget_artist_identity( $profile_id );
			$url    = ec_get_artist_identity( array( 'profile_id' => $profile_id ) )['permalink'];
			$file   = extrachill_cache_file_path( extrachill_cache_key( extrachill_cache_normalize_url_identity( $url ) ), $artist_blog );
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, 'cached' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Seeds a cached page.
			$cached[] = $file;
		}

		$link_purges = array();
		add_action(
			'extrachill_cache_purge_post',
			static function ( $post_id ) use ( &$link_purges ): void {
				if ( get_current_blog_id() === (int) ec_get_link_page_storage_blog_id() ) {
					$link_purges[] = $post_id;
				}
			}
		);
		do_action( 'extrachill_cache_purge_post', $this->event );
		$this->assertFileDoesNotExist( $cached[0], 'The bound profile leaves the cache.' );
		$this->assertFileExists( $cached[1], 'An unbound canonical claim has no profile to purge.' );
		$this->assertSame( $pages, $link_purges, 'Both owners\' Link Pages are purged on their storage site.' );
		$this->assertSame( $events_blog, get_current_blog_id() );

		// Other posts, and purges on other sites, do not fan out.
		$link_purges = array();
		do_action( 'extrachill_cache_purge_post', $this->other );
		$this->assertSame( array(), $link_purges );
		ec_with_link_page_storage_blog( fn() => do_action( 'extrachill_cache_purge_post', $this->event ) );
		$this->assertSame( array( $this->event ), $link_purges, 'Only the direct Link Page purge ran.' );
		wp_delete_file( $cached[1] );
	}

	/** Make the second pass insert fail, as a storage error halfway through an order does. */
	private function fail_second_insert(): callable {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$inserts = 0;
		$filter  = static function ( $query ) use ( &$inserts ) {
			return str_starts_with( $query, 'INSERT INTO `' . RsvpPassesTable::table_name() ) && 2 === ++$inserts ? 'INSERT INTO' : $query;
		};
		add_filter( 'query', $filter );
		return static function () use ( $filter, $wpdb ): void {
			remove_filter( 'query', $filter );
			$wpdb->suppress_errors( false );
		};
	}

	public function test_ticket_inventory_purges_after_committed_changes_only(): void {
		$this->update_offer( array( 'ticket_quantity' => 1 ) );
		$purged = array();
		add_action(
			'extrachill_cache_purge_post',
			function ( int $event_id ) use ( &$purged ): void {
				$this->assertFalse( $this->in_transaction );
				$this->assertSame( array(), $this->held_locks );
				$offer    = ( new TicketAbilities() )->offer( array( 'event' => $event_id ) );
				$purged[] = array( $offer['remaining'], $offer['sale_open'] );
			}
		);
		$sold    = array( 0, false );
		$on_sale = array( 1, true );
		$repair  = $this->fail_second_insert();
		$this->assertWPError( RsvpPassesTable::issue_tickets( $this->event, 2, 0, 0, 'Guest', 'failed', 'cs_failed', 'pi_failed' ) );
		$repair();
		$this->assertSame( array(), $purged );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );

		$this->assertCount( 1, RsvpPassesTable::issue_tickets( $this->event, 1, 0, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
		$this->assertCount( 1, RsvpPassesTable::issue_tickets( $this->event, 1, 0, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
		$this->assertNull( RsvpPassesTable::issue_tickets( $this->event, 1, 0, 1, 'Guest', 'other', 'cs_other', 'pi_other' ) );
		$this->assertSame( array( $sold ), $purged );

		$this->assertSame( array( 'revoked' => 1 ), RsvpPassesTable::revoke_ticket_order( 'cs_123', 'seller_refund' ) );
		$this->assertSame( array( 'revoked' => 0 ), RsvpPassesTable::revoke_ticket_order( 'cs_123', 'seller_refund' ) );
		$this->assertSame( array( $sold, $on_sale ), $purged );

		$this->assertCount( 1, $this->issue( 1, 'other', 'cs_other' ) );
		$this->assertSame( array( 'revoked' => 1 ), RsvpPassesTable::revoke_ticket_order( 'cs_other', 'dispute' ) );
		$this->assertSame( 1, RsvpPassesTable::restore_ticket_order( 'cs_other', 'dispute' )['restored'] );
		$this->assertSame( 0, RsvpPassesTable::restore_ticket_order( 'cs_other', 'dispute' )['restored'] );
		$this->assertSame( array( $sold, $on_sale, $sold, $on_sale, $sold ), $purged );
	}

	public function test_imported_cancellation_closes_an_in_stock_offer_without_changing_settings(): void {
		$ability = new TicketAbilities();
		$input   = array( 'event' => $this->event );
		foreach ( array( 'EventCancelled', 'https://schema.org/EventCancelled' ) as $status ) {
			$this->import_status( $status );
			$offer = $ability->offer( $input );
			$this->assertTrue( $offer['cancelled'] );
			$this->assertFalse( $offer['enabled'] );
			$this->assertFalse( $offer['sale_open'] );
			$this->assertSame( 3, $offer['remaining'] );
			$this->assertTrue( TicketAbilities::settings( $this->event )['tickets_enabled'] );
			$this->assertSame( '', get_post_meta( $this->event, TicketAbilities::CANCELLED_META, true ) );
			$this->assertSame( 'ticket_show_cancelled', TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => true ) )->get_error_code() );
		}

		$this->import_status( 'EventScheduled' );
		$offer = $ability->offer( $input );
		$this->assertFalse( $offer['cancelled'] );
		$this->assertTrue( $offer['sale_open'] );
	}

	/** Calendar offers for this show, asked for by ID. */
	private function calendar_offers(): array {
		return ( new TicketAbilities() )->calendar_offers( array( 'events' => array( $this->event ) ) )['offers'];
	}

	public function test_calendar_offer_follows_repricing_sellout_and_cancellation(): void {
		$ability = new TicketAbilities();
		$input   = array( 'events' => array( 'test-show', $this->event, $this->other, 'missing-show' ) );
		$offer   = array(
			'url'   => get_permalink( $this->event ),
			'state' => 'open',
			'label' => 'Buy tickets — USD 15.00',
		);
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$this->update_offer( array( 'ticket_price_minor' => 2275 ) );
		$offer['label'] = 'Buy tickets — USD 22.75';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$this->issue( 3 );
		$offer['state'] = 'sold_out';
		$offer['label'] = 'Sold out';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$this->update_offer( array( 'tickets_enabled' => false ) );
		update_post_meta( $this->event, TicketAbilities::CANCELLED_META, '1' );
		$offer['state'] = 'cancelled';
		$offer['label'] = 'Cancelled';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$this->set_timing( 'past' );
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
		$this->set_timing( 'upcoming' );
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		wp_update_post(
			array(
				'ID'          => $this->event,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
	}

	public function test_calendar_offer_reports_an_imported_cancellation_without_a_buy_label(): void {
		$this->import_status( 'https://schema.org/EventCancelled' );
		$this->assertSame(
			array(
				array(
					'url'   => get_permalink( $this->event ),
					'state' => 'cancelled',
					'label' => 'Cancelled',
				),
			),
			$this->calendar_offers()
		);

		// A show that never sold native tickets gets no ticket state from Extra Chill.
		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertSame( array(), $this->calendar_offers() );
	}

	public function test_share_description_tracks_native_ticket_changes(): void {
		$data        = array(
			'og:title'       => 'Test show',
			'og:url'         => get_permalink( $this->event ),
			'og:image'       => 'https://events.test/flyer.jpg',
			'og:description' => 'A night of live music.',
		);
		$description = static fn() => extrachill_events_ticket_share_data( $data )['og:description'];
		$this->assertSame( 10, has_filter( 'extrachill_seo_open_graph_data', 'extrachill_events_ticket_share_data' ) );
		$this->go_to(
			add_query_arg(
				array(
					'post_type' => 'data_machine_events',
					'p'         => $this->event,
				),
				home_url( '/' )
			)
		);
		$this->assertTrue( is_singular( 'data_machine_events' ) );

		$this->assertSame( array_replace( $data, array( 'og:description' => 'Buy tickets — USD 15.00. A night of live music.' ) ), extrachill_events_ticket_share_data( $data ) );
		$this->update_offer( array( 'ticket_price_minor' => 3025 ) );
		$this->assertSame( 'Buy tickets — USD 30.25. A night of live music.', $description() );
		$this->tiered();
		$this->assertSame( 'Buy tickets from USD 10.00. A night of live music.', $description() );
		update_post_meta( $this->event, TicketAbilities::META_KEY, $this->offer_settings() );

		$this->set_timing( 'past' );
		$this->assertSame( $data, extrachill_events_ticket_share_data( $data ), 'A finished show keeps its plain description.' );
		$this->set_timing( 'upcoming' );

		$this->issue( 3 );
		$this->assertSame( 'Sold out. A night of live music.', $description() );
		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertSame( $data, extrachill_events_ticket_share_data( $data ), 'Turning tickets off is not cancellation.' );
		update_post_meta( $this->event, TicketAbilities::CANCELLED_META, '1' );
		$this->assertSame( 'Cancelled. A night of live music.', $description() );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( $data, extrachill_events_ticket_share_data( $data ), 'Other pages are untouched.' );
	}

	public function test_artist_can_open_sales_on_their_published_submission(): void {
		$this->submit_other_show();
		$seller = array(
			'type' => 'artist',
			'id'   => $this->create_artist( 'Band', $this->user ),
		);
		$input  = array(
			'event'              => (string) $this->other,
			'ticket_seller'      => $seller,
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1500,
		);

		$this->assertTrue( TicketAbilities::can_set_up_as_artist( $this->user, $this->other ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->user, $this->other ) );
		$this->assertFalse( TicketAbilities::is_artist_ticket_update( $this->user, $this->other, $input + array( 'capacity' => 8 ) ) );
		$settings = TicketAbilities::validate_settings( $this->other, $input );
		$this->assertIsArray( $settings );
		$this->assertSame( $seller, TicketAbilities::output_settings( $settings )['ticket_seller'] );
		$this->assertContains( 'artist', TicketAbilities::fields()['ticket_seller']['properties']['type']['enum'] );
		$this->assertEquals( $seller, $this->site_requests[0]['input']['seller'] );

		$this->shop_status = array( 'can_receive_payments' => false );
		$this->assertSame( 'ticket_seller_payments_unavailable', TicketAbilities::validate_settings( $this->other, $input )->get_error_code() );
	}

	public function test_artist_ticket_setup_cannot_take_over_unrelated_events_or_sellers(): void {
		$this->submit_other_show();
		$this->create_artist( 'Band', $this->user );
		$stranger = array(
			'type' => 'artist',
			'id'   => $this->create_artist( 'Someone else' ),
		);
		wp_update_post(
			array(
				'ID'          => $this->event,
				'post_author' => $this->user,
			)
		);
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( $this->user, $this->event ), 'Authorship without a submission is not enough.' );
		update_post_meta( $this->event, '_datamachine_submitted_by', $this->user );
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( $this->user, $this->event ), 'An existing venue offer is not theirs to change.' );
		$this->assertTrue( TicketAbilities::can_set_up_as_artist( $this->user, $this->other ) );
		foreach ( array( 'pending', 'publish' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $this->other,
					'post_status' => $status,
				)
			);
			$this->assertSame( 'publish' === $status, TicketAbilities::can_set_up_as_artist( $this->user, $this->other ) );
		}
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 0, $this->other ) );
		foreach ( array( $this->offer_settings()['ticket_seller'], $stranger ) as $seller ) {
			$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->other, array( 'ticket_seller' => $seller ) )->get_error_code() );
		}
		wp_set_current_user( $this->create_user( 'editor' ) );
		update_post_meta( $this->other, TicketAbilities::META_KEY, array( 'ticket_seller' => $stranger ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->other, array( 'ticket_quantity' => 5 ) )->get_error_code() );
		$this->assertSame( array(), $this->site_requests );
	}

	/** extrachill#2672: membership edits the show; selling as the artist needs finance access. */
	public function test_bandmate_without_finance_access_cannot_sell_as_the_artist(): void {
		$this->submit_other_show();
		$artist = $this->create_artist( 'Band' );
		$seller = array(
			'type' => 'artist',
			'id'   => $artist,
		);
		$input  = array(
			'event'              => (string) $this->other,
			'ticket_seller'      => $seller,
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1500,
		);

		// Bandmate: an active member of the artist without finance access.
		$this->add_team_member( 'artist', $artist, $this->user, false );
		$this->assertTrue( ec_can_manage_artist( $this->user, $artist ), 'The bandmate is still a profile manager.' );
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( $this->user, $artist ) );
		$this->assertSame( array(), TicketAbilities::artist_sellers( $this->user ), 'The artist is not offered as a seller.' );
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( $this->user, $this->other ) );
		$this->assertFalse( TicketAbilities::is_artist_ticket_update( $this->user, $this->other, $input ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->other, $input )->get_error_code(), 'The bandmate cannot sell as the artist.' );
		// Even as the show's manager, the bandmate cannot pick the artist or change its offer.
		get_userdata( $this->user )->set_role( 'editor' );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->user );
		$this->assertTrue( extrachill_events_user_hosts_event( $this->user, $this->other ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->other, $input )->get_error_code() );
		update_post_meta(
			$this->other,
			TicketAbilities::META_KEY,
			array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => 1500,
				'ticket_seller'      => $seller,
			)
		);
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->other, array( 'ticket_price_minor' => 100 ) )->get_error_code(), 'The bandmate cannot change the artist-sold offer.' );
		$this->assertSame( array(), $this->site_requests );

		// Owner, or a member the owner gave finance access: may sell as and change the artist offer.
		( new TeamMembershipRepository() )->mutate( 'artist', $artist, $this->user, 1, true, false, $this->user );
		$this->assertTrue( TicketAbilities::can_manage_artist_seller( $this->user, $artist ) );
		$this->assertTrue( TicketAbilities::can_set_up_as_artist( $this->user, $this->other ) );
		$this->assertIsArray( TicketAbilities::validate_settings( $this->other, array( 'ticket_price_minor' => 100 ) ) );
		$this->assertIsArray( TicketAbilities::validate_settings( $this->other, $input ) );

		// An outsider, and nobody logged in, never qualify.
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( $this->create_user(), $artist ) );
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( 0, $artist ) );
	}

	private function off_sale(): array {
		$this->update_offer( array( 'tickets_enabled' => false ) );
		return array( 'tickets_enabled' => true );
	}

	/** Enabling asks the Shop ability itself, never the extrachill-api adapter route, whose ability an Events request does not register. */
	public function test_enabling_with_ready_seller_asks_shop_and_succeeds(): void {
		$settings = TicketAbilities::validate_settings( $this->event, $this->off_sale() );
		$this->assertTrue( $settings['tickets_enabled'] );
		$this->assertEquals(
			array(
				array(
					'path'   => '/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run',
					'method' => 'GET',
					'user'   => $this->user,
					'input'  => array( 'seller' => $this->offer_settings()['ticket_seller'] ),
				),
			),
			$this->site_requests
		);
	}

	public function test_seller_status_runs_the_shop_owned_ability_as_the_current_user(): void {
		$request = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$request ) {
				$request = array(
					'host' => wp_parse_url( $url, PHP_URL_HOST ),
					'body' => $args['body'] ?? null,
				);
				return $pre;
			},
			5,
			3
		);
		$seller = array(
			'type' => 'promoter',
			'id'   => 9,
		);
		$this->assertTrue( TicketAbilities::seller_can_receive_payments( $seller ) );
		$this->assertSame( 'GET', $this->site_requests[0]['method'], 'The ability is readonly, so core requires GET.' );
		$this->assertSame( '/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run', $this->site_requests[0]['path'] );
		$this->assertEquals( array( 'seller' => $seller ), $this->site_requests[0]['input'] );
		$this->assertSame( $this->user, $this->site_requests[0]['user'] );
		$this->assertEmpty( $request['body'] );
	}

	public function test_enabling_with_unready_seller_is_refused(): void {
		$this->shop_status = array( 'can_receive_payments' => false );
		$error             = TicketAbilities::validate_settings( $this->event, $this->off_sale() );
		$this->assertSame( 'ticket_seller_payments_unavailable', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}

	public function test_lookup_failure_refuses(): void {
		$input = $this->off_sale();
		foreach ( array( new WP_Error( 'http', 'down' ), array(), 'garbage' ) as $status ) {
			$this->shop_status = $status;
			$this->assertSame( 'ticket_seller_payments_unknown', TicketAbilities::validate_settings( $this->event, $input )->get_error_code() );
		}
	}

	public function test_refunded_tickets_do_not_need_confirmation_to_stop_sales(): void {
		$this->issue();
		$this->set_pass( 0, array( 'status' => 'revoked' ) );
		$this->set_pass( 1, array( 'status' => 'revoked' ) );
		$this->assertFalse( TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => false ) )['tickets_enabled'] );
	}

	public function test_partial_insert_rolls_back(): void {
		$repair = $this->fail_second_insert();
		$result = $this->issue();
		$repair();
		$this->assertSame( 'ticket_storage_failed', $result->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_paid_issuance_subscribes_once_and_sold_out_does_not(): void {
		extrachill_users_install_entity_subscriptions_table();
		$this->service_context();
		$abilities = new TicketAbilities();
		$input     = $this->order(
			array(
				'buyer_user_id'      => $this->user,
				'seller'             => $this->offer_settings()['ticket_seller'],
				'venue_show_updates' => true,
			)
		);
		$this->assertSame( 'issued', $abilities->issue( $input )['status'] );
		$this->assertSame( array( 'lo-fi' ), array_column( $this->subscriptions( $this->user ), 'entity_slug' ) );
		$late = $this->create_user();
		$this->assertSame( 'issued', $abilities->issue( array( 'buyer_user_id' => $late ) + $input )['status'] );
		$this->assertSame( array(), $this->subscriptions( $late ), 'A replay never subscribes again.' );
		$this->assertSame(
			'sold_out',
			$abilities->issue(
				array(
					'buyer_user_id'   => $late,
					'idempotency_key' => 'sold-out',
				) + $input
			)['status']
		);
		$this->assertSame( array(), $this->subscriptions( $late ) );
	}

	public function test_ability_issuance_email_replay_and_order_status(): void {
		$this->service_context();
		$abilities = new TicketAbilities();
		$input     = $this->order();
		$first     = $abilities->issue( $input );
		$this->assertSame( 'issued', $first['status'] );
		$this->assertCount( 2, $first['passes'] );
		$this->assertSame( 0, $first['emails_failed'] );
		$this->assertSame( $first, $abilities->issue( $input ) );
		$this->assertSame( array( 'guest@example.com', 'guest@example.com' ), $this->mail_recipients() );

		$this->service_context( 'get-ticket-order-status', 'GET' );
		$status = $abilities->order_status( array( 'order_reference' => 'cs_123' ) );
		$this->assertSame( $this->event, $status['event_id'] );
		$this->assertTrue( $status['refundable'] );
		$this->assertSame( extrachill_events_guest_list_pass_link( $this->event, $status['passes'][0]['code'], 'Guest' ), $status['passes'][0]['url'], 'Order status carries the buyer pass link for My Account.' );
		$this->set_pass( 0, array( 'status' => 'redeemed' ) );
		$status = $abilities->order_status( array( 'order_reference' => 'cs_123' ) );
		$this->assertTrue( $status['any_redeemed'] );
		$this->assertFalse( $status['refundable'] );

		$this->service_context();
		$this->assertSame(
			array(
				'status'        => 'sold_out',
				'passes'        => array(),
				'emails_failed' => 0,
			),
			$abilities->issue( $this->order( array( 'idempotency_key' => 'second' ) ) )
		);
	}

	public function test_failed_pass_emails_are_reported_and_resent_for_active_passes_only(): void {
		$this->service_context();
		$abilities = new TicketAbilities();
		$resend    = array(
			'order_reference' => 'cs_123',
			'email'           => 'guest@example.com',
		);
		$this->capture_queued_mail( array( 'success' => false ) );
		$this->assertSame( 2, $abilities->issue( $this->order() )['emails_failed'] );
		$this->assertSame( 0, $abilities->issue( $this->order() )['emails_failed'], 'A replay sends nothing, so nothing fails.' );
		$this->assertSame(
			array(
				'emailed' => 0,
				'failed'  => 2,
			),
			$abilities->resend( $resend )
		);
		$this->capture_queued_mail();
		$this->set_pass( 1, array( 'status' => 'revoked' ) );
		$this->assertSame(
			array(
				'emailed' => 1,
				'failed'  => 0,
			),
			$abilities->resend( $resend )
		);
		$this->assertCount( 1, $this->queued_mail );
		$this->assertStringContainsString( $this->pass_rows( $this->event )[0]['code'], $this->queued_mail[0]['context']['body_html'] );
	}

	public function test_recovery_queues_one_email_with_only_active_passes_from_requested_orders(): void {
		$this->service_context( 'email-recovered-ticket-passes' );
		$third = $this->create_event( array( 'post_title' => 'Test show' ) );
		$this->issue( 3 );
		RsvpPassesTable::issue_tickets( $this->other, 1, 10, 0, 'Guest', 'other', 'cs_456', 'pi_456' );
		RsvpPassesTable::issue_tickets( $third, 1, 10, 0, 'Other buyer', 'third', 'cs_other', 'pi_other' );
		$this->set_pass( 1, array( 'status' => 'revoked' ) );
		$this->set_pass( 2, array( 'status' => 'redeemed' ) );

		$abilities = new TicketAbilities();
		$input     = array(
			'email'            => 'buyer@example.com',
			'order_references' => array( 'cs_missing' ),
		);
		$this->assertSame( array( 'queued' => false ), $abilities->email_recovered_passes( $input ) );
		$this->assertSame( array(), $this->queued_mail );

		$input['order_references'] = array( 'cs_123', 'cs_456', 'cs_123' );
		$this->assertSame( array( 'queued' => true ), $abilities->email_recovered_passes( $input ) );
		$this->assertSame( array( 'buyer@example.com' ), $this->mail_recipients() );
		$body = $this->queued_mail[0]['context']['body_html'];
		$this->assertSame( 2, substr_count( $body, '<h2>Test show</h2>' ) );
		$rows = array_merge( $this->pass_rows( $this->event ), $this->pass_rows( $this->other ), $this->pass_rows( $third ) );
		$this->assertCount( 5, $rows );
		foreach ( $rows as $index => $row ) {
			$url = esc_url( extrachill_events_guest_list_pass_link( $row['event_id'], $row['code'], $row['guest_name'] ) );
			$this->assertSame( in_array( $index, array( 0, 3 ), true ) ? 1 : 0, substr_count( $body, $url ) );
		}
	}

	public function test_concurrent_duplicate_waiting_for_last_tickets_sends_no_second_email(): void {
		$this->service_context();
		$abilities = new TicketAbilities();
		$input     = $this->order( array( 'quantity' => 3 ) );
		$first     = null;
		$delivered = false;
		// Another delivery commits before this waiter acquires the key lock.
		$delivery = static function ( $query ) use ( &$delivered, &$first, $abilities, $input ) {
			if ( ! $delivered && str_contains( $query, "GET_LOCK('ec_ticket_" ) ) {
				$delivered = true;
				$first = $abilities->issue( $input );
			}
			return $query;
		};
		add_filter( 'query', $delivery, 1 );
		$waiting = $abilities->issue( $input );
		$this->assertSame( 'issued', $waiting['status'] );
		$this->assertSame( $first, $waiting );
		$this->assertCount( 3, $this->pass_rows( $this->event ) );
		$this->assertCount( 3, $this->queued_mail );
		$this->assertSame( $first, $abilities->issue( $input ) );
		$this->assertCount( 3, $this->queued_mail );
		$this->assertSame( array(), $this->held_locks );
		$this->assertFalse( $this->in_transaction );
	}

	public function test_paid_fulfilment_after_event_end(): void {
		$this->service_context();
		$this->set_timing( 'past' );
		$abilities = new TicketAbilities();
		$this->assertFalse( $abilities->offer( array( 'event' => $this->event ) )['sale_open'] );
		$this->assertSame( 'issued', $abilities->issue( $this->order() )['status'] );
		$this->assertSame( 'issued', $abilities->issue( $this->order() )['status'] );
		$this->assertCount( 2, $this->queued_mail );
	}

	public function test_paid_fulfilment_rejects_cancelled_disabled_and_unpublished_shows(): void {
		$this->service_context();
		$abilities   = new TicketAbilities();
		$input       = $this->order();
		$unavailable = array(
			'status'        => 'show_unavailable',
			'passes'        => array(),
			'emails_failed' => 0,
		);

		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertSame( $unavailable, $abilities->issue( $input ) );

		$this->update_offer( array( 'tickets_enabled' => true ) );
		wp_update_post(
			array(
				'ID'          => $this->event,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		$this->assertSame( 'event_not_found', $abilities->offer( $input )->get_error_code() );
		$this->service_context( 'get-event-ticket-seller' );
		$this->assertSame( array( 'seller' => $this->offer_settings()['ticket_seller'] ), $abilities->order_seller( $input ) );

		$this->service_context();
		wp_publish_post( $this->event );
		$this->import_status( 'EventCancelled' );
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		$this->import_status( 'EventScheduled' );

		update_post_meta( $this->event, TicketAbilities::CANCELLED_META, '1' );
		$this->assertTrue( $abilities->offer( $input )['cancelled'] );
		$this->assertFalse( $abilities->offer( $input )['sale_open'] );
		$this->assertSame( 'ticket_show_cancelled', TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => true ) )->get_error_code() );
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
		$this->assertSame( array(), $this->queued_mail );
	}

	public function test_verified_claims_require_exact_service_and_scope(): void {
		$this->service_context();
		$this->assertTrue( ( new TicketAbilities() )->authorize() );
		$this->service_context( 'issue-ticket-passes', 'POST', array( 'scope' => 'extrachill/events:priority-boost' ) );
		$this->assertSame( 'ticket_service_required', ( new TicketAbilities() )->authorize()->get_error_code() );
	}

	public function test_service_grant_covers_every_ticket_route_and_nothing_else(): void {
		$methods = array(
			'get-event-ticket-seller'       => 'POST',
			'issue-ticket-passes'           => 'POST',
			'get-ticket-order-status'       => 'GET',
			'revoke-ticket-passes'          => 'DELETE',
			'restore-ticket-passes'         => 'POST',
			'record-checkout-ticket-sales'  => 'POST',
			'notify-commerce-seller'        => 'POST',
			'resend-ticket-pass-emails'     => 'POST',
			'email-recovered-ticket-passes' => 'POST',
		);
		foreach ( $methods as $ability => $method ) {
			$this->service_context( $ability, $method );
			$this->assertTrue( extrachill_events_ticket_has_service_authority(), $ability );
			if ( 'POST' !== $method ) {
				$this->service_context( $ability );
				$this->assertFalse( extrachill_events_ticket_has_service_authority(), $ability . ' must not grant POST' );
			}
		}
		$this->service_context( 'grant-event-priority-boost' );
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'priority route' );
		$this->service_context( 'issue-ticket-passes', 'GET' );
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'GET method' );
		$this->service_context( 'issue-ticket-passes', 'POST', array( 'source_site_id' => (int) ec_get_blog_id( 'community' ) ) );
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'wrong source site' );
	}

	public function test_notify_seller_is_service_only_and_emails_finance_owners(): void {
		$promoter = $this->create_promoter( 'Real South' );
		$this->add_team_member( 'promoter', $promoter, get_user_by( 'email', 'owner@example.com' )->ID, true );
		$this->add_team_member( 'promoter', $promoter, $this->user, false );
		$input = array(
			'seller'    => array(
				'type' => 'promoter',
				'id'   => $promoter,
			),
			'subject'   => 'New Order #1 - Lo-Fi',
			'body_html' => '<p>Order</p>',
			'cta_url'   => 'https://shop.test/manage/',
		);
		$this->assertSame( 'ticket_service_required', ( new TicketAbilities() )->notify_seller( $input )->get_error_code() );
		$this->assertCount( 0, $this->queued_mail );
		$this->service_context( 'notify-commerce-seller' );
		$this->assertSame( array( 'sent' => 1 ), ( new TicketAbilities() )->notify_seller( $input ) );
		$this->assertSame( array( 'owner@example.com' ), $this->mail_recipients() );
		$mail = $this->queued_mail[0];
		$this->assertSame( 'New Order #1 - Lo-Fi', $mail['subject'] );
		$this->assertSame( 'Real South', $mail['context']['recipient_name'] );
		$this->assertSame( '<p>Order</p>', $mail['context']['body_html'] );
		$this->assertSame( 'https://shop.test/manage/', $mail['context']['cta_url'] );
		$this->assertArrayNotHasKey( 'preheader', $mail['context'] );
	}

	private function restore( string $email = 'buyer@example.com' ) {
		$this->service_context( 'restore-ticket-passes' );
		$input = array(
			'order_reference' => 'cs_123',
			'reason'          => 'dispute',
		);
		if ( '' !== $email ) {
			$input['email'] = $email;
		}
		return ( new TicketAbilities() )->restore( $input );
	}

	private function revoke( string $reason ) {
		$this->service_context( 'revoke-ticket-passes', 'DELETE' );
		return ( new TicketAbilities() )->revoke(
			array(
				'order_reference' => 'cs_123',
				'reason'          => $reason,
			)
		);
	}

	public function test_dispute_revokes_and_emails_the_seller(): void {
		$this->issue();
		$this->assertSame( array( 'revoked' => 2 ), $this->revoke( 'dispute' ) );
		$this->assertSame( array( 'owner@example.com' ), $this->mail_recipients(), 'The venue\'s finance owner hears about it.' );
		$this->assertStringContainsString( '2 tickets to Test show', $this->queued_mail[0]['context']['body_html'] );
		$this->assertStringContainsString( 'passes are cancelled', $this->queued_mail[0]['context']['body_html'] );
	}

	public function test_dispute_after_check_in_keeps_check_in_and_still_emails(): void {
		$this->issue();
		$this->set_pass( 0, array( 'status' => 'redeemed' ) );
		$this->assertSame( array( 'revoked' => 0 ), $this->revoke( 'dispute' ) );
		$this->assertSame( 'redeemed', $this->pass_rows( $this->event )[0]['status'] );
		$this->assertStringContainsString( 'already checked in', $this->queued_mail[0]['context']['body_html'] );
	}

	public function test_seller_refund_after_check_in_is_refused_without_email(): void {
		$this->issue();
		$this->set_pass( 0, array( 'status' => 'redeemed' ) );
		$this->assertSame( 'ticket_already_redeemed', $this->revoke( 'seller_refund' )->get_error_code() );
		$this->assertCount( 0, $this->queued_mail );
	}

	public function test_won_dispute_restores_only_dispute_revoked_passes_and_keeps_codes(): void {
		$this->issue( 3 );
		$codes = array_column( $this->pass_rows( $this->event ), 'code' );
		// A host removed the third pass by hand before the dispute.
		$this->set_pass( 2, array( 'status' => 'revoked' ) );
		$this->revoke( 'dispute' );
		$this->assertSame( array( 'revoked', 'revoked', 'revoked' ), array_column( $this->pass_rows( $this->event ), 'status' ) );

		$this->capture_queued_mail();
		$this->assertSame( array( 'restored' => 2 ), $this->restore() );
		$rows = $this->pass_rows( $this->event );
		$this->assertSame( array( 'active', 'active', 'revoked' ), array_column( $rows, 'status' ) );
		$this->assertSame( $codes, array_column( $rows, 'code' ), 'Restored passes keep their codes.' );
		$this->assertNull( $rows[0]['revoked_at'] );
		$this->assertNull( $rows[0]['revoke_reason'] );
		$this->assertSame( array( 'buyer@example.com', 'buyer@example.com' ), $this->mail_recipients() );
		foreach ( $this->queued_mail as $index => $mail ) {
			$this->assertStringContainsString( $codes[ $index ], $mail['context']['body_html'] );
			$this->assertStringContainsString( 'works again', $mail['subject'] );
		}

		// Replay: nothing left to restore, no second email.
		$this->assertSame( array( 'restored' => 0 ), $this->restore() );
		$this->assertCount( 2, $this->queued_mail );
	}

	public function test_restore_never_reverses_a_refund(): void {
		$this->issue();
		$this->revoke( 'seller_refund' );
		$this->assertSame( array( 'restored' => 0 ), $this->restore() );
		$this->assertSame( array( 'revoked', 'revoked' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
		$this->assertCount( 0, $this->queued_mail );
	}

	public function test_restore_after_check_in_dispute_leaves_the_check_in(): void {
		$this->issue();
		$this->set_pass( 0, array( 'status' => 'redeemed' ) );
		$this->revoke( 'dispute' );
		$this->assertSame( array( 'restored' => 0 ), $this->restore( '' ) );
		$this->assertSame( array( 'redeemed', 'active' ), array_column( $this->pass_rows( $this->event ), 'status' ) );
	}

	public function test_offer_and_defaults(): void {
		$offer = ( new TicketAbilities() )->offer( array( 'event' => $this->event ) );
		$this->assertSame( 1500, $offer['price_minor'] );
		$this->assertSame( 'usd', $offer['currency'] );
		$this->assertSame( 3, $offer['remaining'] );
		$this->assertTrue( $offer['sale_open'] );
		$this->assertFalse( TicketAbilities::settings( $this->other )['tickets_enabled'] );
	}

	public function test_calendar_offer_uses_only_available_public_tiers(): void {
		$this->tiered();
		$ability = new TicketAbilities();
		$input   = array( 'events' => array( $this->event ) );
		$this->assertSame( 'Buy tickets from USD 10.00', $ability->calendar_offers( $input )['offers'][0]['label'] );

		RsvpPassesTable::issue_tickets( $this->event, 1, 3, 0, 'Guest', 'early', 'cs_early', 'pi_early', 'early-bird' );
		$this->assertSame( 'Buy tickets — USD 15.00', $ability->calendar_offers( $input )['offers'][0]['label'] );

		$this->set_timing( 'past' );
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
	}

	public function test_output_reports_a_missing_seller_as_null_and_keeps_input_strict(): void {
		$unset = TicketAbilities::output_settings( TicketAbilities::settings( $this->other ) );
		$this->assertNull( $unset['ticket_seller'] );
		$this->assertNull( TicketAbilities::output_settings( array(
			'ticket_seller' => array(
				'type' => 'venue',
				'id'   => 0,
			),
		) )['ticket_seller'] );
		$this->assertNull( TicketAbilities::output_settings( array() )['ticket_seller'] );
		$this->assertSame( array(
			'type' => 'venue',
			'id'   => $this->venue,
		), TicketAbilities::output_settings( TicketAbilities::settings( $this->event ) )['ticket_seller'] );
		$this->assertSame( 0, TicketAbilities::settings( $this->other )['ticket_seller']['id'], 'Storage keeps the internal ID-0 default.' );
		$this->assertSame( array( 'object', 'null' ), TicketAbilities::output_fields()['ticket_seller']['type'] );
		$this->assertSame( 'object', TicketAbilities::fields()['ticket_seller']['type'] );
		$this->assertSame( 1, TicketAbilities::output_fields()['ticket_seller']['properties']['id']['minimum'] );
	}

	public function test_sale_follows_event_timing(): void {
		$this->set_timing( 'ongoing' );
		$this->assertTrue( ( new TicketAbilities() )->offer( array( 'event' => $this->event ) )['sale_open'] );
		$this->set_timing( 'past' );
		$this->assertFalse( ( new TicketAbilities() )->offer( array( 'event' => $this->event ) )['sale_open'] );
	}

	public function test_invalid_offer_and_seller_authority(): void {
		$this->assertSame( 'invalid_ticket_offer', TicketAbilities::validate_settings( $this->event, array( 'ticket_price_minor' => 0 ) )->get_error_code() );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( $this->event, array(
			'ticket_seller' => array(
				'type' => 'venue',
				'id'   => $this->create_term( 'venue', 'Elsewhere' ),
			),
		) )->get_error_code() );
	}

	public function test_disabling_and_unrelated_saves_skip_shop(): void {
		$this->shop_status = array( 'can_receive_payments' => false );
		$this->assertFalse( TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => false ) )['tickets_enabled'] );
		$this->assertTrue( TicketAbilities::validate_settings( $this->event, array( 'ticket_quantity' => 50 ) )['tickets_enabled'], 'Already on sale with the same seller.' );
		$this->off_sale();
		$this->assertFalse( TicketAbilities::validate_settings( $this->event, array( 'ticket_price_minor' => 2000 ) )['tickets_enabled'] );
		$this->assertSame( array(), $this->site_requests );
	}

	public function test_turning_sales_off_with_paid_tickets_needs_confirmation(): void {
		$this->issue();
		$error = TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => false ) );
		$this->assertSame( 'ticket_sales_outstanding', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 2, $error->get_error_data()['paid_tickets'] );
		foreach ( array( '2 paid tickets', 'keeps them valid', 'refunds nobody', 'stops new sales', 'refund buyers' ) as $copy ) {
			$this->assertStringContainsString( $copy, $error->get_error_message() );
		}

		$settings = TicketAbilities::validate_settings( $this->event, array(
			'tickets_enabled'                 => false,
			TicketAbilities::STOP_SALES_FLAG => true,
		) );
		$this->assertFalse( $settings['tickets_enabled'] );
		$this->assertArrayNotHasKey( TicketAbilities::STOP_SALES_FLAG, $settings, 'The confirmation is never stored.' );
		$this->assertTrue( TicketAbilities::validate_settings( $this->event, array( 'ticket_quantity' => 50 ) )['tickets_enabled'], 'Other edits with sales on need no confirmation.' );
		$this->off_sale();
		$this->assertFalse( TicketAbilities::validate_settings( $this->event, array( 'tickets_enabled' => false ) )['tickets_enabled'], 'Already off: nothing to confirm.' );
	}

	public function test_replay_and_conflicting_key(): void {
		$first = $this->issue();
		$this->assertFalse( $first[0]['pre_existing'] );
		$replay = $this->issue();
		$this->assertTrue( $replay[0]['pre_existing'] );
		$this->assertSame( array_column( $first, 'code' ), array_column( $replay, 'code' ) );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
		$this->assertSame( 'ticket_idempotency_conflict', $this->issue( 1 )->get_error_code() );
	}

	public function test_capacity_edge_is_all_or_nothing(): void {
		$this->issue();
		$this->assertNull( $this->issue( 2, 'second', 'cs_second' ) );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
		$this->assertCount( 1, $this->issue( 1, 'third', 'cs_third' ) );
		$this->assertNull( $this->issue( 1, 'fourth', 'cs_fourth' ) );
	}

	public function test_ticket_quantity_is_separate_cap(): void {
		$this->assertNull( RsvpPassesTable::issue_tickets( $this->event, 2, 3, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
		$this->assertCount( 0, $this->pass_rows( $this->event ) );
	}

	public function test_revoke_is_idempotent_and_preserves_redeemed_order(): void {
		$this->issue();
		$this->set_pass( 1, array( 'status' => 'redeemed' ) );
		$this->assertSame( 'ticket_already_redeemed', RsvpPassesTable::revoke_ticket_order( 'cs_123' )->get_error_code() );
		$this->assertSame( 'active', $this->pass_rows( $this->event )[0]['status'] );
		$this->set_pass( 1, array( 'status' => 'active' ) );
		$this->assertSame( array( 'revoked' => 2 ), RsvpPassesTable::revoke_ticket_order( 'cs_123' ) );
		$this->assertSame( array( 'revoked' => 0 ), RsvpPassesTable::revoke_ticket_order( 'cs_123' ) );
	}

	public function test_normal_users_cannot_fulfill_or_read_orders(): void {
		$abilities = new TicketAbilities();
		$this->assertSame( 'ticket_service_required', $abilities->authorize()->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->order_status( array( 'order_reference' => 'cs_123' ) )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->issue( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->order_seller( array( 'event' => $this->event ) )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->revoke( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->restore( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->email_recovered_passes( array() )->get_error_code() );
	}

	public function test_revoke_records_the_reason_on_each_pass(): void {
		$this->issue();
		RsvpPassesTable::revoke_ticket_order( 'cs_123', 'dispute' );
		$this->assertSame( array( 'dispute', 'dispute' ), array_column( $this->pass_rows( $this->event ), 'revoke_reason' ) );
	}

	/** Offer settings with two public types, a hidden one and codes. */
	private function tiered( array $extra = array() ): void {
		$settings = $extra + array(
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1000,
			'ticket_quantity'    => 0,
			'ticket_seller'      => array(
				'type' => 'venue',
				'id'   => $this->venue,
			),
			'ticket_types'       => array(
				array(
					'id'          => 'early-bird',
					'name'        => 'Early bird',
					'price_minor' => 1000,
					'quantity'    => 1,
					'hidden'      => false,
				),
				array(
					'id'          => 'ga',
					'name'        => 'GA',
					'price_minor' => 1500,
					'quantity'    => 0,
					'hidden'      => false,
				),
				array(
					'id'          => 'industry',
					'name'        => 'Industry',
					'price_minor' => 500,
					'quantity'    => 0,
					'hidden'      => true,
				),
			),
			'ticket_codes'       => array(
				array(
					'code'             => 'FRIENDS',
					'percent_off'      => 20,
					'amount_off_minor' => 0,
					'max_uses'         => 5,
					'ticket_types'     => array(),
				),
				array(
					'code'             => 'FIVEOFF',
					'percent_off'      => 0,
					'amount_off_minor' => 500,
					'max_uses'         => 0,
					'ticket_types'     => array( 'ga' ),
				),
				array(
					'code'             => 'INDUSTRY',
					'percent_off'      => 0,
					'amount_off_minor' => 0,
					'max_uses'         => 0,
					'ticket_types'     => array( 'industry' ),
				),
			),
		);
		update_post_meta( $this->event, TicketAbilities::META_KEY, $settings );
	}

	public function test_legacy_offer_reads_as_one_default_type(): void {
		$offer = ( new TicketAbilities() )->offer( array( 'event' => $this->event ) );
		$this->assertSame( array(
			array(
				'id'               => 'general',
				'name'             => 'General admission',
				'price_minor'      => 1500,
				'unit_price_minor' => 1500,
				'remaining'        => 3,
				'code_applies'     => false,
			),
		), $offer['ticket_types'] );
		$this->assertNull( $offer['code'] );
		$this->assertFalse( $offer['code_invalid'] );
	}

	public function test_offer_lists_public_types_and_hides_code_only_types(): void {
		$this->tiered();
		$offer = ( new TicketAbilities() )->offer( array( 'event' => $this->event ) );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $offer['ticket_types'], 'id' ) );
		$this->assertSame( array( 1, 3 ), array_column( $offer['ticket_types'], 'remaining' ), 'A type cap is capped again by show capacity.' );
		$this->assertTrue( $offer['sale_open'] );
		$this->assertArrayNotHasKey( 'ticket_codes', $offer, 'The public offer never lists codes.' );
	}

	public function test_codes_discount_and_unlock(): void {
		$this->tiered();
		$offer = ( new TicketAbilities() )->offer( array(
			'event' => $this->event,
			'code'  => ' friends ',
		) );
		$this->assertSame( 'FRIENDS', $offer['code']['code'] );
		$this->assertSame( array( 800, 1200 ), array_column( $offer['ticket_types'], 'unit_price_minor' ), '20% off every public type.' );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => $this->event,
			'code'  => 'FIVEOFF',
		) );
		$this->assertSame( array( 1000, 1000 ), array_column( $offer['ticket_types'], 'unit_price_minor' ), '$5 off GA only.' );
		$this->assertSame( array( false, true ), array_column( $offer['ticket_types'], 'code_applies' ) );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => $this->event,
			'code'  => 'industry',
		) );
		$this->assertSame( array( 'early-bird', 'ga', 'industry' ), array_column( $offer['ticket_types'], 'id' ), 'An access code unlocks its hidden type.' );
		$this->assertSame( 500, $offer['ticket_types'][2]['unit_price_minor'] );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => $this->event,
			'code'  => 'NOPE',
		) );
		$this->assertTrue( $offer['code_invalid'] );
		$this->assertNull( $offer['code'] );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $offer['ticket_types'], 'id' ) );
	}

	public function test_type_sells_out_on_its_own_cap(): void {
		$this->tiered();
		$this->assertCount( 1, RsvpPassesTable::issue_tickets( $this->event, 1, 3, 0, 'Guest', 'k1', 'cs_1', 'pi_1', 'early-bird', 1 ) );
		$this->assertSame( 'early-bird', $this->pass_rows( $this->event )[0]['ticket_type'] );
		$this->assertNull( RsvpPassesTable::issue_tickets( $this->event, 1, 3, 0, 'Guest', 'k2', 'cs_2', 'pi_2', 'early-bird', 1 ), 'Early bird is gone.' );
		$offer = ( new TicketAbilities() )->offer( array( 'event' => $this->event ) );
		$this->assertSame( array( 0, 2 ), array_column( $offer['ticket_types'], 'remaining' ) );
		$this->assertTrue( $offer['sale_open'], 'GA is still on sale.' );
		$this->assertSame( array( 'early-bird' => 1 ), RsvpPassesTable::paid_ticket_counts_by_type( $this->event ) );
	}

	public function test_untyped_passes_count_as_the_default_type(): void {
		$this->issue( 1 );
		$this->assertSame( 'general', $this->pass_rows( $this->event )[0]['ticket_type'] );
		$this->set_pass( 0, array( 'ticket_type' => null ) );
		$this->assertSame( array( 'general' => 1 ), RsvpPassesTable::paid_ticket_counts_by_type( $this->event ) );
	}

	public function test_issue_ability_records_the_paid_type(): void {
		$this->tiered();
		$this->service_context();
		$input = array(
			'event'             => $this->event,
			'quantity'          => 1,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'cs_t',
			'order_reference'   => 'cs_t',
			'payment_reference' => 'pi_t',
			'ticket_type'       => 'early-bird',
		);
		$this->assertSame( 'issued', ( new TicketAbilities() )->issue( $input )['status'] );
		$this->assertSame( 'early-bird', $this->pass_rows( $this->event )[0]['ticket_type'] );
		$input['idempotency_key'] = 'cs_u';
		$input['order_reference'] = 'cs_u';
		$this->assertSame( 'sold_out', ( new TicketAbilities() )->issue( $input )['status'], 'The type cap holds at fulfilment.' );
	}

	public function test_types_validate_and_set_the_from_price(): void {
		$settings = TicketAbilities::validate_settings( $this->event, array(
			'ticket_types' => array(
				array(
					'name'        => 'VIP',
					'price_minor' => 4000,
				),
				array(
					'name'        => 'GA',
					'price_minor' => 2000,
					'quantity'    => 100,
				),
				array(
					'name'        => 'Comp-ish',
					'price_minor' => 100,
					'hidden'      => true,
				),
				array(
					'name'        => 'GA',
					'price_minor' => 2500,
				),
			),
		) );
		$this->assertSame( array( 'vip', 'ga', 'comp-ish', 'ga-2' ), array_column( $settings['ticket_types'], 'id' ) );
		$this->assertSame( 2000, $settings['ticket_price_minor'], 'The from price ignores hidden types.' );
		$this->assertSame( array(), $settings['ticket_codes'] );
		$this->assertSame( array(), $this->site_requests, 'Already on sale: no Shop check.' );

		foreach ( array(
			array(
				array(
					'name'        => '',
					'price_minor' => 100,
				),
			),
			array(
				array(
					'name'        => 'Free',
					'price_minor' => 0,
				),
			),
			array(
				array(
					'id'          => 'a',
					'name'        => 'A',
					'price_minor' => 100,
				),
				array(
					'id'          => 'a',
					'name'        => 'B',
					'price_minor' => 100,
				),
			),
			array_fill( 0, 11, array(
				'name'        => 'X',
				'price_minor' => 100,
			) ),
		) as $types ) {
			$this->assertSame( 'invalid_ticket_types', TicketAbilities::validate_settings( $this->event, array( 'ticket_types' => $types ) )->get_error_code() );
		}
	}

	public function test_codes_validate_against_the_types(): void {
		$this->tiered();
		$settings = TicketAbilities::validate_settings( $this->event, array(
			'ticket_codes' => array(
				array(
					'code'        => 'half-off',
					'percent_off' => 50,
				),
				array(
					'code'         => 'VIPONLY',
					'ticket_types' => array( 'industry', 'industry' ),
				),
			),
		) );
		$this->assertSame( array( 'HALF-OFF', 'VIPONLY' ), array_column( $settings['ticket_codes'], 'code' ) );
		$this->assertSame( array( 'industry' ), $settings['ticket_codes'][1]['ticket_types'] );

		foreach ( array(
			array( array( 'code' => 'ab' ) ),
			array(
				array(
					'code'             => 'BOTH',
					'percent_off'      => 10,
					'amount_off_minor' => 100,
				),
			),
			array(
				array(
					'code'        => 'FREE',
					'percent_off' => 100,
				),
			),
			array( array( 'code' => 'DUP' ), array( 'code' => 'dup' ) ),
			array(
				array(
					'code'         => 'GHOST',
					'ticket_types' => array( 'nope' ),
				),
			),
		) as $codes ) {
			$this->assertSame( 'invalid_ticket_codes', TicketAbilities::validate_settings( $this->event, array( 'ticket_codes' => $codes ) )->get_error_code() );
		}
	}

	public function test_removing_a_type_a_code_names_is_refused(): void {
		$this->tiered();
		$error = TicketAbilities::validate_settings( $this->event, array(
			'ticket_types' => array(
				array(
					'id'          => 'early-bird',
					'name'        => 'Early bird',
					'price_minor' => 1000,
				),
			),
		) );
		$this->assertSame( 'invalid_ticket_codes', $error->get_error_code(), 'FIVEOFF must not widen to every type.' );
	}

	public function test_enabled_offer_needs_a_type_or_a_price(): void {
		$this->assertSame( 'invalid_ticket_offer', TicketAbilities::validate_settings( $this->event, array(
			'ticket_types'       => array(),
			'ticket_price_minor' => 0,
		) )->get_error_code() );
		$this->tiered( array( 'ticket_price_minor' => 0 ) );
		$this->assertTrue( TicketAbilities::validate_settings( $this->event, array( 'ticket_quantity' => 5 ) )['tickets_enabled'] );
	}

	public function test_zero_or_blank_prices_are_refused_in_plain_words(): void {
		// The ticket setup form posts a blank price as 0 (extrachill#2602).
		foreach ( array( 0, -100, null ) as $price ) {
			$error = TicketAbilities::validate_settings( $this->event, array(
				'ticket_types' => array(
					array(
						'name'        => 'GA',
						'price_minor' => $price,
					),
				),
			) );
			$this->assertSame( 'invalid_ticket_types', $error->get_error_code() );
			$this->assertSame( 'Give GA a price above zero. For free entry, use the guest list instead of tickets.', $error->get_error_message() );
		}
		$this->assertSame( 'Give each ticket type a name.', TicketAbilities::validate_settings( $this->event, array(
			'ticket_types' => array(
				array(
					'name'        => ' ',
					'price_minor' => 100,
				),
			),
		) )->get_error_message() );
		$this->assertStringContainsString( 'Add a ticket type with a price above zero', TicketAbilities::validate_settings( $this->event, array(
			'ticket_types'       => array(),
			'ticket_price_minor' => 0,
		) )->get_error_message() );
		$this->update_offer( array( 'ticket_seller' => array(
			'type' => 'venue',
			'id'   => 0,
		) ) );
		$this->assertSame( 'Choose who sells the tickets before turning them on.', TicketAbilities::validate_settings( $this->event, array( 'ticket_quantity' => 5 ) )->get_error_message() );
	}

	public function test_public_settings_hide_codes_and_code_only_types(): void {
		$this->tiered();
		$public = TicketAbilities::public_settings( TicketAbilities::settings( $this->event ) );
		$this->assertSame( array(), $public['ticket_codes'] );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $public['ticket_types'], 'id' ) );
		$this->assertSame( 1000, $public['ticket_price_minor'] );
	}

	public function test_unit_price_rounds_and_never_goes_negative(): void {
		$type = array(
			'id'          => 'ga',
			'price_minor' => 999,
			'hidden'      => false,
		);
		$this->assertSame( 669, TicketTypes::unit_price( $type, array( 'percent_off' => 33 ) ) );
		$this->assertSame( 0, TicketTypes::unit_price( $type, array( 'amount_off_minor' => 5000 ) ) );
		$this->assertSame( 999, TicketTypes::unit_price( $type, null ) );
		$this->assertSame( 999, TicketTypes::unit_price( $type, array(
			'percent_off'  => 50,
			'ticket_types' => array( 'vip' ),
		) ), 'A code scoped elsewhere leaves the price.' );
	}
}
