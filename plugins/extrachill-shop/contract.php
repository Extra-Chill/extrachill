<?php
/**
 * Read-only Shop site contract, available without loading WooCommerce.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_SHOP_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_SHOP_CONTRACT_FILE', __FILE__ );

if ( ! function_exists( 'extrachill_shop_published_seller_product_count' ) ) {
	/**
	 * Count published products for typed sellers, or return 0/1 for one seller.
	 *
	 * @param string $type           Artist, venue, or promoter seller type.
	 * @param int[]  $seller_ids     IDs in the supplied type's namespace.
	 * @param bool   $existence_only Whether to skip counting for a single seller.
	 * @return int Count of matching published products, or 0/1 for existence checks.
	 */
	function extrachill_shop_published_seller_product_count( string $type, array $seller_ids, bool $existence_only = false ): int {
		$blog_id = (int) ec_get_blog_id( 'shop' );
		$ids     = array_values( array_filter( array_map( 'intval', $seller_ids ), static fn ( int $id ): bool => $id > 0 ) );
		if ( $blog_id < 1 || ! $ids || ( $existence_only && 1 !== count( $ids ) ) || ! in_array( $type, array( 'artist', 'venue', 'promoter' ), true ) ) {
			return 0;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $ids, $type, $existence_only ): int {
				$query = new WP_Query(
					array(
						'post_type'      => 'product',
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => $existence_only,
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Typed seller identity is product meta.
							array(
								'key'   => '_extrachill_shop_seller_type',
								'value' => $type,
							),
							array(
								'key'     => '_extrachill_shop_seller_id',
								'value'   => $existence_only ? (string) $ids[0] : $ids,
								'compare' => $existence_only ? '=' : 'IN',
								'type'    => $existence_only ? 'CHAR' : 'NUMERIC',
							),
						),
					)
				);
				return $existence_only ? (int) ! empty( $query->posts ) : (int) $query->found_posts;
			}
		);
	}
}
// CI probe.
