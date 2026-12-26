<?php
/**
 * Artist identity push to the owned Link Page.
 *
 * Seed the page's display title and profile image at creation. Subsequent
 * artist changes only sync the schema entity type and URL, except that the
 * artist's first bio fills a page that has none.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/profile-image.php';
require_once __DIR__ . '/class-artist-data-sync-manager.php';

/**
 * Write owned fields to an artist's Link Page from any artist context.
 *
 * Artist abilities hold the page lock in `separate` mode, and the runtime
 * refuses to mix a `generic` save (ec_save_link_page_persistence()) into
 * it. This helper writes under a `separate` scope unless it finalizes a
 * composed save: it nests inside an active mutation on the same page and
 * acquires the lock itself otherwise, then persists through the locked save API.
 *
 * @param int   $link_page_id Link Page ID.
 * @param array $fields       Fields accepted by the Link Page storage API.
 * @param bool  $composed     Join a composed editor save instead of an artist mutation.
 * @return array|WP_Error Saved persistence or error.
 */
function ec_artist_save_link_page_fields( $link_page_id, $fields, $composed = false ) {
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id ) {
		return new WP_Error( 'invalid_link_page', 'Invalid Link Page ID.' );
	}
	return ec_with_link_page_storage_blog(
		static function () use ( $link_page_id, $fields, $composed ) {
			if ( ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
				return new WP_Error( 'invalid_link_page', 'Invalid Link Page ID.' );
			}
			return ec_with_link_page_lock_scope(
				$link_page_id,
				static function () use ( $link_page_id, $fields ) {
					return ec_save_link_page_persistence_locked( $link_page_id, $fields );
				},
				$composed ? 'generic' : 'separate'
			);
		}
	);
}

/**
 * Sync schema identity and optionally seed a new Link Page.
 *
 * Must run in the artist site context. No-ops when the artist has no Link
 * Page or when the page already matches.
 *
 * @param int  $artist_id Artist profile ID.
 * @param bool $seed      Whether to seed page content during creation.
 * @param bool $composed  Join a composed editor save instead of an artist mutation.
 * @return bool|WP_Error True on success or no-op.
 */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- WordPress plugin idiom: guard class plus procedural hook wiring in one module.
function ec_artist_push_link_page_identity( $artist_id, $seed = false, $composed = false ) {
	$artist_id = absint( $artist_id );
	if ( ! $artist_id || 'artist_profile' !== get_post_type( $artist_id ) ) {
		return new WP_Error( 'invalid_artist_profile', 'Invalid artist profile ID for identity push.' );
	}
	if ( ArtistDataSyncManager::is_syncing() ) {
		return true;
	}
	$link_page_id = (int) ec_get_link_page_for_artist( $artist_id );
	if ( ! $link_page_id ) {
		// A page created later seeds its own bio.
		ArtistDataSyncManager::forget_first_bio( $artist_id );
		return true;
	}

	$artist_blog = get_current_blog_id();
	return ec_with_link_page_storage_blog(
		static function () use ( $artist_id, $link_page_id, $artist_blog, $seed, $composed ) {
			return ec_with_link_page_lock_scope(
				$link_page_id,
				static function () use ( $artist_id, $link_page_id, $artist_blog, $seed ) {
					return ec_with_blog(
						$artist_blog,
						static function () use ( $artist_id, $link_page_id, $seed ) {
							return ec_artist_push_link_page_identity_locked( $artist_id, $link_page_id, $seed );
						}
					);
				},
				$composed ? 'generic' : 'separate'
			);
		}
	);
}

/**
 * Materialize and persist identity while holding the page lock, on the artist blog.
 *
 * @param int  $artist_id    Artist profile ID.
 * @param int  $link_page_id Link Page ID.
 * @param bool $seed         Whether to seed page content during creation.
 * @return bool|WP_Error True on success or no-op.
 */
function ec_artist_push_link_page_identity_locked( $artist_id, $link_page_id, $seed = false ) {
	$permalink = get_permalink( $artist_id );
	$identity  = array(
		'schema_entity_type' => ec_artist_performer_kind_schema_type( ec_artist_get_performer_kind( $artist_id ) ),
		'schema_entity_url'  => $permalink ? (string) $permalink : '',
	);

	$current = ec_read_link_page_persistence( $link_page_id );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	$changes = array();
	if ( $seed ) {
		$artist                   = get_post( $artist_id );
		$changes['display_title'] = wp_slash( $artist ? $artist->post_title : '' );
		$source_id                = (int) get_post_thumbnail_id( $artist_id );
		if ( $source_id && ! $current['profile_image_id'] ) {
			$source_blog = get_current_blog_id();
			$local_image = ec_with_link_page_storage_blog(
				static function () use ( $source_blog, $source_id ) {
					return ec_artist_materialize_profile_image( $source_blog, $source_id );
				}
			);
			if ( is_wp_error( $local_image ) ) {
				return $local_image;
			}
			$changes['profile_image_id'] = $local_image;
		}
	}
	if ( ArtistDataSyncManager::has_first_bio( $artist_id ) && '' === trim( (string) $current['bio'] ) ) {
		$changes['bio'] = wp_slash( ec_artist_link_page_seed_bio( get_post( $artist_id ) ) );
	}
	// Schema entity fields exist from Link Pages 0.6; older runtimes omit
	// them from persistence, so only push when the runtime reports them.
	if ( isset( $current['schema_entity'] ) && is_array( $current['schema_entity'] ) ) {
		if ( ( $current['schema_entity']['type'] ?? '' ) !== $identity['schema_entity_type'] ) {
			$changes['schema_entity_type'] = $identity['schema_entity_type'];
		}
		if ( ( $current['schema_entity']['url'] ?? '' ) !== $identity['schema_entity_url'] ) {
			$changes['schema_entity_url'] = $identity['schema_entity_url'];
		}
	}
	if ( ! $changes ) {
		ArtistDataSyncManager::forget_first_bio( $artist_id );
		return true;
	}

	ArtistDataSyncManager::start_sync();
	try {
		$saved = ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $changes ) {
				return ec_save_link_page_persistence_locked( $link_page_id, $changes );
			}
		);
	} finally {
		ArtistDataSyncManager::stop_sync();
	}
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	ArtistDataSyncManager::forget_first_bio( $artist_id );

	/**
	 * Fires after an artist's identity was pushed to its Link Page.
	 *
	 * @param int $artist_id Artist profile ID.
	 */
	do_action( 'ec_artist_platform_sync_complete', $artist_id );
	return true;
}

