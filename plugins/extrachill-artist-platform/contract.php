<?php
/**
 * Artist site contract: roster, identity and hub binding reads (#2707).
 *
 * One cached, network-wide read of an artist's identity across the two
 * blogs that own it. Artist Platform is only active on the artist blog, so
 * consumers on other blogs used to re-implement this lookup with their own
 * switch_to_blog() calls. They now call ec_get_artist_identity() instead.
 *
 * Ownership:
 * - Main blog: the `artist` taxonomy term. Its term meta `_artist_profile_id`
 *   points at the profile.
 * - Artist blog: the `artist_profile` post. Its post meta `_artist_term_id`
 *   points at the term.
 *
 * Canonical binding rule (binding_valid):
 *   A binding is valid only when ALL of these hold:
 *   1. The profile is a post of type `artist_profile` on the artist blog, in
 *      any post status.
 *   2. The term exists in the `artist` taxonomy on the main blog.
 *   3. The profile's `_artist_term_id` is that term's ID.
 *   4. The term's `_artist_profile_id` is that profile's ID.
 *   Pointers are parsed strictly: only a positive integer, or a string of
 *   digits, counts as a pointer. Anything else reads as unbound (0).
 *
 * This is the owner's rule in Artist Platform's ec_read_locked_artist_binding().
 * Publication is consumer policy, not part of the binding. A consumer that
 * needs a published, bound artist (as the Events authorization path does)
 * checks `binding_valid && 'publish' === status`.
 *
 * The record returned for a lookup:
 * - profile_id / term_id: the looked-up entity's own ID, plus the parsed
 *   pointer it holds to the other side. These are reported even when the
 *   binding is invalid; check binding_valid before treating them as a pair.
 * - name, slug, status, permalink, thumbnail_id, thumbnail_url: read from the
 *   profile post. They are empty when no `artist_profile` exists at
 *   profile_id.
 * - term_name, term_slug: read from the term. They are empty when no
 *   `artist` term exists at term_id.
 *
 * Caching: records live in a network-global object-cache group. Every key is
 * prefixed with a generation counter. ec_forget_artist_identity() bumps the
 * counter, which retires every cached record at once, including slug keys
 * and records that hold one-sided pointers. Artist Platform calls it from
 * its binding mutations and profile lifecycle hooks. The network cache integration calls it on
 * main-blog term changes, on artist profile post-cache cleans, and on
 * binding or thumbnail meta writes, from any blog context.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_ARTIST_PLATFORM_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_ARTIST_PLATFORM_CONTRACT_FILE', __FILE__ );

require_once __DIR__ . '/inc/core/artist-contract-storage.php';

if ( ! defined( 'EXTRACHILL_ARTIST_PLATFORM_CONTRACT_ROUTES' ) ) {
	define(
		'EXTRACHILL_ARTIST_PLATFORM_CONTRACT_ROUTES',
		array( '/extrachill/v1/artists/', '/extrachill/v1/admin/artist-relationships' )
	);
}

if ( ! defined( 'EC_ARTIST_IDENTITY_CACHE_GROUP' ) ) {
	define( 'EC_ARTIST_IDENTITY_CACHE_GROUP', 'ec_artist_identity' );
}

/** Claim anchor type stored in the network claims table. Not a membership team type. */
const EC_ARTIST_CLAIM_TEAM_TYPE = 'events_artist';

require_once __DIR__ . '/inc/core/artist-term-merge.php';

if ( ! function_exists( 'extrachill_artist_contract_run' ) ) {
	/**
	 * Read from the artist blog and restore the caller's context.
	 *
	 * @template T
	 * @param callable(): T $callback Read callback.
	 * @param int           $blog_id  Explicit artist blog ID, or 0 for the canonical one.
	 * @return T
	 */
	function extrachill_artist_contract_run( callable $callback, int $blog_id = 0 ) {
		return ec_with_blog( $blog_id > 0 ? $blog_id : (int) ec_get_blog_id( 'artist' ), $callback );
	}
}

