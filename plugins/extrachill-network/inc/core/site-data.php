<?php
/**
 * Cross-site readers for core WordPress data.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read a site's core sitemap settings without switching the caller's HTTP work.
 *
 * The core enabled check applies the request's wp_sitemaps_enabled filters
 * against the target site's options. It does not load that site's plugins.
 *
 * @return array{label:string,index_url:string} An empty URL means disabled.
 */
function ec_network_sitemap_target( int $blog_id ): array {
	return ec_with_blog(
		$blog_id,
		static function (): array {
			$enabled = get_option( 'blog_public' ) && ( ! function_exists( 'wp_sitemaps_get_server' ) || wp_sitemaps_get_server()->sitemaps_enabled() );
			return array(
				'label'     => (string) get_bloginfo( 'name' ),
				'index_url' => $enabled ? get_home_url( get_current_blog_id(), '/wp-sitemap.xml' ) : '',
			);
		}
	);
}

/** Return a core attachment's image URL on the site that stores the attachment. */
function ec_network_attachment_image_url( int $blog_id, int $attachment_id, string $size ): string {
	if ( $blog_id <= 0 || $attachment_id <= 0 ) {
		return '';
	}

	return ec_with_blog( $blog_id, static fn (): string => (string) wp_get_attachment_image_url( $attachment_id, $size ) );
}

/** Resolve a site-local URL using WordPress's current request rewrite rules. */
function ec_network_url_to_post_id( int $blog_id, string $url ): int {
	return '' === $url ? 0 : ec_with_blog( $blog_id, static fn (): int => (int) url_to_postid( $url ) );
}

/**
 * Read core post fields without exporting a site-local WP_Post.
 *
 * @return array{post_type:string,post_status:string,post_author:int,post_title:string,post_name:string,url:string}|null
 */
function ec_network_post_summary( int $blog_id, int $post_id, bool $with_permalink = false ): ?array {
	if ( $post_id <= 0 ) {
		return null;
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $post_id, $with_permalink ): ?array {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post ) {
				return null;
			}
			return array(
				'post_type'   => $post->post_type,
				'post_status' => $post->post_status,
				'post_author' => (int) $post->post_author,
				'post_title'  => $post->post_title,
				'post_name'   => $post->post_name,
				'url'         => $with_permalink ? (string) get_permalink( $post ) : '',
			);
		}
	);
}

/**
 * Read a post's built-in category names, keyed by term ID.
 *
 * @return array<int,string>
 */
function ec_network_post_category_names( int $blog_id, int $post_id ): array {
	if ( $post_id <= 0 ) {
		return array();
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $post_id ): array {
			$terms = get_the_terms( $post_id, 'category' );
			$names = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$names[ (int) $term->term_id ] = $term->name;
			}
			return $names;
		}
	);
}
