<?php
/**
 * Typed owner references for Link Pages.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Accept and ignore an owner compatibility provider from a deployed consumer.
 *
 * Plugins deploy one after another, so an older Events version may run beside this one.
 *
 * @removal-condition Remove once the Events version that stopped calling them is live (#2765).
 *
 * @param mixed $name     Unused.
 * @param mixed $callback Unused.
 * @param mixed $priority Unused.
 * @return true
 */
function ec_register_link_page_owner_compatibility_provider( $name, $callback, $priority = 10 ) {
	unset( $name, $callback, $priority );
	return true;
}

/**
 * Tell a deployed consumer that its owner compatibility provider can register.
 *
 * @removal-condition Remove once the Events version that stopped calling them is live (#2765).
 *
 * @param mixed $name     Unused.
 * @param mixed $callback Unused.
 * @param mixed $priority Unused.
 * @return true
 */
function ec_can_register_link_page_owner_compatibility_provider( $name, $callback, $priority = 10 ) {
	unset( $name, $callback, $priority );
	return true;
}

/** Parse an opaque owner reference. */
function ec_parse_link_page_owner_reference( $reference ) {
	if ( ! is_string( $reference ) || 1 !== preg_match( '/^(post|term):([1-9][0-9]*):([a-z0-9_-]+):([1-9][0-9]*)$/', $reference, $matches ) ) {
		return new WP_Error( 'invalid_link_page_owner_reference', 'The Link Page owner reference is malformed.' );
	}
	return array(
		'kind'      => $matches[1],
		'blog_id'   => (int) $matches[2],
		'subtype'   => $matches[3],
		'object_id' => (int) $matches[4],
		'reference' => $reference,
	);
}

/** Format owner fields as an opaque reference. */
function ec_format_link_page_owner_reference( $owner ) {
	if ( ! is_array( $owner ) ) {
		return new WP_Error( 'invalid_link_page_owner', 'Link Page owner fields must be an array.' );
	}
	$reference = sprintf(
		'%s:%d:%s:%d',
		isset( $owner['kind'] ) && is_string( $owner['kind'] ) ? $owner['kind'] : '',
		isset( $owner['blog_id'] ) ? absint( $owner['blog_id'] ) : 0,
		isset( $owner['subtype'] ) && is_string( $owner['subtype'] ) ? $owner['subtype'] : '',
		isset( $owner['object_id'] ) ? absint( $owner['object_id'] ) : 0
	);
	$parsed    = ec_parse_link_page_owner_reference( $reference );
	return is_wp_error( $parsed ) ? $parsed : $reference;
}

/** Normalize and validate a reference against its WordPress object. */
function ec_normalize_link_page_owner_reference( $owner ) {
	global $wpdb;
	$reference = is_array( $owner ) ? ec_format_link_page_owner_reference( $owner ) : $owner;
	if ( is_wp_error( $reference ) ) {
		return $reference;
	}
	$parsed = ec_parse_link_page_owner_reference( $reference );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}
	$site = get_site( $parsed['blog_id'] );
	if ( ! $site || ! empty( $site->deleted ) || ! empty( $site->archived ) || ! empty( $site->spam ) ) {
		return new WP_Error( 'invalid_link_page_owner_blog', 'The Link Page owner blog is unavailable.' );
	}
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_blog_prefix' ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return new WP_Error( 'link_page_owner_validation_unavailable', 'The Link Page owner database identity could not be validated.', array( 'status' => 500 ) );
	}
	$prefix = $wpdb->get_blog_prefix( $parsed['blog_id'] );
	if ( 'post' === $parsed['kind'] ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_status FROM {$prefix}posts WHERE ID = %d LIMIT 1", $parsed['object_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct canonical row identity deliberately bypasses remote plugin registration and object caches.
		if ( ! $row ) {
			return new WP_Error( 'invalid_link_page_owner_object', 'The Link Page post owner no longer exists.', array( 'status' => 404 ) );
		}
		if ( (string) $row->post_type !== $parsed['subtype'] || '' === (string) $row->post_status ) {
			return new WP_Error( 'invalid_link_page_owner_object', 'The Link Page post owner does not match its declared type.' );
		}
	} else {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$prefix}term_taxonomy WHERE term_id = %d AND taxonomy = %s LIMIT 1", $parsed['object_id'], $parsed['subtype'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct canonical row identity deliberately bypasses remote plugin registration and object caches.
		if ( ! $row ) {
			$other_taxonomy = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$prefix}term_taxonomy WHERE term_id = %d LIMIT 1", $parsed['object_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Second direct identity check distinguishes a deleted term from a taxonomy mismatch.
			if ( $other_taxonomy ) {
				return new WP_Error( 'invalid_link_page_owner_object', 'The Link Page term owner does not match its declared taxonomy.' );
			}
			return new WP_Error( 'invalid_link_page_owner_object', 'The Link Page term owner no longer exists.', array( 'status' => 404 ) );
		}
	}
	return ec_format_link_page_owner_reference( $parsed );
}

