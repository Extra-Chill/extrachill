<?php
/**
 * Cross-site readers for Community topics.
 *
 * @package ExtraChillCommunity
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_COMMUNITY_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_COMMUNITY_CONTRACT_FILE', __FILE__ );

if ( ! function_exists( 'extrachill_community_is_artist_corner' ) ) {
	/**
	 * Check the destination against the seeded Artist Corner forum.
	 *
	 * @param int $forum_id Forum ID on Community.
	 * @return bool
	 */
	function extrachill_community_is_artist_corner( int $forum_id ): bool {
		$forum = $forum_id > 0 ? get_post( $forum_id ) : null;
		return $forum && 'forum' === $forum->post_type && 'artist-corner' === $forum->post_name;
	}
}

if ( ! function_exists( 'extrachill_community_artist_corner_source' ) ) {
	/**
	 * Read a marked introduction for its actual account author, not its public voice.
	 * Reads on Community from any site. The handoff remains usable after the prompt expires.
	 *
	 * @param int $topic_id Community topic ID.
	 * @param int $author_id Network account ID.
	 * @return WP_Post|null
	 */
	function extrachill_community_artist_corner_source( int $topic_id, int $author_id ): ?WP_Post {
		$blog_id = (int) ec_get_blog_id( 'community' );
		if ( ! $blog_id || $topic_id < 1 || $author_id < 1 ) {
			return null;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $topic_id, $author_id ): ?WP_Post {
				$topic = get_post( $topic_id );
				if ( ! $topic || 'topic' !== $topic->post_type || (int) $topic->post_author !== $author_id
					|| ! in_array( $topic->post_status, array( 'publish', 'closed' ), true ) || '' !== $topic->post_password
					|| ! get_post_meta( $topic_id, '_ec_artist_corner_posted', true )
					|| ! extrachill_community_is_artist_corner( (int) get_post_meta( $topic_id, '_bbp_forum_id', true ) ) ) {
					return null;
				}

				return $topic;
			}
		);
	}
}

if ( ! function_exists( 'extrachill_community_contract_topic_base' ) ) {
	/**
	 * Resolve Community's persisted canonical topic route without bbPress code.
	 *
	 * This must run in Community blog context. The rewrite-rule check proves the
	 * configured destination still maps to the `topic` post type; stale or missing
	 * configuration fails closed rather than emitting a guessed URL.
	 *
	 * @return string Relative topic base, without leading or trailing slashes.
	 */
	function extrachill_community_contract_topic_base() {
		$topic_slug = sanitize_title( (string) get_option( '_bbp_topic_slug', '' ) );
		if ( '' === $topic_slug ) {
			return '';
		}

		$parts = array();
		if ( (bool) get_option( '_bbp_include_root', false ) ) {
			$root_slug = sanitize_title( (string) get_option( '_bbp_root_slug', '' ) );
			if ( '' === $root_slug ) {
				return '';
			}
			$parts[] = $root_slug;
		}
		$parts[] = $topic_slug;
		$base    = implode( '/', $parts );
		$rules   = get_option( 'rewrite_rules', array() );

		if ( ! is_array( $rules ) ) {
			return '';
		}

		foreach ( $rules as $regex => $query ) {
			if (
				str_starts_with( (string) $regex, preg_quote( $base, '#' ) . '/' ) &&
				preg_match( '/(?:^|[?&])topic=\\$matches\\[1\\](?:&|$)/', (string) $query )
			) {
				return $base;
			}
		}

		return '';
	}
}

if ( ! function_exists( 'extrachill_community_contract_topic_url' ) ) {
	/**
	 * Build a canonical Community topic URL from destination-owned routing data.
	 *
	 * This must run in Community blog context.
	 *
	 * @param mixed   $topic      Community topic post; anything else yields ''.
	 * @param string  $topic_base Verified topic route base.
	 * @return string Canonical URL, or an empty string when invalid.
	 */
	function extrachill_community_contract_topic_url( $topic, $topic_base ) {
		if (
			! ( $topic instanceof WP_Post ) ||
			'topic' !== $topic->post_type ||
			! in_array( $topic->post_status, array( 'publish', 'closed' ), true ) ||
			'' === (string) $topic->post_name ||
			'' === $topic_base
		) {
			return '';
		}

		/** @var mixed $site_url Passes through the `site_url` filter. */
		$site_url = get_site_url( get_current_blog_id() );
		if ( ! is_string( $site_url ) || '' === $site_url ) {
			return '';
		}

		return user_trailingslashit(
			trailingslashit( $site_url ) . $topic_base . '/' . $topic->post_name
		);
	}
}

if ( ! function_exists( 'extrachill_community_has_composer_term' ) ) {
	/** Check that a canonical entity slug exists in Community's term catalog. */
	function extrachill_community_has_composer_term( string $taxonomy, string $slug ): bool {
		$blog_id = ec_get_blog_id( 'community' );
		if ( ! $blog_id || '' === $taxonomy || '' === $slug || sanitize_key( $taxonomy ) !== $taxonomy || sanitize_title( $slug ) !== $slug ) {
			return false;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $taxonomy, $slug ): bool {
				$term = get_term_by( 'slug', $slug, $taxonomy );
				return false !== $term && $slug === $term->slug;
			}
		);
	}
}

