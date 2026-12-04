<?php
/**
 * Seller fulfillment summaries from the presale data captured at checkout.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

/** Group order quantities by product run and size, without reading current product settings. */
function extrachill_shop_presale_size_breakdown( $order ): array {
	if ( ! $order->get_meta( '_extrachill_presale_accepted_at' ) ) {
		return array();
	}

	$products = array();
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$date = (string) $item->get_meta( '_extrachill_presale_ships_by' );
		if ( '' === $date ) {
			continue;
		}
		$id = $item->get_product_id();
		if ( ! isset( $products[ $id ] ) ) {
			$products[ $id ] = array(
				'product_id' => $id,
				'run'        => (string) $item->get_meta( '_extrachill_presale_run' ),
				'name'       => (string) $item->get_meta( '_extrachill_presale_product_name' ),
				'ships_by'   => $date,
				'sizes'      => array(),
			);
		}
		$size     = (string) $item->get_meta( '_extrachill_presale_size' );
		$size     = '' === $size ? __( 'One size', 'extrachill-shop' ) : $size;
		$quantity = (int) $item->get_quantity();
		if ( is_object( $order ) && method_exists( $order, 'get_qty_refunded_for_item' ) ) {
			$quantity += (int) $order->get_qty_refunded_for_item( $item->get_id() );
		}
		if ( $quantity > 0 ) {
			$products[ $id ]['sizes'][ $size ] = ( $products[ $id ]['sizes'][ $size ] ?? 0 ) + $quantity;
		}
	}

	return array_values( array_filter( $products, static fn( $product ) => ! empty( $product['sizes'] ) ) );
}

/** Sum paid, non-disputed orders across pages for the seller's print run. */
function extrachill_shop_seller_presale_totals( array $seller ): array {
	$args = extrachill_shop_scope_order_query_to_seller(
		array(
			'status'   => array( 'wc-processing', 'wc-completed' ),
			'limit'    => 50,
			'paged'    => 1,
			'paginate' => true,
			'orderby'  => 'ID',
			'order'    => 'DESC',
		),
		$seller
	);
	$args = extrachill_shop_add_order_meta_clause( extrachill_shop_exclude_disputed_orders( $args ), array(
		'key'     => '_extrachill_presale_accepted_at',
		'compare' => 'EXISTS',
	) );
	$runs = array();
	do {
		/** @var \stdClass $page Paginated result: orders, total, max_num_pages. */
		$page = wc_get_orders( $args );
		foreach ( $page->orders as $order ) {
			foreach ( extrachill_shop_presale_size_breakdown( $order ) as $product ) {
				$key = $product['product_id'] . ':' . ( '' !== (string) $product['run'] ? $product['run'] : $product['ships_by'] );
				if ( ! isset( $runs[ $key ] ) ) {
					$runs[ $key ] = $product;
					continue;
				}
				foreach ( $product['sizes'] as $size => $quantity ) {
					$runs[ $key ]['sizes'][ $size ] = ( $runs[ $key ]['sizes'][ $size ] ?? 0 ) + $quantity;
				}
			}
		}
		++$args['paged'];
	} while ( $args['paged'] <= $page->max_num_pages );
	return array_values( $runs );
}

/** Render a product's size breakdown for the seller email. */
function extrachill_shop_presale_breakdown_text( array $product ): string {
	$sizes = array();
	foreach ( $product['sizes'] as $size => $quantity ) {
		$sizes[] = $size . '×' . $quantity;
	}
	return sprintf(
		/* translators: 1: product name, 2: promised ship date, 3: quantities per size. */
		__( 'Presale: %1$s — ships by %2$s — %3$s', 'extrachill-shop' ),
		$product['name'],
		$product['ships_by'],
		implode( ', ', $sizes )
	);
}
