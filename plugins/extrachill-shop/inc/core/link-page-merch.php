<?php
/**
 * Merch section for Link Pages (#1952).
 *
 * Registers the `shop_products` Link Page section source. The link page
 * owner (artist profile, venue, or promoter) resolves to its shop seller, and
 * the seller's published, purchasable products are snapshotted into the
 * section at write time. Rendering reads only the snapshot and never calls
 * the shop.
 *
 * Product saves, stock changes, and trash or delete re-resolve the affected
 * owner's sections. An hourly backstop fills newly added sections and
 * catches writes made outside these hooks.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_SHOP_LINK_PAGE_SOURCE         = 'shop_products';
const EXTRACHILL_SHOP_LINK_PAGE_PRODUCT_LIMIT  = 12;
const EXTRACHILL_SHOP_LINK_PAGE_PAYMENT_METHOD = 'extrachill_stripe_checkout';
const EXTRACHILL_SHOP_LINK_PAGE_REFRESH_HOOK   = 'extrachill_shop_refresh_link_page_merch';

add_action( 'plugins_loaded', 'extrachill_shop_register_link_page_merch_source', 40 );

/** Optional Link Pages integration, deferred until all plugins are loaded. */
function extrachill_shop_register_link_page_merch_source() {
	if ( ! function_exists( 'ec_register_link_page_section_source' ) ) {
		return;
	}
	$result = ec_register_link_page_section_source(
		EXTRACHILL_SHOP_LINK_PAGE_SOURCE,
		array(
			'label'         => 'Merch',
			'resolve'       => 'extrachill_shop_resolve_link_page_merch',
			'authorize_add' => 'extrachill_shop_authorize_link_page_merch',
		)
	);
	if ( is_wp_error( $result ) ) {
		return;
	}
	add_action( 'init', 'extrachill_shop_schedule_link_page_merch_refresh' );
	add_action( EXTRACHILL_SHOP_LINK_PAGE_REFRESH_HOOK, 'extrachill_shop_refresh_all_link_page_merch' );
	add_action( 'save_post_product', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'save_post_product_variation', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'trashed_post', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'untrashed_post', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'before_delete_post', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'woocommerce_product_set_stock', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'woocommerce_variation_set_stock', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'woocommerce_product_set_stock_status', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'woocommerce_variation_set_stock_status', 'extrachill_shop_link_page_merch_product_changed' );
	add_action( 'added_post_meta', 'extrachill_shop_link_page_merch_meta_changed', 10, 3 );
	add_action( 'updated_post_meta', 'extrachill_shop_link_page_merch_meta_changed', 10, 3 );
	add_action( 'deleted_post_meta', 'extrachill_shop_link_page_merch_meta_changed', 10, 3 );
}

/**
 * Map a Link Page owner reference to the shop seller it sells as.
 *
 * Artist profile pages sell as the artist, and venue or promoter pages as
 * that venue or promoter. Any other owner has no seller.
 *
 * @param string $owner_reference Link Page owner reference.
 * @return array{type: string, id: int}|WP_Error
 */
function extrachill_shop_link_page_owner_seller( $owner_reference ) {
	$owner = function_exists( 'ec_parse_link_page_owner_reference' )
		? ec_parse_link_page_owner_reference( (string) $owner_reference )
		: new WP_Error( 'link_page_merch_unavailable', 'Link Pages is unavailable.' );
	if ( is_wp_error( $owner ) ) {
		return $owner;
	}
	$blog_id = (int) $owner['blog_id'];
	if ( 'post' === $owner['kind'] && 'artist_profile' === $owner['subtype'] && (int) ec_get_blog_id( 'artist' ) === $blog_id ) {
		$type = 'artist';
	} elseif ( 'term' === $owner['kind'] && in_array( $owner['subtype'], array( 'venue', 'promoter' ), true ) && (int) ec_get_blog_id( 'events' ) === $blog_id ) {
		$type = $owner['subtype'];
	} else {
		return new WP_Error( 'link_page_merch_owner_unsupported', 'Merch sections need an artist, venue, or promoter Link Page.' );
	}
	$seller = extrachill_shop_validate_seller_ref(
		array(
			'type' => $type,
			'id'   => (int) $owner['object_id'],
		)
	);
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	return array(
		'type' => (string) $seller['type'],
		'id'   => (int) $seller['id'],
	);
}

/**
 * Link Page owner reference for a shop seller (the inverse mapping).
 *
 * @param array $seller `{type, id}` seller reference.
 * @return string Owner reference, or '' when the seller has no Link Page kind.
 */
function extrachill_shop_link_page_seller_owner_reference( $seller ) {
	$seller = extrachill_shop_validate_seller_ref( $seller );
	if ( is_wp_error( $seller ) || ! function_exists( 'ec_format_link_page_owner_reference' ) ) {
		return '';
	}
	$owner     = 'artist' === $seller['type']
		? array(
			'kind'    => 'post',
			'blog_id' => (int) ec_get_blog_id( 'artist' ),
			'subtype' => 'artist_profile',
		)
		: array(
			'kind'    => 'term',
			'blog_id' => (int) ec_get_blog_id( 'events' ),
			'subtype' => $seller['type'],
		);
	$reference = ec_format_link_page_owner_reference( $owner + array( 'object_id' => $seller['id'] ) );
	return is_wp_error( $reference ) ? '' : $reference;
}

