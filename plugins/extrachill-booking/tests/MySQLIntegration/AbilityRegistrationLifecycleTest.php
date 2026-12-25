<?php
/**
 * Events and Booking abilities on WordPress's own ability registry.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

require_once __DIR__ . '/BookingMySQLIntegrationTestCase.php';

use ExtraChillEvents\Abilities\BookingPrivacyAbilities;
use ExtraChillEvents\Abilities\BookingReportingAbilities;
use ExtraChillEvents\Abilities\PriorityTermAbilities;
use ExtraChillEvents\Abilities\TicketSettlementAbilities;
use ExtraChillEvents\Abilities\VenueBookingAbilities;
use ExtraChillEvents\Abilities\VenueBookingCommunicationAbilities;
use ExtraChillEvents\Abilities\VenueBookingEventAbilities;
use ExtraChillEvents\Abilities\VenueBookingHoldAbilities;
use ExtraChillEvents\Abilities\VenueMembershipAbilities;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Providers\AbilitiesProvider;

/** Covers ability hooks when the registry initializes early on init. */
final class AbilityRegistrationLifecycleTest extends BookingMySQLIntegrationTestCase {
	/** One representative ability from each class. */
	private const ABILITIES = array(
		VenueBookingAbilities::class              => 'extrachill/transition-venue-booking',
		VenueMembershipAbilities::class           => 'extrachill/create-venue-membership',
		VenueBookingHoldAbilities::class          => 'extrachill/create-booking-hold',
		VenueBookingEventAbilities::class         => 'extrachill/convert-booking-to-event',
		VenueBookingCommunicationAbilities::class => 'extrachill/send-booking-message',
		TicketSettlementAbilities::class          => 'extrachill/finalize-booking-settlement',
		BookingReportingAbilities::class          => 'extrachill/get-venue-booking-performance-report',
		BookingPrivacyAbilities::class            => 'extrachill/operate-venue-booking-privacy',
		PriorityTermAbilities::class              => 'extrachill/list-priority-venues',
	);

	/** Abilities must hook in before init, where the registry can first be resolved. */
	public function test_abilities_initialize_before_init(): void {
		$this->assertSame( 25, has_action( 'plugins_loaded', array( AbilitiesProvider::class, 'initialize' ) ) );
		$this->assertFalse( has_action( 'init', array( AbilitiesProvider::class, 'initialize' ) ) );
	}

	/** Booking contributes its classes through the Events filter once its tables exist. */
	public function test_booking_abilities_wait_for_the_booking_schema(): void {
		$booking = array_filter( array_keys( self::ABILITIES ), static fn( string $name ): bool => ! in_array( $name, array( VenueMembershipAbilities::class, PriorityTermAbilities::class ), true ) );
		$booking = array_map( static fn( string $name ): string => substr( $name, strrpos( $name, '\\' ) + 1 ), array_values( $booking ) );

		$this->assertTrue( BookingSchema::is_ready() );
		$this->assertSame( array(), array_diff( $booking, apply_filters( 'extrachill_events_ability_classes', array( 'LocationEventAbilities' ) ) ) );

		delete_option( BookingSchema::VERSION_OPTION );
		$this->assertFalse( BookingSchema::is_ready() );
		$this->assertSame( array(), array_intersect( $booking, apply_filters( 'extrachill_events_ability_classes', array( 'LocationEventAbilities' ) ) ) );
	}

	/** Registering abilities must not build the admission service. */
	public function test_inquiry_admission_is_built_only_when_needed(): void {
		$admission = new ReflectionProperty( VenueBookingAbilities::class, 'inquiry_admission' );
		$this->assertNull( $admission->getValue( new VenueBookingAbilities() ) );
	}

	/** Building an ability class again must not register its abilities twice. */
	public function test_repeated_construction_hooks_each_class_once(): void {
		foreach ( array( 1, 2 ) as $ignored ) {
			foreach ( array_keys( self::ABILITIES ) as $ability_class ) {
				new $ability_class();
			}
		}

		$hooked = array();
		foreach ( $GLOBALS['wp_filter']['wp_abilities_api_init'][10] as $callback ) {
			if ( is_array( $callback['function'] ) && is_object( $callback['function'][0] ) ) {
				$hooked[] = get_class( $callback['function'][0] );
			}
		}
		$hooked = array_count_values( $hooked );
		foreach ( array_keys( self::ABILITIES ) as $ability_class ) {
			$this->assertSame( 1, $hooked[ $ability_class ] ?? 0, $ability_class );
		}
	}

	/** Another plugin resolving the registry on init must still find every ability. */
	public function test_registry_first_resolved_on_init_has_every_ability(): void {
		// The core test suite leaves out core's own categories, but plugins rely on them.
		if ( ! wp_has_ability_category( 'site' ) ) {
			remove_all_actions( 'wp_abilities_api_categories_init' );
			add_action( 'wp_abilities_api_categories_init', 'wp_register_core_ability_categories' );
			do_action( 'wp_abilities_api_categories_init', WP_Ability_Categories_Registry::get_instance() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core categories may only be registered during this hook.
		}

		$registry = new ReflectionProperty( WP_Abilities_Registry::class, 'instance' );
		$original = $registry->getValue();
		$found    = array();
		$registry->setValue( null, null );
		try {
			// Replay only the early reader; core's own init work has already run.
			remove_all_actions( 'init' );
			add_action(
				'init',
				static function () use ( &$found ): void {
					$found = array_keys( wp_get_abilities() );
				}
			);
			do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Replays the core hook under test.
			$this->assertNotSame( $original, $registry->getValue(), 'The registry must have been rebuilt during init.' );
		} finally {
			$registry->setValue( null, $original );
		}
		foreach ( self::ABILITIES as $ability_class => $name ) {
			$this->assertContains( $name, $found, $ability_class );
		}
	}
}
