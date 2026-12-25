<?php
/**
 * Shop-owned commerce state and architecture boundaries.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class CommerceStateMigrationTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private static function artist( int $id ): array {
		return array(
			'type' => 'artist',
			'id'   => $id,
		);
	}

	public function test_typed_seller_records_do_not_collide(): void {
		foreach ( array( 'artist', 'venue', 'promoter' ) as $type ) {
			$seller = array(
				'type' => $type,
				'id'   => 9,
			);
			$this->assertTrue( extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_' . $type ) ) );
			$this->assertSame( $seller, extrachill_shop_get_seller_stripe_account_record( $seller )['seller'] );
			$this->assertTrue( extrachill_shop_update_stripe_account_by_id( 'acct_' . $type, 'active', true ) );
			$this->assertSame( 'active', extrachill_shop_get_seller_stripe_account_record( $seller )['status'] );
		}
		$this->assertSame( 'acct_artist', extrachill_shop_get_seller_stripe_account_record( self::artist( 9 ) )['account_id'] );
	}

	public function test_artist_era_option_and_integer_index_are_ignored(): void {
		// The legacy per-artist option and integer reverse index are gone (#1401).
		update_option( 'extrachill_shop_stripe_artist_9', array( 'account_id' => 'acct_old', 'status' => 'pending' ) );
		update_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', 'acct_old' ), 9 );
		$this->assertFalse( extrachill_shop_get_seller_stripe_account_record( self::artist( 9 ) ) );
		$this->assertFalse( get_option( 'extrachill_shop_stripe_seller_artist:9', false ) );
		$this->assertFalse( extrachill_shop_update_stripe_account_by_id( 'acct_old', 'active', true ) );
	}

	/** @dataProvider invalid_sellers */
	public function test_invalid_sellers_are_rejected( $seller ): void {
		$this->assertWPError( extrachill_shop_validate_seller_ref( $seller ) );
		$this->assertFalse( extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_invalid' ) ) );
	}

	public static function invalid_sellers(): array {
		return array(
			'null'         => array( null ),
			'empty'        => array( array() ),
			'negative ID'  => array( array( 'type' => 'venue', 'id' => -1 ) ),
			'text ID'      => array( array( 'type' => 'venue', 'id' => '9' ) ),
			'unknown type' => array( array( 'type' => 'other', 'id' => 9 ) ),
		);
	}

	public function test_conflicting_account_bindings_are_rejected(): void {
		$this->assertTrue( extrachill_shop_set_seller_stripe_account_record( self::artist( 9 ), array( 'account_id' => 'acct_one' ) ) );
		$this->assertFalse( extrachill_shop_set_seller_stripe_account_record( array( 'type' => 'venue', 'id' => 9 ), array( 'account_id' => 'acct_one' ) ) );
		$this->assertFalse( extrachill_shop_set_seller_stripe_account_record( self::artist( 9 ), array( 'account_id' => 'acct_two' ) ) );
		$this->assertSame( 'acct_one', extrachill_shop_get_seller_stripe_account_record( self::artist( 9 ) )['account_id'] );
	}

	public function test_source_grant_is_exact_and_configuration_driven(): void {
		$secret = str_repeat( 's', 32 );
		$grant  = extrachill_shop_priority_boost_build_source_grant(
			array(
				'source_site_id' => 3,
				'target_site_id' => 7,
				'target_host'    => 'EVENTS.EXTRACHILL.COM',
				'active_key_id'  => 'current',
				'keys'           => array( 'current' => $secret ),
			)
		);

		$this->assertSame( 'extrachill.events.priority-boost', $grant['service_id'] );
		$this->assertSame( 'extrachill/events:priority-boost', $grant['scope'] );
		$this->assertSame( 'POST', $grant['method'] );
		$this->assertSame( '/wp-abilities/v1/abilities/extrachill/grant-event-priority-boost/run', $grant['route'] );
		$this->assertSame( 'events.extrachill.com', $grant['target_host'] );
		$this->assertSame( 'current', $grant['active_key_id'] );
		$this->assertSame( $secret, $grant['keys']['current'] );
	}

	public function test_unconfigured_or_wrong_source_grant_fails_closed(): void {
		$this->assertNull(
			extrachill_shop_priority_boost_build_source_grant(
				array(
					'source_site_id' => 3,
					'target_site_id' => 7,
					'target_host'    => 'events.extrachill.com',
					'active_key_id'  => 'missing',
					'keys'           => array( 'current' => str_repeat( 's', 32 ) ),
				)
			)
		);
		$this->assertCount( 1, extrachill_shop_register_priority_boost_source_grant( array() ) );
		// Keys removed (e.g. an override clearing them) means no grant at all.
		add_filter( 'extrachill_shop_priority_boost_service_assertion_keys', '__return_empty_array' );
		$this->assertSame( array(), extrachill_shop_register_priority_boost_source_grant( array() ) );
	}

	public function test_canonical_artist_identity_uses_artist_read_contract(): void {
		$seller = $this->create_artist( 'Canonical Artist' );
		$urls   = array();
		$hosts  = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$urls, &$hosts ) {
				$urls[]  = (string) wp_parse_url( $url, PHP_URL_PATH );
				$hosts[] = $args['headers']['Host'] ?? '';
				return $pre;
			},
			0,
			3
		);

		$artist = extrachill_shop_get_canonical_artist( $seller['id'] );

		$this->assertSame( $seller['id'], $artist['id'] );
		$this->assertSame( 'Canonical Artist', $artist['name'] );
		$this->assertSame( array( 'artist.extrachill.com' ), $hosts );
		$this->assertCount( 1, $urls );
		$this->assertStringEndsWith( '/wp-abilities/v1/abilities/extrachill/artist-get/run', $urls[0] );
		$this->assertSame( 'GET', $this->requests_to( 'artist-get' )[0]['method'] );
	}

	public function test_public_stripe_status_omits_raw_account_reference(): void {
		// Stored without a sync time, so the status is read from Stripe.
		$seller = self::artist( 12 );
		$this->assertTrue( extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_sensitive' ) ) );
		$this->stripe->accounts['acct_sensitive'] = array(
			'charges_enabled'   => true,
			'payouts_enabled'   => true,
			'details_submitted' => true,
		);

		$result = extrachill_shop_ability_stripe_status( array( 'seller' => $seller ) );

		$this->assertCount( 1, $this->stripe->requests( 'GET accounts/acct_sensitive' ) );
		$this->assertArrayNotHasKey( 'account_id', $result );
		$this->assertStringNotContainsString( 'acct_sensitive', wp_json_encode( $result ) );
		$this->assertTrue( $result['can_receive_payments'] );
	}

	public function test_live_paths_contain_no_direct_artist_or_events_writes(): void {
		$source = '';
		foreach ( array( 'stripe/stripe-connect.php', 'abilities/shop-stripe-status.php', 'abilities/shop-stripe-dashboard-link.php', 'products/priority-boost.php' ) as $file ) {
			$source .= file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/' . $file );
		}

		$this->assertStringNotContainsString( 'switch_to_blog(', $source );
		$this->assertStringNotContainsString( 'update_post_meta( $event_id', $source );
		$this->assertStringNotContainsString( "'_stripe_connect_account_id'", $source );
		$this->assertStringNotContainsString( "wp_cache_delete( 'extrachill_priority_event_ids'", $source );
		$this->assertStringNotContainsString( 'wp_set_object_terms(', file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/core/artist-product-meta.php' ) );
	}
}
