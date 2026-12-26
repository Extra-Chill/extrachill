<?php
/**
 * Cross-site reader for redirects from legacy /festival-wire/ URLs.
 *
 * @package ExtraChillNewsWire
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_NEWS_WIRE_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_NEWS_WIRE_CONTRACT_FILE', __FILE__ );

if ( ! function_exists( 'extrachill_wire_legacy_post_target' ) ) {
	/**
	 * Find a published story, preferring the exact slug over one without a numeric suffix.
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
					$post = get_page_by_path( $candidate, OBJECT, 'news_wire' );
					if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
						return array(
							'slug'      => $post->post_name,
							'post_type' => $post->post_type,
						);
					}
				}
				return null;
			}
		);
	}
}
// CI probe.
