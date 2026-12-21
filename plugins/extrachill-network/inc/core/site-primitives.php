<?php
/**
 * Site-scoped WordPress core operations for network consumers.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/** Read the target site's WordPress timezone. */
function ec_site_timezone( int $blog_id ): DateTimeZone {
	return ec_with_blog( $blog_id, 'wp_timezone' );
}

/** Read the target site's current local MySQL datetime. */
function ec_site_mysql_now( int $blog_id ): string {
	return ec_with_blog( $blog_id, static fn (): string => (string) current_time( 'mysql' ) );
}

/** Count a user's public core posts on the target site. */
function ec_site_public_post_count( int $blog_id, int $user_id ): int {
	return ec_with_blog( $blog_id, static fn (): int => (int) count_user_posts( $user_id, 'post', true ) );
}

/** Fetch the UTC publication dates of a user's public core posts. */
function ec_site_public_post_dates( int $blog_id, int $user_id ): array {
	global $wpdb;

	if ( $blog_id < 1 || $user_id < 1 ) {
		return array();
	}

	$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation is cached by the caller.
	return $wpdb->get_col(
		$wpdb->prepare(
			'SELECT post_date_gmt FROM %i WHERE post_author = %d AND post_type = %s AND post_status = %s',
			$table,
			$user_id,
			'post',
			'publish'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/** Test the current user's effective capabilities in the target site context. */
function ec_site_current_user_can_any( int $blog_id, array $capabilities ): bool {
	return ec_with_blog(
		$blog_id,
		static function () use ( $capabilities ): bool {
			foreach ( $capabilities as $capability ) {
				if ( current_user_can( $capability ) ) {
					return true;
				}
			}
			return false;
		}
	);
}

/** Read a user's explicit capability on a site, ignoring role defaults. */
function ec_site_has_explicit_user_cap( int $blog_id, int $user_id, string $cap ): bool {
	global $wpdb;

	if ( $user_id < 1 || $blog_id < 1 ) {
		return false;
	}
	$caps = get_user_meta( $user_id, $wpdb->get_blog_prefix( $blog_id ) . 'capabilities', true );
	return is_array( $caps ) && ! empty( $caps[ $cap ] );
}

/**
 * Set a direct grant based on effective access, including role capabilities.
 *
 * This is for legacy grant policies that check effective access before
 * writing, not for checking whether a direct grant is present.
 *
 * @param int    $blog_id Site ID.
 * @param int    $user_id User ID.
 * @param string $cap     Capability name.
 * @param bool   $grant   Grant rather than revoke.
 * @return bool Whether the grant or revoke path ran.
 */
function ec_site_update_user_cap_if_needed( int $blog_id, int $user_id, string $cap, bool $grant ): bool {
	return ec_with_blog(
		$blog_id,
		static function () use ( $user_id, $cap, $grant ): bool {
			$user = new WP_User( $user_id );
			if ( ! $user->exists() || $grant === $user->has_cap( $cap ) ) {
				return false;
			}
			if ( $grant ) {
				$user->add_cap( $cap );
			} else {
				$user->remove_cap( $cap );
			}
			return true;
		}
	);
}

/**
 * Write a site's explicit capability for one user.
 *
 * @param int    $blog_id     Site ID.
 * @param int    $user_id     User ID.
 * @param string $cap         Capability name.
 * @param bool   $grant       Grant rather than revoke.
 * @param bool   $clear_false Remove an explicit denial on revocation too.
 * @return bool Whether the capability was changed.
 */
function ec_site_set_explicit_user_cap( int $blog_id, int $user_id, string $cap, bool $grant, bool $clear_false = false ): bool {
	return ec_with_blog(
		$blog_id,
		static function () use ( $user_id, $cap, $grant, $clear_false ): bool {
			$user = new WP_User( $user_id );
			if ( ! $user->exists() ) {
				return false;
			}
			if ( $grant && empty( $user->caps[ $cap ] ) ) {
				$user->add_cap( $cap );
				return true;
			}
			if ( ! $grant && ( ! empty( $user->caps[ $cap ] ) || ( $clear_false && array_key_exists( $cap, $user->caps ) ) ) ) {
				$user->remove_cap( $cap );
				return true;
			}
			return false;
		}
	);
}

/** Read one size of a core media attachment. */
function ec_site_attachment_image_url( int $blog_id, int $attachment_id, string $size ): string {
	return ec_with_blog( $blog_id, static fn (): string => (string) wp_get_attachment_image_url( $attachment_id, $size ) );
}

/** Read image sizes for a batch of core media attachments on one site. */
function ec_site_attachment_image_urls( int $blog_id, array $attachment_ids, array $sizes ): array {
	if ( ! $attachment_ids ) {
		return array();
	}
	return ec_with_blog(
		$blog_id,
		static function () use ( $attachment_ids, $sizes ): array {
			$images = array();
			foreach ( array_unique( $attachment_ids ) as $attachment_id ) {
				$images[ $attachment_id ] = array();
				if ( ! wp_attachment_is_image( $attachment_id ) ) {
					continue;
				}
				foreach ( $sizes as $size ) {
					$url = wp_get_attachment_image_url( $attachment_id, $size );
					if ( is_string( $url ) && '' !== $url ) {
						$images[ $attachment_id ][ $size ] = $url;
					}
				}
			}
			return $images;
		}
	);
}

/** Ensure a core page exists at a site's path, without replacing an existing page. */
function ec_site_ensure_page( int $blog_id, string $path, string $title, string $content ): void {
	ec_with_blog(
		$blog_id,
		static function () use ( $path, $title, $content ): void {
			if ( get_page_by_path( $path ) ) {
				return;
			}
			wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_title'   => $title,
					'post_name'    => $path,
					'post_content' => $content,
					'post_status'  => 'publish',
				)
			);
		}
	);
}

/** Delete a batch of ordinary (site-local) WordPress transients. */
function ec_site_delete_transients( int $blog_id, array $keys ): void {
	ec_with_blog(
		$blog_id,
		static function () use ( $keys ): void {
			foreach ( $keys as $key ) {
				delete_transient( $key );
			}
		}
	);
}

/** Atomically insert or replace an expired per-site option lease. */
function ec_network_acquire_option_lease( string $option, array $payload, int $blog_id ): ?string {
	if ( $blog_id < 1 || '' === $option || ! isset( $payload['owner'], $payload['expires'] ) ) {
		return null;
	}
	return ec_with_blog( $blog_id, static function () use ( $option, $payload ) {
		global $wpdb;
		if ( ! add_option( $option, $payload, '', false ) ) {
			$existing = get_option( $option, false );
			if ( false === $existing ) {
				return null;
			}
			if ( is_array( $existing ) && (int) ( $existing['expires'] ?? 0 ) > time() ) {
				return '0';
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					maybe_serialize( $payload ),
					$option,
					maybe_serialize( $existing )
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Conditional update atomically replaces only the observed stale lock.
			if ( false === $updated ) {
				return null;
			}
			if ( 1 !== (int) $updated ) {
				return '0';
			}
			wp_cache_delete( $option, 'options' );
		}
		return '1';
	} );
}

/** Delete only the exact per-site option lease that was acquired. */
function ec_network_release_option_lease( array $lock, int $blog_id ) {
	if ( $blog_id < 1 || empty( $lock['option'] ) || ! isset( $lock['payload'] ) ) {
		return false;
	}
	return ec_with_blog( $blog_id, static function () use ( $lock ) {
		global $wpdb;
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$lock['option'],
				maybe_serialize( $lock['payload'] )
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Deletes only the exact owner payload acquired by this request.
		if ( 1 === (int) $deleted ) {
			wp_cache_delete( $lock['option'], 'options' );
		}
		return $deleted;
	} );
}

/** Clear a scheduled hook in the specified site's core cron option. */
function ec_network_clear_site_cron_hook( string $hook, int $blog_id ): void {
	if ( $blog_id < 1 ) {
		return;
	}
	ec_with_blog( $blog_id, static function () use ( $hook ) {
		wp_clear_scheduled_hook( $hook );
	} );
}

/**
 * Resolve WordPress's upload limit in the destination site's context.
 *
 * @param int $blog_id Site ID; zero uses the current site.
 * @return int Limit in bytes.
 */
function ec_site_max_upload_size( int $blog_id ): int {
	return ec_with_blog( $blog_id, static fn (): int => (int) wp_max_upload_size() );
}

/**
 * Atomically add a non-autoloaded site option, or read the existing value.
 *
 * @param int    $blog_id Site ID.
 * @param string $key     Option name.
 * @param array  $value   Initial value.
 * @return array{added:bool,value:mixed}
 */
function ec_site_option_add_or_read( int $blog_id, string $key, array $value ): array {
	if ( $blog_id <= 0 || '' === $key ) {
		return array(
			'added' => false,
			'value' => null,
		);
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $key, $value ): array {
			global $wpdb;
			// add_option() uses an upsert, which can overwrite a concurrent claim.
			$added = 1 === $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Unique option key is the claim boundary.
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
					$wpdb->options,
					$key,
					maybe_serialize( $value ),
					'off'
				)
			);
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return array(
				'added' => $added,
				'value' => $added ? $value : get_option( $key, null ),
			);
		}
	);
}

/**
 * Replace a non-autoloaded option only if its stored value still matches.
 *
 * @param int    $blog_id Site ID.
 * @param string $key     Option name.
 * @param array  $current Expected value.
 * @param array  $next    Replacement value.
 * @return bool Whether the value was replaced.
 */
function ec_site_option_compare_and_swap( int $blog_id, string $key, array $current, array $next ): bool {
	if ( $blog_id <= 0 || '' === $key ) {
		return false;
	}

	return ec_with_blog(
		$blog_id,
		static function () use ( $key, $current, $next ): bool {
			global $wpdb;
			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic exact-value comparison cannot use the options API.
				$wpdb->options,
				array( 'option_value' => maybe_serialize( $next ) ),
				array(
					'option_name'  => $key,
					'option_value' => maybe_serialize( $current ),
				),
				array( '%s' ),
				array( '%s', '%s' )
			);
			if ( 1 !== $updated ) {
				return false;
			}
			wp_cache_delete( $key, 'options' );
			return true;
		}
	);
}
