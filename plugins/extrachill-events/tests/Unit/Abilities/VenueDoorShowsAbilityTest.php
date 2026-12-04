<?php
/**
 * extrachill/list-venue-door-shows (extrachill#2174): the Venue Settings
 * Door tab ability. Authorization, the venue-time date window, and counts.
 *
 * Pure PHP with file-level WP doubles; runs in its own host suite
 * (phpunit-venue-door-shows-unit.xml.dist) so the doubles never meet real
 * WordPress or another suite's doubles.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Namespaces.DisallowCurlyBraceSyntax,Universal.Namespaces.OneDeclarationPerFile,Universal.Namespaces.DisallowDeclarationWithoutName,Universal.Files.SeparateFunctionsFromOO,Generic.Files.OneObjectStructurePerFile,WordPress.Files.FileName -- Test doubles and their consuming test share this fixture.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WP and repository doubles keep production signatures.

namespace DataMachineEvents\Core {
	if ( ! class_exists( EventDatesTable::class, false ) ) {
		/** Event dates double backed by the test's show fixtures. */
		class EventDatesTable {
			/** @return string */
			public static function table_name(): string {
				return 'wp_dm_event_dates';
			}

			/**
			 * @param int $post_id Post ID.
			 * @return object|null
			 */
			public static function get( int $post_id ): ?object {
				$show = $GLOBALS['venue_door_test']['shows'][ $post_id ] ?? null;
				return $show ? (object) array(
					'start_datetime' => $show['start'],
					'end_datetime'   => $show['end'],
					'post_status'    => $show['status'],
				) : null;
			}
		}
	}
}

namespace ExtraChillEvents\Core {
	if ( ! class_exists( RsvpPassesTable::class, false ) ) {
		/** Pass table double: only the constants the code under test reads. */
		class RsvpPassesTable {
			const OWNER_VENUE    = 'venue';
			const OWNER_PROMOTER = 'promoter';
			const STATUS_ACTIVE  = 'active';

			/** @return string[] */
			public static function owner_types(): array {
				return array( self::OWNER_VENUE, self::OWNER_PROMOTER );
			}

			/** @return array */
			public static function list_for_event( $event_id ): array {
				return array();
			}
		}
	}

	if ( ! class_exists( VenueMembershipRepository::class, false ) ) {
		/** Venue membership double: the existing active-membership check. */
		class VenueMembershipRepository {
			/**
			 * @param int $venue_id Venue term ID.
			 * @param int $user_id  User ID.
			 * @return array|null
			 */
			public function get_active( int $venue_id, int $user_id ): ?array {
				return in_array( $user_id, $GLOBALS['venue_door_test']['members'][ $venue_id ] ?? array(), true )
					? array(
						'venue_term_id' => $venue_id,
						'user_id'       => $user_id,
					)
					: null;
			}
		}
	}
}

namespace {
	use ExtraChillEvents\Abilities\RsvpPassAbilities;

