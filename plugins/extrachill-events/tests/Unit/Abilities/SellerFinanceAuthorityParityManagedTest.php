<?php
/**
 * The Events contract and extrachill/get-commerce-seller give one finance answer (extrachill#2813).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

/** Runs both readers on real WordPress: the contract from another site, the ability on Events. */
final class SellerFinanceAuthorityParityManagedTest extends WP_UnitTestCase {

	/** Whether this class created the Events site. */
	private static bool $created_events_site = false;

	/** Give the network a real Events site at its canonical ID. */
	public static function wpSetUpBeforeClass( $factory ): void {
		global $wpdb;
		extrachill_users_install_teams_table();
		if ( ! get_site( EC_BLOG_ID_EVENTS ) ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i AUTO_INCREMENT = %d', $wpdb->blogs, EC_BLOG_ID_EVENTS ) ); // phpcs:ignore WordPress.DB -- Test site at the canonical ID.
			$factory->blog->create( array( 'path' => '/events-parity/' ) );
			self::$created_events_site = true;
		}
	}

	/** Leave the shared test network as it was. */
	public static function wpTearDownAfterClass(): void {
		if ( self::$created_events_site ) {
			wp_delete_site( EC_BLOG_ID_EVENTS );
			self::$created_events_site = false;
		}
	}

	/** Start on a site other than Events, as Shop does. */
	public function set_up(): void {
		parent::set_up();
		$this->assertNotNull( get_site( EC_BLOG_ID_EVENTS ), 'The Events test site exists.' );
		$this->assertNotSame( EC_BLOG_ID_EVENTS, get_current_blog_id() );
		foreach ( array( 'venue', 'promoter' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, 'data_machine_events', array( 'public' => true ) );
			}
		}
	}

	/** Only a venue's finance manager is allowed; members and strangers are not. */
	public function test_venue_finance_authority_matches(): void {
		$venue   = $this->create_seller( 'venue' );
		$manager = $this->create_member( 'venue', $venue, true );
		$member  = $this->create_member( 'venue', $venue, false );

		$this->assert_both( true, 'venue', $venue, $manager, 'venue finance manager' );
		$this->assert_both( false, 'venue', $venue, $member, 'venue member without finance access' );
		$this->assert_both( false, 'venue', $venue, self::factory()->user->create(), 'unrelated user' );
	}

	/** Only the owner of an active promoter organization is allowed. */
	public function test_promoter_finance_authority_matches(): void {
		$promoter = $this->create_seller( 'promoter' );
		$owner    = $this->create_member( 'promoter', $promoter, true );
		$member   = $this->create_member( 'promoter', $promoter, false );

		$this->set_promoter_status( $promoter, 'active' );
		$this->assert_both( true, 'promoter', $promoter, $owner, 'promoter owner' );
		$this->assert_both( false, 'promoter', $promoter, $member, 'promoter non-owner member' );
		$this->assert_both( false, 'promoter', $promoter, self::factory()->user->create(), 'unrelated user' );

		$this->set_promoter_status( $promoter, 'revoked' );
		$this->assert_both( 'commerce_seller_not_found', 'promoter', $promoter, $owner, 'inactive promoter organization' );
	}

	/** An unknown ID is refused by both, even with a matching owner row. */
	public function test_unknown_seller_is_refused_by_both(): void {
		foreach ( array( 'venue', 'promoter' ) as $type ) {
			$owner = $this->create_member( $type, 999999, true );
			$this->assert_both( 'commerce_seller_not_found', $type, 999999, $owner, "unknown $type" );
		}
	}

	/**
	 * Ask both readers the same question.
	 *
	 * @param bool|string $expected Finance authority, or the ability's refusal code.
	 * @param string      $type     Seller type.
	 * @param int         $id       Seller term ID.
	 * @param int         $user_id  User being checked.
	 * @param string      $label    Case name.
	 */
	private function assert_both( $expected, string $type, int $id, int $user_id, string $label ): void {
		wp_set_current_user( $user_id );
		$seller = ec_with_blog(
			EC_BLOG_ID_EVENTS,
			static fn() => wp_get_ability( 'extrachill/get-commerce-seller' )->execute(
				array(
					'type' => $type,
					'id'   => $id,
				)
			)
		);
		if ( is_string( $expected ) ) {
			$this->assertWPError( $seller, $label );
			$this->assertSame( $expected, $seller->get_error_code(), $label );
		} else {
			$this->assertIsArray( $seller, $label );
			$this->assertSame( $expected, $seller['can_manage_finances'], $label );
		}
		$this->assertSame( true === $expected, extrachill_events_can_manage_seller_finances( $type, $id, $user_id ), $label );
	}

	/** Create a venue or promoter term on Events. */
	private function create_seller( string $type ): int {
		return ec_with_blog( EC_BLOG_ID_EVENTS, static fn(): int => self::factory()->term->create( array( 'taxonomy' => $type ) ) );
	}

	/** Create a user with an active membership of one seller. */
	private function create_member( string $type, int $id, bool $is_owner ): int {
		$user_id = self::factory()->user->create();
		$store   = new TeamMembershipRepository();
		$this->assertNotFalse( $store->insert( $type, $store->new_row( $type, $id, $user_id, $is_owner, $user_id ) ) );
		return $user_id;
	}

	/** Set a promoter organization's stored status. */
	private function set_promoter_status( int $id, string $status ): void {
		ec_with_blog( EC_BLOG_ID_EVENTS, static fn() => update_term_meta( $id, '_ec_promoter_status', $status ) );
	}
}
