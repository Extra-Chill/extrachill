<?php
/**
 * Limited presales on real WordPress and WooCommerce: product abilities,
 * shared stock, checkout consent, and fulfillment.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class PresaleTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const SETTINGS = array(
		'presale'                => true,
		'presale_cap'            => 10,
		'presale_ships_by'       => '2027-06-01',
		'presale_acknowledgment' => 'This run of {cap} ships by {date}.',
	);

	/** An artist whose owner is on the team, so presale is available to them. */
	private array $artist;

	public function set_up(): void {
		$this->set_up_shop();
		$this->become_network_admin();
		$this->artist = $this->create_artist( 'The Band', get_current_user_id() );
	}

	/** A published "Tour tee" in S and M, optionally on presale. */
	private function tee( bool $presale = true ): array {
		list( $product, $sizes ) = $this->create_sized_product( $this->artist, array( 'S' => '20', 'M' => '20' ), 'Tour tee' );
		if ( $presale ) {
			extrachill_shop_save_presale( $product, extrachill_shop_prepare_presale( self::SETTINGS ) );
		}
		return array( $product, $sizes );
	}

	private function update( int $product, array $input ) {
		return extrachill_shop_ability_update_product( array( 'id' => $product ) + $input );
	}

	/** Put both sizes in the cart. */
	private function fill_cart( int $product, array $sizes ): void {
		wc_load_cart();
		foreach ( $sizes as $name => $variation ) {
			$this->assertNotFalse( WC()->cart->add_to_cart( $product, 1, $variation, array( 'attribute_pa_size' => strtolower( $name ) ) ), implode( ' ', array_column( wc_get_notices( 'error' ), 'notice' ) ) );
		}
	}

	/**
	 * An order whose acknowledgment the Store API has saved.
	 *
	 * @param array<int,array{0:int,1:int}> $lines Product (or variation) ID and quantity.
	 */
	private function acknowledged_order( array $lines ): WC_Order {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		foreach ( $lines as list( $product, $quantity ) ) {
			$order->add_product( wc_get_product( $product ), $quantity );
		}
		// The Store API persists additional_fields before firing the update hook.
		Package::container()->get( CheckoutFields::class )->persist_field_for_order( EXTRACHILL_SHOP_PRESALE_FIELD, true, $order, 'other' );
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	private function submission( string $method, array $fields = array() ): WP_REST_Request {
		$request = new WP_REST_Request( $method, '/wc/store/v1/checkout' );
		$request->set_param( 'additional_fields', $fields );
		return $request;
	}

	public function test_create_and_update_save_and_return_presale_settings(): void {
		$created = extrachill_shop_ability_create_product( self::SETTINGS + array( 'name' => 'Tour tee', 'price' => 20, 'seller' => $this->artist ) );
		$this->assertSame( self::SETTINGS, array_intersect_key( $created, self::SETTINGS ) );
		$this->assertSame( 10, $created['stock_quantity'] );
		$this->assertSame( 'yes', get_post_meta( $created['id'], '_extrachill_presale', true ) );

		wc_update_product_stock( $created['id'], 6, 'decrease' );
		$updated = $this->update(
			$created['id'],
			array(
				'presale_ships_by' => '2027-05-31',
				'manage_stock'     => false,
				'stock_quantity'   => 900,
			)
		);
		$this->assertTrue( $updated['presale'] );
		$this->assertSame( 10, $updated['presale_cap'] );
		$this->assertSame( 4, $updated['stock_quantity'] );
		$this->assertSame( '2027-05-31', $updated['presale_ships_by'] );
		$this->assertSame( '2027-05-31', get_post_meta( $created['id'], '_extrachill_presale_ships_by', true ) );
	}

	public function test_rollout_gate_blocks_presale_input_for_ineligible_users(): void {
		$this->assertSame( 'team', extrachill_shop_presale_ceiling( array() )['shop_presale'] );
		$this->assertTrue( extrachill_shop_can_configure_presale() );
		list( $product ) = $this->tee( false );
		$products        = wp_count_posts( 'product' );
		// The seller's owner is not on the team; neither is a visitor.
		foreach ( array( $this->owner, 0 ) as $user ) {
			wp_set_current_user( $user );
			$this->assertFalse( extrachill_shop_can_configure_presale() );
			$this->assertSame( 'presale_unavailable', extrachill_shop_ability_create_product( self::SETTINGS )->get_error_code() );
			$this->assertSame( 'presale_unavailable', $this->update( $product, array( 'presale' => false ) )->get_error_code() );
		}
		$this->assertEquals( $products, wp_count_posts( 'product' ) );
	}

	public function test_presales_require_a_valid_date_and_positive_cap(): void {
		$this->assertSame( 'invalid_presale', extrachill_shop_prepare_presale( array( 'presale' => true ) )->get_error_code() );
		$this->assertSame( 'invalid_presale', extrachill_shop_prepare_presale( array( 'presale_ships_by' => '2027-02-29' ) + self::SETTINGS )->get_error_code() );
	}

	public function test_sizes_inherit_the_one_woo_stock_pool_and_sold_out_edits_do_not_refill_it(): void {
		list( $product, $sizes ) = $this->tee( false );
		$this->assertSame( 20, wc_get_product( $sizes['S'] )->get_stock_quantity() );
		$this->assertIsArray( $this->update( $product, self::SETTINGS ) );
		foreach ( $sizes as $id ) {
			$this->assertSame( 'no', get_post_meta( $id, '_manage_stock', true ) );
			$this->assertSame( '', (string) get_post_meta( $id, '_stock', true ) );
			$this->assertSame( $product, wc_get_product( $id )->get_stock_managed_by_id() );
		}
		$this->assertSame( 'yes', get_post_meta( $product, '_manage_stock', true ) );
		$this->assertSame( 'no', get_post_meta( $product, '_backorders', true ) );
		$this->assertSame( 10, (int) get_post_meta( $product, '_stock', true ) );

		// WooCommerce takes both sizes from the shared parent stock.
		$order = $this->acknowledged_order( array( array( $sizes['S'], 4 ), array( $sizes['M'], 6 ) ) );
		wc_reduce_stock_levels( $order->get_id() );
		$this->assertSame( 'outofstock', get_post_meta( $product, '_stock_status', true ) );
		$updated = $this->update( $product, self::SETTINGS );
		$this->assertSame( 0, $updated['stock_quantity'] );
		$this->assertSame( 'outofstock', get_post_meta( $product, '_stock_status', true ) );
		$this->assertFalse( wc_get_product( $sizes['S'] )->is_in_stock() );
	}

	public function test_conditional_checkout_checkbox_and_missing_or_false_submission(): void {
		$field = Package::container()->get( CheckoutFields::class )->get_additional_fields()[ EXTRACHILL_SHOP_PRESALE_FIELD ];
		$this->assertSame( EXTRACHILL_SHOP_PRESALE_FIELD, $field['id'] );
		$this->assertSame( 'checkbox', $field['type'] );
		$this->assertSame( extrachill_shop_presale_field_condition( true ), $field['required'] );
		$this->assertSame( extrachill_shop_presale_field_condition( false ), $field['hidden'] );

		list( $product, $sizes ) = $this->tee();
		$order                   = wc_create_order();
		// An empty cart needs no acknowledgment.
		extrachill_shop_validate_presale_submission( $order, $this->submission( 'POST' ) );
		$this->fill_cart( $product, $sizes );
		extrachill_shop_validate_presale_submission( $order, $this->submission( 'PATCH' ) );
		foreach ( array( array(), array( EXTRACHILL_SHOP_PRESALE_FIELD => false ) ) as $fields ) {
			try {
				extrachill_shop_validate_presale_submission( $order, $this->submission( 'POST', $fields ) );
				$this->fail( 'Presale POST must not proceed without acknowledgment.' );
			} catch ( RouteException $error ) {
				$this->assertSame( 'presale_acknowledgment_required', $error->getErrorCode() );
				$this->assertSame( 400, $error->getCode() );
				$this->assertStringContainsString( 'acknowledge the presale', $error->getMessage() );
			}
		}
	}

	public function test_seller_totals_combine_paid_orders_across_pages(): void {
		list( $product, $sizes ) = $this->tee();
		$this->fill_cart( $product, $sizes );
		// Two paid orders count; an unpaid and a disputed one do not.
		foreach ( array( array( 2, 'processing' ), array( 4, 'completed' ), array( 1, 'pending' ), array( 3, 'processing', 'dp_open' ) ) as $row ) {
			$order = $this->acknowledged_order( array( array( $sizes['M'], $row[0] ) ) );
			extrachill_shop_index_order_seller( $order );
			extrachill_shop_record_presale_acceptance( $order );
			if ( isset( $row[2] ) ) {
				$order->update_meta_data( '_extrachill_dispute', $row[2] );
			}
			$order->set_status( $row[1] );
			$order->save();
		}
		// One order per page, so the totals take two pages.
		$pages = array();
		add_filter(
			'woocommerce_order_query_args',
			static function ( $args ) use ( &$pages ) {
				if ( ! empty( $args['extrachill_seller'] ) ) {
					$pages[]       = $args['paged'];
					$args['limit'] = 1;
				}
				return $args;
			}
		);
		$totals = extrachill_shop_seller_presale_totals( $this->artist );
		$this->assertSame( array( 1, 2 ), $pages );
		$this->assertCount( 1, $totals );
		$this->assertSame( array( 'M' => 6 ), $totals[0]['sizes'] );
		$this->assertSame( array(), extrachill_shop_seller_presale_totals( $this->seller ) );
	}

	public function test_accepted_submission_snapshots_terms_and_groups_sizes_for_fulfillment(): void {
		list( $product, $sizes ) = $this->tee();
		$this->fill_cart( $product, $sizes );
		$other = $this->create_product( $this->artist )->get_id();
		$order = $this->acknowledged_order( array( array( $sizes['S'], 2 ), array( $sizes['M'], 4 ), array( $sizes['S'], 1 ), array( $other, 1 ) ) );
		extrachill_shop_validate_presale_submission( $order, $this->submission( 'POST', array( EXTRACHILL_SHOP_PRESALE_FIELD => true ) ) );
		extrachill_shop_record_presale_acceptance( $order );
		// Checked before the reload: the sandbox's SQLite layer stores ISO dates in MySQL format.
		$accepted_at = $order->get_meta( '_extrachill_presale_accepted_at' );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $accepted_at );
		$order = $this->reload( $order );
		$this->assertSame( 'Tour tee — Presale cap: 10. Ships by 2027-06-01. This run of 10 ships by 2027-06-01.', $order->get_meta( '_extrachill_presale_accepted_text' ) );
		$this->assertSame( strtotime( $accepted_at ), strtotime( $order->get_meta( '_extrachill_presale_accepted_at' ) . ' UTC' ) );

		delete_post_meta( $product, '_extrachill_presale' );
		$breakdown = extrachill_shop_presale_size_breakdown( $order );
		$this->assertCount( 1, $breakdown );
		$this->assertSame( array( 'S' => 3, 'M' => 4 ), $breakdown[0]['sizes'] );
		$this->assertSame( 'Presale: Tour tee — ships by 2027-06-01 — S×3, M×4', extrachill_shop_presale_breakdown_text( $breakdown[0] ) );
	}
}
