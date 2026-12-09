<?php
/**
 * Behavioral tests for extrachill/uncovered-venues (extrachill#2429).
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,Generic.CodeAnalysis.UnusedFunctionParameter -- Isolated pure-unit fixtures declare WordPress doubles.

use ExtraChillEvents\Abilities\UncoveredVenuesAbilities;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'WP_Term' ) ) {
	/** Minimal term double. */
	class WP_Term {
		/** @var int */
		public $term_id;
		/** @var string */
		public $name;
		/** @var string */
		public $slug;
		/** @var int */
		public $parent;

		public function __construct( int $term_id, string $name, string $slug, int $parent = 0 ) {
			$this->term_id = $term_id;
			$this->name    = $name;
			$this->slug    = $slug;
			$this->parent  = $parent;
		}
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return in_array( $capability, $GLOBALS['uncovered_venues_test']['caps'] ?? array(), true );
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args ) {
		$GLOBALS['uncovered_venues_registered'][ $name ] = $args;
	}
}

if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $id, $key, $single = false ) {
		return $GLOBALS['uncovered_venues_test']['meta'][ $id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		return $GLOBALS['uncovered_venues_test']['locations'][ (int) $term_id ] ?? null;
	}
}

if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( $GLOBALS['uncovered_venues_test']['locations'] ?? array() as $term ) {
			if ( ( 'slug' === $field && $term->slug === $value ) || ( 'name' === $field && 0 === strcasecmp( $term->name, (string) $value ) ) ) {
				return $term;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'get_term_children' ) ) {
	function get_term_children( $term_id, $taxonomy ) {
		$out = array();
		foreach ( $GLOBALS['uncovered_venues_test']['locations'] ?? array() as $term ) {
			if ( (int) $term->parent === (int) $term_id ) {
				$out[] = $term->term_id;
				$out   = array_merge( $out, get_term_children( $term->term_id, $taxonomy ) );
			}
		}
		return $out;
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/UncoveredVenuesAbilities.php';

/**
 * In-memory wpdb returning pre-aggregated event rows. Each event row carries a
 * `_location_id`; the double honours the query's location IN (...) clause so
 * tests observe which location IDs the ability resolved.
 */
final class UncoveredVenuesTestWpdb {
	/** @var string */
	public $prefix = 'wp_';
	/** @var string */
	public $base_prefix = 'wp_';
	/** @var string */
	public $posts = 'wp_posts';
	/** @var string */
	public $postmeta = 'wp_postmeta';
	/** @var string */
	public $terms = 'wp_terms';
	/** @var string */
	public $term_taxonomy = 'wp_term_taxonomy';
	/** @var string */
	public $term_relationships = 'wp_term_relationships';
	/** @var string */
	public $termmeta = 'wp_termmeta';
	/** @var array[] */
	public $events = array();
	/** @var array[] */
	public $flows = array();
	/** @var array[] */
	public $submissions = array();
	/** @var array<int,string> */
	public $first_runs = array();
	/** @var string[] */
	public $queries = array();

	public function prepare( $query, ...$args ) {
		$query = str_replace( '%%', '%', $query );
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 );
		}
		return $query;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		return 0 === strpos( $query, 'SHOW TABLES' ) ? 'wp_artist_url_submissions' : null;
	}

	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'datamachine_event_dates' ) ) {
			$rows = $this->events;
			if ( preg_match( '/ltt\.term_id IN \(([\d,]+)\)/', $query, $m ) ) {
				$ids  = array_map( 'intval', explode( ',', $m[1] ) );
				$rows = array_filter( $rows, static fn( $r ) => in_array( (int) $r['_location_id'], $ids, true ) );
			}
			return array_values( $rows );
		}
		if ( false !== strpos( $query, 'datamachine_flows' ) ) {
			return $this->flows;
		}
		if ( false !== strpos( $query, 'artist_url_submissions' ) ) {
			return $this->submissions;
		}
		if ( false !== strpos( $query, 'datamachine_jobs' ) ) {
			$rows = array();
			foreach ( $this->first_runs as $flow_id => $first_run ) {
				if ( false !== strpos( $query, "'" . $flow_id . "'" ) ) {
					$rows[] = array(
						'flow_id'   => (string) $flow_id,
						'first_run' => $first_run,
					);
				}
			}
			return $rows;
		}
		return array();
	}
}

