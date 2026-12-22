<?php
/**
 * Behavioral tests for extrachill/uncovered-venues (extrachill#2429).
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachine\Core\Database\Jobs\Jobs;
use ExtraChillEvents\Abilities\UncoveredVenuesAbilities;
use ExtraChillEvents\Core\ArtistUrlSubmissionsTable;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * @covers \ExtraChillEvents\Abilities\UncoveredVenuesAbilities
 */
final class UncoveredVenuesAbilitiesTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,int> Location term IDs by slug. */
	private array $locations;
	private int $pipeline_id;

	/** Run the report as an administrator over a small location tree. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$state           = $this->create_term( 'location', 'South Carolina' );
		$charleston      = $this->create_term( 'location', 'Charleston', $state );
		$this->locations = array(
			'south-carolina' => $state,
			'charleston'     => $charleston,
			'mount-pleasant' => $this->create_term( 'location', 'Mount Pleasant', $charleston ),
			'austin'         => $this->create_term( 'location', 'Austin' ),
		);
		$this->pipeline_id = $this->create_pipeline( 'Charleston Events' );
	}

	/** Create upcoming published events at a venue, optionally stamped with their producing flow. */
	private function add_events( int $venue_id, int $count, int $flow_id = 0, bool $manual = false, string $location = 'charleston', string $post_date = '' ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			$event_id = $this->create_event(
				$post_date ? array( 'post_date' => $post_date ) : array(),
				"+{$i} days",
				array(
					'venue'    => $venue_id,
					'location' => $this->locations[ $location ],
				)
			);
			if ( $flow_id ) {
				update_post_meta( $event_id, '_datamachine_post_flow_id', $flow_id );
			}
			if ( $manual ) {
				update_post_meta( $event_id, '_datamachine_event_source', 'manual_entry' );
			}
		}
	}

	/** Create a venue with optional profile meta. */
	private function venue( string $name, array $meta = array() ): int {
		$venue_id = $this->create_term( 'venue', $name );
		foreach ( $meta as $key => $value ) {
			update_term_meta( $venue_id, $key, $value );
		}
		return $venue_id;
	}

	/** Create a flow importing with one handler. */
	private function import_flow( string $handler, array $config, array $scheduling = array( 'interval' => 'daily' ) ): int {
		return $this->create_flow(
			$this->pipeline_id,
			array(
				's1' => array(
					'step_type'       => 'event_import',
					'handler_configs' => array( $handler => $config ),
				),
			),
			$scheduling
		);
	}

	private function run_report( array $input = array() ) {
		return wp_get_ability( UncoveredVenuesAbilities::ABILITY )->execute( $input );
	}

	private static function venues_by_id( array $result ): array {
		return array_column( $result['venues'], null, 'term_id' );
	}

	public function test_read_only_ability_requires_manage_options(): void {
		$ability = wp_get_ability( UncoveredVenuesAbilities::ABILITY );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		$this->assertTrue( $ability->check_permissions( array() ) );

		wp_set_current_user( $this->create_user( 'editor' ) );
		$this->assertFalse( $ability->check_permissions( array() ) );
	}

	public function test_scheduled_flow_that_produced_an_event_covers_the_venue(): void {
		$flow_id = $this->import_flow( 'universal_web_scraper', array() );
		$this->add_events( $this->venue( 'Pour House' ), 5, $flow_id );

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
		$venue_id = $this->venue( 'Hed Hi Studio' );
		$this->add_events( $venue_id, 3, 0, true );
		// Instagram source submission binding (no venue in flow config).
		$flow_id = $this->import_flow( 'instagram_account', array( 'username' => 'hedhi' ) );
		$url     = 'https://www.instagram.com/hedhi/';
		$row     = array(
			'url'             => $url,
			'url_hash'        => ArtistUrlSubmissionsTable::url_hash( $url ),
			'entity_taxonomy' => 'venue',
			'entity_term_id'  => $venue_id,
			'flow_id'         => $flow_id,
		);
		$submission_id = ArtistUrlSubmissionsTable::insert( $row );
		$this->assertSame( 1, $this->run_report()['totals']['uncovered'], 'An unapproved submission does not bind its flow.' );

		ArtistUrlSubmissionsTable::update( $submission_id, array( 'status' => ArtistUrlSubmissionsTable::STATUS_APPROVED ) );
		$result = $this->run_report();

		$this->assertSame( array(), $result['venues'] );
		$this->assertSame( 1, $result['totals']['covered'] );
	}

	public function test_add_venue_flow_config_binding_covers_the_venue(): void {
		$venue_id = $this->venue( 'Music Farm' );
		$this->add_events( $venue_id, 2, 0, true );
		$this->import_flow( 'universal_web_scraper', array( 'venue' => $venue_id ) );

		$this->assertSame( array(), $this->run_report()['venues'] );
	}

	public function test_instagram_username_matching_venue_meta_binds_the_flow(): void {
		$venue_id = $this->venue( 'Paddock & Whisky', array( '_venue_instagram' => 'https://instagram.com/PaddockWhisky/' ) );
		$this->add_events( $venue_id, 2, 0, true );
		$this->assertSame( 'Paddock & Whisky', $this->run_report()['venues'][0]['name'] );

		$this->import_flow( 'instagram_account', array( 'username' => '@paddockwhisky' ) );

		$this->assertSame( array(), $this->run_report()['venues'] );
	}

	public function test_venue_with_only_manual_events_is_uncovered_no_flow(): void {
		$venue_id = $this->venue(
			'Scottish Rite Auditorium',
			array(
				'_venue_city'      => 'Charleston',
				'_venue_state'     => 'SC',
				'_venue_instagram' => 'scottishrite',
				'_venue_website'   => 'https://scottishrite.example',
			)
		);
		$this->add_events( $venue_id, 2 );
		// Flow-stamped but manually sourced: never counts toward coverage.
		$this->add_events( $venue_id, 1, $this->import_flow( 'universal_web_scraper', array() ), true );

		$result = $this->run_report();

		$this->assertCount( 1, $result['venues'] );
		$venue = $result['venues'][0];
		$this->assertSame( $venue_id, $venue['term_id'] );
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
		$paused_room = $this->venue( 'Paused Room' );
		$manual_room = $this->venue( 'Manual Room' );
		$paused_flow = $this->import_flow(
			'universal_web_scraper',
			array(),
			array(
				'interval' => 'daily',
				'paused'   => true,
			)
		);
		$manual_flow = $this->import_flow( 'universal_web_scraper', array( 'venue' => $manual_room ), array( 'interval' => 'manual' ) );
		$imported    = current_datetime()->modify( '-20 days' )->format( 'Y-m-d' ) . ' 09:00:00';
		$this->add_events( $paused_room, 4, $paused_flow, false, 'charleston', $imported );
		$this->add_events( $manual_room, 2, 0, true );

		$venues = self::venues_by_id( $this->run_report() );

		$this->assertSame( 'flow_inactive', $venues[ $paused_room ]['status'] );
		$this->assertSame( array( $paused_flow ), $venues[ $paused_room ]['flow_ids'] );
		$this->assertSame( $imported, $venues[ $paused_room ]['latest_automated_import'] );
		$this->assertSame( 0, $venues[ $paused_room ]['manual_upcoming_count'] );
		$this->assertSame( 'flow_inactive', $venues[ $manual_room ]['status'] );
		$this->assertSame( array( $manual_flow ), $venues[ $manual_room ]['flow_ids'] );
	}

	public function test_bound_flow_running_past_grace_without_yield_is_zero_yield(): void {
		global $wpdb;
		$venue_id = $this->venue( 'Quiet Bar' );
		$this->add_events( $venue_id, 2, 0, true );
		$flow_id = $this->import_flow( 'universal_web_scraper', array( 'venue' => $venue_id ) );
		$job_id  = ( new Jobs() )->create_job(
			array(
				'pipeline_id' => $this->pipeline_id,
				'flow_id'     => $flow_id,
			)
		);
		$this->assertIsInt( $job_id );
		$this->assertSame( array(), $this->run_report()['venues'], 'A flow still inside its grace period covers the venue.' );

		$wpdb->update( $wpdb->prefix . 'datamachine_jobs', array( 'created_at' => current_datetime()->modify( '-30 days' )->format( 'Y-m-d H:i:s' ) ), array( 'job_id' => $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Age the run past the grace period.
		$result = $this->run_report();

		$this->assertSame( 'flow_zero_yield', $result['venues'][0]['status'] );
		$this->assertSame( array( $flow_id ), $result['venues'][0]['flow_ids'] );
	}

	public function test_location_filter_includes_descendant_locations(): void {
		$charleston = $this->venue( 'Charleston Room' );
		$pleasant   = $this->venue( 'Mount Pleasant Room' );
		$austin     = $this->venue( 'Austin Room' );
		$this->add_events( $charleston, 1, 0, true );
		$this->add_events( $pleasant, 2, 0, true, 'mount-pleasant' );
		$this->add_events( $austin, 5, 0, true, 'austin' );
		$city_ids = array( $this->locations['charleston'], $this->locations['mount-pleasant'] );

		foreach ( array( 'charleston', 'Charleston', $city_ids[0], (string) $city_ids[0] ) as $location ) {
			$result = $this->run_report( array( 'location' => $location ) );
			$this->assertSame( $city_ids, $result['location']['location_ids'] );
			$this->assertSame( array( $pleasant, $charleston ), array_column( $result['venues'], 'term_id' ), 'sorted by manual_upcoming_count desc' );
			$this->assertSame( 2, $result['totals']['venues_with_upcoming'] );
		}

		$state = $this->run_report( array( 'location' => 'south-carolina' ) );
		$this->assertSame( array( $this->locations['south-carolina'], ...$city_ids ), $state['location']['location_ids'] );

		$network = $this->run_report();
		$this->assertNull( $network['location'] );
		$this->assertSame( array( $austin, $pleasant, $charleston ), array_column( $network['venues'], 'term_id' ) );

		$missing = $this->run_report( array( 'location' => 'atlantis' ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'location_not_found', $missing->get_error_code() );
	}

	public function test_min_upcoming_and_pagination(): void {
		$this->add_events( $this->venue( 'A' ), 1, 0, true );
		$this->add_events( $this->venue( 'B' ), 3, 0, true );
		$third = $this->venue( 'C' );
		$this->add_events( $third, 2, 0, true );

		$result = $this->run_report(
			array(
				'min_upcoming' => 2,
				'limit'        => 1,
				'offset'       => 1,
			)
		);

		$this->assertSame( 2, $result['totals']['venues_with_upcoming'] );
		$this->assertSame( array( $third ), array_column( $result['venues'], 'term_id' ) );
		$this->assertFalse( $result['has_more'] );
	}

	public function test_state_and_country_filters_match_abbreviations_and_names(): void {
		$this->assertSame( array( 'us', 'usa', 'united states', 'united states of america' ), UncoveredVenuesAbilities::countryVariants( 'United States' ) );
		$this->assertSame( array( 'sc', 'south carolina' ), UncoveredVenuesAbilities::stateVariants( 'SC' ) );

		$matching = array();
		foreach (
			array(
				array( 'Abbreviated', 'SC', 'US' ),
				array( 'Spelled out', 'South Carolina', 'United States' ),
				array( 'Other state', 'GA', 'US' ),
				array( 'Other country', 'SC', 'Canada' ),
			) as $index => list( $name, $state, $country )
		) {
			$venue_id = $this->venue(
				$name,
				array(
					'_venue_state'   => $state,
					'_venue_country' => $country,
				)
			);
			$this->add_events( $venue_id, 1, 0, true );
			if ( $index < 2 ) {
				$matching[] = $venue_id;
			}
		}

		foreach ( array( array( 'SC', 'US' ), array( 'South Carolina', 'usa' ) ) as list( $state, $country ) ) {
			$result = $this->run_report(
				array(
					'state'   => $state,
					'country' => $country,
				)
			);
			$this->assertSame( $matching, array_column( $result['venues'], 'term_id' ) );
		}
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
