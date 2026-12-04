<?php
/**
 * Presale consent through WooCommerce's Additional Checkout Fields API.
 *
 * @package ExtraChillShop
 */

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_SHOP_PRESALE_FIELD = 'extrachill-shop/presale-acknowledgment';

add_action( 'woocommerce_init', 'extrachill_shop_register_presale_field' );
add_action( 'woocommerce_init', 'extrachill_shop_register_presale_cart_data' );
add_filter( 'woocommerce_get_item_data', 'extrachill_shop_show_presale_cart_item_terms', 10, 2 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'extrachill_shop_record_presale_acceptance', 5 );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'extrachill_shop_validate_presale_submission', 10, 2 );
add_action( 'woocommerce_checkout_process', 'extrachill_shop_require_presale_block_checkout' );

/** Register the core checkbox, conditionally required and hidden. */
function extrachill_shop_register_presale_field(): void {
	if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
		return;
	}
	woocommerce_register_additional_checkout_field(
		array(
			'id'            => EXTRACHILL_SHOP_PRESALE_FIELD,
			'label'         => __( 'Presale acknowledgment: I agree to the presale terms and shipping dates shown in the order summary.', 'extrachill-shop' ),
			'location'      => 'order',
			'type'          => 'checkbox',
			'required'      => extrachill_shop_presale_field_condition( true ),
			'hidden'        => extrachill_shop_presale_field_condition( false ),
			'error_message' => __( 'Please acknowledge the presale shipping terms before placing your order.', 'extrachill-shop' ),
		)
	);
}

/** Match the server-provided presale flag in WooCommerce's checkout document. */
function extrachill_shop_presale_field_condition( bool $expected ): array {
	return array(
		'cart' => array(
			'required'   => array( 'extensions' ),
			'properties' => array(
				'extensions' => array(
					'required'   => array( 'extrachill-shop' ),
					'properties' => array(
						'extrachill-shop' => array(
							'required'   => array( 'has_presale' ),
							'properties' => array( 'has_presale' => array( 'const' => $expected ) ),
						),
					),
				),
			),
		),
	);
}

/** Expose the flag and resolved texts on /cart for the block and headless clients. */
function extrachill_shop_register_presale_cart_data(): void {
	if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
		return;
	}
	woocommerce_store_api_register_endpoint_data(
		array(
			'endpoint'        => CartSchema::IDENTIFIER,
			'namespace'       => 'extrachill-shop',
			'data_callback'   => 'extrachill_shop_presale_cart_data',
			'schema_callback' => static function () {
				return array(
					'has_presale'   => array(
						'type'     => 'boolean',
						'readonly' => true,
					),
					'presale_terms' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'readonly' => true,
					),
				);
			},
			'schema_type'     => ARRAY_A,
		)
	);
}

/** Resolve one acknowledgment per parent product, regardless of size. */
function extrachill_shop_presale_cart_data(): array {
	$terms = array();
	$cart = WC()->cart;
	foreach ( $cart instanceof WC_Cart ? $cart->get_cart() : array() as $item ) {
		$id = (int) $item['product_id'];
		if ( ! isset( $terms[ $id ] ) ) {
			$text = extrachill_shop_presale_terms( $id, (string) get_the_title( $id ) );
			if ( '' !== $text ) {
				$terms[ $id ] = $text;
			}
		}
	}
	return array(
		'has_presale'   => (bool) $terms,
		'presale_terms' => array_values( $terms ),
	);
}

/** Resolve seller-supplied terms, always including the promised date and cap. */
function extrachill_shop_presale_terms( int $product_id, string $name ): string {
	$settings = extrachill_shop_presale_settings( $product_id );
	if ( ! $settings['presale'] ) {
		return '';
	}
	$template = '' !== $settings['presale_acknowledgment'] ? $settings['presale_acknowledgment'] : extrachill_shop_presale_default_acknowledgment();
	return sprintf(
		/* translators: 1: product name, 2: units, 3: ships-by date, 4: seller's acknowledgment. */
		__( '%1$s — Presale cap: %2$d. Ships by %3$s. %4$s', 'extrachill-shop' ),
		$name,
		$settings['presale_cap'],
		$settings['presale_ships_by'],
		strtr( $template, array(
			'{cap}'  => (string) $settings['presale_cap'],
			'{date}' => $settings['presale_ships_by'],
		) )
	);
}

/** Show the current terms in the Checkout block order summary as cart contents change. */
function extrachill_shop_show_presale_cart_item_terms( array $data, array $item ): array {
	$id   = (int) $item['product_id'];
	$text = extrachill_shop_presale_terms( $id, (string) get_the_title( $id ) );
	if ( '' !== $text ) {
		$data[] = array(
			'key'   => __( 'Presale', 'extrachill-shop' ),
			'value' => esc_html( $text ),
		);
	}
	return $data;
}

/** Guard order submission against cart changes after core's field validation. */
function extrachill_shop_validate_presale_submission( WC_Order $order, WP_REST_Request $request ): void {
	if ( 'POST' !== $request->get_method() || ! extrachill_shop_presale_cart_data()['has_presale'] ) {
		return;
	}
	$fields = (array) $request->get_param( 'additional_fields' );
	if ( ! in_array( $fields[ EXTRACHILL_SHOP_PRESALE_FIELD ] ?? false, array( true, 1, '1' ), true ) || ! Package::container()->get( CheckoutFields::class )->get_field_from_object( EXTRACHILL_SHOP_PRESALE_FIELD, $order ) ) {
		throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'presale_acknowledgment_required', esc_html__( 'Please acknowledge the presale shipping terms before placing your order.', 'extrachill-shop' ), 400 );
	}
}

/** Snapshot accepted terms and fulfillment data before payment. */
function extrachill_shop_record_presale_acceptance( WC_Order $order ): void {
	$data = extrachill_shop_presale_cart_data();
	if ( ! $data['has_presale'] || ! Package::container()->get( CheckoutFields::class )->get_field_from_object( EXTRACHILL_SHOP_PRESALE_FIELD, $order ) ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			continue;
		}
		$settings = extrachill_shop_presale_settings( $item->get_product_id() );
		if ( $settings['presale'] ) {
			$item->update_meta_data( '_extrachill_presale_ships_by', $settings['presale_ships_by'] );
			$item->update_meta_data( '_extrachill_presale_run', get_post_meta( $item->get_product_id(), '_extrachill_presale_run', true ) );
			$item->update_meta_data( '_extrachill_presale_product_name', get_the_title( $item->get_product_id() ) );
			$size = (string) $item->get_meta( 'pa_size', true );
			$term = $size ? get_term_by( 'slug', $size, 'pa_size' ) : false;
			$item->update_meta_data( '_extrachill_presale_size', $term ? $term->name : $size );
			$item->save();
		}
	}
	$order->update_meta_data( '_extrachill_presale_accepted_text', implode( "\n", $data['presale_terms'] ) );
	$order->update_meta_data( '_extrachill_presale_accepted_at', gmdate( 'Y-m-d\TH:i:s\Z' ) );
	$order->save();
}

/** Do not bypass the checkout field on a legacy shortcode checkout. */
function extrachill_shop_require_presale_block_checkout(): void {
	if ( extrachill_shop_presale_cart_data()['has_presale'] ) {
		wc_add_notice( __( 'Presale products must be purchased through the shop Checkout block.', 'extrachill-shop' ), 'error' );
	}
}
