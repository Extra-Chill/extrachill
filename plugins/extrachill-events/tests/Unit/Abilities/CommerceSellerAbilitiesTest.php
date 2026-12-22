<?php
/**
 * Commerce seller resolver tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,Universal.Namespaces,Generic.CodeAnalysis.UnusedFunctionParameter,Squiz.Commenting -- File-local WordPress doubles.

namespace {
	foreach ( array(
		'get_current_user_id'  => static fn() => $GLOBALS['cs_user'],
		'get_current_blog_id'  => static fn() => $GLOBALS['cs_blog'],
		'wp_register_ability'  => static function ( $name, $args ) { $GLOBALS['cs_abilities'][ $name ] = $args; },
		'ec_get_blog_id'       => static fn() => 7,
		'ec_cross_site_rest_request' => static function ( $site, $method, $path, $args ) {
			$GLOBALS['cs_dispatch'] = array( $site, $method, $path, $args );
			return $GLOBALS['cs_dispatch_result'];
		},
		'get_term'             => static fn( $id, $tax ) => $GLOBALS['cs_terms'][ $tax ][ $id ] ?? null,
		'get_term_by'          => static function ( $field, $value, $tax ) {
			foreach ( $GLOBALS['cs_terms'][ $tax ] ?? array() as $term ) {
				if ( 'slug' === $field && $value === $term->slug ) {
					return $term;
				}
			}
			return false;
		},
		'sanitize_title'       => static fn( $value ) => strtolower( trim( (string) $value ) ),
		'get_term_link'        => static fn( $term ) => 'https://events.example/' . $term->taxonomy . '/' . $term->term_id . '/',
		'esc_url_raw'          => static fn( $url ) => $url,
		'sanitize_text_field'  => static fn( $value ) => trim( (string) $value ),
		'absint'               => static fn( $value ) => abs( (int) $value ),
		'switch_to_blog'       => static function ( $id ) { $GLOBALS['cs_stack'][] = $GLOBALS['cs_blog'];
			$GLOBALS['cs_blog'] = $id; },
		'restore_current_blog' => static function () { $GLOBALS['cs_blog'] = array_pop( $GLOBALS['cs_stack'] ); },
		'ec_feature_available' => static fn( $feature, $user_id ) => in_array( $user_id, $GLOBALS['cs_shop_rollout'] ?? array(), true ),
		'ec_events_get_venue_settings_url'    => static fn( $id ) => 'https://events.example/venue-settings/?venue_id=' . $id,
		'ec_events_get_promoter_settings_url' => static fn( $id ) => 'https://events.example/venue-settings/?identity=promoter:' . $id,
		'ec_get_shop_manager_url' => static fn( $seller = null ) => 'https://shop.example/manage/' . ( $seller ? '?seller=' . $seller['type'] . ':' . $seller['id'] : '' ),
	) as $name => $impl ) {
		if ( ! function_exists( $name ) ) {
			$GLOBALS['cs_impl'][ $name ] = $impl;
			eval( "function {$name}( ...\$a ) { return ( \$GLOBALS['cs_impl']['{$name}'] )( ...\$a ); }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Define only missing doubles.
		}
	}
	if ( ! function_exists( 'user_can' ) ) {
		function user_can( $user_id, $cap, $term_id = 0 ) {
			return 'ec_manage_venue_finances' === $cap && in_array( array( $user_id, $term_id ), $GLOBALS['cs_venue_grants'], true );
		}
	}
}

namespace ExtraChillEvents\Core {
	class VenueMembershipRepository {
		public function list_active_venue_ids_for_user( int $user_id ) {
			$GLOBALS['cs_read_blog'] = get_current_blog_id();
			return $GLOBALS['cs_venue_ids'];
		}
	}
	require_once dirname( __DIR__, 3 ) . '/inc/core/PromoterAuthorityRepository.php';

	/** Stored promoter rows are faked; the owner rule under test is the real one. */
	class CommerceSellerPromoterRows extends PromoterAuthorityRepository {
		public function list_active_memberships_for_user( int $user_id ) {
			return array_map( static fn( $id ) => array( 'promoter_term_id' => $id ), array_keys( $GLOBALS['cs_members'] ) );
		}
		public function get_organization( int $id ) {
			return $GLOBALS['cs_orgs'][ $id ] ?? null;
		}
		public function get_active_membership( int $id, int $user_id ) {
			return $GLOBALS['cs_members'][ $id ][ $user_id ] ?? null;
		}
	}
}

