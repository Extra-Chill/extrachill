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

	/**
	 * The Royal American buyer file imported as Wholly Ticket, then again
	 * through the default spreadsheet path, lists each buyer once
	 * (extrachill#2370), and a two-ticket barcode row keeps its companion.
	 */
	public function test_same_file_under_two_vendor_labels_and_barcode_companions(): void {
		$csv = "Order ID,Buyer Name,Quantity,Barcode,Status\n"
			. "WT-1,Jo March,2,WT-0001-AB,Paid\n"
			. "WT-2,Beth March,1,WT-0002-CD,Paid\n"
			. "WT-3,Amy March,1,,Paid\n";

		$this->assertSame(
			array(
				'added'          => 4,
				'already_listed' => 0,
				'skipped'        => 0,
			),
			extrachill_events_import_ticket_spreadsheet( self::SHOW, $csv, self::HOST_ID, 'wholly_ticket' )
		);
		$this->assertSame( array( 'Jo March', 'Jo March +1', 'Beth March', 'Amy March' ), array_column( $this->passes(), 'guest_name' ) );
		$this->assertSame( array( 'WT-0001-AB', null, 'WT-0002-CD', null ), array_map( static fn( $row ) => $row['vendor_barcode'] ?? null, $this->passes() ) );

		$this->assertSame(
			array(
				'added'          => 0,
				'already_listed' => 4,
				'skipped'        => 0,
			),
			extrachill_events_import_ticket_spreadsheet( self::SHOW, $csv, self::HOST_ID, 'spreadsheet' )
		);
		$this->assertCount( 4, $this->passes() );

		// The barcode still checks in exactly one pass.
		$this->assertSame( 'Jo March', $this->scan( self::SHOW, 'WT-0001-AB' )['name'] );
		$this->assertSame( 'active', $this->passes()[1]['status'], 'The companion is checked in on its own.' );

		// The barcode dedupe is per show.
		$this->assertSame( 4, extrachill_events_import_ticket_spreadsheet( self::OTHER_SHOW, $csv, self::HOST_ID, 'spreadsheet' )['added'] );
	}

	/** A phone camera reads a vendor ticket QR as a URL (extrachill#2360). */
	public function test_vendor_url_payloads_check_the_imported_buyer_in(): void {
		$csv = "Order ID,Buyer Name,Quantity,Barcode,Status\n"
			. "WT-1,Jo March,1,ABC123,Paid\n"
			. "WT-2,Beth March,1,DEF456,Paid\n"
			. "WT-3,Amy March,1,GHI789,Paid\n";
		extrachill_events_import_ticket_spreadsheet( self::SHOW, $csv, self::HOST_ID, 'wholly_ticket' );

		$path = $this->scan( self::SHOW, 'https://whollyticket.com/t/ABC123' );
		$this->assertIsArray( $path );
		$this->assertFalse( $path['already_redeemed'] );
		$this->assertSame( 'Jo March', $path['name'] );
		$this->assertTrue( $this->scan( self::SHOW, 'https://whollyticket.com/t/ABC123/' )['already_redeemed'] );

		$query = $this->scan( self::SHOW, 'https://whollyticket.com/scan?event=9&BARCODE=def456' );
		$this->assertFalse( $query['already_redeemed'] );
		$this->assertSame( 'Beth March', $query['name'] );

		$prefixed = $this->scan( self::SHOW, 'TICKET:GHI789' );
		$this->assertFalse( $prefixed['already_redeemed'] );
		$this->assertSame( 'Amy March', $prefixed['name'] );

		$this->assertSame( 'rsvp_pass_not_found', $this->scan( self::SHOW, 'https://whollyticket.com/t/NOPE999' )->get_error_code() );
	}

	public function test_query_barcode_url_checks_the_buyer_in(): void {
		extrachill_events_import_ticket_spreadsheet( self::SHOW, "Order ID,Buyer Name,Barcode\nWT-1,Jo March,ABC123\n", self::HOST_ID, 'wholly_ticket' );

		$result = $this->scan( self::SHOW, 'https://whollyticket.com/tickets?barcode=ABC123' );
		$this->assertIsArray( $result );
		$this->assertSame( 'Jo March', $result['name'] );
		$this->assertSame( 'redeemed', RsvpPassesTable::find_by_vendor_barcode( self::SHOW, 'ABC123' )['status'] );
	}

	/** Our own pass QR encodes extrachill_events_rsvp_verify_url(): home_url( '/rsvp-verify' )?code=<CODE>. */
	public function test_our_verify_url_checks_our_pass_in(): void {
		$guest = RsvpPassesTable::issue_anonymous( self::SHOW, 0, 'Laurie', self::HOST_ID );
		$url   = 'https://events.extrachill.com/rsvp-verify?code=' . rawurlencode( $guest['code'] );

		$first = $this->scan( self::SHOW, $url );
		$this->assertIsArray( $first );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( $guest['code'], $first['code'] );
		$this->assertTrue( $this->scan( self::SHOW, $url )['already_redeemed'] );
	}

	public function test_another_shows_url_payload_still_misses(): void {
		extrachill_events_import_ticket_spreadsheet( self::OTHER_SHOW, "Order ID,Buyer Name,Barcode\nWT-1,Jo March,ABC123\n", self::HOST_ID, 'wholly_ticket' );
		$elsewhere = RsvpPassesTable::issue_anonymous( self::OTHER_SHOW, 0, 'Amy', self::HOST_ID );

		foreach ( array( 'https://whollyticket.com/t/ABC123', 'https://whollyticket.com/t?barcode=ABC123', 'https://events.extrachill.com/rsvp-verify?code=' . $elsewhere['code'] ) as $payload ) {
			$miss = $this->scan( self::SHOW, $payload );
			$this->assertInstanceOf( WP_Error::class, $miss, $payload );
			$this->assertSame( 'rsvp_pass_not_found', $miss->get_error_code() );
		}
		$this->assertSame( 'active', RsvpPassesTable::find_by_vendor_barcode( self::OTHER_SHOW, 'ABC123' )['status'] );
		$this->assertSame( 'active', RsvpPassesTable::find_by_code( $elsewhere['code'] )['status'] );
	}

	public function test_scan_code_candidates(): void {
		$this->assertSame( array(), RsvpPassesTable::scan_code_candidates( " \r\n" ) );
		$this->assertSame( array( 'WT-0001-AB' ), RsvpPassesTable::scan_code_candidates( " WT-0001-AB\r\n" ) );
		$this->assertSame( array( 'https://whollyticket.com/t/ABC123', 'ABC123' ), RsvpPassesTable::scan_code_candidates( 'https://whollyticket.com/t/ABC123' ) );
		$this->assertSame(
			array( 'https://x.test/rsvp-verify?ID=9&Code=AB12', 'AB12', '9', 'rsvp-verify' ),
			RsvpPassesTable::scan_code_candidates( 'https://x.test/rsvp-verify?ID=9&Code=AB12' )
		);
		$this->assertSame( array( 'barcode=12345', '12345' ), RsvpPassesTable::scan_code_candidates( 'barcode=12345' ) );
		$this->assertSame( array( 'TICKET: 12345', '12345' ), RsvpPassesTable::scan_code_candidates( 'TICKET: 12345' ) );
		$this->assertSame( array( 'ftp://x/1' ), RsvpPassesTable::scan_code_candidates( 'ftp://x/1' ), 'Only http(s) URLs are taken apart.' );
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
