<?php
/**
 * Door scan of an imported buyer's vendor barcode (extrachill#2355).
 *
 * Covers: a Wholly Ticket / Eventbrite spreadsheet with a barcode column
 * stores each ticket's barcode on its pass; scanning it at the door
 * (extrachill/redeem-event-pass with `code`) checks the buyer in once and a
 * second scan reports the existing check-in; a barcode on another show's
 * pass never matches; re-importing a file imported before barcodes were
 * stored adds no passes and fills the barcodes in; and pass codes and
 * account (user_id) check-in keep working.
 *
 * Reuses the shims and the stateful $wpdb double from OwnerGuestListTest.php.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile -- File pairs a require with the test case class.

use ExtraChillEvents\Abilities\RsvpPassAbilities;
use ExtraChillEvents\Core\RsvpPassesTable;

require_once __DIR__ . '/OwnerGuestListTest.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/eventbrite-attendee-import.php';

final class VendorBarcodeDoorScanTest extends PHPUnit\Framework\TestCase {

	private const SHOW       = 414996;
	private const OTHER_SHOW = 414997;
	private const HOST_ID    = 1;

	private const WHOLLY_CSV = "Order ID,Buyer Name,Buyer Email,Quantity,Barcode,Status\n"
		. "WT-1,Jo March,jo@example.com,1,WT-0001-AB,Paid\n"
		. "WT-2,Beth March,beth@example.com,1,WT-0002-CD,Paid\n";

	private OwnerGuestListFakeWpdb $db;

	/** @var mixed */
	private $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new OwnerGuestListFakeWpdb();
		$GLOBALS['wpdb']     = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test double.
		foreach ( array( self::SHOW, self::OTHER_SHOW ) as $event_id ) {
			$GLOBALS['event_perk_test']['meta'][ $event_id ] = array( '_extrachill_event_perk_enabled' => true );
		}
		$GLOBALS['owner_list_test']['current_user'] = self::HOST_ID;
		$GLOBALS['test_current_user_id']            = self::HOST_ID;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the runtime database.
		unset( $GLOBALS['event_perk_test']['meta'][ self::SHOW ], $GLOBALS['event_perk_test']['meta'][ self::OTHER_SHOW ], $GLOBALS['owner_list_test'], $GLOBALS['test_current_user_id'] );
	}

	private function scan( int $event_id, string $code ) {
		return ( new RsvpPassAbilities() )->redeem_event_pass(
			array(
				'event_id' => $event_id,
				'code'     => $code,
			)
		);
	}

	/** @return array[] Pass rows. */
	private function passes(): array {
		return $this->db->rows( RsvpPassesTable::table_name() );
	}

	public function test_imported_barcode_checks_the_buyer_in_once(): void {
		$this->assertSame(
			array(
				'added'          => 2,
				'already_listed' => 0,
				'skipped'        => 0,
			),
			extrachill_events_import_ticket_spreadsheet( self::SHOW, self::WHOLLY_CSV, self::HOST_ID, 'wholly_ticket' )
		);
		$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $this->passes(), 'vendor_barcode' ) );

		// A scanner may send lower case and a trailing Enter.
		$first = $this->scan( self::SHOW, " wt-0001-ab\r\n" );
		$this->assertIsArray( $first );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( 'Jo March', $first['name'] );
		$this->assertSame( self::HOST_ID, $first['redeemed_by_user_id'] );
		$this->assertNotSame( '', $first['redeemed_time'] );
		$jo = RsvpPassesTable::find_by_vendor_barcode( self::SHOW, 'WT-0001-AB' );
		$this->assertSame( 'redeemed', $jo['status'] );
		$this->assertSame( $jo['code'], $first['code'], 'The response names the pass, so the door can mark its row.' );

		$again = $this->scan( self::SHOW, 'WT-0001-AB' );
		$this->assertTrue( $again['already_redeemed'], 'A second scan is the existing check-in, not a new one.' );
		$this->assertSame( $first['redeemed_at'], $again['redeemed_at'] );
		$this->assertSame( 'Jo March', $again['name'] );

		$this->assertSame( 'active', RsvpPassesTable::find_by_vendor_barcode( self::SHOW, 'WT-0002-CD' )['status'], 'Only the scanned ticket checked in.' );
	}

	public function test_a_barcode_on_another_show_does_not_match(): void {
		extrachill_events_import_ticket_spreadsheet( self::OTHER_SHOW, self::WHOLLY_CSV, self::HOST_ID, 'wholly_ticket' );

		$miss = $this->scan( self::SHOW, 'WT-0001-AB' );
		$this->assertInstanceOf( WP_Error::class, $miss );
		$this->assertSame( 'rsvp_pass_not_found', $miss->get_error_code() );
		$this->assertNull( RsvpPassesTable::find_by_vendor_barcode( self::SHOW, 'WT-0001-AB' ) );

		// The same barcode on both shows checks in only this show's pass.
		extrachill_events_import_ticket_spreadsheet( self::SHOW, self::WHOLLY_CSV, self::HOST_ID, 'wholly_ticket' );
		$this->assertFalse( $this->scan( self::SHOW, 'WT-0001-AB' )['already_redeemed'] );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_by_vendor_barcode( self::SHOW, 'WT-0001-AB' )['status'] );
		$this->assertSame( 'active', RsvpPassesTable::find_by_vendor_barcode( self::OTHER_SHOW, 'WT-0001-AB' )['status'] );
	}

	public function test_reimport_backfills_barcodes_on_passes_imported_before_and_adds_none(): void {
		// Passes an import before extrachill#2355 left: the same keys, no barcode.
		foreach ( array( 'WT-0001-AB' => 'Jo March', 'WT-0002-CD' => 'Beth March' ) as $ticket => $name ) {
			$this->assertSame( 'added', RsvpPassesTable::import_external_pass( self::SHOW, $name, 'wholly_ticket:' . self::SHOW . ':attendee:' . $ticket, self::HOST_ID, 'Wholly Ticket' ) );
		}
		$this->assertSame( array( null, null ), array_map( static fn( $row ) => $row['vendor_barcode'] ?? null, $this->passes() ) );
		$this->assertSame( 'rsvp_pass_not_found', $this->scan( self::SHOW, 'WT-0001-AB' )->get_error_code() );

		$again = extrachill_events_import_ticket_spreadsheet( self::SHOW, self::WHOLLY_CSV, self::HOST_ID, 'wholly_ticket' );

		$this->assertSame(
			array(
				'added'          => 0,
				'already_listed' => 2,
				'skipped'        => 0,
			),
			$again
		);
		$this->assertCount( 2, $this->passes(), 'Re-importing never duplicates a pass.' );
		$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $this->passes(), 'vendor_barcode' ) );
		$this->assertFalse( $this->scan( self::SHOW, 'WT-0002-CD' )['already_redeemed'] );

		// A third import changes nothing.
		extrachill_events_import_ticket_spreadsheet( self::SHOW, self::WHOLLY_CSV, self::HOST_ID, 'wholly_ticket' );
		$this->assertCount( 2, $this->passes() );
	}

	public function test_pass_codes_and_account_check_in_still_work(): void {
		$guest = RsvpPassesTable::issue_anonymous( self::SHOW, 0, 'Laurie', self::HOST_ID );
		$this->assertIsArray( $guest );

		$first = $this->scan( self::SHOW, strtolower( $guest['code'] ) );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( 'Laurie', $first['name'] );
		$this->assertSame( $guest['code'], $first['code'] );
		$this->assertTrue( $this->scan( self::SHOW, $guest['code'] )['already_redeemed'] );

		// Another show's pass code is still not on this list.
		$elsewhere = RsvpPassesTable::issue_anonymous( self::OTHER_SHOW, 0, 'Amy', self::HOST_ID );
		$this->assertSame( 'rsvp_pass_not_found', $this->scan( self::SHOW, $elsewhere['code'] )->get_error_code() );
		$this->assertSame( 'active', RsvpPassesTable::find_by_code( $elsewhere['code'] )['status'] );

		// Name search check-in of an account holder redeems by user_id.
		$this->assertIsArray( RsvpPassesTable::issue_or_reactivate( self::SHOW, 77 ) );
		$abilities = new RsvpPassAbilities();
		$this->assertFalse(
			$abilities->redeem_event_pass(
				array(
					'event_id' => self::SHOW,
					'user_id'  => 77,
				)
			)['already_redeemed']
		);
		$this->assertTrue(
			$abilities->redeem_event_pass(
				array(
					'event_id' => self::SHOW,
					'user_id'  => 77,
				)
			)['already_redeemed']
		);

		$this->assertSame( 'rsvp_pass_not_found', $this->scan( self::SHOW, 'NOPE-0000' )->get_error_code() );
	}
}