/**
 * @covers \ExtraChillEvents\Abilities\UncoveredVenuesAbilities
 */
final class UncoveredVenuesAbilitiesTest extends TestCase {

	private const NOW = 1797000000; // 2026-12-11 14:40 site-local.

	/** @var UncoveredVenuesTestWpdb */
	private $db;

	protected function setUp(): void {
		$GLOBALS['uncovered_venues_test'] = array(
			'caps'      => array(),
			'meta'      => array(),
			'locations' => array(
				10 => new WP_Term( 10, 'South Carolina', 'south-carolina' ),
				11 => new WP_Term( 11, 'Charleston', 'charleston', 10 ),
				12 => new WP_Term( 12, 'Mount Pleasant', 'mount-pleasant', 11 ),
				20 => new WP_Term( 20, 'Austin', 'austin' ),
			),
		);
		$this->db                         = new UncoveredVenuesTestWpdb();
	}

	private static function event( int $venue_id, string $name, int $flow_id, int $upcoming, bool $manual = false, int $location = 11, string $latest = '2026-12-01 10:00:00' ): array {
		return array(
			'venue_id'         => (string) $venue_id,
			'venue_name'       => $name,
			'flow_id'          => (string) $flow_id,
			'manual_source'    => $manual ? '1' : '0',
			'upcoming'         => (string) $upcoming,
			'latest_post_date' => $latest,
			'_location_id'     => $location,
		);
	}

	private static function flow( int $flow_id, array $scheduling, array $config = array() ): array {
		return array(
			'flow_id'           => (string) $flow_id,
			'flow_name'         => 'Flow ' . $flow_id,
			'scheduling_config' => json_encode( $scheduling ),
			'flow_config'       => json_encode( $config ),
		);
	}

	private function run_report( array $input = array() ) {
		return ( new UncoveredVenuesAbilities( $this->db, self::NOW ) )->execute( $input );
	}

	private static function venues_by_id( array $result ): array {
		$out = array();
		foreach ( $result['venues'] as $venue ) {
			$out[ $venue['term_id'] ] = $venue;
		}
		return $out;
	}

	public function test_registers_read_only_ability_behind_manage_options(): void {
		( new UncoveredVenuesAbilities( $this->db, self::NOW ) )->registerAbilities();
		$args = $GLOBALS['uncovered_venues_registered']['extrachill/uncovered-venues'] ?? null;
		$this->assertIsArray( $args );
		$this->assertTrue( $args['meta']['annotations']['readonly'] );
		$this->assertFalse( ( $args['permission_callback'] )() );
		$GLOBALS['uncovered_venues_test']['caps'] = array( 'manage_options' );
		$this->assertTrue( ( $args['permission_callback'] )() );
	}

	public function test_scheduled_flow_that_produced_an_event_covers_the_venue(): void {
		$this->db->events = array( self::event( 1, 'Pour House', 100, 5 ) );
		$this->db->flows  = array( self::flow( 100, array( 'interval' => 'daily' ) ) );

		$result = $this->run_report();

		$this->assertSame( array(), $result['venues'] );
		$this->assertSame(
			array(
				'venues_with_upcoming' => 1,
				'uncovered'            => 0,
				'covered'              => 1,
			),
			$result['totals']
		);
	}

	public function test_freshly_bound_flow_with_no_events_covers_the_venue(): void {
		$this->db->events      = array( self::event( 2, 'Hed Hi Studio', 0, 3, true ) );
		$this->db->flows       = array(
			// Instagram source submission binding (no venue in flow config).
			self::flow( 1210, array( 'interval' => 'daily' ), array( 's1' => array( 'handler_configs' => array( 'instagram_account' => array( 'username' => 'hedhi' ) ) ) ) ),
		);
		$this->db->submissions = array(
			array(
				'entity_term_id' => '2',
				'flow_id'        => '1210',
			),
		);

		$result = $this->run_report();

		$this->assertSame( array(), $result['venues'] );
		$this->assertSame( 1, $result['totals']['covered'] );
	}

