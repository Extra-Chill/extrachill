<?php
/**
 * Limited presales: product abilities, WooCommerce boundaries, and fulfillment.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Existing isolated shop test harness and its doubles.
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ProductApprovalTest.php';
require_once __DIR__ . '/ShopManagerTest.php';
require_once __DIR__ . '/SellerListingTest.php';
require_once __DIR__ . '/fixtures/ticket-wc-orders.php';
require_once __DIR__ . '/fixtures/presale-checkout.php';
require_once dirname( __DIR__ ) . '/inc/abilities/shop-create-product.php';
require_once dirname( __DIR__ ) . '/inc/abilities/shop-update-product.php';
require_once dirname( __DIR__ ) . '/inc/abilities/shop-list-products.php';
require_once dirname( __DIR__ ) . '/inc/core/presale-checkout.php';

if ( ! function_exists( 'wp_get_object_terms' ) ) {
	function wp_get_object_terms( $id, $taxonomy, $args = array() ) {
		return $GLOBALS['test_presale_terms'][ $id ][ $taxonomy ] ?? array();
	}
}

// Shared with InPersonSalesTest: whichever file loads first defines it, so
// behavior is driven by $GLOBALS['test_term_by'] rather than the definition.
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy = '' ) {
		return isset( $GLOBALS['test_term_by'] ) ? ( $GLOBALS['test_term_by'] )( $field, $value, $taxonomy ) : false;
	}
}

/** Stock-write spy, not an inventory implementation. */
class PresaleProductDouble {
	public function __construct( private int $id ) {}
	public function set_manage_stock( $manage ) { update_post_meta( $this->id, '_manage_stock', $manage ? 'yes' : 'no' ); }
	public function set_backorders( $backorders ) { update_post_meta( $this->id, '_backorders', $backorders ); }
	public function set_stock_quantity( $quantity ) { update_post_meta( $this->id, '_stock', $quantity ?? '' ); }
	public function set_stock_status( $status ) { update_post_meta( $this->id, '_stock_status', $status ); }
	public function save() {}
}

/** Minimal variable parent for exercising the presale conversion path. */
class WC_Product_Variable extends PresaleProductDouble {
	public function get_children() { return array( 502, 503 ); }
}

class PresaleOrderItem extends WC_Order_Item_Product {
	public function __construct( private int $presale_product, int $quantity, string $size = '' ) {
		$this->quantity = $quantity;
		$this->meta     = array( 'pa_size' => $size );
	}
	public function get_product_id() { return $this->presale_product; }
	public function get_quantity() { return $this->quantity; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() {}
}

final class PresaleTest extends TestCase {
	private const PRODUCT = 501;

	private const SETTINGS = array(
		'presale'                => true,
		'presale_cap'            => 10,
		'presale_ships_by'       => '2027-06-01',
		'presale_acknowledgment' => 'This run of {cap} ships by {date}.',
	);

	protected function setUp(): void {
		$GLOBALS['test_term_by'] = static fn( $field, $size, $taxonomy ) => 'pa_size' === $taxonomy ? (object) array( 'name' => strtoupper( $size ) ) : false;
		$GLOBALS['test_inserted_posts'] = array();
		$GLOBALS['test_post_meta'][ self::PRODUCT ] = array();
		$GLOBALS['test_posts'][ self::PRODUCT ] = (object) array(
			'ID' => self::PRODUCT,
			'post_type' => 'product',
			'post_title' => 'Tour tee',
			'post_content' => 'Help fund our tour.',
			'post_status' => 'draft',
		);
		$GLOBALS['test_wc_products'][ self::PRODUCT ] = new PresaleProductDouble( self::PRODUCT );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['test_term_by'], $GLOBALS['test_presale_cart'], $GLOBALS['test_presale_field'], $GLOBALS['test_feature_denied'], $GLOBALS['test_inserted_posts'] );
		unset( $GLOBALS['test_posts'][ self::PRODUCT ] );
		foreach ( array( 501, 502, 503 ) as $id ) {
			unset( $GLOBALS['test_wc_products'][ $id ], $GLOBALS['test_post_meta'][ $id ] );
		}
	}