/**
 * Report a failed identity push so it is never dropped silently.
 *
 * Hook-driven callers cannot surface an error to anyone, so a failed push
 * used to vanish (that is how new Link Pages went without the artist photo
 * for months before #1465). Success and no-op results, including an artist
 * that has no Link Page yet, return true from the push and stay silent here.
 *
 * @param int    $artist_id    Artist profile ID.
 * @param mixed  $result       Result of ec_artist_push_link_page_identity().
 * @param string $context      Caller label, e.g. `save` or `create`.
 * @param int    $link_page_id Optional Link Page ID when the caller knows it.
 * @return bool True when a failure was reported.
 */
function ec_artist_report_link_page_identity_push( $artist_id, $result, $context, $link_page_id = 0 ) {
	if ( ! is_wp_error( $result ) ) {
		return false;
	}
	$artist_id    = absint( $artist_id );
	$link_page_id = absint( $link_page_id );
	$context      = (string) $context;

	/**
	 * Fires when pushing an artist's identity onto its Link Page failed.
	 *
	 * @param int      $artist_id Artist profile ID.
	 * @param WP_Error $error     Push error.
	 * @param string   $context   Caller label.
	 */
	do_action( 'ec_artist_link_page_identity_push_failed', $artist_id, $result, $context );

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operator signal for a non-fatal identity push.
	error_log(
		sprintf(
			'Artist %d Link Page%s identity push failed (%s): %s: %s',
			$artist_id,
			$link_page_id ? ' ' . $link_page_id : '',
			$context,
			$result->get_error_code(),
			$result->get_error_message()
		)
	);
	return true;
}

/**
 * Historical entry point: sync now means "push identity to the page".
 *
 * @param int $artist_id Artist profile ID.
 * @return bool|WP_Error
 */
function ec_handle_artist_platform_sync( $artist_id ) {
	return ec_artist_push_link_page_identity( $artist_id );
}

/**
 * Public API alias.
 *
 * @param int $artist_id Artist profile ID.
 * @return bool|WP_Error
 */
function ec_sync_artist_platform( $artist_id ) {
	return ec_artist_push_link_page_identity( $artist_id );
}

/**
 * Action handler for `ec_artist_platform_sync`.
 *
 * @param int  $artist_id Artist profile ID.
 * @param bool $composed  Whether the Link Page editor already holds the page lock.
 */
function ec_handle_sync_action( $artist_id, $composed = false ) {
	if ( ArtistDataSyncManager::is_managing_save( $artist_id ) ) {
		// update-artist pushes explicitly so it can return a write failure.
		return;
	}
	$result = ec_artist_push_link_page_identity( $artist_id, false, $composed );
	ec_artist_report_link_page_identity_push( $artist_id, $result, 'sync_action' );
}
add_action( 'ec_artist_platform_sync', 'ec_handle_sync_action', 10, 2 );

/**
 * Notice when an artist writes a bio for the first time.
 *
 * WordPress fires `post_updated` before the save hooks, so the identity push
 * for the same save can copy the bio to a Link Page that has none.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $after   Post after the update.
 * @param WP_Post $before  Post before the update.
 */
function ec_artist_notice_first_bio( $post_id, $after, $before ) {
	if ( 'artist_profile' === $after->post_type && '' === ec_artist_link_page_seed_bio( $before ) && '' !== ec_artist_link_page_seed_bio( $after ) ) {
		ArtistDataSyncManager::record_first_bio( (int) $post_id );
	}
}
add_action( 'post_updated', 'ec_artist_notice_first_bio', 10, 3 );

/**
 * Push identity when the artist profile is saved (name changes).
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post object.
 */
function ec_artist_push_identity_on_save( $post_id, $post ) {
	if ( ArtistDataSyncManager::is_managing_save( $post_id ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'artist_profile' !== $post->post_type ) {
		return;
	}
	ec_artist_report_link_page_identity_push( $post_id, ec_artist_push_link_page_identity( $post_id ), 'save' );
}
add_action( 'save_post_artist_profile', 'ec_artist_push_identity_on_save', 20, 2 );

// A freshly created Link Page gets its identity from ec_create_link_page()
// once provisioning has released the page lock. The identity push takes a
// separate page lock scope, which cannot nest inside the combined scope the
// `ec_link_page_created` finalizer runs in.
