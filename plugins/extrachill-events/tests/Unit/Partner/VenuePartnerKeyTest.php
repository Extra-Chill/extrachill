<?php
/**
 * Venue partner credential lifecycle on the Events site.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\VenuePartnerKey;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Issues, uses, rotates and revokes keys as real venue team members. */
final class VenuePartnerKeyTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;

	private int $owner;

	/** Term meta writes and deletes since the last reset. */
	private int $writes = 0;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->owner = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
		wp_set_current_user( $this->owner );
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'count_write' ) );
		}
	}

	/** Count one stored change. */
	public function count_write(): void {
		++$this->writes;
	}

	public function test_lifecycle_and_private_storage(): void {
		$site   = get_current_blog_id();
		$issued = VenuePartnerKey::manage( $this->venue, 'issue' );
		$this->assertMatchesRegularExpression( '/^ecpk_' . $this->venue . '_[a-f0-9]{64}$/', $issued['key'] );
		$this->assertSame( $this->owner, $issued['issued_by'] );
		$this->assertStringNotContainsString( $issued['key'], maybe_serialize( get_term_meta( $this->venue ) ) );
		$this->assertSame( $site, get_current_blog_id() );
		$this->assertSame( $this->venue, VenuePartnerKey::verify( $issued['key'] ) );
		$writes = $this->writes;
		$this->assertSame( $this->venue, VenuePartnerKey::verify( $issued['key'] ) );
		$this->assertSame( $writes, $this->writes, 'last-used writes are throttled' );
		$status = VenuePartnerKey::manage( $this->venue, 'status' );
		$this->assertArrayNotHasKey( 'hash', $status );
		$this->assertArrayNotHasKey( 'key', $status );
		$this->assertNotNull( $status['last_used_at'] );
		$this->assertSame( substr( $issued['key'], -4 ), $status['last_four'] );
		$this->assertSame( 'extrachill_partner_key_exists', VenuePartnerKey::manage( $this->venue, 'issue' )->get_error_code() );
		$rotated = VenuePartnerKey::manage( $this->venue, 'rotate' );
		$this->assertSame( 401, VenuePartnerKey::verify( $issued['key'] )->get_error_data()['status'] );
		$this->assertSame( $this->venue, VenuePartnerKey::verify( $rotated['key'] ) );
		$this->assertFalse( VenuePartnerKey::manage( $this->venue, 'revoke' )['active'] );
		$this->assertSame( 401, VenuePartnerKey::verify( $rotated['key'] )->get_error_data()['status'] );
		$this->assertSame( $site, get_current_blog_id() );
	}

	public function test_forged_prefix_and_secret_fail(): void {
		$other = $this->create_term( 'venue', 'Music Farm' );
		$this->add_team_member( 'venue', $other, $this->owner, true );
		$key    = VenuePartnerKey::manage( $this->venue, 'issue' )['key'];
		$prefix = 'ecpk_' . $this->venue . '_';
		$this->assertArrayHasKey( 'key', VenuePartnerKey::manage( $other, 'issue' ) );
		$this->assertSame( 401, VenuePartnerKey::verify( str_replace( $prefix, 'ecpk_' . $other . '_', $key ) )->get_error_data()['status'] );
		$this->assertSame( 401, VenuePartnerKey::verify( $prefix . str_repeat( '0', 64 ) )->get_error_data()['status'] );
		$this->assertSame( 401, VenuePartnerKey::verify( 'not-a-key' )->get_error_data()['status'] );
		$this->assertSame( 'extrachill_partner_key_invalid', VenuePartnerKey::verify( 'not-a-key' )->get_error_code() );
		$this->assertSame( 401, VenuePartnerKey::verify( '' )->get_error_data()['status'] );
	}

	/** Signed-out visitors, strangers, plain members and another venue's owner are all refused. */
	public function test_only_the_venue_owner_can_manage_any_operation(): void {
		$stranger = $this->create_user();
		$member   = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $member, false );
		$other_owner = $this->create_user();
		$this->add_team_member( 'venue', $this->create_term( 'venue', 'Music Farm' ), $other_owner, true );
		$this->writes = 0;

		foreach ( array( 0, $stranger, $member, $other_owner ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( 'issue', 'rotate', 'revoke', 'status' ) as $operation ) {
				$this->assertSame( 'venue_action_forbidden', VenuePartnerKey::manage( $this->venue, $operation )->get_error_code() );
			}
		}
		$this->assertSame( 0, $this->writes );
	}

	/** Keys belong to the Events site and mean nothing elsewhere on the network. */
	public function test_keys_only_work_on_the_events_site(): void {
		$key = VenuePartnerKey::manage( $this->venue, 'issue' )['key'];
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$managed  = VenuePartnerKey::manage( $this->venue, 'status' );
		$verified = VenuePartnerKey::verify( $key );
		restore_current_blog();
		$this->assertSame( 503, $managed->get_error_data()['status'] );
		$this->assertSame( 401, $verified->get_error_data()['status'] );
	}

	public function test_verification_uses_timing_safe_compare(): void {
		$source = file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/VenuePartnerKey.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$this->assertStringContainsString( 'hash_equals( $expected, self::digest( $key ) )', $source );
	}
}
