<?php
/** Cross-site Artist Profile storage. */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ec_artist_contract_invalidate_slug_cache' ) ) {
	/** Invalidate cached Artist Profile queries. */
	function ec_artist_contract_invalidate_slug_cache( int $blog_id ): void {
		if ( $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () {
			wp_cache_delete( 'last_changed', 'posts' );
		} );
	}

	/** Remove an inverse term ID only if its value matches. */
	function ec_artist_contract_delete_term_binding( int $profile_id, int $term_id, int $blog_id ): void {
		if ( $profile_id < 1 || $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $profile_id, $term_id ) {
			delete_post_meta( $profile_id, '_artist_term_id', $term_id );
		} );
	}

	/** Write the canonical term ID to an artist profile. */
	function ec_artist_contract_set_term_binding( int $profile_id, int $term_id, int $blog_id ): void {
		if ( $profile_id < 1 || $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $profile_id, $term_id ) {
			update_post_meta( (int) $profile_id, '_artist_term_id', (int) $term_id );
		} );
	}

	/** Find the eligible artist profile with an exact slug. */
	function ec_artist_contract_find_profile_id( string $slug, int $blog_id ): int {
		if ( $blog_id < 1 ) {
			return 0;
		}
		return ec_with_blog( $blog_id, static function () use ( $slug ) {
			$profile_id = 0;
			$found      = get_posts(
				array(
					'post_type'        => 'artist_profile',
					'name'             => $slug,
					'post_status'      => 'publish',
					'posts_per_page'   => 1,
					'fields'           => 'ids',
					'suppress_filters' => false,
				)
			);
			if ( ! empty( $found ) ) {
				$profile_id = (int) $found[0];
			}
			return $profile_id;
		} );
	}

	/** List all artist profile IDs eligible for the binding backfill. */
	function ec_artist_contract_profile_ids_for_backfill( int $blog_id ): array {
		if ( $blog_id < 1 ) {
			return array();
		}
		return ec_with_blog( $blog_id, static function () {
			$profile_ids = get_posts(
				array(
					'post_type'        => 'artist_profile',
					'post_status'      => 'any',
					'posts_per_page'   => -1,
					'fields'           => 'ids',
					'suppress_filters' => false,
				)
			);
			return array_map( 'intval', $profile_ids );
		} );
	}

	/** Project artist roster relationships for network administration. */
	function ec_artist_contract_admin_relationships( string $view, string $search, int $blog_id ): array {
		if ( $blog_id < 1 ) {
			return array();
		}
		return ec_with_blog( $blog_id, static function () use ( $view, $search ) {
			$items = array();
			if ( 'artists' === $view ) {
				$args = array(
					'post_type'      => 'artist_profile',
					'post_status'    => 'any',
					'posts_per_page' => 50,
					'orderby'        => 'title',
					'order'          => 'ASC',
				);
				if ( '' !== $search ) {
					$args['s'] = $search;
				}

				foreach ( get_posts( $args ) as $artist ) {
					$members = array_map(
						static function ( $member ) {
							return array(
								'ID'           => $member->ID,
								'user_login'   => $member->user_login,
								'display_name' => $member->display_name,
							);
						},
						ec_get_linked_members( $artist->ID )
					);
					$items[] = array(
						'id'      => $artist->ID,
						'title'   => $artist->post_title,
						'members' => $members,
					);
				}
			} else {
				$args = array(
					'number'     => 50,
					'meta_query' => array(
						'relation' => 'OR',
						array(
							'key'     => 'user_is_artist',
							'value'   => '1',
							'compare' => '=',
						),
						array(
							'key'     => 'user_is_professional',
							'value'   => '1',
							'compare' => '=',
						),
					),
				);
				if ( '' !== $search ) {
					$args['search']         = '*' . $search . '*';
					$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
				}

				foreach ( ( new WP_User_Query( $args ) )->get_results() as $user ) {
					$ids      = ec_artist_profile_ids_for_member( (int) $user->ID );
					$profiles = $ids ? get_posts(
						array(
							'post_type'      => 'artist_profile',
							'post__in'       => $ids,
							'posts_per_page' => -1,
							'post_status'    => 'publish',
						)
					) : array();
					$artists  = array_map(
						static function ( $artist ) {
							return array(
								'ID'         => $artist->ID,
								'post_title' => $artist->post_title,
							);
						},
						$profiles
					);
					$items[]  = array(
						'ID'           => $user->ID,
						'user_login'   => $user->user_login,
						'user_email'   => $user->user_email,
						'display_name' => $user->display_name,
						'artists'      => $artists,
					);
				}
			}
			return $items;
		} );
	}

	/** Project active memberships for missing artist profiles. */
	function ec_artist_contract_orphaned_relationships( int $blog_id ): array {
		if ( $blog_id < 1 || ! class_exists( \ExtraChill\Users\Teams\TeamMembershipRepository::class ) ) {
			return array();
		}
		return ec_with_blog( $blog_id, static function () {
			$orphans    = array();
			$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
			foreach ( $repository->select( 'artist', array( 'status' => 'active' ), 'id ASC' ) as $row ) {
				$artist_id = (int) $row['artist_id'];
				if ( get_post( $artist_id ) && 'artist_profile' === get_post_type( $artist_id ) ) {
					continue;
				}
				$user      = get_userdata( (int) $row['user_id'] );
				$orphans[] = array(
					'user'              => array(
						'ID'           => (int) $row['user_id'],
						'user_login'   => $user ? $user->user_login : '',
						'display_name' => $user ? $user->display_name : '',
					),
					'invalid_artist_id' => $artist_id,
				);
			}
			return $orphans;
		} );
	}

	/** Resolve the artist invitation outcome URL. */
	function ec_artist_contract_invitation_redirect( int $team_id, bool $accepted, int $blog_id ): string {
		return ec_with_blog( $blog_id, static function () use ( $team_id, $accepted ) {
			$target = $team_id > 0 ? get_permalink( $team_id ) : false;
			return add_query_arg( 'artist_invitation', $accepted ? 'accepted' : 'failed', $target ? $target : home_url( '/' ) );
		} );
	}

	/** Project invitation email labels and URLs on the artist site. */
	function ec_artist_contract_invitation_email( int $id, array $invitation, string $token, int $blog_id ): array {
		if ( $id < 1 || $blog_id < 1 || ! isset( $invitation['public_id'], $invitation['version'] ) ) {
			return array();
		}
		return ec_with_blog( $blog_id, static function () use ( $id, $invitation, $token ) {
			$name    = get_the_title( $id );
			$inviter = get_userdata( (int) ( $invitation['invited_by_user_id'] ?? 0 ) );
			return array(
				/* translators: 1: Artist name, 2: Site name. */
				'subject'      => sprintf( __( 'You\'re invited to join %1$s on %2$s!', 'extrachill-artist-platform' ), $name, get_bloginfo( 'name' ) ),
				/* translators: 1: Inviter name, 2: Artist name, 3: Site name. */
				'intro'        => sprintf( __( '%1$s has invited you to join the artist “%2$s” on %3$s.', 'extrachill-artist-platform' ), $inviter ? $inviter->display_name : __( 'An artist member', 'extrachill-artist-platform' ), $name, get_bloginfo( 'name' ) ),
				'accept_label' => __( 'Accept invitation', 'extrachill-artist-platform' ),
				'from_name'    => 'Extra Chill Community',
				'accept_url'   => add_query_arg( array(
					'action'        => 'ec_accept_team_invitation',
					'team_type'     => 'artist',
					'team_id'       => $id,
					'invitation_id' => $invitation['public_id'],
					'token'         => $token,
					'is_owner'      => empty( $invitation['is_owner'] ) ? 0 : 1,
					'version'       => (int) $invitation['version'],
				), admin_url( 'admin-post.php' ) ),
			);
		} );
	}

	/** Check an artist profile without exposing a cross-site post object. */
	function ec_artist_contract_is_profile( int $id ): bool {
		return $id > 0 && extrachill_artist_contract_run( static fn (): bool => 'artist_profile' === get_post_type( $id ) );
	}

	/** Check whether a membership target is a published artist profile. */
	function ec_artist_contract_is_published_profile( int $id ): bool {
		$blog_id = (int) ec_get_blog_id( 'artist' );
		return $id > 0 && $blog_id > 0 && ec_with_blog( $blog_id, static fn (): bool => 'artist_profile' === get_post_type( $id ) && 'publish' === get_post_status( $id ) );
	}

	/** Return the bound term and assigned genre slugs for mirroring. */
	function ec_artist_contract_read_genre_binding( int $profile_id, int $blog_id ): array {
		if ( $profile_id < 1 || $blog_id < 1 ) {
			return array(
				'term_id' => 0,
				'slugs'   => array(),
			);
		}
		return ec_with_blog( $blog_id, static function () use ( $profile_id ): array {
			$terms = taxonomy_exists( 'genre' ) ? get_the_terms( $profile_id, 'genre' ) : false;
			return array(
				'term_id' => (int) get_post_meta( $profile_id, '_artist_term_id', true ),
				'slugs'   => is_array( $terms ) ? array_map( static fn ( WP_Term $term ): string => (string) $term->slug, $terms ) : array(),
			);
		} );
	}

	/**
	 * Read the Artist storage inputs for the lookup form.
	 *
	 * @return array{slug:string,term_id:int}
	 */
	function ec_artist_contract_where_to_play_source( int $artist_id ): array {
		if ( $artist_id < 1 ) {
			return array(
				'slug'    => '',
				'term_id' => 0,
			);
		}
		return extrachill_artist_contract_run( static function () use ( $artist_id ): array {
			$slug = get_post_field( 'post_name', $artist_id );
			return array(
				'slug'    => is_string( $slug ) ? $slug : '',
				'term_id' => (int) get_post_meta( $artist_id, '_artist_term_id', true ),
			);
		} );
	}

	/** Resolve the published Link Page for the profile's socials, if available. */
	function ec_artist_contract_social_link_page_id( int $artist_id ): int {
		return $artist_id > 0 && function_exists( 'ec_get_link_page_for_artist' )
			? extrachill_artist_contract_run( static fn (): int => (int) ec_get_link_page_for_artist( $artist_id ) )
			: 0;
	}

	/** Read the legacy fallback socials stored on the profile. */
	function ec_artist_contract_legacy_socials( int $artist_id ): array {
		if ( $artist_id < 1 ) {
			return array();
		}
		return extrachill_artist_contract_run( static function () use ( $artist_id ): array {
			$raw = get_post_meta( $artist_id, '_artist_profile_social_links', true );
			$raw = is_array( $raw ) ? $raw : maybe_unserialize( $raw );
			return is_array( $raw ) ? $raw : array();
		} );
	}

	/** Save fallback socials, treating an identical payload as success. */
	function ec_artist_contract_save_legacy_socials( int $artist_id, array $links ): bool {
		return $artist_id > 0 && extrachill_artist_contract_run( static function () use ( $artist_id, $links ): bool {
			$key = '_artist_profile_social_links';
			return false !== update_post_meta( $artist_id, $key, $links ) || get_post_meta( $artist_id, $key, true ) === $links;
		} );
	}

	/** Remove fallback socials once the Link Page owns the value. */
	function ec_artist_contract_delete_legacy_socials( int $artist_id ): void {
		if ( $artist_id > 0 ) {
			extrachill_artist_contract_run( static fn (): bool => delete_post_meta( $artist_id, '_artist_profile_social_links' ) );
		}
	}
}
