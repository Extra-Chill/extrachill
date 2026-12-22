<?php
/**
 * Who gets a venue's or promoter's commerce emails.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\CommerceSellerNotifications;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Resolves recipients from real terms, team rows and capabilities. */
final class CommerceSellerNotificationsTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** @var array<string,int> */
	private array $users = array();

	/** Create a team with two active owners, a revoked owner and a non-owner. */
	private function create_team( string $taxonomy ): int {
		$term_id = $this->create_term( $taxonomy, ucfirst( $taxonomy ) );
		foreach ( array( 'first', 'second', 'revoked', 'member' ) as $key ) {
			$this->users[ $key ] = $this->create_user( 'subscriber', $key . '@example.com' );
			$this->add_team_member( $taxonomy, $term_id, $this->users[ $key ], 'member' !== $key, 'revoked' === $key ? 'revoked' : 'active' );
		}
		return $term_id;
	}

	/** Venue owners hold finance authority by default, so withdraw it from the second one. */
	public function test_venue_only_reaches_owners_with_finance_authority(): void {
		$venue_id = $this->create_team( 'venue' );
		$denied   = $this->users['second'];
		add_filter(
			'map_meta_cap',
			static fn( $caps, $cap, $user_id ) => 'ec_manage_venue_finances' === $cap && $denied === (int) $user_id ? array( 'do_not_allow' ) : $caps,
			20,
			3
		);
		$switches = did_action( 'switch_blog' );

		$this->assertSame(
			array(
				'name'       => 'Venue',
				'recipients' => array( 'first@example.com' ),
			),
			CommerceSellerNotifications::get_data( 'venue', $venue_id )
		);
		$this->assertSame( $switches, did_action( 'switch_blog' ), 'Recipient resolution does not switch sites.' );
	}

	public function test_off_site_lookup_does_not_read_recipients(): void {
		$venue_id = $this->create_team( 'venue' );
		switch_to_blog( get_main_site_id() );
		try {
			$switches = did_action( 'switch_blog' );
			$data     = CommerceSellerNotifications::get_data( 'venue', $venue_id );
			$this->assertSame( $switches, did_action( 'switch_blog' ) );
		} finally {
			restore_current_blog();
		}
		$this->assertSame(
			array(
				'name'       => '',
				'recipients' => array(),
			),
			$data
		);
	}

	public function test_promoter_reaches_active_owners(): void {
		$promoter_id = $this->create_team( 'promoter' );
		update_term_meta( $promoter_id, '_ec_promoter_status', 'active' );
		$this->assertSame( array( 'first@example.com', 'second@example.com' ), CommerceSellerNotifications::get_data( 'promoter', $promoter_id )['recipients'] );
	}

	public function test_inactive_promoter_and_unknown_types_reach_nobody(): void {
		$promoter_id = $this->create_team( 'promoter' );
		update_term_meta( $promoter_id, '_ec_promoter_status', 'revoked' );
		$this->assertSame( array(), CommerceSellerNotifications::get_data( 'promoter', $promoter_id )['recipients'] );
		$this->assertSame( array(), CommerceSellerNotifications::get_data( 'artist', $promoter_id )['recipients'] );
	}
}
