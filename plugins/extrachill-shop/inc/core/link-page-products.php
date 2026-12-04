<?php
/**
 * Link Page `products` feed source: an artist's merch as Link Page cards.
 *
 * Reads only the link page owner's own products: published (approved),
 * purchasable, catalog-visible products whose seller is the owning artist
 * profile. The seller is never taken from the section config.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/presale.php';

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_link_page_products_ability' );

/**
 * Public read of a Link Page owner's products.
 *
 * Link Pages render and are edited on sites where the shop is not loaded, so
 * the `products` section source (registered by Link Pages) reads through this
 * ability on the shop site.
 */
function extrachill_shop_register_link_page_products_ability() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	wp_register_ability(
		'extrachill-shop/link-page-products',
		array(
			'label'               => 'Link Page products',
			'description'         => 'Published, purchasable products sold by a Link Page owner, as feed cards.',
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'owner_reference' ),
				'additionalProperties' => false,
				'properties'           => array(
					'owner_reference' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 200,
						'description' => 'Link Page owner reference. Only artist profile owners sell products.',
					),
					'limit'           => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 25,
						'default' => 10,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'items' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'title'             => array( 'type' => 'string' ),
								'url'               => array( 'type' => 'string' ),
								'date'              => array( 'type' => 'string' ),
								'image'             => array( 'type' => 'string' ),
								'price'             => array( 'type' => 'string' ),
								'regular_price'     => array( 'type' => 'string' ),
								'in_stock'          => array( 'type' => 'boolean' ),
								'presale_ships_by'  => array( 'type' => 'string' ),
								'presale_remaining' => array( 'type' => 'integer' ),
							),
						),
					),
				),
			),
			'execute_callback'    => 'extrachill_shop_link_page_products_ability',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * Execute `extrachill-shop/link-page-products`.
 *
 * @param mixed $input Ability input.
 * @return array{items: array<int,array>}
 */
function extrachill_shop_link_page_products_ability( $input ) {
	$input = is_array( $input ) ? $input : array();
	return array(
		'items' => extrachill_shop_link_page_products_feed_items(
			array( 'owner_reference' => (string) ( $input['owner_reference'] ?? '' ) ),
			array(),
			(int) ( $input['limit'] ?? 10 )
		),
	);
}

/**
 * Seller for a Link Page owner: only artist-profile owners are sellers.
 *
 * @param string $reference Opaque Link Page owner reference.
 * @return array{type: string, id: int}|null
 */
function extrachill_shop_link_page_owner_seller( $reference ): ?array {
	if ( ! function_exists( 'ec_parse_link_page_owner_reference' ) || ! function_exists( 'ec_get_blog_id' ) ) {
		return null;
	}
	$owner = ec_parse_link_page_owner_reference( $reference );
	if ( ! is_array( $owner ) || 'post' !== ( $owner['kind'] ?? '' ) || 'artist_profile' !== ( $owner['subtype'] ?? '' )
		|| (int) ec_get_blog_id( 'artist' ) !== (int) $owner['blog_id'] || (int) $owner['object_id'] < 1 ) {
		return null;
	}
	return array(
		'type' => 'artist',
		'id'   => (int) $owner['object_id'],
	);
}

/**
 * Feed items for the owning artist's purchasable products.
 *
 * @param array $context Render context with `owner_reference`.
 * @param array $config  Source config (ignored: the seller is the owner).
 * @param int   $limit   Maximum items.
 * @return array[] `{title, url, date, image, price, regular_price, in_stock}` items.
 */
function extrachill_shop_link_page_products_feed_items( $context, $config, $limit ) {
	unset( $config );
	$seller  = extrachill_shop_link_page_owner_seller( $context['owner_reference'] ?? '' );
	$blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'shop' ) : 0;
	if ( ! $seller || ! $blog_id ) {
		return array();
	}
	$limit = max( 1, min( 25, (int) $limit ) );
	if ( get_current_blog_id() === $blog_id ) {
		return extrachill_shop_link_page_products_query( $seller, $limit );
	}
	if ( ! function_exists( 'ec_with_blog' ) ) {
		return array();
	}
	return ec_with_blog( $blog_id, static fn() => extrachill_shop_link_page_products_query( $seller, $limit ) );
}

/**
 * Query one seller's products on the current (Shop) site.
 *
 * @param array         $seller      `{type, id}` seller reference.
 * @param int           $limit       Maximum items.
 * @param callable|null $get_product Product loader; defaults to wc_get_product().
 * @return array[]
 */
function extrachill_shop_link_page_products_query( array $seller, int $limit, ?callable $get_product = null ): array {
	if ( null === $get_product ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array();
		}
		$get_product = 'wc_get_product';
	}
	$ids   = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish', // Pending products await approval.
			'has_password'   => false,
			'fields'         => 'ids',
			'posts_per_page' => $limit * 2, // Headroom for non-purchasable products.
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'meta_query'     => extrachill_shop_seller_products_meta_query( $seller ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Seller identity is product meta.
		)
	);
	$items = array();
	foreach ( $ids as $id ) {
		$product = $get_product( $id );
		if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_visible() || ! $product->is_purchasable() ) {
			continue;
		}
		$items[] = extrachill_shop_link_page_product_item( $product, (int) $id );
		if ( count( $items ) >= $limit ) {
			break;
		}
	}
	return $items;
}

/**
 * Project one product into a Link Page feed item.
 *
 * @param WC_Product $product Product.
 * @return array
 */
function extrachill_shop_link_page_product_item( $product, int $id ): array {
	$image_id = (int) $product->get_image_id();
	$price    = (string) $product->get_price();
	$regular  = (string) $product->get_regular_price();
	$on_sale  = $product->is_on_sale() && '' !== $regular && (float) $regular > (float) $price;
	$date     = $product->get_date_created();
	return extrachill_shop_presale_display_data( $id ) + array(
		'title'         => $product->get_name(),
		'url'           => (string) $product->get_permalink(),
		'date'          => $date ? $date->format( DATE_ATOM ) : '',
		'image'         => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '',
		'price'         => '' === $price ? '' : extrachill_shop_link_page_format_price( $price ),
		'regular_price' => $on_sale ? extrachill_shop_link_page_format_price( $regular ) : '',
		'in_stock'      => (bool) $product->is_in_stock(),
	);
}

/**
 * Plain-text price in the store currency (the card escapes it).
 *
 * @param string $amount Price amount.
 * @return string
 */
function extrachill_shop_link_page_format_price( string $amount ): string {
	return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' ) );
}