	public function test_create_and_update_save_and_return_presale_settings(): void {
		$created = extrachill_shop_ability_create_product( self::SETTINGS + array(
			'name' => 'Tour tee',
			'price' => 20,
			'seller' => array( 'type' => 'artist', 'id' => 12 ),
		) );
		$this->assertSame( self::SETTINGS, array_intersect_key( $created, self::SETTINGS ) );
		$this->assertSame( 10, $created['stock_quantity'] );
		$this->assertSame( 'yes', get_post_meta( self::PRODUCT, '_extrachill_presale', true ) );

		update_post_meta( self::PRODUCT, '_stock', 4 );
		$updated = extrachill_shop_ability_update_product( array(
			'id' => self::PRODUCT,
			'presale_ships_by' => '2027-05-31',
			'manage_stock' => false,
			'stock_quantity' => 900,
		) );
		$this->assertTrue( $updated['presale'] );
		$this->assertSame( 10, $updated['presale_cap'] );
		$this->assertSame( 4, $updated['stock_quantity'] );
		$this->assertSame( '2027-05-31', $updated['presale_ships_by'] );
		$this->assertSame( '2027-05-31', get_post_meta( self::PRODUCT, '_extrachill_presale_ships_by', true ) );
	}

	public function test_rollout_gate_blocks_presale_input_for_ineligible_users(): void {
		$this->assertSame( 'team', extrachill_shop_presale_ceiling( array() )['shop_presale'] );
		$GLOBALS['test_feature_denied'] = array( 0, get_current_user_id() );
		$this->assertFalse( extrachill_shop_can_configure_presale() );
		$this->assertSame( 'presale_unavailable', extrachill_shop_ability_create_product( self::SETTINGS )->get_error_code() );
		$this->assertSame( 'presale_unavailable', extrachill_shop_ability_update_product( array( 'id' => self::PRODUCT, 'presale' => false ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['test_inserted_posts'] );
	}

	public function test_presales_require_a_valid_date_and_positive_cap(): void {
		$this->assertSame( 'invalid_presale', extrachill_shop_prepare_presale( array( 'presale' => true ) )->get_error_code() );
		$this->assertSame( 'invalid_presale', extrachill_shop_prepare_presale( array( 'presale_ships_by' => '2027-02-29' ) + self::SETTINGS )->get_error_code() );
	}

	public function test_sizes_inherit_the_one_woo_stock_pool_and_sold_out_edits_do_not_refill_it(): void {
		$GLOBALS['test_wc_products'][501] = new WC_Product_Variable( 501 );
		foreach ( array( 502, 503 ) as $id ) {
			$GLOBALS['test_wc_products'][ $id ] = new PresaleProductDouble( $id );
			update_post_meta( $id, '_manage_stock', 'yes' );
			update_post_meta( $id, '_stock', 100 );
		}
		extrachill_shop_ability_update_product( array( 'id' => self::PRODUCT ) + self::SETTINGS );
		foreach ( array( 502, 503 ) as $id ) {
			$this->assertSame( 'no', get_post_meta( $id, '_manage_stock', true ) );
			$this->assertSame( '', get_post_meta( $id, '_stock', true ) );
		}
		$this->assertSame( 'yes', get_post_meta( 501, '_manage_stock', true ) );
		$this->assertSame( 'no', get_post_meta( 501, '_backorders', true ) );
		$this->assertSame( 10, get_post_meta( 501, '_stock', true ) );
		// Stand in for WooCommerce decrementing the shared parent stock for two sizes.
		update_post_meta( 501, '_stock', 10 - 4 - 6 );
		update_post_meta( 501, '_stock_status', 'outofstock' );
		$updated = extrachill_shop_ability_update_product( array( 'id' => self::PRODUCT ) + self::SETTINGS );
		$this->assertSame( 0, $updated['stock_quantity'] );
		$this->assertSame( 'outofstock', get_post_meta( 501, '_stock_status', true ) );
	}

	private function presale_cart(): void {
		extrachill_shop_save_presale( self::PRODUCT, extrachill_shop_prepare_presale( self::SETTINGS ) );
		$GLOBALS['test_presale_cart'] = new class() extends WC_Cart {
			public function get_cart() {
				return array( array( 'product_id' => 501, 'variation_id' => 502 ), array( 'product_id' => 501, 'variation_id' => 503 ) );
			}
		};
	}

	public function test_conditional_checkout_checkbox_and_missing_or_false_submission(): void {
		extrachill_shop_register_presale_field();
		$field = $GLOBALS['test_presale_field'];
		$this->assertSame( EXTRACHILL_SHOP_PRESALE_FIELD, $field['id'] );
		$this->assertSame( 'checkbox', $field['type'] );
		$this->assertSame( extrachill_shop_presale_field_condition( true ), $field['required'] );
		$this->assertSame( extrachill_shop_presale_field_condition( false ), $field['hidden'] );

		$order = new PresaleTestOrder( array() );
		extrachill_shop_validate_presale_submission( $order, new WP_REST_Request( 'POST' ) );
		$this->presale_cart();
		extrachill_shop_validate_presale_submission( $order, new WP_REST_Request( 'PATCH' ) );
		foreach ( array( array(), array( EXTRACHILL_SHOP_PRESALE_FIELD => false ) ) as $fields ) {
			try {
				extrachill_shop_validate_presale_submission( $order, new WP_REST_Request( 'POST', $fields ) );
				$this->fail( 'Presale POST must not proceed without acknowledgment.' );
			} catch ( RouteException $error ) {
				$this->assertSame( 'presale_acknowledgment_required', $error->error_code );
				$this->assertSame( 400, $error->getCode() );
				$this->assertStringContainsString( 'acknowledge the presale', $error->getMessage() );
			}
		}
	}

	public function test_seller_totals_combine_paid_orders_across_pages(): void {
		$this->presale_cart();
		$orders = array();
		foreach ( array( 2, 4 ) as $quantity ) {
			$order = new PresaleTestOrder( array( new PresaleOrderItem( self::PRODUCT, $quantity, 'm' ) ) );
			$order->update_meta_data( '_wc_other/' . EXTRACHILL_SHOP_PRESALE_FIELD, '1' );
			extrachill_shop_record_presale_acceptance( $order );
			$orders[] = $order;
		}
		$GLOBALS['test_wc_get_orders_callback'] = function ( $args ) use ( $orders ) {
			$this->assertSame( array( 'wc-processing', 'wc-completed' ), $args['status'] );
			$this->assertSame( 'artist:12', $args['extrachill_seller'] );
			$this->assertTrue( $args['extrachill_exclude_disputed'] );
			return (object) array( 'orders' => array( $orders[ $args['paged'] - 1 ] ), 'max_num_pages' => 2 );
		};
		try {
			$totals = extrachill_shop_seller_presale_totals( array( 'type' => 'artist', 'id' => 12 ) );
			$this->assertCount( 1, $totals );
			$this->assertSame( array( 'M' => 6 ), $totals[0]['sizes'] );
		} finally {
			unset( $GLOBALS['test_wc_get_orders_callback'] );
		}
	}

	public function test_accepted_submission_snapshots_terms_and_groups_sizes_for_fulfillment(): void {
		$this->presale_cart();
		$order = new PresaleTestOrder( array( new PresaleOrderItem( 501, 2, 's' ), new PresaleOrderItem( 501, 4, 'm' ), new PresaleOrderItem( 501, 1, 's' ), new PresaleOrderItem( 900, 1 ) ) );
		// The Store API persists additional_fields before firing the update hook.
		$order->update_meta_data( '_wc_other/' . EXTRACHILL_SHOP_PRESALE_FIELD, '1' );
		extrachill_shop_validate_presale_submission( $order, new WP_REST_Request( 'POST', array( EXTRACHILL_SHOP_PRESALE_FIELD => true ) ) );
		extrachill_shop_record_presale_acceptance( $order );
		$this->assertTrue( $order->saved );
		$this->assertSame( 'Tour tee — Presale cap: 10. Ships by 2027-06-01. This run of 10 ships by 2027-06-01.', $order->get_meta( '_extrachill_presale_accepted_text' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $order->get_meta( '_extrachill_presale_accepted_at' ) );

		delete_post_meta( self::PRODUCT, '_extrachill_presale' );
		$breakdown = extrachill_shop_presale_size_breakdown( $order );
		$this->assertCount( 1, $breakdown );
		$this->assertSame( array( 'S' => 3, 'M' => 4 ), $breakdown[0]['sizes'] );
		$this->assertSame( 'Presale: Tour tee — ships by 2027-06-01 — S×3, M×4', extrachill_shop_presale_breakdown_text( $breakdown[0] ) );
	}
}
