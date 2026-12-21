<?php
/** Cross-site canonical artist taxonomy storage. */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ec_network_artist_meta_values_match' ) ) {
	/**
	 * Compare metadata value collections without coercing scalar types or order.
	 *
	 * @param array $left  First metadata value collection.
	 * @param array $right Second metadata value collection.
	 * @return bool Whether both collections contain the same exact values.
	 */
	function ec_network_artist_meta_values_match( $left, $right ) {
		$normalize = static function ( $value ) {
			return gettype( $value ) . ':' . serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Exact scalar type comparison prevents unsafe compensation.
		};
		$left      = array_map( $normalize, (array) $left );
		$right     = array_map( $normalize, (array) $right );
		sort( $left, SORT_STRING );
		sort( $right, SORT_STRING );
		return $left === $right;
	}

	/**
	 * Read a term count while tolerating partial term objects.
	 *
	 * @param mixed $term Term object.
	 * @return int
	 */
	function ec_network_artist_term_count( $term ) {
		return is_object( $term ) && isset( $term->count ) ? (int) $term->count : 0;
	}

	/** Invalidate the canonical artist taxonomy cache. */
	function ec_network_artist_invalidate_slug_cache( int $blog_id ): void {
		if ( $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () {
			clean_taxonomy_cache( 'artist' );
		} );
	}

	/** Remove an inverse profile ID only if its value matches. */
	function ec_network_artist_delete_profile_binding( int $term_id, int $profile_id, int $blog_id ): void {
		if ( $term_id < 1 || $profile_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $term_id, $profile_id ) {
			delete_term_meta( $term_id, '_artist_profile_id', $profile_id );
		} );
	}

	/** Write the artist profile ID to its canonical term. */
	function ec_network_artist_set_profile_binding( int $term_id, int $profile_id, int $blog_id ): void {
		if ( $term_id < 1 || $profile_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $term_id, $profile_id ) {
			update_term_meta( (int) $term_id, '_artist_profile_id', (int) $profile_id );
		} );
	}

	/** Clear the recoverable slug after a successful binding. */
	function ec_network_artist_clear_recoverable_slug( int $term_id, int $blog_id ): void {
		if ( $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $term_id ) {
			delete_term_meta( (int) $term_id, '_ec_artist_binding_recoverable' );
		} );
	}

	/**
	 * Delete a newly created empty term or mark it recoverable.
	 *
	 * @return array{deleted:bool,recoverable:bool,delete_state_mismatch:bool}
	 */
	function ec_network_artist_restore_created_term( int $new_term_id, string $slug, int $blog_id ): array {
		if ( $new_term_id < 1 || $blog_id < 1 ) {
			return array(
				'deleted'               => false,
				'recoverable'           => false,
				'delete_state_mismatch' => false,
			);
		}
		return ec_with_blog( $blog_id, static function () use ( $new_term_id, $slug, $blog_id ) {
			$deleted               = false;
			$recoverable           = false;
			$delete_state_mismatch = false;
			ec_network_artist_invalidate_term_cache( $new_term_id, $blog_id );
			$created_term     = get_term( $new_term_id, 'artist' );
			$bound_profile_id = (int) get_term_meta( $new_term_id, '_artist_profile_id', true );
			if ( $created_term && ! is_wp_error( $created_term ) && 0 === ec_network_artist_term_count( $created_term ) && 0 === $bound_profile_id ) {
				$delete_result   = wp_delete_term( $new_term_id, 'artist' );
				$delete_reported = ! is_wp_error( $delete_result ) && (bool) $delete_result;
				ec_network_artist_invalidate_term_cache( $new_term_id, $blog_id );
				/** @var WP_Term|WP_Error|null $deleted_term The term may disappear after deletion. */
				$deleted_term          = get_term( $new_term_id, 'artist' );
				$deleted               = $delete_reported && ( ! $deleted_term || is_wp_error( $deleted_term ) );
				$delete_state_mismatch = $delete_reported && ! $deleted;
				if ( ! $deleted && ! $delete_state_mismatch ) {
					ec_network_artist_invalidate_term_cache( $new_term_id, $blog_id );
					/** @var WP_Term|WP_Error|null $created_term Re-read because deletion may have changed term state. */
					$created_term     = get_term( $new_term_id, 'artist' );
					$bound_profile_id = (int) get_term_meta( $new_term_id, '_artist_profile_id', true );
					if ( $created_term && ! is_wp_error( $created_term ) && 0 === ec_network_artist_term_count( $created_term ) && 0 === $bound_profile_id ) {
						update_term_meta( $new_term_id, '_ec_artist_binding_recoverable', $slug );
						$recoverable = (string) get_term_meta( $new_term_id, '_ec_artist_binding_recoverable', true ) === $slug;
					}
				}
			}
			return compact( 'deleted', 'recoverable', 'delete_state_mismatch' );
		} );
	}

	/**
	 * Restore journaled inverse values without overwriting newer state.
	 *
	 * @return array{failed_term_ids:list<int>,failure_stage:string}
	 */
	function ec_network_artist_restore_inverse_references( array $journal, int $blog_id ): array {
		if ( $blog_id < 1 ) {
			return array(
				'failed_term_ids' => array_column( $journal, 'term_id' ),
				'failure_stage'   => 'site_unavailable',
			);
		}
		return ec_with_blog( $blog_id, static function () use ( $journal, $blog_id ) {
			$failed_term_ids = array();
			$failure_stage   = '';
			foreach ( array_reverse( $journal ) as $entry ) {
				$target   = array_merge( $entry['expected_after'], $entry['values'] );
				$restored = false;
				for ( $attempt = 0; $attempt < 3; ++$attempt ) {
					ec_network_artist_invalidate_term_cache( $entry['term_id'], $blog_id );
					$current = get_term_meta( $entry['term_id'], '_artist_profile_id', false );
					if ( ec_network_artist_meta_values_match( $current, $target ) ) {
						$restored = true;
						break;
					}
					if ( ! ec_network_artist_meta_values_match( $current, $entry['expected_after'] ) ) {
						$failure_stage = 'state_changed';
						break;
					}

					$writes_succeeded = true;
					foreach ( $entry['values'] as $value ) {
						$writes_succeeded = add_term_meta( $entry['term_id'], '_artist_profile_id', $value, false ) && $writes_succeeded;
					}
					ec_network_artist_invalidate_term_cache( $entry['term_id'], $blog_id );
					$verified = get_term_meta( $entry['term_id'], '_artist_profile_id', false );
					if ( ec_network_artist_meta_values_match( $verified, $target ) ) {
						$restored = true;
						break;
					}
					$failure_stage = $writes_succeeded ? 'verification' : 'write';
				}
				if ( ! $restored ) {
					$failed_term_ids[] = (int) $entry['term_id'];
				}
			}
			return compact( 'failed_term_ids', 'failure_stage' );
		} );
	}

	/**
	 * Remove all inverse references and record compensating writes.
	 *
	 * @return array{failure:array{code:string,message:string,data:array}|null,journal:list<array>}
	 */
	function ec_network_artist_remove_inverse_references( int $profile_id, int $blog_id ): array {
		if ( $profile_id < 1 || $blog_id < 1 ) {
			return array(
				'failure' => array(
					'code'    => 'artist_binding_delete_context_invalid',
					'message' => __( 'Canonical artist binding deletion is unavailable in this site context.', 'extrachill-network' ),
					'data'    => array( 'retryable' => false ),
				),
				'journal' => array(),
			);
		}
		return ec_with_blog( $blog_id, static function () use ( $profile_id, $blog_id ) {
			$failure           = null;
			$journal           = array();
			$batch_size        = 100;
			$offset            = 0;
			$profile_id_string = (string) (int) $profile_id;
			do {
				$term_ids = get_terms(
					array(
						'taxonomy'               => 'artist',
						'hide_empty'             => false,
						'fields'                 => 'ids',
						'number'                 => $batch_size,
						'offset'                 => $offset,
						'orderby'                => 'term_id',
						'order'                  => 'ASC',
						'cache_results'          => false,
						'update_term_meta_cache' => false,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Deletion must find every stale inverse reference.
						'meta_query'             => array(
							array(
								'key'     => '_artist_profile_id',
								'value'   => (int) $profile_id,
								'compare' => '=',
								'type'    => 'NUMERIC',
							),
						),
					)
				);
				if ( is_wp_error( $term_ids ) ) {
					$failure = array(
						'code'    => 'artist_binding_delete_query_failed',
						'message' => __( 'Canonical artist inverse references could not be read before deletion.', 'extrachill-network' ),
						'data'    => array(
							'profile_id' => (int) $profile_id,
							'retryable'  => true,
						),
					);
					break;
				}
				if ( empty( $term_ids ) ) {
					break;
				}

				$deleted = false;
				foreach ( $term_ids as $term_id ) {
					ec_network_artist_invalidate_term_cache( (int) $term_id, $blog_id );
					$stored_values    = get_term_meta( (int) $term_id, '_artist_profile_id', false );
					$processed_values = array();
					foreach ( $stored_values as $stored_value ) {
						if ( ! is_int( $stored_value ) && ! is_string( $stored_value ) ) {
							continue;
						}
						$value_key = gettype( $stored_value ) . ':' . serialize( $stored_value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Exact scalar type identity avoids duplicate compensation records.
						if ( isset( $processed_values[ $value_key ] ) ) {
							continue;
						}
						$processed_values[ $value_key ] = true;

						$stored_value_string = (string) $stored_value;
						if ( 1 !== preg_match( '/^\+?\d+$/D', $stored_value_string ) ) {
							continue;
						}
						$normalized_value = ltrim( ltrim( $stored_value_string, '+' ), '0' );
						$normalized_value = '' === $normalized_value ? '0' : $normalized_value;
						if ( $normalized_value === $profile_id_string ) {
							$before_count  = count(
								array_filter(
									$stored_values,
									static function ( $value ) use ( $stored_value ) {
										return $value === $stored_value;
									}
								)
							);
							$delete_result = delete_term_meta( (int) $term_id, '_artist_profile_id', $stored_value );
							ec_network_artist_invalidate_term_cache( (int) $term_id, $blog_id );
							$remaining     = get_term_meta( (int) $term_id, '_artist_profile_id', false );
							$after_count   = count(
								array_filter(
									$remaining,
									static function ( $value ) use ( $stored_value ) {
										return $value === $stored_value;
									}
								)
							);
							$removed_count = max( 0, $before_count - $after_count );
							if ( $removed_count > 0 ) {
								$journal[] = array(
									'term_id'        => (int) $term_id,
									'values'         => array_fill( 0, $removed_count, $stored_value ),
									'expected_after' => $remaining,
								);
							}
							if ( ! $delete_result && in_array( $stored_value, $remaining, true ) ) {
								$failure = array(
									'code'    => 'artist_binding_delete_inverse_failed',
									'message' => __( 'A canonical artist inverse reference could not be removed.', 'extrachill-network' ),
									'data'    => array(
										'profile_id' => (int) $profile_id,
										'term_id'    => (int) $term_id,
										'retryable'  => false,
									),
								);
								break 2;
							}
							foreach ( $remaining as $remaining_value ) {
								if ( ( is_int( $remaining_value ) || is_string( $remaining_value ) ) && (string) $remaining_value === $stored_value_string ) {
									$failure = array(
										'code'    => 'artist_binding_delete_inverse_remaining',
										'message' => __( 'A canonical artist inverse reference remained after deletion.', 'extrachill-network' ),
										'data'    => array(
											'profile_id' => (int) $profile_id,
											'term_id'    => (int) $term_id,
											'retryable'  => false,
										),
									);
									break 3;
								}
							}
							$deleted = $removed_count > 0 || $deleted;
						}
					}
				}
				if ( null !== $failure ) {
					break;
				}

				if ( ! $deleted ) {
					$offset += count( $term_ids );
				}
			} while ( true );
			return compact( 'failure', 'journal' );
		} );
	}

	/**
	 * Build the render-ready card payload for a single coverage article.
	 *
	 * MUST be called while switched to the main blog — it reads the permalink and
	 * thumbnail, both of which resolve against the current blog.
	 *
	 * @param WP_Post $article Coverage article (main blog).
	 * @return array{permalink:string,title:string,image_url:string,date_str:string}
	 */
	function ec_network_artist_coverage_build_card( $article ) {
		$permalink = get_permalink( $article );
		$title     = get_the_title( $article );
		$image_url = get_the_post_thumbnail_url( $article, 'medium_large' );
		$date_str  = get_the_date( '', $article );

		return array(
			'permalink' => (string) $permalink,
			'title'     => (string) $title,
			'image_url' => $image_url ? (string) $image_url : '',
			'date_str'  => (string) $date_str,
		);
	}


	/** Project published main-site posts tagged with the canonical artist. */
	function ec_network_artist_coverage_cards( string $slug, int $limit, int $blog_id ): array {
		if ( $blog_id < 1 ) {
			return array();
		}
		return ec_with_blog( $blog_id, static function () use ( $slug, $limit ) {
			if ( ! taxonomy_exists( 'artist' ) ) {
				return array();
			}

			$term = get_term_by( 'slug', $slug, 'artist' );
			if ( ! ( $term instanceof WP_Term ) ) {
				return array();
			}

			$cards = array();
			$query = new WP_Query(
				array(
					'post_type'           => 'post',
					'post_status'         => 'publish',
					'posts_per_page'      => $limit,
					'orderby'             => 'date',
					'order'               => 'DESC',
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
					'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => 'artist',
							'field'    => 'term_id',
							'terms'    => (int) $term->term_id,
						),
					),
				)
			);

			foreach ( $query->posts as $article ) {
				if ( ! ( $article instanceof WP_Post ) ) {
					continue;
				}
				$cards[] = ec_network_artist_coverage_build_card( $article );
			}
			return $cards;
		} );
	}

	/** Mirror genre slugs to a canonical artist term, or clear the mirror. */
	function ec_network_artist_set_genres( int $term_id, array $slugs, int $blog_id ): void {
		if ( $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $term_id, $slugs ) {
			if ( empty( $slugs ) ) {
				delete_term_meta( $term_id, '_genres' );
			} else {
				update_term_meta( $term_id, '_genres', wp_json_encode( array_values( $slugs ) ) );
			}
		} );
	}

	/** Fail closed when inverse references remain or cannot be read. */
	function ec_network_artist_has_inverse_references( int $profile_id, int $blog_id ): bool {
		if ( $profile_id < 1 || $blog_id < 1 ) {
			return true;
		}
		return ec_with_blog( $blog_id, static function () use ( $profile_id ) {
			$remaining_terms = get_terms(
				array(
					'taxonomy'   => 'artist',
					'hide_empty' => false,
					'fields'     => 'ids',
					'number'     => 1,
					'meta_query' => array(
						array(
							'key'     => '_artist_profile_id',
							'value'   => $profile_id,
							'compare' => '=',
							'type'    => 'NUMERIC',
						),
					),
				)
			);
			return is_wp_error( $remaining_terms ) || ! empty( $remaining_terms );
		} );
	}

	/** Look up a canonical artist by exact slug. */
	function ec_network_artist_term_id_for_slug( string $slug, int $blog_id ): int {
		if ( '' === $slug || $blog_id < 1 ) {
			return 0;
		}
		return ec_with_blog( $blog_id, static function () use ( $slug ): int {
			$term = get_term_by( 'slug', $slug, 'artist' );
			return $term instanceof WP_Term ? (int) $term->term_id : 0;
		} );
	}

	/**
	 * Find or create a canonical artist, distinguishing newly created terms.
	 *
	 * @return array{id:int,created:bool}
	 */
	function ec_network_artist_ensure_term( string $name, string $slug, int $blog_id ): array {
		if ( '' === $name || '' === $slug || $blog_id < 1 ) {
			return array(
				'id'      => 0,
				'created' => false,
			);
		}
		return ec_with_blog( $blog_id, static function () use ( $name, $slug ): array {
			$term = get_term_by( 'slug', $slug, 'artist' );
			if ( $term instanceof WP_Term ) {
				return array(
					'id'      => (int) $term->term_id,
					'created' => false,
				);
			}
			$inserted = wp_insert_term( $name, 'artist', array( 'slug' => $slug ) );
			$id       = is_wp_error( $inserted ) ? 0 : (int) ( $inserted['term_id'] ?? 0 );
			return array(
				'id'      => $id,
				'created' => $id > 0,
			);
		} );
	}

	/** Read the recoverable slug left behind by failed term creation cleanup. */
	function ec_network_artist_recoverable_slug( int $term_id, int $blog_id ): string {
		return $term_id > 0 && $blog_id > 0 ? ec_with_blog( $blog_id, static fn (): string => (string) get_term_meta( $term_id, '_ec_artist_binding_recoverable', true ) ) : '';
	}

	/** Clear local caches prior to a locked canonical term read. */
	function ec_network_artist_invalidate_term_cache( int $term_id, int $blog_id ): void {
		if ( $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		ec_with_blog( $blog_id, static function () use ( $term_id ): void {
			clean_term_cache( $term_id, 'artist' );
			wp_cache_delete( $term_id, 'term_meta' );
		} );
	}

	/** Read the Events mapping stored on a canonical artist term. */
	function ec_network_artist_events_mapping( int $term_id, int $blog_id ): int {
		return $term_id > 0 && $blog_id > 0 ? ec_with_blog( $blog_id, static fn (): int => absint( get_term_meta( $term_id, '_extrachill_events_artist_term_id', true ) ) ) : 0;
	}

	/** Set the mapping under the caller's binding lock, never replacing a different mapping. */
	function ec_network_artist_set_events_mapping( int $term_id, int $events_term_id, int $blog_id ): string {
		if ( $term_id < 1 || $events_term_id < 1 || $blog_id < 1 ) {
			return 'failed';
		}
		return ec_with_blog( $blog_id, static function () use ( $term_id, $events_term_id ): string {
			wp_cache_delete( $term_id, 'term_meta' );
			$current = absint( get_term_meta( $term_id, '_extrachill_events_artist_term_id', true ) );
			if ( $current === $events_term_id ) {
				return 'saved';
			}
			if ( $current > 0 ) {
				return 'conflict';
			}
			$updated = update_term_meta( $term_id, '_extrachill_events_artist_term_id', $events_term_id );
			return false === $updated || is_wp_error( $updated ) ? 'failed' : 'saved';
		} );
	}
}
