<?php
/**
 * Partner venue events contract (Extra-Chill/extrachill#1802).
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Core\PartnerVenueEvents;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Core\VenuePartnerKey;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/**
 * Four real shows at one venue: an outside seller, first-party checkout, a cancelled show and a sold-out one.
 *
 * Only `extrachill/event-schema` is supplied here: extrachill-seo owns it and only its recurring-event window loads in this sandbox.
 */
final class PartnerVenueEventsTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private string $key;

	private int $venue;

	/** Calendar year after this one, so every show is upcoming. */
	private int $year;

	/** @var array<string,int> Event IDs by letter. */
	private array $events = array();

	/** @var array<int,array> JSON-LD entities by event ID. */
	private array $schemas = array();

	public function set_up(): void {
		$this->set_up_events_site();
		update_option( 'home', 'https://events.extrachill.com' );
		$this->year  = (int) current_datetime()->format( 'Y' ) + 1;
		$this->venue = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'Lo-Fi & Brewing',
				'slug'     => 'lo-fi-brewing',
			)
		);
		update_term_meta( $this->venue, '_venue_timezone', 'America/New_York' );
		$owner = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $owner, true );
		wp_set_current_user( $owner );

		$this->events = array(
			'a' => $this->create_show(
				'Show A &amp; Friends',
				'12-01 20:00:00',
				null,
				array(
					'performer' => 'Fallback Band',
					'price'     => '$10',
					'ticketUrl' => 'https://seller.example/buy?aff=1',
				),
				'<p>An evening &amp; more.</p>'
			),
			'b' => $this->create_show(
				'Show B',
				'07-04 19:30:00',
				'07-04 23:00:00',
				array(
					'performer' => 'Solo Act',
					'ticketUrl' => 'https://seller.example/rsvp',
				)
			),
			'c' => $this->create_show(
				'Show C',
				'12-02 20:00:00',
				'12-02 20:00:00',
				array(
					'eventStatus' => 'EventCancelled',
					'ticketUrl'   => 'https://seller.example/x',
				)
			),
			'd' => $this->create_show( 'Show D', '12-03 20:00:00', null, array() ),
		);
		$this->sell_tickets( $this->events['b'], 1250 );
		$this->sell_tickets( $this->events['d'], 1000 );
		update_post_meta( $this->events['d'], EXTRACHILL_EVENTS_PERK_CAPACITY_META, 1 );
		$this->seed_pass( $this->events['d'], $owner );

		$this->schemas = $this->page_entities();
		$this->register_event_schema();
		$this->record_ability( 'data-machine-events/query-events' );
		$this->key = VenuePartnerKey::manage( $this->venue, 'issue' )['key'];
	}

	public function tear_down(): void {
		unset( $_GET['ec_rsvp'] );
		wp_unregister_ability( 'extrachill/event-schema' );
		$this->tear_down_events_site();
	}

	/** Publish one show at the venue the way an import stores it. */
	private function create_show( string $title, string $start, ?string $end, array $attributes, string $excerpt = '' ): int {
		$event_id = $this->create_event(
			array(
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_excerpt' => $excerpt,
				'post_content' => $this->event_block( array_merge( array( 'startDate' => $this->year . '-' . substr( $start, 0, 5 ) ), $attributes ) ),
			),
			'',
			array( 'venue' => $this->venue )
		);
		$this->assertTrue( EventDatesTable::upsert( $event_id, $this->year . '-' . $start, null === $end ? null : $this->year . '-' . $end ) );
		return $event_id;
	}

	/** Event details block markup, slashed for post storage. */
	private function event_block( array $attributes ): string {
		return wp_slash( '<!-- wp:data-machine-events/event-details ' . wp_json_encode( $attributes ) . ' /-->' );
	}

	/**
	 * Replace or remove (null) stored event details.
	 *
	 * The venue is attached afterwards, as in create_show(), because the publication guard refuses direct writes to a venue's published show.
	 */
	private function update_details( string $show, array $changes ): void {
		$post       = get_post( $this->events[ $show ] );
		$attributes = array_filter( array_merge( parse_blocks( $post->post_content )[0]['attrs'], $changes ), static fn( $value ) => null !== $value );
		wp_set_object_terms( $post->ID, array(), 'venue' );
		$this->assertSame(
			$post->ID,
			wp_update_post(
				array(
					'ID'           => $post->ID,
					'post_content' => $this->event_block( $attributes ),
				)
			)
		);
		wp_set_object_terms( $post->ID, $this->venue, 'venue' );
		$this->assertTrue( EventDatesTable::upsert( $post->ID, $this->year . '-12-01 20:00:00' ) );
	}

	/** Put a show on sale through Extra Chill. */
	private function sell_tickets( int $event_id, int $price_minor ): void {
		update_post_meta(
			$event_id,
			TicketAbilities::META_KEY,
			array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => $price_minor,
				'ticket_seller'      => array(
					'type' => 'venue',
					'id'   => $this->venue,
				),
			)
		);
	}

	/** Give a show a featured flyer served from an exact URL. */
	private function feature_flyer( string $show, string $url ): void {
		$flyer = $this->create_image( 'flyer.jpg' );
		set_post_thumbnail( $this->events[ $show ], $flyer );
		add_filter( 'wp_get_attachment_url', static fn( $current, $id ) => $flyer === (int) $id ? $url : $current, 10, 2 );
	}

	/** Allow or clear booking embed origins on an enabled venue. */
	private function enable_booking( array $origins ): void {
		foreach ( array( 'BookingAttachmentPolicy', 'BookingAttachmentReadiness', 'VenueBookingConfig' ) as $class_name ) {
			if ( ! class_exists( 'ExtraChillEvents\\Core\\' . $class_name, false ) ) {
				require_once WP_PLUGIN_DIR . '/extrachill-booking/inc/Core/' . $class_name . '.php';
			}
		}
		$config = ( new VenueBookingConfig() )->defaults();
		unset( $config['correspondence']['cc_address'] );
		$config['enabled'] = true;
		$config['embed']   = array( 'allowed_parent_origins' => $origins );
		update_term_meta( $this->venue, VenueBookingConfig::META_KEY, $config );
		$this->assertSame( $origins, ( new VenueBookingConfig() )->get( $this->venue )['embed']['allowed_parent_origins'] );
	}

	/** Register the ability extrachill-seo provides, answering from this test's entities. */
	private function register_event_schema(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		wp_register_ability(
			'extrachill/event-schema',
			array(
				'label'               => 'Get Event Schema',
				'description'         => 'Page entity owned by extrachill-seo.',
				'category'            => 'extrachill-events',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => fn( $input ) => $this->schemas[ $input['post_id'] ] ?? new WP_Error( 'extrachill_event_schema_unavailable', 'none', array( 'status' => 404 ) ),
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
	}

	/**
	 * Page entities as ec_seo_build_event_schema() emits them for our own event pages:
	 * offers.url is the outside seller, Place.url the venue's own website, organizer.url a promoter site.
	 */
	private function page_entities(): array {
		return array(
			$this->events['a'] => array(
				'@context'            => 'https://schema.org',
				'@type'               => 'MusicEvent',
				'@id'                 => 'https://events.extrachill.com/events/show-a/#event',
				'name'                => 'Show A & Friends',
				'url'                 => 'https://events.extrachill.com/events/show-a/',
				'eventStatus'         => 'https://schema.org/EventScheduled',
				'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
				'image'               => 'https://events.extrachill.com/og/101.png',
				'location'            => array(
					'@type' => 'Place',
					'name'  => 'Lo-Fi Brewing',
					'url'   => 'https://www.lofibrewing.com/',
				),
				'organizer'           => array(
					'@type' => 'Organization',
					'name'  => 'Pixel Promotions',
					'url'   => 'https://pixelpromo.example/',
				),
				'performer'           => array(
					array(
						'@type' => 'MusicGroup',
						'name'  => 'Band One',
					),
					array(
						'@type' => 'MusicGroup',
						'name'  => 'Band Two',
					),
				),
				'offers'              => array(
					'@type'         => 'Offer',
					'price'         => '10',
					'priceCurrency' => 'USD',
					'availability'  => 'https://schema.org/InStock',
					'url'           => 'https://www.eventbrite.com/e/pixel-chix-tickets-123456789',
				),
			),
			$this->events['b'] => array(
				'@context'    => 'https://schema.org',
				'@type'       => 'MusicEvent',
				'name'        => 'Show B',
				'url'         => 'https://events.extrachill.com/events/show-b/',
				'eventStatus' => 'https://schema.org/EventScheduled',
				'location'    => array(
					'@type' => 'Place',
					'name'  => 'Lo-Fi Brewing',
					'url'   => 'https://www.lofibrewing.com/',
				),
				'performer'   => array(
					'@type' => 'MusicGroup',
					'name'  => 'Solo Act',
				),
				'offers'      => array(
					'@type'         => 'AggregateOffer',
					'lowPrice'      => '10',
					'highPrice'     => '15',
					'priceCurrency' => 'USD',
					'url'           => 'https://www.eventbrite.com/e/show-b-tickets-1',
					'offers'        => array(
						array(
							'@type' => 'Offer',
							'price' => '10',
							'url'   => 'https://www.eventbrite.com/e/show-b-tickets-1?tier=ga',
						),
						array(
							'@type' => 'Offer',
							'price' => '15',
							'url'   => 'https://www.ticketmaster.com/show-b/event/2',
						),
					),
				),
			),
			$this->events['c'] => array(
				'@context'    => 'https://schema.org',
				'@type'       => 'MusicEvent',
				'name'        => 'Show C',
				'eventStatus' => 'https://schema.org/EventCancelled',
				'offers'      => array(
					array(
						'@type' => 'Offer',
						'url'   => 'https://seller.example/x',
					),
					array(
						'@type' => 'Offer',
						'url'   => 'https://seller.example/y',
					),
				),
			),
		);
	}

	/** Every event in the partner document, keyed by letter. */
	private function partner_events(): array {
		$doc = PartnerVenueEvents::for_key( $this->key, 20 );
		$this->assertIsArray( $doc );
		$by_id  = array_column( $doc['events'], null, 'id' );
		$events = array();
		foreach ( $this->events as $letter => $event_id ) {
			$events[ $letter ] = $by_id[ $event_id ];
		}
		return $events;
	}

	public function test_only_upcoming_non_cancelled_partner_landings_get_rsvp_emphasis(): void {
		$scheduled = $this->events['b'];
		$cancelled = $this->events['c'];
		$this->assertFalse( ec_events_is_partner_rsvp( $scheduled, 'upcoming' ) );
		$_GET['ec_rsvp'] = array( '1' );
		$this->assertFalse( ec_events_is_partner_rsvp( $scheduled, 'upcoming' ) );
		$_GET['ec_rsvp'] = '1';
		$this->assertTrue( ec_events_is_partner_rsvp( $scheduled, 'upcoming' ) );
		$this->assertFalse( ec_events_is_partner_rsvp( $scheduled, 'past' ) );
		$this->assertFalse( ec_events_is_partner_rsvp( $scheduled, 'ongoing' ) );
		$this->assertFalse( ec_events_is_partner_rsvp( $cancelled, 'upcoming' ) );

		$this->assertSame( array( 'ticket-button', 'button-tertiary', 'button-medium' ), extrachill_events_add_ticket_button_classes( array( 'ticket-button' ), $scheduled, 'upcoming' ) );
		$this->assertSame( array( 'ticket-button', 'button-primary', 'button-medium' ), extrachill_events_add_ticket_button_classes( array( 'ticket-button' ), $cancelled, 'upcoming' ) );

		$render = static function ( int $event_id ): string {
			ob_start();
			ec_events_render_attendance_button( $event_id, 'https://seller.example/rsvp', 'upcoming' );
			return (string) ob_get_clean();
		};
		$html   = $render( $scheduled );
		$this->assertStringContainsString( '<h2>RSVP on Extra Chill</h2>', $html );
		foreach ( array( 'data-event-id="' . $scheduled . '"', 'data-primary="1"', 'data-focus="1"', 'data-analytics-context="partner_rsvp"' ) as $attribute ) {
			$this->assertStringContainsString( $attribute, $html );
		}
		$html = $render( $cancelled );
		$this->assertStringContainsString( 'data-event-id="' . $cancelled . '"', $html );
		$this->assertStringNotContainsString( 'partner_rsvp', $html );
	}

	public function test_contract_shape_for_the_keyed_venue(): void {
		$doc = PartnerVenueEvents::for_key( $this->key, 20 );

		$this->assertSame( array( 'venue', 'events', 'generated_at', 'cache_ttl' ), array_keys( $doc ) );
		$this->assertSame( 300, $doc['cache_ttl'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $doc['generated_at'] );
		$this->assertStringContainsString( '&amp;', get_term( $this->venue, 'venue' )->name, 'WordPress stores the name entity-encoded.' );
		$this->assertSame(
			array(
				'id'                => $this->venue,
				'name'              => 'Lo-Fi & Brewing',
				'slug'              => 'lo-fi-brewing',
				'url'               => get_term_link( $this->venue, 'venue' ),
				'booking_embed_url' => null,
			),
			$doc['venue']
		);

		// The venue comes from the key only.
		$query = $this->ability_inputs[0];
		$this->assertSame( array( 'venue' => array( $this->venue ) ), $query['tax_filters'] );
		$this->assertSame( 'upcoming', $query['scope'] );
		$this->assertSame( 20, $query['per_page'] );
		$this->assertSame( array( $this->events['b'], $this->events['a'], $this->events['c'], $this->events['d'] ), array_column( $doc['events'], 'id' ), 'Soonest show first.' );

		$keys = array( 'id', 'title', 'url', 'start', 'end', 'timezone', 'performers', 'price', 'image', 'excerpt', 'status', 'ticket', 'schema' );
		foreach ( $doc['events'] as $event ) {
			$this->assertSame( $keys, array_keys( $event ) );
			$this->assertSame( array( 'url', 'label', 'kind' ), array_keys( $event['ticket'] ) );
		}

		$a = $doc['events'][1];
		$this->assertSame( 'Show A & Friends', $a['title'] );
		$this->assertSame( get_permalink( $this->events['a'] ), $a['url'] );
		$this->assertSame( $this->year . '-12-01T20:00:00-05:00', $a['start'] );
		$this->assertNull( $a['end'] );
		$this->assertSame( 'America/New_York', $a['timezone'] );
		$this->assertSame( array( 'Band One', 'Band Two' ), $a['performers'], 'performers follow the JSON-LD' );
		$this->assertSame( '$10', $a['price'] );
		$this->assertSame( 'https://events.extrachill.com/og/101.png', $a['image'] );
		$this->assertSame( 'An evening & more.', $a['excerpt'] );
		$this->assertSame( 'EventScheduled', $a['status'] );
		$this->assertSame( 'https://schema.org', $a['schema']['@context'] );
		$this->assertSame( 'MusicEvent', $a['schema']['@type'] );
		// Outside seller: the event page, never the seller/affiliate URL.
		$this->assertSame(
			array(
				'url'   => $a['url'],
				'label' => 'Get Tickets',
				'kind'  => 'external',
			),
			$a['ticket']
		);
		$this->assertStringNotContainsString( 'seller.example', wp_json_encode( $doc ) );
	}

	/** Another venue's shows never reach this venue's partner. */
	public function test_other_venues_events_are_not_listed(): void {
		$other = $this->create_event( array(), '+3 days', array( 'venue' => $this->create_term( 'venue', 'Music Farm' ) ) );
		$this->assertNotContains( $other, array_column( PartnerVenueEvents::for_key( $this->key, 20 )['events'], 'id' ) );
	}

	public function test_ticket_kinds_dates_and_fallbacks(): void {
		$this->feature_flyer( 'b', 'https://events.extrachill.com/thumb-102.jpg' );
		$events = $this->partner_events();

		$b = $events['b'];
		$this->assertSame( $this->year . '-07-04T19:30:00-04:00', $b['start'], 'DST offset comes from the venue zone' );
		$this->assertSame( $this->year . '-07-04T23:00:00-04:00', $b['end'] );
		$this->assertSame( array( 'Solo Act' ), $b['performers'] );
		$this->assertSame( '$12.50', $b['price'] );
		$this->assertSame( 'https://events.extrachill.com/thumb-102.jpg', $b['image'], 'no schema image: featured image' );
		$this->assertSame( array( $b['image'] ), $b['schema']['image'] );
		$this->assertNull( $b['excerpt'] );
		$this->assertSame(
			array(
				'url'   => get_permalink( $this->events['b'] ),
				'label' => 'Get Tickets',
				'kind'  => 'checkout',
			),
			$b['ticket']
		);

		$c = $events['c'];
		$this->assertNull( $c['end'], 'end identical to start is no end' );
		$this->assertSame( 'EventCancelled', $c['status'] );
		$this->assertSame(
			array(
				'url'   => null,
				'label' => 'Cancelled',
				'kind'  => 'none',
			),
			$c['ticket']
		);

		$d = $events['d'];
		$this->assertNull( $d['schema'], 'schema is null when the SEO entity is unavailable' );
		$this->assertSame( array(), $d['performers'] );
		$this->assertNull( $d['image'] );
		$this->assertSame(
			array(
				'url'   => null,
				'label' => 'Sold Out',
				'kind'  => 'none',
			),
			$d['ticket']
		);
	}

	public function test_info_ticket_when_no_seller(): void {
		$this->update_details( 'a', array( 'ticketUrl' => null ) );
		$this->assertSame(
			array(
				'url'   => get_permalink( $this->events['a'] ),
				'label' => 'Event Details',
				'kind'  => 'info',
			),
			$this->partner_events()['a']['ticket']
		);
	}

	/**
	 * @dataProvider free_external_prices
	 */
	public function test_free_external_ticket_links_to_unsigned_rsvp_landing( string $price ): void {
		$this->update_details( 'a', array( 'price' => $price ) );
		$event = $this->partner_events()['a'];

		$this->assertSame( 'RSVP', $event['ticket']['label'] );
		$this->assertSame( 'rsvp', $event['ticket']['kind'] );
		$this->assertStringEndsWith( 'ec_rsvp=1', $event['ticket']['url'] );
		$this->assertSame( $event['url'], remove_query_arg( 'ec_rsvp', $event['ticket']['url'] ) );
	}

	public static function free_external_prices(): array {
		return array(
			'free (case and whitespace)' => array( '  fReE  ' ),
			'dollar zero'                => array( '$0' ),
			'bare zero'                  => array( '0' ),
			'zero dollars and cents'     => array( '$0.00' ),
			'empty'                      => array( '' ),
		);
	}

	public function test_schema_performer_list_projects_individual_names_in_order(): void {
		$names = array( 'Pixel Chix', 'Bruissierre', 'Dr. Primate', 'Poster Grrrl' );
		$this->update_details( 'a', array( 'performer' => implode( ', ', $names ) ) );
		$this->schemas[ $this->events['a'] ]['performer'] = array_map(
			static fn( string $name ): array => array(
				'@type' => 'MusicGroup',
				'name'  => $name,
			),
			$names
		);

		$this->assertSame( $names, $this->partner_events()['a']['performers'] );
	}

	public function test_limit_caps_events(): void {
		$this->assertCount( 2, PartnerVenueEvents::for_key( $this->key, 2 )['events'] );
	}

	public function test_booking_embed_url_requires_enabled_allowlisted_booking(): void {
		$this->enable_booking( array() );
		$this->assertNull( PartnerVenueEvents::for_key( $this->key )['venue']['booking_embed_url'] );

		$this->enable_booking( array( 'https://lofibrewing.com' ) );
		$venue = PartnerVenueEvents::for_key( $this->key )['venue'];
		$this->assertStringEndsWith( 'booking-embed=1', $venue['booking_embed_url'] );
		$this->assertSame( $venue['url'], remove_query_arg( 'booking-embed', $venue['booking_embed_url'] ) );
	}

	public function test_unusable_keys_are_one_401(): void {
		$prefix = 'ecpk_' . $this->venue . '_';
		foreach ( array( '', 'garbage', $prefix . str_repeat( 'a', 64 ), str_replace( $prefix, 'ecpk_' . ( $this->venue + 1 ) . '_', $this->key ) ) as $key ) {
			$error = PartnerVenueEvents::for_key( $key );
			$this->assertWPError( $error );
			$this->assertSame( 'extrachill_partner_key_invalid', $error->get_error_code() );
			$this->assertSame( 401, $error->get_error_data()['status'] );
		}

		VenuePartnerKey::manage( $this->venue, 'revoke' );
		$this->assertSame( 401, PartnerVenueEvents::for_key( $this->key )->get_error_data()['status'] );
		$this->assertSame( array(), $this->ability_inputs, 'no data is read for a bad key' );
	}

	public function test_deleted_venue_key_is_401(): void {
		$this->assertTrue( wp_delete_term( $this->venue, 'venue' ) );
		$this->assertSame( 'extrachill_partner_key_invalid', PartnerVenueEvents::for_key( $this->key )->get_error_code() );
	}

	public function test_limit_out_of_range_is_400_and_missing_query_is_503(): void {
		$this->assertSame( 400, PartnerVenueEvents::for_key( $this->key, 0 )->get_error_data()['status'] );
		$this->assertSame( 400, PartnerVenueEvents::for_key( $this->key, 51 )->get_error_data()['status'] );

		$registry  = WP_Abilities_Registry::get_instance();
		$property  = new ReflectionProperty( $registry, 'registered_abilities' );
		$abilities = $property->getValue( $registry );
		$property->setValue( $registry, array_diff_key( $abilities, array( 'data-machine-events/query-events' => true ) ) );
		try {
			$missing = PartnerVenueEvents::for_key( $this->key );
		} finally {
			$property->setValue( $registry, $abilities );
		}
		$this->assertSame( 503, $missing->get_error_data()['status'] );
	}

	public function test_ability_registration_keeps_key_off_wp_abilities_rest(): void {
		$ability = wp_get_ability( 'extrachill/get-partner-venue-events' );
		$input   = $ability->get_input_schema();
		$output  = $ability->get_output_schema();

		$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertSame( array( 'partner_key' ), $input['required'] );
		$this->assertSame( array( 'partner_key', 'limit' ), array_keys( $input['properties'] ) );
		$this->assertSame( 50, $input['properties']['limit']['maximum'] );
		$this->assertSame( 20, $input['properties']['limit']['default'] );

		// The key is the credential: a partner's server has no user session.
		wp_set_current_user( 0 );
		$doc = $ability->execute(
			array(
				'partner_key' => $this->key,
				'limit'       => 1,
			)
		);
		$this->assertSame( $this->venue, $doc['venue']['id'] );
		$this->assertSame( $output['required'], array_keys( $doc ) );
		$this->assertSame( $output['properties']['events']['items']['required'], array_keys( $doc['events'][0] ) );
	}

	public function test_external_ticket_schema_offer_routes_through_extra_chill(): void {
		$a = $this->partner_events()['a'];

		$this->assertSame( 'external', $a['ticket']['kind'] );
		$this->assertSame( $a['ticket']['url'], $a['schema']['offers']['url'], 'schema.offers.url equals ticket.url' );
		$this->assertSame( '10', $a['schema']['offers']['price'], 'the rest of the offer is the page entity' );
		$this->assertSame( 'https://schema.org/InStock', $a['schema']['offers']['availability'] );
		$this->assertSame( 'Lo-Fi Brewing', $a['schema']['location']['name'] );
		$this->assertArrayNotHasKey( 'url', $a['schema']['location'], 'off-network venue website is dropped' );
		$this->assertSame(
			array(
				'@type' => 'Organization',
				'name'  => 'Pixel Promotions',
			),
			$a['schema']['organizer']
		);
		$this->assertSame( 'https://events.extrachill.com/events/show-a/#event', $a['schema']['@id'] );

		$this->assertOnlyExtraChillHosts( $a );
	}

	public function test_checkout_aggregate_offer_and_nested_offers_route_through_extra_chill(): void {
		$b = $this->partner_events()['b'];

		$this->assertSame( 'checkout', $b['ticket']['kind'] );
		$offers = $b['schema']['offers'];
		$this->assertSame( 'AggregateOffer', $offers['@type'] );
		$this->assertSame( $b['ticket']['url'], $offers['url'] );
		$this->assertSame( '10', $offers['lowPrice'] );
		$this->assertCount( 2, $offers['offers'] );
		foreach ( $offers['offers'] as $offer ) {
			$this->assertSame( $b['ticket']['url'], $offer['url'] );
		}

		$this->assertOnlyExtraChillHosts( $b );
	}

	public function test_offer_list_without_ticket_url_drops_offer_urls(): void {
		$c = $this->partner_events()['c'];

		$this->assertNull( $c['ticket']['url'] );
		$this->assertSame( array( array( '@type' => 'Offer' ), array( '@type' => 'Offer' ) ), $c['schema']['offers'] );
		$this->assertOnlyExtraChillHosts( $c );
	}

	public function test_offer_list_with_ticket_url_points_every_offer_at_it(): void {
		$this->schemas[ $this->events['a'] ]['offers'] = array(
			array(
				'@type' => 'Offer',
				'price' => '10',
				'url'   => 'https://www.eventbrite.com/e/a',
			),
			array(
				'@type' => 'Offer',
				'price' => '20',
			),
		);
		$a = $this->partner_events()['a'];

		$this->assertSame( get_permalink( $this->events['a'] ), $a['ticket']['url'] );
		$this->assertSame(
			array(
				array(
					'@type' => 'Offer',
					'price' => '10',
					'url'   => $a['ticket']['url'],
				),
				array(
					'@type' => 'Offer',
					'price' => '20',
					'url'   => $a['ticket']['url'],
				),
			),
			$a['schema']['offers']
		);
	}

	public function test_featured_flyer_precedes_the_schema_card_in_display_and_json_ld(): void {
		$card  = $this->schemas[ $this->events['a'] ]['image'];
		$flyer = 'https://events.extrachill.com/flyer-101.jpg';
		$this->feature_flyer( 'a', $flyer );
		$event = $this->partner_events()['a'];

		$this->assertSame( $flyer, $event['image'] );
		$this->assertSame( array( $flyer, $card ), $event['schema']['image'] );
	}

	public function test_partner_schema_moves_the_flyer_to_the_front_without_duplicating_it(): void {
		$card  = $this->schemas[ $this->events['a'] ]['image'];
		$flyer = 'https://events.extrachill.com/flyer-101.jpg';
		$this->feature_flyer( 'a', $flyer );
		$this->schemas[ $this->events['a'] ]['image'] = array( $card, $flyer, 'https://cdn.seller.example/poster.jpg' );

		$this->assertSame( array( $flyer, $card ), $this->partner_events()['a']['schema']['image'] );
	}

	public function test_offsite_flyer_falls_back_to_the_allowed_schema_image(): void {
		$card = $this->schemas[ $this->events['a'] ]['image'];
		$this->feature_flyer( 'a', 'https://cdn.seller.example/poster.jpg' );
		$event = $this->partner_events()['a'];

		$this->assertSame( $card, $event['image'] );
		$this->assertSame( $card, $event['schema']['image'] );
	}

	public function test_offsite_schema_image_is_not_published(): void {
		$this->schemas[ $this->events['a'] ]['image'] = array( 'https://cdn.seller.example/poster.jpg' );
		$a = $this->partner_events()['a'];

		$this->assertSame( array(), $a['schema']['image'] );
		$this->assertNull( $a['image'] );
		$this->assertOnlyExtraChillHosts( $a );
	}

	public function test_whole_response_has_no_offsite_host(): void {
		$this->enable_booking( array( 'https://www.lofibrewing.com' ) );
		$this->assertOnlyExtraChillHosts( PartnerVenueEvents::for_key( $this->key, 20 ) );
	}

	/**
	 * Every URL host in the serialized value is Extra Chill (or a schema.org
	 * vocabulary IRI, which is an identifier, not a destination).
	 *
	 * @param mixed $value Response fragment.
	 */
	private function assertOnlyExtraChillHosts( $value ): void {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		preg_match_all( '#(?:[a-z][a-z0-9+.-]*:)?//([^/"?\\#:\s]+)#i', $json, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $host ) {
			$this->assertMatchesRegularExpression( '/^(?:[a-z0-9-]+\.)*(?:extrachill\.com|schema\.org)$/i', $host, "off-network host in partner response: {$host}" );
		}
		$this->assertStringNotContainsString( 'eventbrite', $json );
		$this->assertStringNotContainsString( 'ticketmaster', $json );
		$this->assertStringNotContainsString( 'seller.example', $json );
		$this->assertStringNotContainsString( 'lofibrewing', $json );
	}
}