	public function test_add_venue_flow_config_binding_covers_the_venue(): void {
		$this->db->events = array( self::event( 3, 'Music Farm', 0, 2, true ) );
		$this->db->flows  = array(
			self::flow( 300, array( 'interval' => 'daily' ), array( 's1' => array( 'handler_configs' => array( 'universal_web_scraper' => array( 'venue' => 3 ) ) ) ) ),
		);

		$this->assertSame( array(), $this->run_report()['venues'] );
	}

	public function test_instagram_username_matching_venue_meta_binds_the_flow(): void {
		$GLOBALS['uncovered_venues_test']['meta'][4]['_venue_instagram'] = 'https://instagram.com/PaddockWhisky/';
		$this->db->events = array( self::event( 4, 'Paddock &amp; Whisky', 0, 2, true ) );
		$this->db->flows  = array(
			self::flow( 1209, array( 'interval' => 'daily' ), array( 's1' => array( 'handler_configs' => array( 'instagram_account' => array( 'username' => '@paddockwhisky' ) ) ) ) ),
		);

		$this->assertSame( array(), $this->run_report()['venues'] );
	}

	public function test_venue_with_only_manual_events_is_uncovered_no_flow(): void {
		$GLOBALS['uncovered_venues_test']['meta'][5] = array(
			'_venue_city'      => 'Charleston',
			'_venue_state'     => 'SC',
			'_venue_instagram' => 'scottishrite',
			'_venue_website'   => 'https://scottishrite.example',
		);
		$this->db->events                            = array(
			self::event( 5, 'Scottish Rite Auditorium', 0, 2 ),
			// Flow-stamped but manually sourced: never counts toward coverage.
			self::event( 5, 'Scottish Rite Auditorium', 100, 1, true ),
		);
		$this->db->flows                             = array( self::flow( 100, array( 'interval' => 'daily' ) ) );

		$result = $this->run_report();

		$this->assertCount( 1, $result['venues'] );
		$venue = $result['venues'][0];
		$this->assertSame( 5, $venue['term_id'] );
		$this->assertSame( 'no_flow', $venue['status'] );
		$this->assertSame( array(), $venue['flow_ids'] );
		$this->assertSame( 3, $venue['upcoming_count'] );
		$this->assertSame( 3, $venue['manual_upcoming_count'] );
		$this->assertSame( 'Charleston', $venue['city'] );
		$this->assertSame( 'SC', $venue['state'] );
		$this->assertSame( 'scottishrite', $venue['instagram'] );
		$this->assertSame( 'https://scottishrite.example', $venue['website'] );
		$this->assertNull( $venue['latest_automated_import'] );
		$this->assertSame( 1, $result['totals']['uncovered'] );
	}

	public function test_paused_or_manual_only_flows_are_flow_inactive(): void {
		$this->db->events = array(
			self::event( 6, 'Paused Room', 600, 4, false, 11, '2026-11-20 09:00:00' ),
			self::event( 7, 'Manual Room', 0, 2, true ),
		);
		$this->db->flows  = array(
			self::flow(
				600,
				array(
					'interval' => 'daily',
					'paused'   => true,
				)
			),
			self::flow( 700, array( 'interval' => 'manual' ), array( 's1' => array( 'handler_configs' => array( 'universal_web_scraper' => array( 'venue' => 7 ) ) ) ) ),
		);

		$venues = self::venues_by_id( $this->run_report() );

		$this->assertSame( 'flow_inactive', $venues[6]['status'] );
		$this->assertSame( array( 600 ), $venues[6]['flow_ids'] );
		$this->assertSame( '2026-11-20 09:00:00', $venues[6]['latest_automated_import'] );
		$this->assertSame( 0, $venues[6]['manual_upcoming_count'] );
		$this->assertSame( 'flow_inactive', $venues[7]['status'] );
		$this->assertSame( array( 700 ), $venues[7]['flow_ids'] );
	}