namespace ExtraChillEvents\Tests\Unit\Abilities {
	use ExtraChillEvents\Abilities\CommerceSellerAbilities;
	use ExtraChillEvents\Core\CommerceSellerPromoterRows;
	use PHPUnit\Framework\TestCase;

	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/CommerceSellerAbilities.php';

	final class CommerceSellerAbilitiesTest extends TestCase {
		private CommerceSellerAbilities $ability;

		protected function setUp(): void {
			$GLOBALS['cs_blog']         = 7;
			$GLOBALS['cs_stack']        = array();
			$GLOBALS['cs_venue_ids']    = array( 1524 );
			$GLOBALS['cs_user']         = 5;
			$GLOBALS['cs_terms']        = array(
				'venue'    => array(
					1524 => (object) array(
						'term_id'  => 1524,
						'taxonomy' => 'venue',
						'name'     => ' Lo-Fi Brewing ',
						'slug'     => 'lo-fi-brewing',
					),
				),
				'promoter' => array(
					88 => (object) array(
						'term_id'  => 88,
						'taxonomy' => 'promoter',
						'name'     => 'Real South',
						'slug'     => 'real-south',
					),
				),
			);
			$GLOBALS['cs_venue_grants'] = array( array( 5, 1524 ) );
			$GLOBALS['cs_orgs']         = array( 88 => array( 'status' => 'active' ) );
			$GLOBALS['cs_members']      = array(
				88 => array(
					5 => array( 'is_owner' => true ),
					6 => array( 'is_owner' => false ),
				),
			);
			$this->ability              = new CommerceSellerAbilities( new CommerceSellerPromoterRows(), false );
		}

		public function test_lists_only_finance_authorized_sellers_sorted_by_name(): void {
			$GLOBALS['cs_terms']['promoter'][88]->name = 'Alpha Promotions';
			$sellers                                   = $this->ability->execute_list()['sellers'];
			$this->assertSame( array( 'Alpha Promotions', 'Lo-Fi Brewing' ), array_column( $sellers, 'name' ) );
			foreach ( $sellers as $seller ) {
				$this->assertSame( $this->ability->execute( array(
					'type' => $seller['type'],
					'id'   => $seller['id'],
				) ), $seller );
			}
			$GLOBALS['cs_user'] = 6;
			$this->assertSame( array( 'sellers' => array() ), $this->ability->execute_list() );
		}

		public function test_shop_link_only_for_finance_authorized_users_in_rollout(): void {
			$GLOBALS['cs_shop_rollout'] = array( 5, 6 );
			$this->assertSame( 'https://shop.example/manage/?seller=venue:1524', $this->ability->shop_manager_url( 'venue', 1524 ) );
			$this->assertSame( 'https://shop.example/manage/?seller=promoter:88', $this->ability->shop_manager_url( 'promoter', 88 ) );
			$this->assertSame( '', $this->ability->shop_manager_url( 'venue', 999 ) );
			$this->assertSame( '', $this->ability->shop_manager_url( 'artist', 1524 ) );

			$GLOBALS['cs_user'] = 6; // Promoter member without ownership, no venue finance grant.
			$this->assertSame( '', $this->ability->shop_manager_url( 'venue', 1524 ) );
			$this->assertSame( '', $this->ability->shop_manager_url( 'promoter', 88 ) );

			$GLOBALS['cs_user']         = 5;
			$GLOBALS['cs_shop_rollout'] = array();
			$this->assertSame( '', $this->ability->shop_manager_url( 'venue', 1524 ) );
		}

		public function test_list_excludes_inactive_and_missing_sellers(): void {
			$GLOBALS['cs_orgs'][88]['status'] = 'revoked';
			$GLOBALS['cs_venue_ids'][]        = 999;
			$this->assertSame( array( 1524 ), array_column( $this->ability->execute_list()['sellers'], 'id' ) );
		}

		public function test_list_requires_authentication(): void {
			$GLOBALS['cs_user'] = 0;
			$this->assertSame( 'commerce_seller_authentication_required', $this->ability->execute_list()->get_error_code() );
		}

		public function test_list_routes_to_events_and_restores_after_success_and_error(): void {
			$GLOBALS['cs_blog'] = 4;
			$GLOBALS['cs_dispatch_result'] = array( 'sellers' => array() );
			$this->assertSame( $GLOBALS['cs_dispatch_result'], $this->ability->execute_list() );
			$this->assertSame( array( 'events', 'GET', '/wp-abilities/v1/abilities/extrachill/list-commerce-sellers/run', array( 'target_runtime' => true ) ), $GLOBALS['cs_dispatch'] );
			$this->assertSame( 4, $GLOBALS['cs_blog'] );
			$GLOBALS['cs_dispatch_result'] = new \WP_Error( 'read_failed' );
			$this->assertSame( 'read_failed', $this->ability->execute_list()->get_error_code() );
			$this->assertSame( 4, $GLOBALS['cs_blog'] );
		}

