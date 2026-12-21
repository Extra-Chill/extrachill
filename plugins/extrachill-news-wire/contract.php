<?php
/**
 * Cross-site readers for Wire's legacy festival redirects.
 *
 * @package ExtraChillNewsWire
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_NEWS_WIRE_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_NEWS_WIRE_CONTRACT_FILE', __FILE__ );

if ( ! function_exists( 'extrachill_wire_has_published_festival_posts' ) ) {
	/** Whether any published posts still use the legacy post type. */
	function extrachill_wire_has_published_festival_posts(): ?bool {
		$blog_id = ec_get_blog_id( 'wire' );
		if ( ! $blog_id ) {
			return null;
		}

		return ec_with_blog(
			$blog_id,
			static function (): bool {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-row existence check without post type registration.
				return null !== $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'festival_wire' AND post_status = 'publish' LIMIT 1" );
			}
		);
	}
}

if ( ! function_exists( 'extrachill_wire_legacy_post_target' ) ) {
	/**
	 * Find a published post, preferring exact slugs and the legacy post type.
	 *
	 * @param string $slug Sanitized request slug.
	 * @return array{slug:string,post_type:string}|null
	 */
	function extrachill_wire_legacy_post_target( string $slug ): ?array {
		$blog_id = ec_get_blog_id( 'wire' );
		if ( ! $blog_id || '' === $slug || sanitize_title( $slug ) !== $slug ) {
			return null;
		}

		$candidates = array( $slug );
		$clean      = preg_replace( '/-\d+$/', '', $slug );
		if ( is_string( $clean ) && '' !== $clean && $clean !== $slug ) {
			$candidates[] = $clean;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $candidates ): ?array {
				foreach ( $candidates as $candidate ) {
					foreach ( array( 'festival_wire', 'news_wire' ) as $post_type ) {
						$post = get_page_by_path( $candidate, OBJECT, $post_type );
						if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
							return array(
								'slug'      => $post->post_name,
								'post_type' => $post->post_type,
							);
						}
					}
				}
				return null;
			}
		);
	}
}
