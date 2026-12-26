<?php
/**
 * Confirmed bookings and their real canonical events.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Fixtures write and inspect disposable rows directly.

use DataMachineEvents\Core\Event_Type_Taxonomy;
use ExtraChillEvents\Abilities\VenueBookingEventAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

/** Runs Data Machine Events' own abilities, and can watch, alter or remove one at its edge. */
trait BookingEventFixtures {
	/** The wrapper production registers, with its permission filters attached for this test. */
	private VenueBookingEventAbilities $events;
	/** @var array<string,array[]> Validated inputs each watched ability ran with. */
	private array $ability_calls = array();
	/** @var array<string,array<string,mixed>> Ability properties to put back after the test. */
	private array $ability_originals = array();
	/** @var array<string,WP_Ability> Abilities to put back in the registry after the test. */
	private array $removed_abilities = array();
	private int $booked_weeks        = 0;

	/** Complete the venue's public data and watch both event writes. */
	private function set_up_events(): void {
		register_taxonomy_for_object_type( 'venue', 'data_machine_events' );
		$this->describe_venue( $this->venue_id );
		$this->events = new VenueBookingEventAbilities();
		$this->around_ability( 'data-machine-events/upsert-event' );
		$this->around_ability( 'data-machine-events/update-source-event' );
	}

	/** Put every altered ability back; the registry outlives the test. */
	private function restore_abilities(): void {
		foreach ( array_keys( $this->removed_abilities ) as $name ) {
			$this->restore_ability( $name );
		}
		foreach ( $this->ability_originals as $name => $properties ) {
			foreach ( $properties as $property => $value ) {
				( new ReflectionProperty( WP_Ability::class, $property ) )->setValue( wp_get_ability( $name ), $value );
			}
		}
		$this->ability_originals = array();
	}