	if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
		define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
	}

	/** $wpdb double that evaluates the door window query against fixtures. */
	class Venue_Door_Test_Wpdb {
		/** @var string */
		public $term_relationships = 'wp_term_relationships';
		/** @var string */
		public $term_taxonomy = 'wp_term_taxonomy';
		/** @var array */
		public $last_args = array();

		/**
		 * @param string $query SQL.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( $query, ...$args ) {
			$this->last_args = $args;
			return $query;
		}

		/**
		 * Mirrors the WHERE clause of extrachill_events_owner_event_ids_in_window().
		 *
		 * @param string $query SQL.
		 * @return string[]
		 */
		public function get_col( $query ) {
			list( $taxonomy, $term_id, $until, $from, $running_from, $limit ) = $this->last_args;
			$rows = array();
			foreach ( $GLOBALS['venue_door_test']['shows'] as $id => $show ) {
				if ( 'venue' !== $taxonomy || $show['venue'] !== $term_id || 'publish' !== $show['status'] ) {
					continue;
				}
				if ( $show['start'] > $until ) {
					continue;
				}
				if ( $show['start'] >= $from || ( null !== $show['end'] && $show['end'] >= $running_from ) ) {
					$rows[ $id ] = $show['start'];
				}
			}
			asort( $rows );
			return array_map( 'strval', array_slice( array_keys( $rows ), 0, $limit ) );
		}
	}

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return (int) ( $GLOBALS['venue_door_test']['user'] ?? 0 );
		}
	}
	if ( ! function_exists( 'user_can' ) ) {
		function user_can( $user_id, $cap, ...$args ) {
			return 1 === (int) $user_id && 'manage_options' === $cap;
		}
	}
	if ( ! function_exists( 'get_term' ) ) {
		function get_term( $term_id, $taxonomy = '' ) {
			return 'venue' === $taxonomy && in_array( (int) $term_id, array( 2, 3 ), true )
				? (object) array(
					'term_id' => (int) $term_id,
					'name'    => 'The Royal American',
				)
				: null;
		}
	}
	if ( ! function_exists( 'get_post' ) ) {
		function get_post( $post_id ) {
			$show = $GLOBALS['venue_door_test']['shows'][ (int) $post_id ] ?? null;
			return $show ? (object) array(
				'ID'          => (int) $post_id,
				'post_type'   => 'data_machine_events',
				'post_status' => $show['status'],
				'post_title'  => $show['title'],
			) : null;
		}
	}
	if ( ! function_exists( 'wp_register_ability' ) ) {
		function wp_register_ability( $name, $args ) {
			$GLOBALS['venue_door_test']['abilities'][ $name ] = $args;
		}
	}
	if ( ! function_exists( 'wp_timezone' ) ) {
		function wp_timezone() {
			return new DateTimeZone( 'UTC' );
		}
	}
	if ( ! function_exists( 'data_machine_events_get_venue_data' ) ) {
		function data_machine_events_get_venue_data( int $term_id ): ?array {
			return array( 'timezone' => $GLOBALS['venue_door_test']['venue_tz'] ?? '' );
		}
	}
	if ( ! function_exists( 'extrachill_events_perk_enabled' ) ) {
		function extrachill_events_perk_enabled( $id ) {
			return ! empty( $GLOBALS['venue_door_test']['shows'][ (int) $id ]['perk'] );
		}
	}
	if ( ! function_exists( 'extrachill_events_get_perk_text' ) ) {
		function extrachill_events_get_perk_text( $id ) {
			return '';
		}
	}
	if ( ! function_exists( 'extrachill_events_get_guest_list_counts' ) ) {
		function extrachill_events_get_guest_list_counts( $id ) {
			return array();
		}
	}
	if ( ! function_exists( 'extrachill_events_has_guest_list_page' ) ) {
		function extrachill_events_has_guest_list_page( $id ) {
			return extrachill_events_perk_enabled( $id );
		}
	}
	if ( ! function_exists( 'extrachill_events_guest_list_url' ) ) {
		function extrachill_events_guest_list_url( int $event_id ): string {
			return 'https://events.test/events/' . $GLOBALS['venue_door_test']['shows'][ $event_id ]['slug'] . '/guest-list/';
		}
	}
	if ( ! function_exists( 'ec_users_get_event_attendees_full' ) ) {
		function ec_users_get_event_attendees_full( $id ) {
			// An RSVP with no pass is not on the check-in list.
			return array(
				array(
					'user_id'      => 99,
					'display_name' => 'Going, no pass',
					'marked_at'    => '',
				),
			);
		}
	}
	if ( ! function_exists( 'mysql2date' ) ) {
		function mysql2date( $format, $date ) {
			return $date;
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $key, $default_value = false ) {
			return 'Y-m-d';
		}
	}
	if ( ! function_exists( 'extrachill_events_door_list_guest_rows' ) ) {
		function extrachill_events_door_list_guest_rows( $event_id, $event_guests = true ): array {
			$rows = array();
			foreach ( $GLOBALS['venue_door_test']['shows'][ (int) $event_id ]['guests'] ?? array() as $index => $status ) {
				$rows[] = array(
					'pass_id'    => $index + 1,
					'code'       => 'CODE' . $index,
					'guest_name' => 'Guest ' . $index,
					'label'      => 'Guest ' . $index,
					'status'     => $status,
				);
			}
			return $rows;
		}
	}

	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/event-management-authority.php';
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-pass-integration.php';
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-door.php';
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/owner-guest-list.php';
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/venue-door-shows.php';
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/RsvpPassAbilities.php';

	/** The Door tab ability. */
	final class VenueDoorShowsAbilityTest extends BookingTestCase {
		/** @var RsvpPassAbilities */
		private $ability;

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['wpdb']            = new Venue_Door_Test_Wpdb();
			$GLOBALS['venue_door_test'] = array(
				'user'     => 5,
				'members'  => array( 2 => array( 5 ) ),
				'venue_tz' => 'America/New_York',
				'shows'    => array(),
			);
			$this->ability              = new RsvpPassAbilities();
			$this->ability->register();
		}

		/**
		 * Register a show.
		 *
		 * @param int         $id    Event ID.
		 * @param string      $start Wall-clock start.
		 * @param string|null $end   Wall-clock end.
		 * @param array       $extra Overrides.
		 */
		private function show( int $id, string $start, ?string $end = null, array $extra = array() ): void {
			$GLOBALS['venue_door_test']['shows'][ $id ] = $extra + array(
				'title'  => 'Show ' . $id,
				'slug'   => 'show-' . $id,
				'venue'  => 2,
				'status' => 'publish',
				'start'  => $start,
				'end'    => $end,
				'perk'   => true,
				'guests' => array(),
			);
		}

		/**
		 * Run the ability at a venue-local moment.
		 *
		 * @param string $local_now Wall-clock time in America/New_York.
		 * @return array
		 */
		private function run_at( string $local_now ): array {
			$now = ( new DateTimeImmutable( $local_now, new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
			add_filter(
				'extrachill_events_venue_door_now',
				static function () use ( $now ) {
					return $now;
				}
			);
			return $this->ability->list_venue_door_shows( array( 'venue_id' => 2 ) );
		}

		/** @return int[] */
		private function ids( array $result ): array {
			return array_column( $result['shows'], 'event_id' );
		}

		public function test_registered_beside_door_abilities_for_rest(): void {
			$definition = $GLOBALS['venue_door_test']['abilities']['extrachill/list-venue-door-shows'];
			$this->assertTrue( $definition['meta']['show_in_rest'] );
			$this->assertTrue( $definition['meta']['annotations']['readonly'] );
			$this->assertSame( array( $this->ability, 'can_work_venue_door' ), $definition['permission_callback'] );
			$this->assertSame( array( 'venue_id' ), $definition['input_schema']['required'] );
		}

		public function test_venue_member_and_admin_allowed(): void {
			$this->assertTrue( $this->ability->can_work_venue_door( array( 'venue_id' => 2 ) ) );
			$GLOBALS['venue_door_test']['user'] = 1;
			$this->assertTrue( $this->ability->can_work_venue_door( array( 'venue_id' => 2 ) ) );
		}

		public function test_non_member_denied(): void {
			$GLOBALS['venue_door_test']['user'] = 6;
			$result                             = $this->ability->can_work_venue_door( array( 'venue_id' => 2 ) );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'venue_door_forbidden', $result->get_error_code() );
			$this->assertSame( 403, $result->get_error_data()['status'] );

			// A member of one venue cannot read another venue's door.
			$GLOBALS['venue_door_test']['user'] = 5;
			$other                              = $this->ability->can_work_venue_door( array( 'venue_id' => 3 ) );
			$this->assertInstanceOf( WP_Error::class, $other );
			$this->assertSame( 403, $other->get_error_data()['status'] );

			$GLOBALS['venue_door_test']['user'] = 0;
			$this->assertInstanceOf( WP_Error::class, $this->ability->can_work_venue_door( array( 'venue_id' => 2 ) ) );
		}

		public function test_unknown_venue_not_found(): void {
			$result = $this->ability->can_work_venue_door( array( 'venue_id' => 404 ) );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 404, $result->get_error_data()['status'] );
		}

		public function test_window_is_today_through_fourteen_days_in_venue_time(): void {
			$this->show( 10, '2027-01-13 20:00:00' ); // Yesterday.
			$this->show( 11, '2027-01-14 20:00:00' ); // Tonight.
			$this->show( 12, '2027-01-28 21:00:00' ); // Today + 14.
			$this->show( 13, '2027-01-29 19:00:00' ); // Today + 15.
			$this->show( 14, '2027-01-20 20:00:00' );
			$this->show( 15, '2027-01-16 20:00:00', null, array( 'status' => 'draft' ) );
			$this->show( 16, '2027-01-16 20:00:00', null, array( 'venue' => 3 ) );

			// 11:30 PM in New York is already Jan 15 in UTC (the site
			// timezone here): tonight's show must still count as today.
			$result = $this->run_at( '2027-01-14 23:30:00' );

			$this->assertSame( array( 11, 14, 12 ), $this->ids( $result ) );
			$this->assertSame( '2027-01-14', $result['today'] );
			$this->assertSame( 'America/New_York', $result['timezone'] );
			$this->assertTrue( $result['shows'][0]['is_today'] );
			$this->assertFalse( $result['shows'][1]['is_today'] );
			$this->assertSame( '2027-01-14', $result['shows'][0]['start_date'] );
			$this->assertSame( '20:00', $result['shows'][0]['start_time'] );
		}

		public function test_falls_back_to_site_timezone(): void {
			$GLOBALS['venue_door_test']['venue_tz'] = '';
			$this->show( 11, '2027-01-14 20:00:00' );
			$this->show( 12, '2027-01-15 20:00:00' );

			// 2027-01-14 23:30 New York is 2027-01-15 04:30 UTC.
			$result = $this->run_at( '2027-01-14 23:30:00' );

			$this->assertSame( 'UTC', $result['timezone'] );
			$this->assertSame( '2027-01-15', $result['today'] );
			$this->assertSame( array( 12 ), $this->ids( $result ) );
		}

		public function test_show_that_started_before_midnight_stays_listed(): void {
			$this->show( 20, '2027-01-14 22:00:00', '2027-01-15 02:00:00' ); // Running past midnight.
			$this->show( 21, '2027-01-14 21:00:00' ); // No end stored, started 4 hours ago.
			$this->show( 22, '2027-01-14 13:00:00' ); // Matinee, long over.
			$this->show( 23, '2027-01-14 18:00:00', '2027-01-14 23:00:00' ); // Ended before midnight.
			$this->show( 24, '2027-01-15 20:00:00' ); // Tonight.

			$result = $this->run_at( '2027-01-15 01:00:00' );

			$this->assertSame( array( 21, 20, 24 ), $this->ids( $result ) );
			foreach ( $result['shows'] as $show ) {
				$this->assertTrue( $show['is_today'], 'Show ' . $show['event_id'] . ' is tonight' );
			}
		}

		public function test_rows_carry_counts_and_host_screen_link(): void {
			$this->show( 564326, '2027-01-14 20:00:00', null, array( 'title' => 'SUSTO &amp; Friends', 'slug' => 'susto', 'guests' => array( 'active', 'redeemed', 'redeemed', 'revoked' ) ) );
			$this->show( 31, '2027-01-15 20:00:00', null, array( 'perk' => false ) );

			$result = $this->run_at( '2027-01-14 19:00:00' );
			$susto  = $result['shows'][0];
			$off    = $result['shows'][1];

			$this->assertSame( 564326, $susto['event_id'] );
			$this->assertSame( 'SUSTO & Friends', $susto['title'] );
			$this->assertSame( 3, $susto['on_list'] );
			$this->assertSame( 2, $susto['checked_in'] );
			$this->assertTrue( $susto['guest_list_enabled'] );
			$this->assertSame( '', $susto['door_time'] );
			$this->assertSame( 'https://events.test/events/susto/guest-list/', $susto['door_url'] );

			// Guest list off: still listed, still links to the host screen.
			$this->assertFalse( $off['guest_list_enabled'] );
			$this->assertSame( 0, $off['on_list'] );
			$this->assertSame( 0, $off['checked_in'] );
			$this->assertSame( 'https://events.test/events/show-31/guest-list/', $off['door_url'] );
		}

		public function test_counts_match_the_door_list_ability(): void {
			$this->show( 40, '2027-01-14 20:00:00', null, array( 'guests' => array( 'active', 'redeemed' ) ) );
			$result = $this->run_at( '2027-01-14 19:00:00' );
			$door   = $this->ability->get_event_door_list( array( 'event_id' => 40 ) );

			$this->assertSame( $door['total'], $result['shows'][0]['on_list'] );
			$this->assertSame( $door['checked_in'], $result['shows'][0]['checked_in'] );
		}

		public function test_owner_list_door_lookup_uses_shared_window_helper(): void {
			$this->show( 50, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
			$this->assertSame( array( 50 ), extrachill_events_owner_list_door_event_ids( 'venue', 2 ) );
			$this->assertSame( 10, $GLOBALS['wpdb']->last_args[5] );
		}
	}
}
