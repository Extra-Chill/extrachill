<?php
/**
 * Commerce seller resolver tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\CommerceSellerAbilities;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Resolves real venue and promoter sellers with real team authority. */
final class CommerceSellerAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private CommerceSellerAbilities $ability;
	private int $venue;
	private int $promoter;

	/** Owns the venue's and the promoter's finances. */
	private int $owner;

	/** Belongs to the promoter without owning it. */
	private int $member;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->ability  = new CommerceSellerAbilities( false );
		$this->venue    = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->promoter = $this->create_term( 'promoter', 'Real South' );
		$this->owner    = $this->create_user();
		$this->member   = $this->create_user();
		update_term_meta( $this->promoter, '_ec_promoter_status', 'active' );
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
		$this->add_team_member( 'promoter', $this->promoter, $this->owner, true );
		$this->add_team_member( 'promoter', $this->promoter, $this->member, false );
		wp_set_current_user( $this->owner );
	}

	/**
	 * Resolve one seller by ID.
	 *
	 * @param string $type Seller type.
	 * @param mixed  $id   Seller term ID.
	 */
	private function seller( string $type, $id ) {
		return $this->ability->execute(
			array(
				'type' => $type,
				'id'   => $id,
			)
		);
	}

	public function test_lists_only_finance_authorized_sellers_sorted_by_name(): void {
		wp_update_term( $this->promoter, 'promoter', array( 'name' => 'Alpha Promotions' ) );
		$sellers = $this->ability->execute_list()['sellers'];
		$this->assertSame( array( 'Alpha Promotions', 'Lo-Fi Brewing' ), array_column( $sellers, 'name' ) );
		foreach ( $sellers as $seller ) {
			$this->assertSame( $this->seller( $seller['type'], $seller['id'] ), $seller );
		}
		wp_set_current_user( $this->member );
		$this->assertSame( array( 'sellers' => array() ), $this->ability->execute_list() );
	}

	public function test_shop_link_only_for_finance_authorized_users_in_rollout(): void {
		ec_feature_set_tier( 'shop', 'public' );
		$manage = trailingslashit( ec_get_site_url( 'shop' ) ) . 'manage/?seller=';
		$this->assertSame( $manage . 'venue:' . $this->venue, $this->ability->shop_manager_url( 'venue', $this->venue ) );
		$this->assertSame( $manage . 'promoter:' . $this->promoter, $this->ability->shop_manager_url( 'promoter', $this->promoter ) );
		$this->assertSame( '', $this->ability->shop_manager_url( 'venue', 999999 ) );
		$this->assertSame( '', $this->ability->shop_manager_url( 'artist', $this->venue ) );

		wp_set_current_user( $this->member ); // Promoter member without ownership, no venue finance grant.
		$this->assertSame( '', $this->ability->shop_manager_url( 'venue', $this->venue ) );
		$this->assertSame( '', $this->ability->shop_manager_url( 'promoter', $this->promoter ) );

		wp_set_current_user( $this->owner );
		ec_feature_set_tier( 'shop', 'admin' );
		$this->assertSame( '', $this->ability->shop_manager_url( 'venue', $this->venue ) );
	}

	public function test_list_excludes_inactive_and_missing_sellers(): void {
		update_term_meta( $this->promoter, '_ec_promoter_status', 'revoked' );
		$this->add_team_member( 'venue', 999999, $this->owner, true );
		$this->assertSame( array( $this->venue ), array_column( $this->ability->execute_list()['sellers'], 'id' ) );
	}

	public function test_list_requires_authentication(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 'commerce_seller_authentication_required', $this->ability->execute_list()->get_error_code() );
	}

	public function test_another_site_lists_the_same_sellers_in_process(): void {
		$this->answer_site_requests( static fn() => new WP_Error( 'unexpected_http', 'No HTTP.' ) );
		$expected = $this->ability->execute_list();
		$this->assertCount( 2, $expected['sellers'] );
		$without_url = static fn( array $seller ): array => array_diff_key( $seller, array( 'url' => true ) );
		$revoked     = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $revoked, true, 'revoked' );
		$this->add_team_member( 'promoter', $this->promoter, $revoked, true, 'revoked' );

		$artist_blog = (int) ec_get_blog_id( 'artist' );
		ec_with_blog(
			$artist_blog,
			function () use ( $artist_blog, $expected, $without_url, $revoked ): void {
				$this->assertSame( $expected, $this->ability->execute_list() );
				$this->assertSame( array_map( $without_url, $expected['sellers'] ), extrachill_events_managed_sellers( $this->owner ) );
				$this->assertSame( array(), extrachill_events_managed_sellers( $this->member ), 'A member without finance access sells nothing.' );
				$this->assertSame( array(), extrachill_events_managed_sellers( $revoked ) );
				$this->assertSame( 'commerce_seller_authentication_required', extrachill_events_managed_sellers( 0 )->get_error_code() );
				$this->assertSame( $artist_blog, get_current_blog_id() );
			}
		);
		$this->assertSame( array(), $this->site_requests );
	}

	public function test_a_failed_read_is_an_error_not_an_empty_list(): void {
		global $wpdb;
		$failing    = '';
		$suppressed = $wpdb->suppress_errors( true );
		add_filter(
			'query',
			static function ( $query ) use ( &$failing, $wpdb ) {
				return '' !== $failing && str_contains( $query, $failing ) ? 'SELECT unavailable FROM ' . $wpdb->terms : $query;
			}
		);
		foreach ( array(
			'venue_membership_list_failed'    => "team_type = 'venue'",
			'promoter_membership_list_failed' => "team_type = 'promoter'",
			'events_team_terms_read_failed'   => 'tt.description',
		) as $code => $query ) {
			$failing = $query;
			$result  = $this->ability->execute_list();
			$this->assertWPError( $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
		$wpdb->suppress_errors( $suppressed );
	}

	public function test_list_is_registered_for_rest_with_authenticated_permission(): void {
		$ability = wp_get_ability( 'extrachill/list-commerce-sellers' );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->check_permissions() );
		$this->assertSame( array( $this->promoter, $this->venue ), $this->sorted_ids( $ability->execute()['sellers'] ) );
		wp_set_current_user( 0 );
		$this->assertSame( 'commerce_seller_authentication_required', $ability->check_permissions()->get_error_code() );
	}

	/**
	 * Seller IDs with the promoter first.
	 *
	 * @param array $sellers Listed sellers.
	 */
	private function sorted_ids( array $sellers ): array {
		usort( $sellers, static fn( $a, $b ) => $a['type'] <=> $b['type'] );
		return array_column( $sellers, 'id' );
	}

	public function test_venue_finance_owner_can_manage(): void {
		$this->assertSame(
			array(
				'type'                => 'venue',
				'id'                  => $this->venue,
				'name'                => 'Lo-Fi Brewing',
				'slug'                => 'lo-fi-brewing',
				'url'                 => get_term_link( $this->venue, 'venue' ),
				'manage_url'          => home_url( '/venue-settings?venue_id=' . $this->venue ),
				'can_manage_finances' => true,
			),
			$this->seller( 'venue', $this->venue )
		);
		wp_set_current_user( $this->member );
		$this->assertFalse( $this->seller( 'venue', $this->venue )['can_manage_finances'] );
	}

	public function test_promoter_requires_active_organization_and_owner_membership(): void {
		$this->assertTrue( $this->seller( 'promoter', $this->promoter )['can_manage_finances'] );
		wp_set_current_user( $this->member );
		$this->assertFalse( $this->seller( 'promoter', $this->promoter )['can_manage_finances'] );
		update_term_meta( $this->promoter, '_ec_promoter_status', 'revoked' );
		$this->assertSame( 'commerce_seller_not_found', $this->seller( 'promoter', $this->promoter )->get_error_code() );
	}

	public function test_unreadable_promoter_organization_returns_its_error(): void {
		update_term_meta( $this->promoter, '_ec_promoter_status', 'nonsense' );
		$this->assertSame( 'promoter_organization_corrupt_status', $this->seller( 'promoter', $this->promoter )->get_error_code() );
	}

	public function test_rejects_invalid_and_unknown_sellers(): void {
		foreach ( array( array( 'artist', 1 ), array( 'venue', (string) $this->venue ), array( 'venue', 0 ) ) as list( $type, $id ) ) {
			$this->assertSame( 'invalid_commerce_seller', $this->seller( $type, $id )->get_error_code() );
		}
		$this->assertSame( 'commerce_seller_not_found', $this->seller( 'venue', $this->promoter )->get_error_code() );
	}

	public function test_sellers_resolve_by_slug_for_storefront_paths(): void {
		wp_set_current_user( 0 );
		$venue = $this->ability->execute(
			array(
				'type' => 'venue',
				'slug' => 'lo-fi-brewing',
			)
		);
		$this->assertSame( array( $this->venue, 'lo-fi-brewing' ), array( $venue['id'], $venue['slug'] ) );
		$this->assertSame(
			'commerce_seller_not_found',
			$this->ability->execute(
				array(
					'type' => 'promoter',
					'slug' => 'lo-fi-brewing',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'invalid_commerce_seller',
			$this->ability->execute(
				array(
					'type' => 'venue',
					'slug' => '',
				)
			)->get_error_code()
		);
	}

	public function test_anonymous_visitors_get_public_identity_without_authority(): void {
		wp_set_current_user( 0 );
		$venue = $this->seller( 'venue', $this->venue );
		$this->assertSame( 'Lo-Fi Brewing', $venue['name'] );
		$this->assertFalse( $venue['can_manage_finances'] );
		$promoter = $this->seller( 'promoter', $this->promoter );
		$this->assertSame( home_url( '/venue-settings?identity=promoter:' . $this->promoter ), $promoter['manage_url'] );
		$this->assertFalse( $promoter['can_manage_finances'] );
		$registered = wp_get_ability( 'extrachill/get-commerce-seller' )->execute(
			array(
				'type' => 'venue',
				'id'   => $this->venue,
			)
		);
		$this->assertSame( $venue, $registered );
	}
}
