<?php
/**
 * RSVP pass storage: issuance idempotency, revocation, and redemption against the real table.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpPassesTableTest extends WP_UnitTestCase {
	use GuestListFixtures;

	/** Count every stored pass row. */
	private function stored_passes(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', RsvpPassesTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads stored state.
	}

	public function test_issue_creates_a_new_active_pass_with_an_unguessable_code(): void {
		$pass = RsvpPassesTable::issue_or_reactivate( 100, 7 );

		$this->assertNotNull( $pass );
		$this->assertSame( RsvpPassesTable::STATUS_ACTIVE, $pass['status'] );
		$this->assertMatchesRegularExpression(
			'/^[23456789A-HJ-NP-Z]{5}-[23456789A-HJ-NP-Z]{5}-[23456789A-HJ-NP-Z]{5}$/',
			$pass['code']
		);
		// Not derived from the event/user IDs.
		$this->assertStringNotContainsString( '100', $pass['code'] );
		$this->assertStringNotContainsString( '007', $pass['code'] );
	}

	public function test_issue_is_idempotent_when_already_active(): void {
		$first  = RsvpPassesTable::issue_or_reactivate( 100, 7 );
		$second = RsvpPassesTable::issue_or_reactivate( 100, 7 );

		$this->assertSame( $first['code'], $second['code'] );
		$this->assertSame( 1, $this->stored_passes() );
	}

	public function test_revoke_deactivates_an_active_pass(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );

		$revoked = RsvpPassesTable::revoke( 100, 7 );

		$this->assertTrue( $revoked );
		$pass = RsvpPassesTable::find_for_user_event( 100, 7 );
		$this->assertSame( RsvpPassesTable::STATUS_REVOKED, $pass['status'] );
	}

	public function test_revoke_is_a_no_op_against_an_already_revoked_pass(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );
		RsvpPassesTable::revoke( 100, 7 );

		$this->assertFalse( RsvpPassesTable::revoke( 100, 7 ) );
	}

	public function test_reactivating_a_revoked_pass_issues_a_fresh_code(): void {
		$original = RsvpPassesTable::issue_or_reactivate( 100, 7 );
		RsvpPassesTable::revoke( 100, 7 );

		$reactivated = RsvpPassesTable::issue_or_reactivate( 100, 7 );

		$this->assertSame( RsvpPassesTable::STATUS_ACTIVE, $reactivated['status'] );
		$this->assertNotSame( $original['code'], $reactivated['code'] );
		$this->assertNull( $reactivated['revoked_at'] );
		// Still the same logical row — reactivation, not a duplicate.
		$this->assertSame( 1, $this->stored_passes() );
	}

	public function test_revoke_never_erases_an_existing_redemption(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );
		RsvpPassesTable::redeem( 100, 7, 3 );

		$revoked = RsvpPassesTable::revoke( 100, 7 );

		$this->assertFalse( $revoked );
		$pass = RsvpPassesTable::find_for_user_event( 100, 7 );
		$this->assertSame( RsvpPassesTable::STATUS_REDEEMED, $pass['status'] );
		$this->assertSame( 3, (int) $pass['redeemed_by_user_id'] );
	}

	public function test_redeem_marks_the_pass_redeemed_and_records_the_host(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );

		$result = RsvpPassesTable::redeem( 100, 7, 3 );

		$this->assertFalse( $result['already_redeemed'] );
		$this->assertSame( 3, $result['redeemed_by_user_id'] );
		$pass = RsvpPassesTable::find_for_user_event( 100, 7 );
		$this->assertSame( RsvpPassesTable::STATUS_REDEEMED, $pass['status'] );
	}

	public function test_redeem_is_idempotent_against_a_double_tap(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );
		$first = RsvpPassesTable::redeem( 100, 7, 3 );

		// A second host taps Redeem on the same pass (or the same host
		// double-taps): the pass is already redeemed, so this must report
		// the existing redemption rather than erroring or re-redeeming.
		$second = RsvpPassesTable::redeem( 100, 7, 9 );

		$this->assertFalse( $first['already_redeemed'] );
		$this->assertTrue( $second['already_redeemed'] );
		$this->assertSame( $first['redeemed_by_user_id'], $second['redeemed_by_user_id'] );
	}

	public function test_redeem_rejects_a_revoked_pass(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );
		RsvpPassesTable::revoke( 100, 7 );

		$result = RsvpPassesTable::redeem( 100, 7, 3 );

		$this->assertWPError( $result );
		$this->assertSame( 'rsvp_pass_revoked', $result->get_error_code() );
	}

	public function test_redeem_rejects_a_nonexistent_pass(): void {
		$result = RsvpPassesTable::redeem( 100, 7, 3 );

		$this->assertWPError( $result );
		$this->assertSame( 'rsvp_pass_not_found', $result->get_error_code() );
	}

	public function test_list_for_event_is_keyed_by_user_id(): void {
		RsvpPassesTable::issue_or_reactivate( 100, 7 );
		RsvpPassesTable::issue_or_reactivate( 100, 9 );
		RsvpPassesTable::issue_or_reactivate( 200, 7 ); // Different event; must not leak in.

		$list = RsvpPassesTable::list_for_event( 100 );

		$this->assertCount( 2, $list );
		$this->assertArrayHasKey( 7, $list );
		$this->assertArrayHasKey( 9, $list );
	}

	public function test_photo_import_marker(): void {
		$this->assertTrue( RsvpPassesTable::is_photo_import( array( 'idempotency_key' => 'photo:42:ABCD' ) ) );
		$this->assertFalse( RsvpPassesTable::is_photo_import( array( 'idempotency_key' => 'eventbrite:42:9001' ) ) );
		$this->assertFalse( RsvpPassesTable::is_photo_import( array( 'idempotency_key' => null ) ) );
		$this->assertFalse( RsvpPassesTable::is_photo_import( array() ) );
	}
}