if ( ! function_exists( 'extrachill_artist_remove_deleted_term_binding' ) ) {
	/** Remove one reciprocal or unambiguous inverse binding to a deleted hub term. */
	function extrachill_artist_remove_deleted_term_binding( int $term_id, int $profile_id ): void {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		if ( $term_id < 1 || $blog_id < 1 ) {
			return;
		}

		extrachill_artist_contract_run(
			static function () use ( $term_id, $profile_id ): void {
				if ( $profile_id > 0 ) {
					$profile = get_post( $profile_id );
					if ( $profile && 'artist_profile' === $profile->post_type && (int) get_post_meta( $profile_id, '_artist_term_id', true ) === $term_id ) {
						delete_post_meta( $profile_id, '_artist_term_id', $term_id );
						return;
					}
				}

				$profile_ids = get_posts(
					array(
						'post_type'      => 'artist_profile',
						'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft' ),
						'posts_per_page' => 2,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'meta_key'       => '_artist_term_id',
						'meta_value'     => (string) $term_id,
					)
				);

				if ( 1 === count( $profile_ids ) ) {
					delete_post_meta( (int) $profile_ids[0], '_artist_term_id', $term_id );
				}
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_active_member_ids' ) ) {
	/**
	 * Return the active team user IDs for a published artist profile.
	 *
	 * @param int $artist_profile_id Artist profile ID on the artist blog.
	 * @return int[] Network user IDs in membership order.
	 */
	function ec_artist_active_member_ids( int $artist_profile_id ): array {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		if ( $artist_profile_id < 1 || $blog_id < 1 || ! class_exists( \ExtraChill\Users\Teams\TeamMembershipRepository::class ) ) {
			return array();
		}

		$valid = extrachill_artist_contract_run(
			static function () use ( $artist_profile_id ): bool {
				$post = get_post( $artist_profile_id );
				return $post && 'artist_profile' === $post->post_type && 'publish' === $post->post_status;
			},
			$blog_id
		);
		if ( ! $valid ) {
			return array();
		}

		$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$rows       = $repository->select(
			'artist',
			array(
				'term'   => $artist_profile_id,
				'status' => 'active',
			),
			'id ASC'
		);
		return array_map( 'intval', array_column( $rows, 'user_id' ) );
	}
}

if ( ! function_exists( 'ec_get_linked_members' ) ) {
	/**
	 * Return WP_User objects for active members of a published artist profile.
	 *
	 * @param int $artist_profile_id Artist profile ID on the artist blog.
	 * @return WP_User[] Existing network users in membership order.
	 */
	function ec_get_linked_members( $artist_profile_id ) {
		return array_values( array_filter( array_map( 'get_userdata', ec_artist_active_member_ids( absint( $artist_profile_id ) ) ) ) );
	}
}

if ( ! function_exists( 'ec_artist_profile_ids_for_member' ) ) {
	/**
	 * List profiles a user actively belongs to. Moderation can include drafts.
	 *
	 * @param int  $user_id        Network user ID.
	 * @param bool $published_only Whether to exclude unpublished profiles.
	 * @return int[] Artist profile IDs.
	 */
	function ec_artist_profile_ids_for_member( int $user_id, bool $published_only = true ): array {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		if ( $user_id < 1 || $blog_id < 1 || ! class_exists( \ExtraChill\Users\Teams\TeamMembershipRepository::class ) ) {
			return array();
		}

		$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$ids        = $repository->term_ids(
			'artist',
			array(
				'user_id' => $user_id,
				'status'  => 'active',
			)
		);
		if ( ! $ids ) {
			return array();
		}

		return extrachill_artist_contract_run(
			static function () use ( $ids, $published_only ): array {
				$profiles = array();
				foreach ( $ids as $id ) {
					$id   = (int) $id;
					$post = $id > 0 ? get_post( $id ) : null;
					if ( $post && 'artist_profile' === $post->post_type && ( ! $published_only || 'publish' === $post->post_status ) ) {
						$profiles[] = $id;
					}
				}
				return $profiles;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_has_profile_or_pending_onboarding' ) ) {
	/**
	 * Check artist relationships without restricting profile post status.
	 *
	 * @param int $user_id Network account ID.
	 * @return bool Whether to suppress an invitation to create a profile.
	 */
	function ec_artist_has_profile_or_pending_onboarding( int $user_id ): bool {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		if ( ! $blog_id || $user_id < 1 || ! class_exists( \ExtraChill\Users\Teams\TeamMembershipRepository::class ) ) {
			return true;
		}

		if ( get_user_meta( $user_id, 'artist_access_request', true ) || ec_artist_profile_ids_for_member( $user_id, false ) ) {
			return true;
		}

		$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		foreach ( array( \ExtraChill\Users\Teams\TeamMembershipRepository::STATUS_INVITED, \ExtraChill\Users\Teams\TeamMembershipRepository::STATUS_PAUSED ) as $status ) {
			$criteria = array(
				'user_id' => $user_id,
				'status'  => $status,
			);
			if ( $repository->term_ids( 'artist', $criteria, 1 ) ) {
				return true;
			}
		}

		$owns_profile = ec_with_blog(
			$blog_id,
			static function () use ( $user_id ): bool {
				return (bool) get_posts(
					array(
						'post_type'      => 'artist_profile',
						'post_status'    => array_values( get_post_stati() ),
						'author'         => $user_id,
						'posts_per_page' => 1,
						'fields'         => 'ids',
					)
				);
			}
		);
		if ( $owns_profile ) {
			return true;
		}

		return \ExtraChill\Users\Teams\TeamOnboardingRepository::has_pending_claim( EC_ARTIST_CLAIM_TEAM_TYPE, $user_id );
	}
}

if ( ! function_exists( 'ec_artist_profile_hometown' ) ) {
	/**
	 * Read the preferred Events scene slug and legacy hometown label.
	 *
	 * @param int $profile_id Artist profile ID.
	 * @return array{scene:string,legacy:string}
	 */
	function ec_artist_profile_hometown( int $profile_id ): array {
		if ( $profile_id < 1 || ! ec_get_blog_id( 'artist' ) ) {
			return array(
				'scene'  => '',
				'legacy' => '',
			);
		}
		return extrachill_artist_contract_run(
			static function () use ( $profile_id ): array {
				return array(
					'scene'  => (string) get_post_meta( $profile_id, '_local_support_scene', true ),
					'legacy' => (string) get_post_meta( $profile_id, '_local_city', true ),
				);
			}
		);
	}
}

if ( ! function_exists( 'ec_artist_published_profile_ids' ) ) {
	/**
	 * List all published profiles for management callers with an admin override.
	 *
	 * @return int[] Published artist profile IDs.
	 */
	function ec_artist_published_profile_ids(): array {
		if ( ! ec_get_blog_id( 'artist' ) ) {
			return array();
		}
		return extrachill_artist_contract_run(
			static function (): array {
				return array_map(
					'intval',
					get_posts(
						array(
							'post_type'   => 'artist_profile',
							'post_status' => 'publish',
							'numberposts' => -1,
							'fields'      => 'ids',
						)
					)
				);
			}
		);
	}
}

if ( ! function_exists( 'ec_get_artist_identity' ) ) {
	/**
	 * Read an artist's canonical identity.
	 *
	 * Pass exactly one key:
	 * - profile_id: an artist_profile post ID on the artist blog, in any status.
	 * - term_id: an `artist` term ID on the main blog.
	 * - slug: the post_name of a published artist_profile.
	 *
	 * See the file header for the binding rule and record fields.
	 *
	 * @param array $by Lookup with exactly one of profile_id, term_id or slug.
	 * @return array{profile_id:int,term_id:int,slug:string,name:string,status:string,permalink:string,thumbnail_id:int,thumbnail_url:string,term_slug:string,term_name:string,binding_valid:bool}|null
	 *         Identity, or null when the lookup is invalid or the entity does not exist.
	 */
	function ec_get_artist_identity( array $by ) {
		require_once __DIR__ . '/inc/core/artist-contract-identity.php';
		return ec_artist_identity_cached_read( $by );
	}
}

if ( ! function_exists( 'ec_forget_artist_identity' ) ) {
	/**
	 * Forget cached artist identities after a change.
	 *
	 * Deletes the direct keys for the given IDs, then bumps the generation.
	 * The bump retires records that cannot be listed, such as slug keys and
	 * terms whose one-sided pointer names this profile. Records are rebuilt
	 * on the next read.
	 *
	 * @param int $profile_id Artist profile post ID, or 0.
	 * @param int $term_id    Main-blog artist term ID, or 0.
	 * @return void
	 */
	function ec_forget_artist_identity( $profile_id = 0, $term_id = 0 ) {
		require_once __DIR__ . '/inc/core/artist-contract-identity.php';
		ec_artist_identity_cache_forget( $profile_id, $term_id );
	}
}

if ( ! function_exists( 'ec_get_artist_profile_activity' ) ) {
	/**
	 * Read the public update stamp of the published artist profile with a slug.
	 *
	 * In-process read of the artist blog for page renders, which must not make
	 * cross-site HTTP requests. Uses the cached identity for the permalink and
	 * reads only the profile's modified date, never its content.
	 *
	 * @param string $slug Artist slug (the profile's post_name).
	 * @return array{link:string,modified_gmt:string}|null Profile stamp, or null when there is no published profile.
	 */
	function ec_get_artist_profile_activity( $slug ) {
		require_once __DIR__ . '/inc/core/artist-contract-identity.php';
		return ec_artist_contract_profile_activity( $slug );
	}
}

if ( ! function_exists( 'ec_artist_binding_invalidate_profile_cache' ) ) {
	/**
	 * Invalidate profile caches before an authoritative locked read.
	 *
	 * @param int $profile_id    Artist profile post ID.
	 * @param int $artist_blog_id Artist blog ID.
	 * @return void
	 */
	function ec_artist_binding_invalidate_profile_cache( $profile_id, $artist_blog_id ) {
		if ( empty( $GLOBALS['ec_artist_binding_lock'] ) ) {
			return;
		}
		extrachill_artist_contract_run(
			static function () use ( $profile_id ): void {
				clean_post_cache( (int) $profile_id );
				wp_cache_delete( (int) $profile_id, 'post_meta' );
			},
			$artist_blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_binding_invalidate_term_cache' ) ) {
	/**
	 * Invalidate term caches before an authoritative locked read.
	 *
	 * @param int $term_id      Artist term ID.
	 * @param int $main_blog_id Main blog ID.
	 * @return void
	 */
	function ec_artist_binding_invalidate_term_cache( $term_id, $main_blog_id ) {
		if ( empty( $GLOBALS['ec_artist_binding_lock'] ) ) {
			return;
		}
		ec_with_blog(
			$main_blog_id,
			static function () use ( $term_id ): void {
				clean_term_cache( (int) $term_id, 'artist' );
				wp_cache_delete( (int) $term_id, 'term_meta' );
			}
		);
	}
}

if ( ! defined( 'EC_ARTIST_CLAIM_EVENTS_MAPPING_META' ) ) {
	/** Main-term meta mapping a canonical artist to its Events term (owned by extrachill-events). */
	define( 'EC_ARTIST_CLAIM_EVENTS_MAPPING_META', '_extrachill_events_artist_term_id' );
}

if ( ! function_exists( 'ec_artist_binding_blog_ids' ) ) {
	/**
	 * Resolve the blogs that own each side of the binding.
	 *
	 * @return array{artist:int,main:int}|array{}
	 */
	function ec_artist_binding_blog_ids() {
		$artist_blog_id = (int) ec_get_blog_id( 'artist' );
		$main_blog_id   = (int) ec_get_blog_id( 'main' );
		if ( $artist_blog_id <= 0 || $main_blog_id <= 0 ) {
			return array();
		}

		return array(
			'artist' => $artist_blog_id,
			'main'   => $main_blog_id,
		);
	}
}

if ( ! function_exists( 'ec_artist_binding_read_profile' ) ) {
	/**
	 * Read and validate an artist profile from its owning blog.
	 *
	 * @param int $profile_id     Artist profile post ID.
	 * @param int $artist_blog_id Artist blog ID.
	 * @return array{id:int,term_id:int,slug:string,title:string,status:string}|array{}
	 *
	 * @phpstan-impure Reads live metadata that binding mutations change between calls.
	 */
	function ec_artist_binding_read_profile( $profile_id, $artist_blog_id ) {
		if ( $profile_id < 1 || $artist_blog_id < 1 ) {
			return array();
		}
		ec_artist_binding_invalidate_profile_cache( $profile_id, $artist_blog_id );
		return extrachill_artist_contract_run(
			static function () use ( $profile_id ): array {
				$post = get_post( $profile_id );
				if ( ! $post || 'artist_profile' !== $post->post_type ) {
					return array();
				}
				return array(
					'id'      => (int) $post->ID,
					'term_id' => (int) get_post_meta( $profile_id, '_artist_term_id', true ),
					'slug'    => (string) $post->post_name,
					'title'   => (string) $post->post_title,
					'status'  => (string) $post->post_status,
				);
			},
			$artist_blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_genre_mirrors_by_slug' ) ) {
	/**
	 * Read the canonical artist genre mirrors for a batch of exact slugs.
	 *
	 * @param array<int,string> $slugs Caller term IDs mapped to artist slugs.
	 * @return array<int,mixed> Caller term IDs mapped to stored genre mirrors.
	 */
	function ec_artist_genre_mirrors_by_slug( array $slugs ): array {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main < 1 ) {
			return array();
		}
		return extrachill_artist_contract_run(
			static function () use ( $slugs ): array {
				$mirrors = array();
				foreach ( $slugs as $term_id => $slug ) {
					if ( $term_id < 1 || '' === $slug ) {
						continue;
					}
					$identity = extrachill_network_resolve_term_identity( 'artist', $slug );
					if ( ! is_wp_error( $identity ) && ! empty( $identity['source_term_id'] ) ) {
						$mirrors[ $term_id ] = get_term_meta( (int) $identity['source_term_id'], '_genres', true );
					}
				}
				return $mirrors;
			},
			$main
		);
	}
}

if ( ! function_exists( 'ec_artist_covered_terms' ) ) {
	/**
	 * Return main-site artist names with at least the requested post count.
	 *
	 * @param int $min_posts Minimum published post count.
	 * @return array<int,string>
	 */
	function ec_artist_covered_terms( int $min_posts ): array {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main < 1 || $min_posts < 0 ) {
			return array();
		}
		return extrachill_artist_contract_run(
			static function () use ( $min_posts ): array {
				$terms = get_terms(
					array(
						'taxonomy'   => 'artist',
						'hide_empty' => true,
					)
				);
				$names = array();
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					if ( (int) $term->count >= $min_posts ) {
						$names[ (int) $term->term_id ] = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}
				return $names;
			},
			$main
		);
	}
}

if ( ! function_exists( 'ec_artist_booking_profile' ) ) {
	/**
	 * Read a published profile without coercing its stored term ID.
	 *
	 * @param int $profile_id Artist profile ID.
	 * @return array{title:string,term_id:mixed}|null
	 */
	function ec_artist_booking_profile( int $profile_id ): ?array {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		if ( $profile_id < 1 || $blog_id < 1 ) {
			return null;
		}
		return extrachill_artist_contract_run(
			static function () use ( $profile_id ): ?array {
				$post = get_post( $profile_id );
				return $post && 'artist_profile' === $post->post_type && 'publish' === $post->post_status
					? array(
						'title'   => (string) $post->post_title,
						'term_id' => get_post_meta( $profile_id, '_artist_term_id', true ),
					)
					: null;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_booking_term' ) ) {
	/**
	 * Read a canonical term without coercing its stored profile ID.
	 *
	 * @param int $term_id Main-site artist term ID.
	 * @return array{name:string,profile_id:mixed}|null
	 */
	function ec_artist_booking_term( int $term_id ): ?array {
		$blog_id = (int) ec_get_blog_id( 'main' );
		if ( $term_id < 1 || $blog_id < 1 ) {
			return null;
		}
		return extrachill_artist_contract_run(
			static function () use ( $term_id ): ?array {
				$term = get_term( $term_id, 'artist' );
				return $term && ! is_wp_error( $term ) && 'artist' === $term->taxonomy
					? array(
						'name'       => (string) $term->name,
						'profile_id' => get_term_meta( $term_id, '_artist_profile_id', true ),
					)
					: null;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'ec_artist_binding_read_term' ) ) {
	/**
	 * Read and validate an artist term from the main blog.
	 *
	 * @param int $term_id      Artist term ID.
	 * @param int $main_blog_id Main blog ID.
	 * @return array{id:int,profile_id:int,slug:string,count:int}|array{}
	 *
	 * @phpstan-impure Reads live metadata that binding mutations change between calls.
	 */
	function ec_artist_binding_read_term( $term_id, $main_blog_id ) {
		$artist_term = array();
		ec_artist_binding_invalidate_term_cache( $term_id, $main_blog_id );
		switch_to_blog( $main_blog_id );
		try {
			$term = get_term( $term_id, 'artist' );
			if ( $term && ! is_wp_error( $term ) && 'artist' === $term->taxonomy ) {
				$artist_term = array(
					'id'         => (int) $term->term_id,
					'profile_id' => (int) get_term_meta( $term_id, '_artist_profile_id', true ),
					'slug'       => (string) $term->slug,
					'count'      => (int) $term->count,
				);
			}
		} finally {
			restore_current_blog();
		}

		return $artist_term;
	}
}

if ( ! function_exists( 'ec_artist_claim_invalid_term_error' ) ) {
	/** Invalid claim anchor error. */
	function ec_artist_claim_invalid_term_error(): WP_Error {
		return new WP_Error( 'invalid_artist_claim_term', __( 'A valid Events artist is required.', 'extrachill-artist-platform' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'ec_artist_claim_mapping_conflict_error' ) ) {
	/** Conflicting Events mapping error. */
	function ec_artist_claim_mapping_conflict_error(): WP_Error {
		return new WP_Error( 'artist_claim_mapping_conflict', __( 'This Events artist is mapped to a different canonical artist. It needs operator repair before it can be claimed.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
	}
}

if ( ! function_exists( 'ec_artist_claim_read_events_term' ) ) {
	/**
	 * Read an Events artist term.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{id:int,name:string,slug:string}|array{}
	 */
	function ec_artist_claim_read_events_term( int $events_term_id ): array {
		require_once __DIR__ . '/inc/core/artist-contract-claim.php';
		return ec_artist_contract_claim_read_events_term( $events_term_id );
	}
}

if ( ! function_exists( 'ec_artist_claim_canonical_term_id' ) ) {
	/**
	 * Find the canonical main-site artist term for an Events artist term.
	 *
	 * An explicit Events mapping wins. Otherwise a main term with the same exact
	 * slug is the canonical artist unless it is already mapped to a different
	 * Events term.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return int|WP_Error Main term ID, 0 when none exists yet, or a conflict.
	 */
	function ec_artist_claim_canonical_term_id( int $events_term_id ) {
		require_once __DIR__ . '/inc/core/artist-contract-claim.php';
		return ec_artist_contract_claim_canonical_term_id( $events_term_id );
	}
}

if ( ! function_exists( 'ec_artist_claim_bound_profile_id' ) ) {
	/**
	 * The artist profile reciprocally bound to a canonical main term, without locking.
	 *
	 * @param int $canonical_term_id Main artist term ID.
	 * @return int Profile ID, or 0 when the term is unbound or one-sided.
	 */
	function ec_artist_claim_bound_profile_id( int $canonical_term_id ): int {
		require_once __DIR__ . '/inc/core/artist-contract-claim.php';
		return ec_artist_contract_claim_bound_profile_id( $canonical_term_id );
	}
}

if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
	/**
	 * Where an Events artist term stands: its canonical term and bound profile.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
	 */
	function ec_artist_claim_term_state( int $events_term_id ) {
		require_once __DIR__ . '/inc/core/artist-contract-claim.php';
		return ec_artist_contract_claim_term_state( $events_term_id );
	}
}

if ( ! function_exists( 'ec_artist_resolve_events_term' ) ) {
	/**
	 * Resolve or lazily establish a canonical artist's Events binding.
	 *
	 * @param int  $term_id Canonical artist term ID.
	 * @param bool $allow_mapping Whether a missing mapping may be created.
	 * @return array{term_id:int,term_slug:string}|WP_Error
	 */
	function ec_artist_resolve_events_term( int $term_id, bool $allow_mapping ) {
		if ( $term_id < 1 ) {
			return new WP_Error( 'invalid_canonical_artist', __( 'The canonical artist term is missing or invalid.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
		}
		require_once __DIR__ . '/inc/core/artist-contract-events-mapping.php';
		return ec_artist_contract_resolve_events_term( $term_id, $allow_mapping );
	}
}

if ( ! function_exists( 'ec_artist_events_mapping_claims' ) ) {
	/** Read canonical claimant IDs for a positive Events artist ID. */
	function ec_artist_events_mapping_claims( int $id ) {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main < 1 || $id < 1 ) {
			return array();
		}
		require_once __DIR__ . '/inc/core/artist-contract-events-mapping.php';
		return extrachill_artist_contract_run( static fn() => ec_artist_query_events_mapping_claims( $id ), $main );
	}
}

if ( ! function_exists( 'ec_artist_canonical_slug_matches' ) ) {
	/**
	 * Read at most two exact-slug canonical artists.
	 *
	 * @param string $slug Exact artist slug.
	 * @return array<int,array{term_id:int,slug:string}>|WP_Error Matching terms or a read error.
	 */
	function ec_artist_canonical_slug_matches( string $slug ) {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main < 1 || '' === $slug ) {
			return array();
		}
		require_once __DIR__ . '/inc/core/artist-contract-events-mapping.php';
		$unavailable = ec_artist_events_contract_error();
		return $unavailable ? $unavailable : extrachill_events_contract_site_artist_slug_matches( $slug, $main );
	}
}

if ( ! function_exists( 'ec_artist_read_canonical_profile_pointer' ) ) {
	/**
	 * Read the main-site binding, distinguishing database failure from absence.
	 *
	 * @param int $term_id Canonical artist term ID.
	 * @return int|WP_Error
	 */
	function ec_artist_read_canonical_profile_pointer( int $term_id ) {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $term_id < 1 || $main < 1 ) {
			return 0;
		}
		return extrachill_artist_contract_run(
			static function () use ( $term_id ) {
				global $wpdb;
				$wpdb->flush();
				$query = new WP_Term_Query();
				$terms = $query->query(
					array(
						'taxonomy'      => 'artist',
						'hide_empty'    => false,
						'include'       => array( $term_id ),
						'number'        => 1,
						'cache_results' => false,
					)
				);
				if ( '' !== (string) $wpdb->last_error || ! is_array( $terms ) ) {
					return new WP_Error( 'canonical_artist_terms_unavailable', __( 'Artist taxonomy data could not be validated.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
				}
				return empty( $terms ) ? 0 : absint( get_term_meta( $term_id, '_artist_profile_id', true ) );
			},
			$main
		);
	}
}
