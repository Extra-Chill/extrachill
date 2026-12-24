<?php
/**
 * The operator ability that lists, removes and restores festival terms (extrachill#3008).
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventLineupGrowth;
use ExtraChillEvents\Abilities\FestivalTermRepairAbilities;
use ExtraChillEvents\Tests\Support\FestivalRulesFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/FestivalRulesFixtures.php';

/** @covers \ExtraChillEvents\Abilities\FestivalTermRepairAbilities */
final class FestivalTermRepairAbilitiesTest extends WP_UnitTestCase {
	use FestivalRulesFixtures;

	private const RECORD = '_datamachine_event_festival_repair';
	private const KEPT   = '_datamachine_event_festival_kept';

	/** Run the registered ability, with its schemas and permission check. */
	private function repair( array $input = array() ) {
		return wp_get_ability( FestivalTermRepairAbilities::ABILITY )->execute( $input );
	}

	private function festival_id( string $name = 'Jazz' ): int {
		return (int) get_term_by( 'name', $name, 'festival' )->term_id;
	}

	public function test_ability_is_hidden_from_rest(): void {
		$this->assertFalse( wp_get_ability( FestivalTermRepairAbilities::ABILITY )->get_meta_item( 'show_in_rest' ) );
	}

	public function test_dry_run_lists_rows_and_writes_nothing(): void {
		$derived = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz', '06-12 20:00:00' );
		$unclear = $this->make_event( 'Late Jazz Jam', 'The Royal American', 'Jazz' );

		$result = $this->repair();

		$rows = array_column( $result['rows'], null, 'event_id' );
		$this->assertSame(
			array(
				'event_id'    => $derived,
				'title'       => 'Cedar Foxes',
				'date'        => $this->year . '-06-12',
				'festival_id' => $this->festival_id(),
				'festival'    => 'Jazz',
				'venue'       => 'Jazz at Cedar Hall',
				'artists'     => '',
				'reason'      => 'venue_prefix',
				'removable'   => true,
			),
			$rows[ $derived ]
		);
		$this->assertFalse( $rows[ $unclear ]['removable'] );
		$this->assertSame( array( 0, array(), array() ), array( $result['removed'], $result['failed'], $result['restored'] ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $derived ) );
		$this->assertFalse( metadata_exists( 'post', $derived, self::RECORD ) );
	}

	public function test_apply_removes_only_removable_rows_within_the_filters(): void {
		$derived = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		$unclear = $this->make_event( 'Late Jazz Jam', 'The Royal American', 'Jazz' );
		$other   = $this->make_event( 'Maple Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		$blues   = $this->make_event( 'Birch Foxes', 'Blues at The Hall', 'Blues' );

		$result = $this->repair(
			array(
				'apply'       => true,
				'festival_id' => $this->festival_id(),
				'event_ids'   => array( $derived, $unclear, $blues ),
			)
		);

		$this->assertSame( array( 1, array() ), array( $result['removed'], $result['failed'] ) );
		$this->assertEqualsCanonicalizing( array( $derived, $unclear ), array_column( $result['rows'], 'event_id' ) );
		$this->assertFalse( has_term( 'Jazz', 'festival', $derived ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $unclear ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $other ) );
		$this->assertTrue( has_term( 'Blues', 'festival', $blues ) );
	}

	public function test_restored_term_survives_the_daily_check(): void {
		$id = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz', '06-12 20:00:00' );
		$this->assertSame( 1, $this->repair( array( 'apply' => true ) )['removed'] );

		$result = $this->repair(
			array(
				'restore'   => true,
				'event_ids' => array( $id ),
			)
		);
		$this->assertSame(
			array(
				array(
					'event_id' => $id,
					'result'   => 'restored',
				),
			),
			$result['restored']
		);

		delete_option( EventLineupCheck::STATE_OPTION );
		update_post_meta( $id, EventLineupGrowth::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s' ) );
		$totals = ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );
		$this->assertSame( array( 1, 0 ), array( $totals['checked'], $totals['terms_removed']['festival'] ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}

	/** Written as `wp data-machine-events repair-festival-terms --apply` stored it. */
	public function test_removal_by_the_old_command_is_restored(): void {
		$id       = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall' );
		$festival = $this->create_term( 'festival', 'Jazz' );
		$record   = array(
			'festival_id' => $festival,
			'removed_at'  => '2026-11-02T09:30:00+00:00',
		);
		update_post_meta( $id, self::RECORD, array( $record ) );

		$result = $this->repair(
			array(
				'restore'   => true,
				'event_ids' => array( $id ),
			)
		);

		$this->assertSame( 'restored', $result['restored'][0]['result'] );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
		$this->assertSame( array( $festival ), get_post_meta( $id, self::KEPT, true ) );
		$this->assertFalse( metadata_exists( 'post', $id, self::RECORD ) );
	}

	/** @dataProvider invalid_inputs */
	public function test_invalid_input_changes_nothing( array $input, string $code ): void {
		$id     = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		$result = $this->repair( $input + array( 'apply' => true ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}

	/** @return array<string, array{array, string}> */
	public static function invalid_inputs(): array {
		return array(
			'festival without an ID' => array( array( 'festival_id' => 0 ), 'invalid_festival_repair_filter' ),
			'no event IDs'           => array( array( 'event_ids' => array() ), 'invalid_festival_repair_filter' ),
			'only zero event IDs'    => array( array( 'event_ids' => array( 0 ) ), 'invalid_festival_repair_filter' ),
			'festival name'          => array( array( 'festival_id' => 'jazz' ), 'ability_invalid_input' ),
			'misspelled filter'      => array( array( 'festival' => 12 ), 'ability_invalid_input' ),
			'restore with apply'     => array(
				array(
					'restore'   => true,
					'event_ids' => array( 12 ),
				),
				'invalid_festival_restore',
			),
			'restore without events' => array(
				array(
					'restore' => true,
					'apply'   => false,
				),
				'invalid_festival_restore',
			),
		);
	}

	public function test_only_administrators_may_run_it(): void {
		$id = $this->make_event( 'Cedar Foxes', 'Jazz at Cedar Hall', 'Jazz' );
		foreach ( array( 0, $this->create_user( 'editor' ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$result = $this->repair( array( 'apply' => true ) );
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}
}