	public function test_bound_flow_running_past_grace_without_yield_is_zero_yield(): void {
		$this->db->events     = array( self::event( 8, 'Quiet Bar', 0, 2, true ) );
		$this->db->flows      = array(
			self::flow( 800, array( 'interval' => 'daily' ), array( 's1' => array( 'handler_configs' => array( 'universal_web_scraper' => array( 'venue' => 8 ) ) ) ) ),
		);
		$this->db->first_runs = array( 800 => '2026-10-01 00:00:00' );

		$result = $this->run_report();

		$this->assertSame( 'flow_zero_yield', $result['venues'][0]['status'] );
		$this->assertSame( array( 800 ), $result['venues'][0]['flow_ids'] );
	}

	public function test_location_filter_includes_descendant_locations(): void {
		$this->db->events = array(
			self::event( 1, 'Charleston Room', 0, 1, true, 11 ),
			self::event( 2, 'Mount Pleasant Room', 0, 2, true, 12 ),
			self::event( 3, 'Austin Room', 0, 5, true, 20 ),
		);

		foreach ( array( 'charleston', 'Charleston', 11, '11' ) as $location ) {
			$result = $this->run_report( array( 'location' => $location ) );
			$this->assertSame( array( 11, 12 ), $result['location']['location_ids'] );
			$this->assertSame( array( 2, 1 ), array_column( $result['venues'], 'term_id' ), 'sorted by manual_upcoming_count desc' );
			$this->assertSame( 2, $result['totals']['venues_with_upcoming'] );
		}

		$state = $this->run_report( array( 'location' => 'south-carolina' ) );
		$this->assertSame( array( 10, 11, 12 ), $state['location']['location_ids'] );

		$network = $this->run_report();
		$this->assertNull( $network['location'] );
		$this->assertSame( array( 3, 2, 1 ), array_column( $network['venues'], 'term_id' ) );

		$missing = $this->run_report( array( 'location' => 'atlantis' ) );
		$this->assertInstanceOf( WP_Error::class, $missing );
	}

	public function test_min_upcoming_and_pagination(): void {
		$this->db->events = array(
			self::event( 1, 'A', 0, 1, true ),
			self::event( 2, 'B', 0, 3, true ),
			self::event( 3, 'C', 0, 2, true ),
		);

		$result = $this->run_report(
			array(
				'min_upcoming' => 2,
				'limit'        => 1,
				'offset'       => 1,
			)
		);

		$this->assertSame( 2, $result['totals']['venues_with_upcoming'] );
		$this->assertSame( array( 3 ), array_column( $result['venues'], 'term_id' ) );
		$this->assertFalse( $result['has_more'] );
	}

	public function test_state_and_country_filters_match_abbreviations_and_names(): void {
		$this->assertSame( array( 'us', 'usa', 'united states', 'united states of america' ), UncoveredVenuesAbilities::countryVariants( 'United States' ) );
		$this->assertContains( 'sc', UncoveredVenuesAbilities::stateVariants( 'SC' ) );

		$this->run_report(
			array(
				'state'   => 'SC',
				'country' => 'US',
			)
		);
		$events_query = $this->db->queries[0];
		$this->assertStringContainsString( "_venue_state'", $events_query );
		$this->assertStringContainsString( "LOWER(stm.meta_value) IN ('sc'", $events_query );
		$this->assertStringContainsString( "LOWER(ctm.meta_value) IN ('us','usa','united states','united states of america')", $events_query );
		$this->assertStringContainsString( "LIKE 'manual%'", $events_query );
	}

	public function test_is_scheduled_active(): void {
		$this->assertTrue( UncoveredVenuesAbilities::isScheduledActive( array( 'interval' => 'daily' ) ) );
		$this->assertFalse( UncoveredVenuesAbilities::isScheduledActive( array( 'interval' => 'manual' ) ) );
		$this->assertFalse(
			UncoveredVenuesAbilities::isScheduledActive(
				array(
					'interval' => 'daily',
					'paused'   => true,
				)
			)
		);
		$this->assertFalse(
			UncoveredVenuesAbilities::isScheduledActive(
				array(
					'interval' => 'daily',
					'enabled'  => false,
				)
			)
		);
		$this->assertFalse( UncoveredVenuesAbilities::isScheduledActive( null ) );
	}
}
