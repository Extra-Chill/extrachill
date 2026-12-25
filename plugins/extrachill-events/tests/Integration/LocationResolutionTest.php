<?php
/**
 * Canonical venue-city location resolution on the Events site.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/** Resolves venue cities against a stored location tree with cities that share a name. */
final class LocationResolutionTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var array<string,int> Location term IDs by slug. */
	private array $places = array();

	/** Venue in Wilmington, NC. */
	private int $venue;

	/** Event at the venue, filed under Wilmington, NC. */
	private int $event;

	public function set_up(): void {
		$this->enter_events_site();
		foreach (
			array(
				array( 'usa', 'USA', '' ),
				array( 'north-carolina', 'North Carolina', 'usa' ),
				array( 'delaware', 'Delaware', 'usa' ),
				array( 'south-carolina', 'South Carolina', 'usa' ),
				array( 'canada', 'Canada', '' ),
				array( 'ontario', 'Ontario', 'canada' ),
				array( 'quebec', 'Quebec', 'canada' ),
				array( 'united-kingdom', 'United Kingdom', '' ),
				array( 'england', 'England', 'united-kingdom' ),
				array( 'wilmington-nc', 'Wilmington', 'north-carolina' ),
				array( 'wilmington-de', 'Wilmington', 'delaware' ),
				array( 'london-on', 'London', 'ontario' ),
				array( 'london-uk', 'London', 'england' ),
				array( 'oxford-uk', 'Oxford', 'england' ),
				array( 'charleston-sc', 'Charleston', 'south-carolina' ),
				array( 'montreal-qc', 'Montreal', 'quebec' ),
				array( 'toronto-on', 'Toronto', 'ontario' ),
			) as list( $slug, $name, $parent_slug )
		) {
			$this->places[ $slug ] = self::factory()->term->create(
				array(
					'taxonomy' => 'location',
					'name'     => $name,
					'slug'     => $slug,
					'parent'   => $this->places[ $parent_slug ] ?? 0,
				)
			);
		}
		extrachill_events_get_location_terms_by_name( true );

		$this->venue = $this->create_term( 'venue', 'Resolution Venue' );
		$this->move_venue( 'NC' );
		update_term_meta( $this->venue, '_venue_zip', '28401' );
		$this->event = $this->create_event(
			array(),
			'',
			array(
				'venue'    => $this->venue,
				'location' => $this->places['wilmington-nc'],
			)
		);
	}

	public function tear_down(): void {
		$this->leave_events_site();
		extrachill_events_get_location_terms_by_name( true );
	}

	/** Put the venue in the Wilmington of a state, or of no known state. */
	private function move_venue( string $state ): void {
		update_term_meta( $this->venue, '_venue_city', 'Wilmington' );
		update_term_meta( $this->venue, '_venue_state', $state );
		update_term_meta( $this->venue, '_venue_country', 'US' );
	}

	/**
	 * Venue addresses and the city each belongs to.
	 *
	 * @return array<string,array{string,string,string,?string}>
	 */
	public static function addresses(): array {
		return array(
			'state abbreviation selects North Carolina'  => array( 'Wilmington', 'NC', 'US', 'wilmington-nc' ),
			'full state name selects North Carolina'     => array( 'Wilmington', 'North Carolina', 'United States', 'wilmington-nc' ),
			'Delaware remains independently resolvable'  => array( 'Wilmington', 'DE', 'USA', 'wilmington-de' ),
			'country alone leaves duplicate US cities unresolved' => array( 'Wilmington', '', 'US', null ),
			'conflicting state fails safely'             => array( 'Wilmington', 'PA', 'US', null ),
			'country context selects Canada hierarchy'   => array( 'London', '', 'Canada', 'london-on' ),
			'country code selects United Kingdom hierarchy' => array( 'London', '', 'GB', 'london-uk' ),
			'sole city match rejects conflicting hierarchy' => array( 'Oxford', 'Mississippi', 'US', null ),
			'Charleston resolves through South Carolina hierarchy' => array( 'Charleston', 'SC', 'US', 'charleston-sc' ),
			'Montreal resolves through Quebec hierarchy' => array( 'Montreal', 'QC', 'CA', 'montreal-qc' ),
			'Toronto resolves through Ontario hierarchy' => array( 'Toronto', 'ON', 'CA', 'toronto-on' ),
		);
	}

	/** @dataProvider addresses */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'addresses' )]
	public function test_venue_city_resolves_within_its_hierarchy( string $city, string $state, string $country, ?string $expected ): void {
		$resolved = extrachill_events_resolve_location_term_for_venue_city( $city, $state, '', $country );
		$this->assertSame( $expected, $resolved?->slug );
	}

	public function test_only_the_delaware_wilmington_rolls_up_to_philadelphia(): void {
		$this->assertSame( 'philadelphia', extrachill_events_get_market_slug_for_venue( 'Wilmington', 'DE', '', 'US' ) );
		$this->assertNull( extrachill_events_get_market_slug_for_venue( 'Wilmington', 'NC', '', 'US' ) );
	}

	public function test_an_already_correct_location_is_not_rewritten(): void {
		$writes = array();
		add_action(
			'set_object_terms',
			static function ( $post_id, $terms, $tt_ids, $taxonomy ) use ( &$writes ): void {
				if ( 'location' === $taxonomy ) {
					$writes[] = $terms;
				}
			},
			10,
			4
		);
		do_action( 'datamachine_event_taxonomy_processed', $this->event );
		$this->assertSame( array(), $writes );

		// The same hook does correct a wrong city, so silence above means it ran and agreed.
		wp_set_object_terms( $this->event, $this->places['wilmington-de'], 'location' );
		do_action( 'datamachine_event_taxonomy_processed', $this->event );
		$this->assertSame( array( $this->places['wilmington-nc'] ), wp_get_object_terms( $this->event, 'location', array( 'fields' => 'ids' ) ) );
	}

	public function test_ai_decided_location_resolves_to_the_existing_city(): void {
		$this->assertSame(
			(string) $this->places['wilmington-nc'],
			apply_filters( 'datamachine_taxonomy_assign_value', 'Wilmington, NC', 'location', $this->event )
		);
	}

	public function test_missing_city_is_created_from_the_venue_and_not_from_ai_text(): void {
		$this->move_venue( 'PA' );
		$city = get_term( (int) apply_filters( 'datamachine_taxonomy_assign_value', 'Wilmington, PA', 'location', $this->event ), 'location' );
		$this->assertInstanceOf( WP_Term::class, $city );
		$this->assertSame( 'Wilmington', $city->name );
		$this->assertSame( 'Pennsylvania', get_term( $city->parent, 'location' )->name );
	}

	public function test_ambiguous_city_does_not_fall_back_to_the_flow_location(): void {
		$this->move_venue( '' );
		$flow = $this->create_flow(
			$this->create_pipeline( 'Wilmington shows' ),
			array(
				'upsert' => array(
					'step_type'       => 'upsert',
					'handler_slugs'   => array( 'upsert_event' ),
					'handler_configs' => array( 'upsert_event' => array( 'taxonomy_location_selection' => $this->places['wilmington-de'] ) ),
				),
			)
		);
		update_post_meta( $this->event, '_datamachine_post_flow_id', $flow );
		wp_set_current_user( $this->create_user( 'administrator' ) );

		foreach ( array( false, true ) as $apply ) {
			$report = wp_get_ability( 'extrachill/reconcile-event-locations' )->execute(
				array(
					'apply'    => $apply,
					'post_ids' => array( $this->event ),
				)
			);
			$this->assertNotWPError( $report );
			$result = $report['results'][0];
			$this->assertSame( array( 'unresolved', 'ambiguous_location_hierarchy', '' ), array( $result['status'], $result['reason'], $result['expected_location'] ) );
			$this->assertSame( 'Wilmington', $result['flow_config_location'], 'The flow does name a location to fall back to.' );
		}
		$this->assertSame( array( $this->places['wilmington-nc'] ), wp_get_object_terms( $this->event, 'location', array( 'fields' => 'ids' ) ) );
	}
}