	/** Change one property of a registered ability until the test ends. */
	private function alter_ability( string $name, string $property, $value ): void {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, $name );
		$reflection                                    = new ReflectionProperty( WP_Ability::class, $property );
		$this->ability_originals[ $name ]            ??= array();
		$this->ability_originals[ $name ][ $property ] ??= $reflection->getValue( $ability );
		$reflection->setValue( $ability, $value );
	}

	/** Record an ability's calls; the callable receives the input and the real operation. */
	private function around_ability( string $name, ?callable $around = null ): void {
		$real = $this->ability_originals[ $name ]['execute_callback'] ?? ( new ReflectionProperty( WP_Ability::class, 'execute_callback' ) )->getValue( wp_get_ability( $name ) );
		$this->alter_ability(
			$name,
			'execute_callback',
			function ( $input = null ) use ( $name, $around, $real ) {
				$this->ability_calls[ $name ][] = $input;
				return $around ? $around( $input, $real ) : $real( $input );
			}
		);
	}

	/** Take an ability out of the registry, as on a site without its plugin. */
	private function remove_ability( string $name ): void {
		$this->removed_abilities[ $name ] = wp_unregister_ability( $name );
	}

	private function restore_ability( string $name ): void {
		$registry                       = WP_Abilities_Registry::get_instance();
		$property                       = new ReflectionProperty( $registry, 'registered_abilities' );
		$registered                     = $property->getValue( $registry );
		$registered[ $name ]            = $this->removed_abilities[ $name ];
		$property->setValue( $registry, $registered );
		unset( $this->removed_abilities[ $name ] );
	}

	/** Inputs the real event creation ran with. */
	private function upserts(): array {
		return $this->ability_calls['data-machine-events/upsert-event'] ?? array();
	}

	/** Inputs the real event correction ran with. */
	private function updates(): array {
		return $this->ability_calls['data-machine-events/update-source-event'] ?? array();
	}

	/** Let Data Machine Events itself refuse the next event writes. */
	private function refuse_events( string $code, array $data ): Closure {
		$refuse = static fn(): WP_Error => new WP_Error( $code, 'Refused.', $data );
		add_filter( 'datamachine_events_before_event_upsert_persistence', $refuse, 1 );
		return $refuse;
	}

	private function accept_events( Closure $refuse ): void {
		remove_filter( 'datamachine_events_before_event_upsert_persistence', $refuse, 1 );
	}

	/** Use one event vocabulary, including the enum Data Machine Events registers from it. */
	private function use_event_types( ?array $vocabulary ): void {
		remove_all_filters( 'data_machine_events_event_type_vocabulary' );
		if ( null !== $vocabulary ) {
			add_filter( 'data_machine_events_event_type_vocabulary', static fn(): array => $vocabulary );
		}
		$schema = wp_get_ability( 'data-machine-events/upsert-event' )->get_input_schema();
		$this->assertArrayHasKey( 'enum', $schema['properties']['event']['properties']['eventType'] );
		$schema['properties']['event']['properties']['eventType']['enum'] = Event_Type_Taxonomy::get_vocabulary_names();
		$this->alter_ability( 'data-machine-events/upsert-event', 'input_schema', $schema );
	}

	private function describe_venue( int $venue_id ): void {
		foreach (
			array(
				'_venue_address'     => '123 King Street',
				'_venue_city'        => 'Charleston',
				'_venue_state'       => 'SC',
				'_venue_zip'         => '29401',
				'_venue_country'     => 'US',
				'_venue_phone'       => '843-555-0100',
				'_venue_website'     => 'https://venue.example',
				'_venue_coordinates' => '32.7765,-79.9311',
				'_venue_capacity'    => '500',
				'_venue_timezone'    => 'America/New_York',
			) as $key => $value
		) {
			update_term_meta( $venue_id, $key, $value );
		}
	}

	/** A second described venue, operated by the actor unless stated otherwise. */
	private function other_venue( bool $operated = true ): int {
		$venue_id = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'Second Room ' . wp_generate_uuid4(),
			)
		);
		$this->describe_venue( $venue_id );
		if ( $operated ) {
			$this->assertIsArray(
				( new VenueMembershipRepository() )->create(
					array(
						'venue_term_id'      => $venue_id,
						'user_id'            => $this->actor_id,
						'is_owner'           => true,
						'status'             => TeamAuthorization::STATUS_ACTIVE,
						'created_by_user_id' => $this->actor_id,
					)
				)
			);
		}
		return $venue_id;
	}

	private function event_deal( array $overrides = array() ): array {
		return $this->deal(
			array_merge(
				array(
					'revenue_share_basis_points' => 1500,
					'capacity'                   => 300,
					'advance_ticket_price_cents' => 2000,
					'door_ticket_price_cents'    => 2500,
					'ticket_fee_cents'           => 300,
					'tickets_on_sale_at'         => '2030-01-01 15:00:00',
					'ticket_url'                 => 'https://tickets.example/test-band',
					'additional_terms'           => 'Private merch and settlement terms.',
				),
				$overrides
			)
		);
	}

	/** A confirmed booking and its converted hold, a week after the previous one. */
	private function confirmed_booking( array $overrides = array(), bool $with_hold = true, string $status = 'confirmed' ): array {
		$week    = '+' . ( 7 * $this->booked_weeks++ ) . ' days';
		$booking = $this->booking(
			array_merge(
				array(
					'intake'               => array( 'private_contact' => 'hidden' ),
					'contact_email'        => 'private@example.com',
					'space_key'            => 'main-room',
					'performance_start_at' => gmdate( 'Y-m-d H:i:s', strtotime( '2030-03-10 00:00:00 UTC ' . $week ) ),
					'performance_end_at'   => gmdate( 'Y-m-d H:i:s', strtotime( '2030-03-10 03:00:00 UTC ' . $week ) ),
					'confirmed_deal'       => $this->event_deal(),
				),
				$overrides
			),
			$status
		);
		$this->assertIsArray( $booking );
		if ( $with_hold ) {
			$this->converted_hold( $booking );
		}
		return $booking;
	}

	private function converted_hold( array $booking ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame(
			1,
			$wpdb->insert(
				BookingSchema::holds_table(),
				array(
					'booking_id'           => $booking['id'],
					'venue_term_id'        => $booking['venue_term_id'],
					'space_key'            => $booking['space_key'],
					'start_at'             => $booking['performance_start_at'],
					'end_at'               => $booking['performance_end_at'],
					'expires_at'           => $now,
					'status'               => 'converted',
					'version'              => 2,
					'created_by_user_id'   => $this->actor_id,
					'created_at'           => $now,
					'updated_at'           => $now,
					'converted_at'         => $now,
					'converted_by_user_id' => $this->actor_id,
				)
			)
		);
	}

	/** Convert as the signed-in operator. */
	private function convert( array $booking, int $version = 1 ) {
		return $this->events->execute(
			array(
				'booking_id'       => $booking['id'],
				'expected_version' => $version,
			)
		);
	}

	/** A booking whose canonical event was really published. */
	private function converted_booking( array $overrides = array() ): array {
		$booking = $this->confirmed_booking( $overrides );
		$result  = $this->convert( $booking );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() . ' ' . wp_json_encode( $result->get_error_data() ) : '' );
		return $this->stored_booking( $booking['id'] );
	}

	/** Correct a converted booking as the signed-in operator. */
	private function reconcile( array $booking, array $changes = array(), int $version = 2 ) {
		return $this->events->reconcile(
			array(
				'booking_id'       => $booking['id'],
				'expected_version' => $version,
				'changes'          => $changes,
			)
		);
	}

	/** Attributes stored in the event post's details block. */
	private function event_attributes( int $event_id ): array {
		clean_post_cache( $event_id );
		foreach ( parse_blocks( get_post( $event_id )->post_content ) as $block ) {
			if ( 'data-machine-events/event-details' === $block['blockName'] ) {
				return $block['attrs'];
			}
		}
		$this->fail( 'The event has no details block.' );
	}

	/** Venue term IDs stored on the event post. */
	private function event_venues( int $event_id ): array {
		clean_object_term_cache( $event_id, 'data_machine_events' );
		return wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) );
	}

	/** Stored activity of one kind, newest first. */
	private function booking_activity( int $booking_id, string $kind ): array {
		return array_values( array_filter( ( new BookingActivityRepository() )->list_for_booking( $booking_id ), static fn( array $item ): bool => $kind === $item['kind'] ) );
	}

	/** Make MySQL reject storing one kind of booking activity. */
	private function reject_activity( string $kind ): void {
		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . "` .*'" . $kind . "'/s" );
	}

	/** Rows production locked in the bookings table. */
	private function booking_locks(): int {
		return $this->sent( '/FROM `?' . BookingSchema::bookings_table() . '`? .*FOR UPDATE/s' );
	}

	/** A published artist profile and canonical artist term bound to each other. */
	private function canonical_artist( string $name = 'Canonical Artist' ): array {
		$main = (int) ec_get_blog_id( 'main' );
		$home = (int) ec_get_blog_id( 'artist' );
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', 'post' );
		}
		$term_id = ec_with_blog(
			$main,
			static fn(): int => self::factory()->term->create(
				array(
					'taxonomy' => 'artist',
					'name'     => $name . ' ' . wp_generate_uuid4(),
				)
			)
		);
		$profile = ec_with_blog(
			$home,
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'  => 'artist_profile',
					'post_title' => $name,
				)
			)
		);
		ec_with_blog( $home, static fn() => update_post_meta( $profile, '_artist_term_id', $term_id ) );
		ec_with_blog( $main, static fn() => update_term_meta( $term_id, '_artist_profile_id', $profile ) );
		return array( $term_id, $profile );
	}
}