/**
 * Only someone who may manage the seller's shop may add its Merch section.
 *
 * This applies the shop rollout gate (`ec_feature_available( 'shop' )`).
 *
 * @param array $context Section source context.
 * @return true|WP_Error
 */
function extrachill_shop_authorize_link_page_merch( $context ) {
	$seller = extrachill_shop_link_page_owner_seller( $context['owner_reference'] ?? '' );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	return extrachill_shop_can_manage_seller( get_current_user_id(), $seller );
}

/**
 * Resolve the owner's purchasable products into product links.
 *
 * @param array $context Section source context.
 * @return array|WP_Error Product links, or an error that keeps the last snapshot.
 */
function extrachill_shop_resolve_link_page_merch( $context ) {
	$seller = extrachill_shop_link_page_owner_seller( $context['owner_reference'] ?? '' );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	$shop_blog_id = (int) ec_get_blog_id( 'shop' );
	if ( $shop_blog_id < 1 ) {
		return new WP_Error( 'link_page_merch_shop_unavailable', 'The shop site is unavailable.' );
	}
	$switched = get_current_blog_id() !== $shop_blog_id;
	if ( $switched ) {
		switch_to_blog( $shop_blog_id );
	}
	try {
		return extrachill_shop_link_page_merch_links( $seller );
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Snapshot a seller's purchasable products. Must run on the shop blog.
 *
 * @param array $seller Validated seller reference.
 * @return array Product links.
 */
function extrachill_shop_link_page_merch_links( array $seller ) {
	$product_ids = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'orderby'        => 'menu_order date',
			'order'          => 'ASC',
			'meta_query'     => extrachill_shop_seller_products_meta_query( $seller ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Seller products are selected by their typed seller meta.
		)
	);
	$store_api   = (string) apply_filters( 'extrachill_shop_link_page_store_api_url', untrailingslashit( get_rest_url( null, 'wc/store/v1' ) ) );
	$terms_url   = extrachill_shop_legal_document( 'terms', 'url' );
	$links       = array();
	foreach ( (array) $product_ids as $product_id ) {
		$product_id = (int) $product_id;
		if ( count( $links ) >= EXTRACHILL_SHOP_LINK_PAGE_PRODUCT_LIMIT ) {
			break;
		}
		if ( 'publish' !== get_post_status( $product_id ) || extrachill_shop_is_priority_boost_product_id( $product_id )
			|| extrachill_shop_get_product_seller( $product_id ) !== $seller ) {
			continue;
		}
		$product = extrachill_shop_link_page_product_snapshot( $product_id );
		if ( null === $product ) {
			continue;
		}
		$post    = get_post( $product_id );
		$links[] = array(
			'link_text' => wp_strip_all_tags( (string) ( $post->post_title ?? '' ) ),
			'link_url'  => (string) get_permalink( $product_id ),
			'product'   => $product + array(
				'store_api' => $store_api,
				'payment'   => EXTRACHILL_SHOP_LINK_PAGE_PAYMENT_METHOD,
				'terms_url' => $terms_url,
			),
		);
	}
	return $links;
}

/**
 * Price, image, and purchasable options for one product.
 *
 * Simple products check out by product ID. Variable products check out by the
 * chosen in-stock variation, labelled by its size.
 *
 * @param int $product_id Product ID.
 * @return array|null Snapshot fields, or null when nothing can be bought.
 */
function extrachill_shop_link_page_product_snapshot( int $product_id ) {
	$types    = wp_get_object_terms( $product_id, 'product_type', array( 'fields' => 'slugs' ) );
	$variable = ! is_wp_error( $types ) && in_array( 'variable', (array) $types, true );
	$options  = array();
	$prices   = array();
	if ( $variable ) {
		$variation_ids = get_children(
			array(
				'post_parent' => $product_id,
				'post_type'   => 'product_variation',
				'post_status' => 'publish',
				'orderby'     => 'menu_order',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);
		foreach ( $variation_ids as $variation_id ) {
			$variation_id = is_numeric( $variation_id ) ? (int) $variation_id : 0;
			$price        = (string) get_post_meta( $variation_id, '_price', true );
			if ( ! extrachill_shop_link_page_in_stock( $variation_id ) || '' === $price ) {
				continue;
			}
			$slug  = (string) get_post_meta( $variation_id, 'attribute_pa_size', true );
			$term  = '' !== $slug ? get_term_by( 'slug', $slug, 'pa_size' ) : false;
			$label = $term && ! empty( $term->name ) ? (string) $term->name : $slug;
			if ( '' === $label ) {
				continue;
			}
			$options[] = array(
				'id'    => $variation_id,
				'label' => $label,
			);
			$prices[]  = (float) $price;
		}
		if ( empty( $options ) ) {
			return null;
		}
	} else {
		$price = (string) get_post_meta( $product_id, '_price', true );
		if ( '' === $price || ! extrachill_shop_link_page_in_stock( $product_id ) ) {
			return null;
		}
		$prices[] = (float) $price;
	}
	if ( empty( $prices ) ) {
		return null;
	}
	$low      = min( $prices );
	$high     = max( $prices );
	$image_id = (int) get_post_thumbnail_id( $product_id );
	return array(
		'id'          => $product_id,
		'price'       => ( $low < $high ? 'From ' : '' ) . '$' . number_format( $low, 2 ),
		'image_url'   => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '',
		'checkout_id' => $variable ? 0 : $product_id,
		'options'     => $options,
	);
}

/**
 * Whether a product or variation can be bought now.
 *
 * @param int $post_id Product or variation ID.
 * @return bool
 */
function extrachill_shop_link_page_in_stock( int $post_id ) {
	return 'outofstock' !== (string) get_post_meta( $post_id, '_stock_status', true );
}

/** Hourly backstop: fills newly added sections and catches unhooked writes. */
function extrachill_shop_schedule_link_page_merch_refresh() {
	if ( get_current_blog_id() === (int) ec_get_blog_id( 'shop' ) && ! wp_next_scheduled( EXTRACHILL_SHOP_LINK_PAGE_REFRESH_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', EXTRACHILL_SHOP_LINK_PAGE_REFRESH_HOOK );
	}
}

/**
 * Queue a refresh for the seller that owns a changed product or variation.
 *
 * Read the seller now, while the product still exists. Trash and delete hooks
 * run before the product is gone.
 *
 * @param int|object $post_id Changed post ID, or a WC_Product from the stock hooks.
 */
function extrachill_shop_link_page_merch_product_changed( $post_id ) {
	if ( is_object( $post_id ) && method_exists( $post_id, 'get_id' ) ) {
		$post_id = $post_id->get_id();
	}
	$post_id = (int) $post_id;
	$type    = get_post_type( $post_id );
	if ( 'product_variation' === $type ) {
		$parent  = get_post( $post_id );
		$post_id = (int) ( $parent->post_parent ?? 0 );
		$type    = $post_id ? get_post_type( $post_id ) : false;
	}
	if ( 'product' !== $type ) {
		return;
	}
	$seller = extrachill_shop_get_product_seller( $post_id );
	if ( $seller ) {
		extrachill_shop_queue_link_page_merch_refresh( $seller );
	}
}

/**
 * A product changed seller. Queue every Merch section, because the previous
 * seller is no longer readable from the product.
 *
 * @param int    $meta_id  Meta ID.
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 */
function extrachill_shop_link_page_merch_meta_changed( $meta_id, $post_id, $meta_key ) {
	if ( in_array( $meta_key, array( '_extrachill_shop_seller_type', '_extrachill_shop_seller_id' ), true ) && 'product' === get_post_type( $post_id ) ) {
		extrachill_shop_queue_link_page_merch_refresh( null );
	}
}

/**
 * Pending Merch refreshes for this request.
 *
 * @return array<string, array|null> Sellers keyed by `type:id`, or `*` for all.
 */
function &extrachill_shop_link_page_merch_refresh_queue() {
	static $queue = array();
	return $queue;
}

/**
 * Collect sellers to refresh once at shutdown, after all product writes land.
 *
 * @param array|null $seller Seller to refresh, or null for every Merch section.
 */
function extrachill_shop_queue_link_page_merch_refresh( $seller ) {
	$queue = &extrachill_shop_link_page_merch_refresh_queue();
	if ( empty( $queue ) ) {
		add_action( 'shutdown', 'extrachill_shop_flush_link_page_merch_refresh', 20 );
	}
	if ( null === $seller ) {
		$queue['*'] = null;
	} else {
		$queue[ $seller['type'] . ':' . $seller['id'] ] = $seller;
	}
}

/**
 * Re-resolve queued owners through the Link Pages managed-section operation.
 *
 * @return array<string, mixed> Refresh results keyed like the queue.
 */
function extrachill_shop_flush_link_page_merch_refresh() {
	$queue   = &extrachill_shop_link_page_merch_refresh_queue();
	$pending = $queue;
	$queue   = array();
	if ( ! function_exists( 'ec_refresh_link_page_sections_for_source' ) ) {
		return array();
	}
	if ( array_key_exists( '*', $pending ) ) {
		return array( '*' => extrachill_shop_refresh_all_link_page_merch() );
	}
	$results = array();
	foreach ( $pending as $key => $seller ) {
		$reference = extrachill_shop_link_page_seller_owner_reference( $seller );
		if ( '' !== $reference ) {
			$results[ $key ] = ec_refresh_link_page_sections_for_source( EXTRACHILL_SHOP_LINK_PAGE_SOURCE, $reference );
		}
	}
	return $results;
}

/** Refresh every Merch section on the network. */
function extrachill_shop_refresh_all_link_page_merch() {
	return function_exists( 'ec_refresh_link_page_sections_for_source' )
		? ec_refresh_link_page_sections_for_source( EXTRACHILL_SHOP_LINK_PAGE_SOURCE )
		: new WP_Error( 'link_page_merch_unavailable', 'Link Pages is unavailable.' );
}
