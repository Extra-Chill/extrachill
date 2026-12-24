<?php
/**
 * The festival part of the daily lineup check, and undoing its removals.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\FestivalLineupRepair;
use DataMachineEvents\Core\FestivalTermRepair;
use ExtraChillEvents\Tests\Support\FestivalRulesFixtures;
use ExtraChill_Events_Festival_Term_Repair as Repair;

require_once dirname( __DIR__ ) . '/Support/FestivalRulesFixtures.php';

/** Ported from Data Machine Events (data-machine#4556), against the check of this plugin. */
final class FestivalTermCheckTest extends WP_UnitTestCase {
	use FestivalRulesFixtures {
		set_up as private enter_festival_site;
	}

	public function set_up(): void {
		$this->enter_festival_site();
		delete_option( EventLineupCheck::STATE_OPTION );
	}

	/** Run the daily check over everything changed so far. */
	private function run_daily_check(): array {
		return ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );
	}

	public function test_lists_derived_terms_and_removes_only_venue_prefix_rows(): void {
		$derived = $this->make_event( 'Celebrating Nancy Wilson', 'Jazz At Lincoln Center', 'Jazz' );
		$human   = $this->make_event( 'Hand Edited Show', 'Jazz At Lincoln Center', 'Jazz' );
		$split   = $this->make_event( 'Spring Gala', 'Lincoln Center', 'Jazz' );
		$venue   = $this->make_event( 'Mimi Jones Quartet', 'Blue Note Jazz Club', 'Jazz' );
		$title   = $this->make_event( 'Late Jazz Jam', 'The Royal American', 'Jazz' );
		$acronym = $this->make_event( 'Showcase', 'SXSW at Mohawk', 'SXSW' );
		$plain   = $this->make_event( 'Opening Night', 'The Royal American', 'Jazz' );
		$named   = $this->make_event( 'Set', 'Big Ears at The Bijou', 'Big Ears' );
		EventOwnership::markHumanOwned( $human, 1 );
		wp_set_object_terms( $derived, 'Richie Vitale Trio', 'artist' );

		$rows = array_column( Repair::find(), null, 'event_id' );

		$this->assertSame( 'Richie Vitale Trio', $rows[ $derived ]['artists'] );
		$expected = array(
			$derived => array( Repair::REASON_VENUE_PREFIX, true ),
			$human   => array( Repair::REASON_VENUE_PREFIX, false ),
			$split   => array( Repair::REASON_SPLIT_VENUE, false ),
			$venue   => array( Repair::REASON_VENUE_WORD, false ),
			$title   => array( Repair::REASON_TITLE_WORD, false ),
			$acronym => array( Repair::REASON_VENUE_PREFIX, false ),
		);
		foreach ( $expected as $id => $row ) {
			$this->assertSame( $row, array( $rows[ $id ]['reason'] ?? '', $rows[ $id ]['removable'] ?? null ), get_the_title( $id ) );
		}
		$this->assertArrayNotHasKey( $plain, $rows );
		$this->assertArrayNotHasKey( $named, $rows );
		$this->assertTrue( has_term( 'Jazz', 'festival', $derived ), 'Listing must not write.' );

		$applied = array(
			'removed' => 1,
			'failed'  => array(),
		);
		$this->assertSame( $applied, Repair::apply( $rows ) );
		$this->assertFalse( has_term( 'Jazz', 'festival', $derived ) );
		foreach ( array( $human, $split, $venue, $title, $plain ) as $id ) {
			$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
		}
		$this->assertTrue( has_term( 'SXSW', 'festival', $acronym ) );
	}

	public function test_filters_limit_the_scan(): void {
		$this->make_event( 'One', 'Jazz At Lincoln Center', 'Jazz' );
		$second = $this->make_event( 'Two', 'Jazz At Lincoln Center', 'Jazz' );
		$blues  = $this->make_event( 'Three', 'Blues at The Hall', 'Blues' );
		$term   = get_term_by( 'name', 'Blues', 'festival' );

		$this->assertSame( array( $second ), array_column( Repair::find( 0, array( $second ) ), 'event_id' ) );
		$this->assertSame( array( $blues ), array_column( Repair::find( (int) $term->term_id ), 'event_id' ) );
	}

	/** The daily check removes a derived term, and a restored one stays. */
	public function test_derived_festival_is_removed_and_stays_restored(): void {
		$id = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz', '06-12 20:00:00' );
		wp_set_object_terms( $id, 'Cedar Foxes', 'artist' );
		$festival = (int) get_term_by( 'name', 'Jazz', 'festival' )->term_id;

		$this->assertSame( 1, $this->run_daily_check()['terms_removed']['festival'] );
		$this->assertFalse( has_term( 'Jazz', 'festival', $id ) );
		$records = get_post_meta( $id, '_datamachine_event_festival_repair', true );
		$this->assertCount( 1, $records );
		$this->assertSame( array( 'festival_id', 'removed_at' ), array_keys( $records[0] ) );
		$this->assertSame( $festival, $records[0]['festival_id'] );

		$this->assertSame( array( $id => 'restored' ), Repair::restore( array( $id ) ) );
		$this->assertSame( array( $festival ), get_post_meta( $id, '_datamachine_event_festival_kept', true ) );
		$this->assertSame( '', get_post_meta( $id, '_datamachine_event_festival_repair', true ) );
		$this->assertSame( array( $id => 'no_record' ), Repair::restore( array( $id ) ) );

		update_post_meta( $id, EventLineupGrowth::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s', time() + 10 ) );
		$totals = $this->run_daily_check();
		$this->assertSame( array( 1, 0 ), array( $totals['checked'], $totals['terms_removed']['festival'] ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}

	/** `wp data-machine-events repair-festival-terms --restore` still undoes a removal made here. */
	public function test_data_machine_events_can_undo_a_removal(): void {
		if ( ! class_exists( FestivalTermRepair::class ) ) {
			$this->markTestSkipped( 'The restore command has moved out of Data Machine Events.' );
		}
		$id = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		$this->assertSame( 1, Repair::apply( Repair::find( 0, array( $id ) ) )['removed'] );
		$this->assertSame( array( $id => 'restored' ), FestivalTermRepair::restore( array( $id ) ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
		$this->assertFalse( Repair::find( 0, array( $id ) )[0]['removable'], 'A term a person put back is kept.' );
	}

	/** @dataProvider festivals */
	public function test_festival_flags( string $festival, array $shows, int $flagged ): void {
		foreach ( $shows as $i => $show ) {
			$id = $this->make_event( "Headliner $i", $show[1], $festival, $show[0] . ' 20:00:00' );
			wp_set_object_terms( $id, "Headliner $i", 'artist' );
		}
		$totals = $this->run_daily_check();
		$this->assertSame( count( $shows ), $totals['checked'] );
		$this->assertSame( $flagged, $totals['terms_flagged']['festival'] );
		$this->assertSame( 0, $totals['terms_removed']['festival'], 'An unclear festival is only reported.' );
	}

	/** @return array<string, array{string, array<int, array{string, string}>, int}> */
	public static function festivals(): array {
		$tour   = array();
		$series = array();
		foreach ( array( '03-01', '04-05', '05-10', '06-14', '07-19', '08-23' ) as $i => $date ) {
			$tour[]   = array( $date, "City $i Arena" );
			$series[] = array( $date, 'Corner Room' );
		}
		return array(
			'tour with a long date spread' => array( 'Open Road Tour', $tour, 0 ),
			'series at one venue'          => array( 'Corner Sessions Fest', $series, 6 ),
			'two long weekends'            => array(
				'Lake Days Fest',
				array_map( static fn( string $day ): array => array( "10-$day", 'Lake Park' ), array( '01', '02', '03', '08', '09', '10' ) ),
				0,
			),
			'named like the venue'         => array( 'Grand Festival Hall', array( array( '05-01', 'Grand Festival Hall, South Bank' ) ), 1 ),
			'venue named after festival'   => array( 'Big Lake Fest', array( array( '05-01', 'Big Lake Fest at Lake Park' ) ), 0 ),
		);
	}

	public function test_series_is_measured_per_year(): void {
		$year = (int) $this->year;
		foreach ( range( 0, 5 ) as $years ) {
			$this->year = (string) ( $year + $years );
			$this->make_event( "Headliner $years", 'Lake Park', 'Lake Days Fest', '07-01 20:00:00' );
		}
		$totals = $this->run_daily_check();
		$this->assertSame( array( 6, 0 ), array( $totals['checked'], $totals['terms_flagged']['festival'] ) );
	}

	/** A real festival protects its merged lineup; a derived term does not. */
	public function test_only_a_real_festival_protects_the_lineup(): void {
		$titled  = $this->make_event( 'Lake Days Fest', 'Lake Park' );
		$tagged  = $this->make_event( 'Maple Foxes', 'Lake Park', 'Lake Days' );
		$derived = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		$plain   = $this->make_event( 'Birch Foxes', 'Lake Park' );
		foreach ( array( $titled => 'festival', $tagged => 'festival', $derived => '', $plain => '' ) as $id => $reason ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			$this->assertSame( $reason, ( new FestivalLineupRepair() )->skip_reason( $id ), get_the_title( $id ) );
		}
	}
}
