<?php
/**
 * Named multisite readers for core WordPress content and activity.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolve a published core article slug, including old slugs on a site.
 *
 * @param int $blog_id Site ID.
 * @param string $slug Sanitized article slug.
 */
function ec_site_published_post_url_by_slug( int $blog_id, string $slug ): string {
	if ( $blog_id <= 0 || '' === $slug ) {
		return '';
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $slug ): string {
			$post = get_page_by_path( $slug, OBJECT, 'post' );

			if ( ! $post || 'publish' !== get_post_status( $post ) ) {
				$old_slug_posts = get_posts(
					array(
						'post_type'      => 'post',
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'meta_key'       => '_wp_old_slug',
						'meta_value'     => $slug,
						'orderby'        => 'ID',
						'order'          => 'DESC',
						'no_found_rows'  => true,
					)
				);
				$post           = ! empty( $old_slug_posts ) ? (int) $old_slug_posts[0] : null;
			}

			return $post ? (string) get_permalink( $post ) : '';
		}
	);
}

/**
 * Resolve a published core article or attachment shortlink on a site.
 *
 * @param int $blog_id Site ID.
 * @param int $post_id Shortlink post ID.
 */
function ec_site_published_shortlink_url( int $blog_id, int $post_id ): string {
	if ( $blog_id <= 0 || $post_id <= 0 ) {
		return '';
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $post_id ): string {
			$post = get_post( $post_id );

			if ( ! $post ) {
				return '';
			}

			if ( 'attachment' === $post->post_type ) {
				$parent = $post->post_parent ? get_post( (int) $post->post_parent ) : null;
				if ( ! $parent || 'publish' !== get_post_status( $parent ) ) {
					return '';
				}

				return (string) get_permalink( $parent );
			}

			if ( 'post' === $post->post_type && 'publish' === get_post_status( $post ) ) {
				return (string) get_permalink( $post );
			}

			return '';
		}
	);
}

/**
 * Read approved core comments and their display fields on one site.
 *
 * @param int $blog_id Site ID.
 * @param int $user_id Network user ID.
 * @return list<array<string,mixed>>
 */
function ec_site_user_comments( int $blog_id, int $user_id ): array {
	if ( $blog_id <= 0 || $user_id <= 0 ) {
		return array();
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $blog_id, $user_id ): array {
			$comments = array();
			$rows     = get_comments(
				array(
					'user_id' => $user_id,
					'status'  => 'approve',
					'type'    => 'comment',
					'order'   => 'DESC',
					'orderby' => 'comment_date_gmt',
				)
			);
			foreach ( (array) $rows as $comment ) {
				if ( ! $comment instanceof WP_Comment ) {
					continue;
				}
				$post = get_post( (int) $comment->comment_post_ID );
				if ( ! $post ) {
					continue;
				}
				$url        = (string) get_permalink( $post->ID );
				$comments[] = array(
					'blog_id'           => $blog_id,
					'comment_ID'        => $comment->comment_ID,
					'post_id'           => (int) $post->ID,
					'post_type'         => (string) $post->post_type,
					'post_permalink'    => $url,
					'comment_permalink' => $url . '#comment-' . $comment->comment_ID,
					'post_title'        => $post->post_title,
					'comment_date_gmt'  => $comment->comment_date_gmt,
					'comment_content'   => $comment->comment_content,
					'author_id'         => $comment->user_id,
					'author_name'       => get_the_author_meta( 'display_name', (int) $comment->user_id ),
					'author_avatar'     => get_avatar_url( $comment->user_id, array( 'size' => 80 ) ),
				);
			}
			return $comments;
		}
	);
}

/**
 * Count a user's approved comments on one site.
 *
 * @param int $blog_id Site ID.
 * @param int $user_id Network user ID.
 */
function ec_site_user_comment_count( int $blog_id, int $user_id ): int {
	return $blog_id > 0 && $user_id > 0 ? ec_with_blog(
		$blog_id,
		static fn(): int => (int) get_comments( array(
			'user_id' => $user_id,
			'count'   => true,
			'status'  => 'approve',
		) )
	) : 0;
}

/**
 * Count a user's public core articles on one site.
 *
 * @param int $blog_id Site ID.
 * @param int $user_id Network user ID.
 */
function ec_site_user_post_count( int $blog_id, int $user_id ): int {
	return $blog_id > 0 && $user_id > 0 ? ec_with_blog(
		$blog_id,
		static fn(): int => (int) count_user_posts( $user_id, 'post', true )
	) : 0;
}

/**
 * Project standard fields from a published post, for callers with authorization.
 * No plugin meta, taxonomy or registered post type runtime is required.
 *
 * @param int $blog_id Site ID.
 * @param int $post_id Post ID.
 * @return array{site_id:int,post_id:int,title:string,content:string,excerpt:string}|null
 */
function ec_site_published_post_source( int $blog_id, int $post_id ): ?array {
	if ( $blog_id <= 0 || $post_id <= 0 ) {
		return null;
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $blog_id, $post_id ): ?array {
			$post = get_post( $post_id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				return null;
			}

			return array(
				'site_id' => $blog_id,
				'post_id' => $post_id,
				'title'   => (string) $post->post_title,
				'content' => (string) $post->post_content,
				'excerpt' => (string) $post->post_excerpt,
			);
		}
	);
}
