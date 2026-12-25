<?php
/**
 * The order seller record and seller-scoped listings, in both WooCommerce order stores.
 *
 * @package ExtraChillShop
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerListingTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** One ID shared by an artist, a venue and a promoter, so only the type tells them apart. */
	private const ID    = 1226;
	private const VENUE = array( 'type' => 'venue', 'id' => self::ID );

	/** @var array<string,WC_Product> Products by seller type; `platform` has no seller. */
	private array $products = array();

	/** @var WC_Order[] Two artist lines, venue, two venue lines, promoter, mixed, platform. */
	private array $orders = array();

	/** @var array[] Arguments of every order query, leaving out WooCommerce's own lookup of an order's refunds. */
	private array $queries = array();

	public function set_up(): void {
		$this->set_up_shop();
		$this->become_network_admin();
		$this->products['platform'] = $this->create_product( null );
		foreach ( array( 'artist', 'venue', 'promoter' ) as $type ) {
			$this->products[ $type ] = $this->create_product( array( 'type' => $type, 'id' => self::ID ), '10', array( 'name' => $type ) );
		}
		add_filter(
			'woocommerce_order_query_args',
			function ( $args ) {
				if ( 'shop_order_refund' !== ( $args['type'] ?? '' ) ) {
					$this->queries[] = $args;
				}
				return $args;
			}
		);
	}

	/** @return array<string,array{0:bool}> */
	public static function order_stores(): array {
		return array(
			'posts' => array( false ),
			'HPOS'  => array( true ),
		);
	}

	/** Choose the order store and create the orders in it. */
	private function use_store( bool $hpos ): void {
		if ( $hpos ) {
			wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		}
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
		foreach ( array( array( 'artist', 'artist' ), array( 'venue' ), array( 'venue', 'venue' ), array( 'promoter' ), array( 'venue', 'promoter' ), array( 'platform' ) ) as $types ) {
			$this->orders[] = $this->place_order( $types );
		}
		$this->queries = array();
	}

	/** Place an order with one $10 line per seller type, as WooCommerce checkout does. */
	private function place_order( array $types, array $meta = array(), string $status = 'processing' ): WC_Order {
		$order = wc_create_order();
		foreach ( $types as $type ) {
			$order->add_product( $this->products[ $type ] );
		}
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->calculate_totals( false );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		remove_action( 'woocommerce_order_status_processing', 'extrachill_shop_notify_sellers_of_order' );
		$order->update_status( $status );
		return $this->reload( $order );
	}

	private function list_orders( array $input ): array {
		$result = wp_get_ability( 'extrachill/shop-list-orders' )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** IDs, lowest first. */
	private function ids( array $orders ): array {
		$ids = array_map( static fn( $order ) => $order instanceof WC_Order ? $order->get_id() : $order['id'], $orders );
		sort( $ids );
		return $ids;
	}

	/** @dataProvider order_stores */
	public function test_order_seller_is_one_key_derived_from_line_items( bool $hpos ): void {
		$this->use_store( $hpos );
		$this->assertSame(
			array( 'artist:1226', 'venue:1226', 'venue:1226', 'promoter:1226', '', '' ),
			array_map( static fn( $order ) => $order->get_meta( '_extrachill_seller' ), $this->orders ),
			'Mixed and platform orders have no seller.'
		);
		$this->assertFalse( $this->orders[4]->meta_exists( '_extrachill_seller' ) );
		$this->assertFalse( $this->orders[5]->meta_exists( '_extrachill_seller' ) );

		// Replays are no-ops.
		$writes = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query ) ) {
					$writes[] = $query;
				}
				return $query;
			}
		);
		extrachill_shop_index_order_seller( $this->orders[0] );
		$this->assertSame( array(), $writes );
	}

	/** @dataProvider order_stores */
	public function test_checkout_freezes_the_order_seller( bool $hpos ): void {
		$this->use_store( $hpos );
		$order = $this->orders[1];
		$order->update_meta_data( '_extrachill_checkout_sessions', array( 'cs_1' => 'acct_venue' ) );
		$order->save();
		extrachill_shop_set_product_seller( $this->products['venue']->get_id(), array( 'type' => 'promoter', 'id' => self::ID ) );
		extrachill_shop_index_order_seller( $order );
		$this->assertSame( 'venue:1226', $this->reload( $order )->get_meta( '_extrachill_seller' ) );

		// An order checkout has not bound follows its products.
		extrachill_shop_index_order_seller( $this->orders[2] );
		$this->assertSame( 'promoter:1226', $this->reload( $this->orders[2] )->get_meta( '_extrachill_seller' ) );
	}

	/** @dataProvider order_stores */
	public function test_order_listing_scopes_all_seller_types_and_paginates( bool $hpos ): void {
		$this->use_store( $hpos );
		foreach ( array( 'artist' => 1, 'venue' => 2, 'promoter' => 1 ) as $type => $total ) {
			$input  = array( 'seller' => array( 'type' => $type, 'id' => self::ID ), 'per_page' => 1 );
			$result = $this->list_orders( $input );
			$this->assertSame( $total, $result['total'] );
			$this->assertSame( $total, $result['total_pages'] );
			$this->assertCount( 1, $result['orders'] );
			$this->assertNotEmpty( $result['orders'][0]['items'] );
			foreach ( $result['orders'][0]['items'] as $item ) {
				$this->assertSame( $type, extrachill_shop_get_product_seller( $item['product_id'] )['type'] );
			}
			$this->assertSame( $total, $result['needs_fulfillment_count'] );
			$this->assertSame( array(), $this->list_orders( $input + array( 'page' => $total + 1 ) )['orders'] );
		}
		$this->assertSame( 'missing_seller', extrachill_shop_ability_list_orders( array( 'artist_id' => self::ID ) )->get_error_code() );
		$this->assertNotEmpty( $this->queries );
		foreach ( $this->queries as $args ) {
			$this->assertGreaterThan( 0, $args['limit'] );
		}
	}

	public function test_product_queries_use_seller_meta_and_bounded_pagination(): void {
		foreach ( array( 'artist', 'venue', 'promoter' ) as $type ) {
			$seller = array( 'type' => $type, 'id' => self::ID );
			$ids    = array( $this->products[ $type ]->get_id() );
			for ( $i = 0; $i < 6; $i++ ) {
				$ids[] = $this->create_product( $seller )->get_id();
			}
			$this->create_product( array( 'type' => $type, 'id' => 122 ) );
			rsort( $ids );
			$list = fn( int $page ) => array_column( wp_get_ability( 'extrachill/shop-list-products' )->execute( array( 'seller' => $seller, 'page' => $page, 'per_page' => 5 ) ), 'id' );
			$this->assertSame( array_slice( $ids, 0, 5 ), $list( 1 ) );
			$this->assertSame( array_slice( $ids, 5 ), $list( 2 ) );
		}
		$this->assertSame( 'missing_seller', extrachill_shop_ability_list_products( array( 'artist_id' => self::ID ) )->get_error_code() );
	}

	public function test_unauthorized_seller_is_refused_by_both_abilities(): void {
		$input = array( 'seller' => $this->seller );
		foreach ( array( 'shop-list-orders', 'shop-list-products' ) as $name ) {
			$ability = wp_get_ability( 'extrachill/' . $name );
			wp_set_current_user( self::factory()->user->create() );
			$this->assertSame( 'cannot_manage_seller', $ability->check_permissions( $input )->get_error_code() );
			wp_set_current_user( $this->owner );
			$this->assertTrue( $ability->check_permissions( $input ) );
		}
	}

	/** @dataProvider order_stores */
	public function test_second_page_and_disputed_orders_in_each_store( bool $hpos ): void {
		$this->use_store( $hpos );
		$disputed = $this->place_order( array( 'venue' ), array( '_extrachill_dispute' => 'dp_1' ), 'on-hold' );
		$first    = $this->list_orders( array( 'seller' => self::VENUE, 'per_page' => 1 ) );
		$second   = $this->list_orders( array( 'seller' => self::VENUE, 'per_page' => 1, 'page' => 2 ) );
		$this->assertCount( 1, $second['orders'] );
		$this->assertNotSame( $first['orders'][0]['id'], $second['orders'][0]['id'] );

		// All includes disputed orders; the Needs Fulfillment count leaves them out.
		$this->assertSame( 3, $second['total'] );
		$this->assertSame( 2, $second['needs_fulfillment_count'] );
		$this->assertContains( $disputed->get_id(), $this->ids( $this->list_orders( array( 'seller' => self::VENUE ) )['orders'] ) );
	}

	/** @dataProvider order_stores */
	public function test_ticket_orders_never_reach_the_orders_tab( bool $hpos ): void {
		$this->use_store( $hpos );
		$ticket = wc_create_order( array( 'status' => 'processing' ) );
		$ticket->update_meta_data( '_extrachill_seller', 'venue:1226' );
		$ticket->update_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META, EXTRACHILL_SHOP_TICKET_KIND );
		$ticket->save();
		$merch = $this->ids( array( $this->orders[1], $this->orders[2] ) );
		foreach ( array( 'all', 'needs_fulfillment' ) as $status ) {
			$result = $this->list_orders( array( 'seller' => self::VENUE, 'status' => $status ) );
			$this->assertSame( $merch, $this->ids( $result['orders'] ) );
			$this->assertSame( 2, $result['needs_fulfillment_count'] );
		}

		// The merch tools refuse a ticket order even when its seller matches.
		$ticket = $this->reload( $ticket );
		$this->assertFalse( extrachill_shop_order_has_seller( $ticket, self::VENUE ) );
		$this->assertNull( extrachill_shop_get_order_seller_record( $ticket ) );
		$this->assertSame( self::VENUE, extrachill_shop_get_order_seller( $ticket ) );
		$ticket->delete_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META );
		$this->assertTrue( extrachill_shop_order_has_seller( $ticket, self::VENUE ) );
	}

	/** @dataProvider order_stores */
	public function test_needs_fulfillment_query_excludes_disputed_orders( bool $hpos ): void {
		$this->use_store( $hpos );
		$settled   = $this->place_order( array( 'venue' ), array( '_extrachill_dispute' => '' ), 'on-hold' );
		$disputed  = $this->place_order( array( 'venue' ), array( '_extrachill_dispute' => 'dp_1' ), 'on-hold' );
		$completed = $this->place_order( array( 'venue' ), array(), 'completed' );
		$open      = array( $this->orders[1], $this->orders[2], $settled );

		$result = $this->list_orders( array( 'seller' => self::VENUE, 'status' => 'needs_fulfillment' ) );
		$this->assertSame( $this->ids( $open ), $this->ids( $result['orders'] ) );
		$this->assertSame( 3, $result['needs_fulfillment_count'] );

		$result = $this->list_orders( array( 'seller' => self::VENUE ) );
		$this->assertSame( $this->ids( array( ...$open, $disputed, $completed ) ), $this->ids( $result['orders'] ) );
		$this->assertSame( array( $completed->get_id() ), $this->ids( $this->list_orders( array( 'seller' => self::VENUE, 'status' => 'completed' ) )['orders'] ) );
	}

	public function test_cpt_adapter_excludes_disputed_orders_when_asked(): void {
		$query = extrachill_shop_order_seller_cpt_query( array(), array( 'extrachill_seller' => 'venue:1226', 'extrachill_exclude_disputed' => true ) );
		$this->assertSame( extrachill_shop_not_disputed_meta_clause(), $query['meta_query'][1] );
		$this->assertSame( 'NOT EXISTS', $query['meta_query'][1][0]['compare'] );
		$this->assertCount( 1, extrachill_shop_order_seller_cpt_query( array(), array( 'extrachill_seller' => 'venue:1226' ) )['meta_query'] );
	}

	/** @dataProvider order_stores */
	public function test_seller_constraint_is_exact( bool $hpos ): void {
		$this->use_store( $hpos );
		foreach ( array( 122, 12260 ) as $id ) {
			$this->assertSame( 0, $this->list_orders( array( 'seller' => array( 'type' => 'venue', 'id' => $id ) ) )['total'] );
		}
		$query = extrachill_shop_order_seller_cpt_query( array(), array( 'extrachill_seller' => 'venue:1226' ) );
		$this->assertSame( array( 'key' => '_extrachill_seller', 'value' => 'venue:1226' ), $query['meta_query'][0] );
	}
}