/** Return every stored canonical value. */
function ec_get_stored_link_page_owner_references( $link_page_id ) {
	$values = get_post_meta( $link_page_id, EC_LINK_PAGE_OWNER_META_KEY, false );
	return array_values( is_array( $values ) ? $values : array( $values ) );
}

/** Restore the exact multisite context captured before provider execution. */
function ec_restore_link_page_owner_provider_context( $blog_id, $stack, $switched ) {
	$current_stack = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] ) ? $GLOBALS['_wp_switched_stack'] : array();
	$attempts      = 0;
	$current_depth = count( $current_stack );
	$target_depth  = count( $stack );
	while ( $current_depth > $target_depth && $attempts < 100 ) {
		restore_current_blog();
		// restore_current_blog() pops the global switch stack; PHPStan keeps the narrowing from before the call.
		$current_stack = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] ) ? $GLOBALS['_wp_switched_stack'] : array(); // @phpstan-ignore booleanAnd.rightAlwaysTrue
		$current_depth = count( $current_stack );
		++$attempts;
	}
	if ( get_current_blog_id() !== $blog_id ) {
		switch_to_blog( $blog_id );
	}
	$GLOBALS['_wp_switched_stack'] = $stack;
	$GLOBALS['switched']           = $switched;
	return get_current_blog_id() === $blog_id;
}

/** Resolve the normalized owner fields for a Link Page. */
function ec_get_link_page_owner( $link_page_id ) {
	$storage_blog_id = function_exists( 'ec_get_link_page_storage_blog_id' ) ? ec_get_link_page_storage_blog_id() : get_current_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id ) {
				return ec_get_link_page_owner( $link_page_id );
			}
		);
	}
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
		return new WP_Error( 'invalid_link_page', 'The Link Page does not exist.' );
	}
	$stored = ec_get_stored_link_page_owner_references( $link_page_id );
	if ( count( $stored ) > 1 ) {
		return new WP_Error( 'duplicate_link_page_owner_references', 'The Link Page has duplicate stored owner references.' );
	}
	if ( ! $stored ) {
		return new WP_Error( 'link_page_owner_not_found', 'The Link Page has no owner association.' );
	}
	$reference = ec_normalize_link_page_owner_reference( $stored[0] );
	return is_wp_error( $reference ) ? $reference : ec_parse_link_page_owner_reference( $reference );
}