		public function test_list_is_registered_for_rest_with_authenticated_permission(): void {
			$this->ability->register();
			$definition = $GLOBALS['cs_abilities']['extrachill/list-commerce-sellers'];
			$this->assertTrue( $definition['meta']['show_in_rest'] );
			$this->assertSame( array( $this->ability, 'authorize' ), $definition['permission_callback'] );
			$this->assertSame( array( $this->ability, 'execute_list' ), $definition['execute_callback'] );
		}

		public function test_venue_finance_owner_can_manage(): void {
			$this->assertSame(
				array(
					'type'                => 'venue',
					'id'                  => 1524,
					'name'                => 'Lo-Fi Brewing',
					'slug'                => 'lo-fi-brewing',
					'url'                 => 'https://events.example/venue/1524/',
					'manage_url'          => 'https://events.example/venue-settings/?venue_id=1524',
					'can_manage_finances' => true,
				),
				$this->ability->execute(
					array(
						'type' => 'venue',
						'id'   => 1524,
					)
				)
			);
			$GLOBALS['cs_user'] = 6;
			$this->assertFalse(
				$this->ability->execute(
					array(
						'type' => 'venue',
						'id'   => 1524,
					)
				)['can_manage_finances']
			);
		}

		public function test_promoter_requires_active_organization_and_owner_membership(): void {
			$this->assertTrue(
				$this->ability->execute(
					array(
						'type' => 'promoter',
						'id'   => 88,
					)
				)['can_manage_finances']
			);
			$GLOBALS['cs_user'] = 6;
			$this->assertFalse(
				$this->ability->execute(
					array(
						'type' => 'promoter',
						'id'   => 88,
					)
				)['can_manage_finances']
			);
			$GLOBALS['cs_orgs'][88]['status'] = 'revoked';
			$this->assertSame(
				'commerce_seller_not_found',
				$this->ability->execute(
					array(
						'type' => 'promoter',
						'id'   => 88,
					)
				)->get_error_code()
			);
		}

		public function test_unreadable_promoter_organization_returns_its_error(): void {
			$GLOBALS['cs_orgs'][88] = new \WP_Error( 'promoter_organization_corrupt_status' );
			$this->assertSame(
				'promoter_organization_corrupt_status',
				$this->ability->execute(
					array(
						'type' => 'promoter',
						'id'   => 88,
					)
				)->get_error_code()
			);
		}

		public function test_rejects_invalid_and_unknown_sellers(): void {
			foreach ( array(
				array(
					'type' => 'artist',
					'id'   => 1,
				),
				array(
					'type' => 'venue',
					'id'   => '1524',
				),
				array(
					'type' => 'venue',
					'id'   => 0,
				),
			) as $input ) {
				$this->assertSame( 'invalid_commerce_seller', $this->ability->execute( $input )->get_error_code() );
			}
			$this->assertSame(
				'commerce_seller_not_found',
				$this->ability->execute(
					array(
						'type' => 'venue',
						'id'   => 88,
					)
				)->get_error_code()
			);
		}

		public function test_sellers_resolve_by_slug_for_storefront_paths(): void {
			$GLOBALS['cs_user'] = 0;
			$venue              = $this->ability->execute(
				array(
					'type' => 'venue',
					'slug' => 'lo-fi-brewing',
				)
			);
			$this->assertSame( array( 1524, 'lo-fi-brewing' ), array( $venue['id'], $venue['slug'] ) );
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
			$this->assertSame( 7, $GLOBALS['cs_blog'] );
		}

		public function test_anonymous_visitors_get_public_identity_without_authority(): void {
			$GLOBALS['cs_user'] = 0;
			$venue              = $this->ability->execute(
				array(
					'type' => 'venue',
					'id'   => 1524,
				)
			);
			$this->assertSame( 'Lo-Fi Brewing', $venue['name'] );
			$this->assertFalse( $venue['can_manage_finances'] );
			$promoter = $this->ability->execute(
				array(
					'type' => 'promoter',
					'id'   => 88,
				)
			);
			$this->assertSame( 'https://events.example/venue-settings/?identity=promoter:88', $promoter['manage_url'] );
			$this->assertFalse( $promoter['can_manage_finances'] );
			$this->ability->register();
			$this->assertSame( '__return_true', $GLOBALS['cs_abilities']['extrachill/get-commerce-seller']['permission_callback'] );
		}
	}
}
