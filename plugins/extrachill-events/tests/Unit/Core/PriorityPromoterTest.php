<?php
/**
 * Priority promoters: auto-flag hook, backfill, and abilities (#942).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\PriorityTermAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Covers the priority promoter primitive end to end on real events and terms. */
final class PriorityPromoterTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private int $house;
	private int $other;

	public function set_up(): void {
		$this->enter_events_site();
		$this->house = self::factory()->term->create(
			array(
				'taxonomy' => 'promoter',
				'name'     => 'Extra Chill',
				'slug'     => 'extra-chill',
			)
		);
		$this->other = $this->create_term( 'promoter', 'Someone Else' );
	}

	private function is_priority_event( int $post_id ): bool {
		return '1' === get_post_meta( $post_id, '_extrachill_priority_event', true );
	}

	public function test_assigning_priority_promoter_flags_event_and_busts_cache(): void {
		ec_set_priority_promoter( $this->house, true );
		$event_id = $this->create_event();
		$this->assertSame( array(), extrachill_get_priority_event_ids() );

		wp_set_object_terms( $event_id, array( $this->house ), 'promoter' );

		$this->assertTrue( $this->is_priority_event( $event_id ) );
		$this->assertSame( array( $event_id ), extrachill_get_priority_event_ids() );
	}

	public function test_non_priority_promoter_does_not_flag_event(): void {
		ec_set_priority_promoter( $this->house, true );
		$this->assertFalse( $this->is_priority_event( $this->create_event( array(), '', array( 'promoter' => $this->other ) ) ) );
	}

	public function test_hook_ignores_other_taxonomies_and_post_types(): void {
		$event_id = $this->create_event( array(), '', array( 'promoter' => $this->house ) );
		ec_set_priority_promoter( $this->house, true );
		$this->assertFalse( $this->is_priority_event( $event_id ), 'An undated event is not backfilled.' );

		wp_set_object_terms( $event_id, array( $this->create_term( 'venue', 'Some Hall' ) ), 'venue' );
		$this->assertFalse( $this->is_priority_event( $event_id ) );

		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, array( $this->house ), 'promoter' );
		$this->assertFalse( $this->is_priority_event( $post_id ) );
	}

	public function test_hook_is_noop_without_priority_promoters(): void {
		$this->assertFalse( $this->is_priority_event( $this->create_event( array(), '', array( 'promoter' => $this->house ) ) ) );
	}

	public function test_removing_promoter_preserves_existing_priority_flag(): void {
		ec_set_priority_promoter( $this->house, true );
		$event_id = $this->create_event( array(), '', array( 'promoter' => $this->house ) );
		$this->assertTrue( $this->is_priority_event( $event_id ) );

		wp_set_object_terms( $event_id, array(), 'promoter' );
		ec_set_priority_promoter( $this->house, false );

		$this->assertTrue( $this->is_priority_event( $event_id ) );
	}

	public function test_priority_promoter_ids_are_cached_and_invalidated(): void {
		$this->assertSame( array(), ec_get_priority_promoter_ids() );

		update_term_meta( $this->house, '_ec_priority_promoter', true );
		$this->assertSame( array(), ec_get_priority_promoter_ids(), 'Cached value served until invalidated.' );

		ec_set_priority_promoter( $this->house, true );
		$this->assertSame( array( $this->house ), ec_get_priority_promoter_ids() );
	}

	public function test_marking_promoter_backfills_upcoming_published_events(): void {
		$house    = array( 'promoter' => $this->house );
		$upcoming = $this->create_event( array(), '+3 days', $house );
		$flagged  = $this->create_event( array(), '+4 days', $house );
		$skipped  = array(
			'past'           => $this->create_event( array(), '-3 days', $house ),
			'draft'          => $this->create_event( array( 'post_status' => 'draft' ), '+3 days', $house ),
			'other promoter' => $this->create_event( array(), '+3 days', array( 'promoter' => $this->other ) ),
		);
		update_post_meta( $flagged, '_extrachill_priority_event', true );

		$this->assertSame( 1, ec_set_priority_promoter( $this->house, true ), 'Already-priority events are not re-counted.' );

		$this->assertTrue( $this->is_priority_event( $upcoming ) );
		$this->assertTrue( $this->is_priority_event( $flagged ) );
		foreach ( $skipped as $reason => $event_id ) {
			$this->assertFalse( $this->is_priority_event( $event_id ), $reason );
		}
	}

	public function test_remarking_existing_priority_promoter_skips_backfill(): void {
		$event_id = $this->create_event( array(), '+3 days', array( 'promoter' => $this->house ) );
		update_term_meta( $this->house, '_ec_priority_promoter', true );

		$this->assertSame( 0, ec_set_priority_promoter( $this->house, true ) );
		$this->assertFalse( $this->is_priority_event( $event_id ) );
	}

	public function test_set_priority_promoter_ability_by_slug(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->create_event( array(), '+3 days', array( 'promoter' => $this->house ) );

		$result = wp_get_ability( 'extrachill/set-priority-promoter' )->execute( array( 'promoter' => 'extra-chill' ) );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $this->house, $result['promoter']['term_id'] );
		$this->assertTrue( $result['promoter']['priority'] );
		$this->assertSame( 1, $result['events_flagged'] );
		$this->assertSame( array( $this->house ), ec_get_priority_promoter_ids() );
	}

	public function test_set_priority_promoter_ability_errors(): void {
		$abilities = new PriorityTermAbilities();

		$missing = $abilities->set_term( 'promoter', array() );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'missing_promoter', $missing->get_error_code() );

		$unknown = $abilities->set_term( 'promoter', array( 'promoter' => 'nobody' ) );
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'promoter_not_found', $unknown->get_error_code() );
	}

	public function test_list_priority_promoters_ability(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$ability = wp_get_ability( 'extrachill/list-priority-promoters' );
		$this->assertSame(
			array(
				'promoters' => array(),
				'count'     => 0,
			),
			$ability->execute( array() )
		);

		ec_set_priority_promoter( $this->house, true );
		$listed = $ability->execute( array() );

		$this->assertSame( 1, $listed['count'] );
		$this->assertSame( 'extra-chill', $listed['promoters'][0]['slug'] );
	}

	public function test_abilities_register_expected_names(): void {
		$this->assertTrue( wp_has_ability( 'extrachill/list-priority-promoters' ) );
		$ability = wp_get_ability( 'extrachill/set-priority-promoter' );
		$this->assertNotNull( $ability );
		$this->assertSame( array( 'promoter' ), $ability->get_input_schema()['required'] );
		$this->assertArrayHasKey( 'events_flagged', $ability->get_output_schema()['properties'] );
	}

	public function test_venue_family_registers_from_the_same_class(): void {
		$list = wp_get_ability( 'extrachill/list-priority-venues' );
		$set  = wp_get_ability( 'extrachill/set-priority-venue' );
		$this->assertNotNull( $list );
		$this->assertNotNull( $set );
		$this->assertSame( array( 'venue' ), $set->get_input_schema()['required'] );
		$this->assertArrayHasKey( 'venues', $list->get_output_schema()['properties'] );
		$this->assertArrayNotHasKey( 'events_flagged', $set->get_output_schema()['properties'] );
		$this->assertSame(
			array_keys( wp_get_ability( 'extrachill/set-priority-promoter' )->get_meta() ),
			array_keys( $set->get_meta() )
		);
	}

	public function test_set_priority_venue_writes_meta_without_backfill(): void {
		$venue_id = $this->create_term( 'venue', 'Priority Hall' );
		$event_id = $this->create_event( array(), '+3 days', array( 'venue' => $venue_id ) );

		$this->assertSame( 0, ec_set_priority_venue( $venue_id, true ) );
		$this->assertTrue( (bool) get_term_meta( $venue_id, '_ec_priority_venue', true ) );
		$this->assertFalse( $this->is_priority_event( $event_id ) );

		ec_set_priority_venue( $venue_id, false );
		$this->assertFalse( (bool) get_term_meta( $venue_id, '_ec_priority_venue', true ) );
	}
}