/** Find the unique Link Page assigned to an owner. */
function ec_get_link_page_id_for_owner( $owner, $allowed_link_pages = array() ) {
	$storage_blog_id = function_exists( 'ec_get_link_page_storage_blog_id' ) ? ec_get_link_page_storage_blog_id() : get_current_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $owner, $allowed_link_pages ) {
				return ec_get_link_page_id_for_owner( $owner, $allowed_link_pages );
			}
		);
	}
	$reference = ec_normalize_link_page_owner_reference( $owner );
	if ( is_wp_error( $reference ) ) {
		return $reference;
	}
	// Owner uniqueness requires an exact lookup on the canonical metadata value.
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	$link_page_ids = get_posts(
		array(
			'post_type'      => ec_link_page_post_type(),
			'post_status'    => 'any',
			'meta_key'       => EC_LINK_PAGE_OWNER_META_KEY,
			'meta_value'     => $reference,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	$allowed = array_values( array_filter( array_unique( array_map( 'absint', $allowed_link_pages ) ) ) );
	sort( $link_page_ids, SORT_NUMERIC );
	sort( $allowed, SORT_NUMERIC );
	if ( count( $link_page_ids ) > 1 && $allowed !== $link_page_ids ) {
		return new WP_Error( 'duplicate_link_pages_for_owner', 'Multiple Link Pages resolve to the same owner.' );
	}
	return $link_page_ids ? (int) $link_page_ids[0] : 0;
}

/** Assign the unique normalized owner of a Link Page. */
function ec_assign_link_page_owner( $link_page_id, $owner, $replace_link_page_id = 0 ) {
	$storage_blog_id = function_exists( 'ec_get_link_page_storage_blog_id' ) ? ec_get_link_page_storage_blog_id() : get_current_blog_id();
	if ( ! $storage_blog_id ) {
		return new WP_Error( 'link_page_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id, $owner, $replace_link_page_id ) {
				return ec_assign_link_page_owner( $link_page_id, $owner, $replace_link_page_id );
			}
		);
	}
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
		return new WP_Error( 'invalid_link_page', 'The Link Page does not exist.' );
	}
	$reference = ec_normalize_link_page_owner_reference( $owner );
	if ( is_wp_error( $reference ) ) {
		return $reference;
	}
	$stored = ec_get_stored_link_page_owner_references( $link_page_id );
	if ( count( $stored ) > 1 ) {
		return new WP_Error( 'duplicate_link_page_owner_references', 'The Link Page has duplicate stored owner references.' );
	}
	if ( $stored && $stored[0] !== $reference ) {
		return new WP_Error( 'link_page_owner_conflict', 'The Link Page is already assigned to another owner.' );
	}
	$allowed  = $replace_link_page_id ? array( $link_page_id, $replace_link_page_id ) : array();
	$existing = ec_get_link_page_id_for_owner( $reference, $allowed );
	if ( is_wp_error( $existing ) ) {
		return $existing;
	}
	if ( $existing && $link_page_id !== $existing && absint( $replace_link_page_id ) !== $existing ) {
		return new WP_Error( 'link_page_owner_conflict', 'The owner is already assigned to another Link Page.' );
	}
	if ( 1 === count( $stored ) && $stored[0] === $reference ) {
		return true;
	}
	$meta_id = add_post_meta( $link_page_id, EC_LINK_PAGE_OWNER_META_KEY, $reference, true );
	if ( ! $meta_id ) {
		$stored = ec_get_stored_link_page_owner_references( $link_page_id );
		if ( 1 === count( $stored ) && $reference === $stored[0] ) {
			$persisted = ec_get_link_page_id_for_owner( $reference, $allowed );
			return is_wp_error( $persisted ) ? $persisted : true;
		}
		return $stored ? new WP_Error( 'link_page_owner_conflict', 'A different owner was assigned before this Link Page could be claimed.' ) : new WP_Error( 'link_page_owner_assignment_failed', 'The Link Page owner could not be persisted.' );
	}
	$stored = ec_get_stored_link_page_owner_references( $link_page_id );
	if ( 1 !== count( $stored ) || $reference !== $stored[0] ) {
		return ec_compensate_link_page_owner_assignment( $link_page_id, $reference, $meta_id, new WP_Error( 'link_page_owner_assignment_failed', 'The Link Page owner could not be persisted.' ) );
	}
	$persisted = ec_get_link_page_id_for_owner( $reference, $allowed );
	return is_wp_error( $persisted ) ? ec_compensate_link_page_owner_assignment( $link_page_id, $reference, $meta_id, $persisted ) : true;
}

/** Remove and verify metadata written by a failed assignment. */
function ec_compensate_link_page_owner_assignment( $link_page_id, $reference, $owner_meta_id, $error ) {
	$metadata = get_metadata_by_mid( 'post', $owner_meta_id );
	if ( ! $metadata ) {
		return $error;
	}
	if ( (int) $metadata->post_id !== (int) $link_page_id || EC_LINK_PAGE_OWNER_META_KEY !== $metadata->meta_key || $reference !== $metadata->meta_value ) {
		return new WP_Error( 'link_page_owner_compensation_failed', 'The metadata created by a failed owner assignment changed before compensation. Manual reconciliation is required.', array( 'retryable' => false ) );
	}
	delete_metadata_by_mid( 'post', $owner_meta_id );
	// PHPStan reuses the pre-delete lookup above, but delete_metadata_by_mid() removed the row, so this re-read is a real verification.
	return get_metadata_by_mid( 'post', $owner_meta_id ) // @phpstan-ignore ternary.alwaysTrue
		? new WP_Error( 'link_page_owner_compensation_failed', 'A failed owner assignment could not be compensated. Manual reconciliation is required.', array( 'retryable' => false ) )
		: $error;
}