if ( ! function_exists( 'extrachill_community_artist_discussions' ) ) {
	/**
	 * Return the archive and four most recent discussion cards for an artist.
	 *
	 * @param string $slug Canonical artist term slug.
	 * @return array{archive_url:string,artist_name:string,topics:list<array{url:string,title:string,date:string}>}|null
	 */
	function extrachill_community_artist_discussions( string $slug ): ?array {
		$blog_id = ec_get_blog_id( 'community' );
		if ( ! $blog_id || '' === $slug || sanitize_title( $slug ) !== $slug ) {
			return null;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $slug ): ?array {
				if ( ! taxonomy_exists( 'artist' ) ) {
					return null;
				}

				$term = get_term_by( 'slug', $slug, 'artist' );
				if ( ! ( $term instanceof WP_Term ) ) {
					return null;
				}

				$archive_url = get_term_link( $term );
				$topic_base  = extrachill_community_contract_topic_base();
				if ( is_wp_error( $archive_url ) || '' === (string) $archive_url || '' === $topic_base ) {
					return null;
				}

				$query = new WP_Query(
					array(
						'post_type'              => 'topic',
						'post_status'            => array( 'publish', 'closed' ),
						'posts_per_page'         => 4,
						'orderby'                => 'date',
						'order'                  => 'DESC',
						'ignore_sticky_posts'    => true,
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
							array(
								'taxonomy' => 'artist',
								'field'    => 'term_id',
								'terms'    => (int) $term->term_id,
							),
						),
					)
				);

				$topics = array();
				foreach ( $query->posts as $topic ) {
					$url = extrachill_community_contract_topic_url( $topic, $topic_base );
					if ( '' === $url ) {
						continue;
					}

					$topics[] = array(
						'url'   => $url,
						'title' => wp_strip_all_tags( html_entity_decode( (string) get_the_title( $topic ), ENT_QUOTES, get_bloginfo( 'charset' ) ) ),
						'date'  => (string) get_the_date( '', $topic ),
					);
				}

				return array(
					'archive_url' => (string) $archive_url,
					'artist_name' => (string) $term->name,
					'topics'      => $topics,
				);
			}
		);
	}
}

if ( ! function_exists( 'ec_community_has_published_contribution' ) ) {
	/** Check for a published topic or reply within a UTC observation window. */
	function ec_community_has_published_contribution( int $user_id, int $since, int $until ): bool {
		$blog_id = (int) ec_get_blog_id( 'community' );
		if ( $blog_id <= 0 || $user_id <= 0 || $since < 0 || $until <= $since ) {
			return false;
		}

		return ec_with_blog(
			$blog_id,
			static function () use ( $user_id, $since, $until ): bool {
				return (bool) get_posts(
					array(
						'post_type'   => array( 'topic', 'reply' ),
						'post_status' => 'publish',
						'author'      => $user_id,
						'fields'      => 'ids',
						'numberposts' => 1,
						'date_query'  => array(
							'column' => 'post_date_gmt',
							array(
								'after'     => gmdate( 'Y-m-d H:i:s', $since ),
								'inclusive' => true,
							),
							array( 'before' => gmdate( 'Y-m-d H:i:s', $until ) ),
						),
					)
				);
			}
		);
	}
}

if ( ! function_exists( 'extrachill_community_published_forum_source' ) ) {
	/**
	 * Read published fields for an already approved Community source.
	 *
	 * This covers forums, topics, replies and ordinary Community posts/pages.
	 * Publication is not an access check; callers must authorize the source.
	 * This deliberately does not treat bbPress's closed status as publish.
	 *
	 * @param int $post_id Community post ID.
	 * @return array{site_id:int,post_id:int,title:string,content:string,excerpt:string}|null
	 */
	function extrachill_community_published_forum_source( int $post_id ): ?array {
		$blog_id = (int) ec_get_blog_id( 'community' );
		return ec_site_published_post_source( $blog_id, $post_id );
	}
}

if ( ! function_exists( 'extrachill_community_member_title' ) ) {
	/**
	 * Read the member's custom Community title from network-wide usermeta.
	 *
	 * @param int $user_id Network user ID.
	 */
	function extrachill_community_member_title( int $user_id ): string {
		$title = $user_id > 0 ? get_user_meta( $user_id, 'ec_custom_title', true ) : '';
		return is_scalar( $title ) ? (string) $title : '';
	}
}

if ( ! function_exists( 'extrachill_community_stats' ) ) {
	/**
	 * Overall Community counts, as `extrachill/community-get-stats` returns them.
	 *
	 * Forums, topics and replies are published counts. Uses plain queries because
	 * bbPress and its post types are loaded only on Community.
	 *
	 * @return array{forums:int,topics:int,replies:int,active_users:int}|WP_Error
	 */
	function extrachill_community_stats() {
		$blog_id = (int) ec_get_blog_id( 'community' );
		if ( $blog_id < 1 ) {
			return new WP_Error( 'community_site_unresolved', 'Could not resolve the Community site.', array( 'status' => 500 ) );
		}

		return ec_with_blog(
			$blog_id,
			static function () {
				require_once __DIR__ . '/inc/core/contract-stats.php';
				return extrachill_community_read_stats();
			}
		);
	}
}
