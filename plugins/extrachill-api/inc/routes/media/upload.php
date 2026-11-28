<?php
/**
 * Unified Media Upload Endpoint
 *
 * POST /wp-json/extrachill/v1/media - Upload and assign image
 * DELETE /wp-json/extrachill/v1/media - Remove assigned image
 *
 * Contexts:
 * - user_avatar: User profile avatar (target_id = user_id)
 * - artist_profile: Artist featured image (target_id = artist_id)
 * - artist_header: Artist header image (target_id = artist_id)
 * - link_page_profile: Link page profile image (target_id = artist_id)
 * - link_page_background: Link page background (target_id = artist_id)
 * - content_embed: Content image embed (target_id = optional post_id)
 *
 * Product images are owned by the Shop: POST/DELETE /shop/products/{id}/images.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_media_routes' );

function extrachill_api_register_media_routes() {
	register_rest_route(
		'extrachill/v1',
		'/media',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'extrachill_api_media_upload_handler',
				'permission_callback' => 'extrachill_api_media_permission_check',
				'args'                => array(
					'context'   => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array(
							'user_avatar',
							'artist_profile',
							'artist_header',
							'link_page_profile',
							'link_page_background',
							'content_embed',
						),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'target_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'extrachill_api_media_delete_handler',
				'permission_callback' => 'extrachill_api_media_permission_check',
				'args'                => array(
					'context'   => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array(
							'user_avatar',
							'artist_profile',
							'artist_header',
							'link_page_profile',
							'link_page_background',
						),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'target_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			),
		)
	);
}

/**
 * Permission check for media operations
 */
function extrachill_api_media_permission_check( WP_REST_Request $request ) {
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'rest_forbidden',
			'You must be logged in to upload media.',
			array( 'status' => 401 )
		);
	}

	$context   = $request->get_param( 'context' );
	$target_id = $request->get_param( 'target_id' );
	$user_id   = get_current_user_id();

	// content_embed only requires login
	if ( 'content_embed' === $context ) {
		return true;
	}

	// All other contexts require target_id
	if ( ! $target_id ) {
		return new WP_Error(
			'missing_target_id',
			'target_id is required for this context.',
			array( 'status' => 400 )
		);
	}

	// User avatar: must be own profile
	if ( 'user_avatar' === $context ) {
		if ( $user_id !== $target_id ) {
			return new WP_Error(
				'rest_forbidden',
				'You can only manage your own avatar.',
				array( 'status' => 403 )
			);
		}
		return true;
	}

	// Artist contexts: check ec_can_manage_artist
	$artist_contexts = array( 'artist_profile', 'artist_header', 'link_page_profile', 'link_page_background' );
	if ( in_array( $context, $artist_contexts, true ) ) {
		if ( ! function_exists( 'ec_can_manage_artist' ) ) {
			return new WP_Error(
				'dependency_missing',
				'Artist platform plugin is not active.',
				array( 'status' => 500 )
			);
		}

		$allowed = static function () use ( $user_id, $target_id ) {
			return ec_can_manage_artist( $user_id, $target_id );
		};
		if ( ! extrachill_api_media_on_artist_blog( $allowed ) ) {
			return new WP_Error(
				'rest_forbidden',
				'You do not have permission to manage this artist.',
				array( 'status' => 403 )
			);
		}
		return true;
	}

	return false;
}

/**
 * Handle media upload (POST)
 */
function extrachill_api_media_upload_handler( WP_REST_Request $request ) {
	$context   = $request->get_param( 'context' );
	$target_id = $request->get_param( 'target_id' );

	if ( in_array( $context, array( 'link_page_profile', 'link_page_background' ), true ) ) {
		if ( ! function_exists( 'ec_with_link_page_storage_blog' ) ) {
			return new WP_Error( 'dependency_missing', 'Link Page storage is unavailable.', array( 'status' => 500 ) );
		}
		/* Re-enter once with the storage blog current so the attachment lands there. */
		static $in_storage_blog = false;
		if ( ! $in_storage_blog ) {
			$in_storage_blog = true;
			try {
				return ec_with_link_page_storage_blog(
					static function () use ( $request ) {
						return extrachill_api_media_upload_handler( $request );
					}
				);
			} finally {
				$in_storage_blog = false;
			}
		}
	}

	if ( in_array( $context, array( 'artist_profile', 'artist_header' ), true ) ) {
		return extrachill_api_media_on_artist_blog( static function () use ( $request ) {
			return extrachill_api_media_store_upload( $request );
		} );
	}
	return extrachill_api_media_store_upload( $request );
}

/** Store the upload in the already-resolved attachment blog. */
function extrachill_api_media_store_upload( WP_REST_Request $request ) {
	$context   = $request->get_param( 'context' );
	$target_id = $request->get_param( 'target_id' );

	// Get uploaded file
	$files = $request->get_file_params();

	if ( empty( $files['file']['name'] ) ) {
		return new WP_Error(
			'no_file',
			'No file uploaded.',
			array( 'status' => 400 )
		);
	}

	$uploaded_file = $files['file'];

	// Validate file type
	$allowed_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
	$file_type     = wp_check_filetype_and_ext( $uploaded_file['tmp_name'], $uploaded_file['name'] );

	if ( ! in_array( $file_type['type'], $allowed_types, true ) ) {
		return new WP_Error(
			'invalid_file_type',
			'Invalid file type. Only JPG, PNG, GIF, and WebP are allowed.',
			array( 'status' => 400 )
		);
	}

	// Validate file size (5MB max)
	$max_size = 5 * 1024 * 1024;
	if ( $uploaded_file['size'] > $max_size ) {
		return new WP_Error(
			'file_too_large',
			'File size exceeds the 5MB limit.',
			array( 'status' => 400 )
		);
	}

	// Handle upload
	if ( ! function_exists( 'wp_handle_upload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	$upload_result = wp_handle_upload( $uploaded_file, array( 'test_form' => false ) );

	if ( ! $upload_result || isset( $upload_result['error'] ) ) {
		return new WP_Error(
			'upload_failed',
			isset( $upload_result['error'] ) ? $upload_result['error'] : 'Upload failed.',
			array( 'status' => 500 )
		);
	}

	// Create attachment
	$attachment = array(
		'guid'           => $upload_result['url'],
		'post_author'    => get_current_user_id(),
		'post_mime_type' => $upload_result['type'],
		'post_title'     => preg_replace( '/\.[^.]+$/', '', basename( $upload_result['file'] ) ),
		'post_content'   => '',
		'post_status'    => 'inherit',
	);

	// Associate with post for content_embed if target_id provided
	$parent_post_id = ( 'content_embed' === $context && $target_id ) ? $target_id : 0;
	$attachment_id  = wp_insert_attachment( $attachment, $upload_result['file'], $parent_post_id, true );

	if ( is_wp_error( $attachment_id ) ) {
		return $attachment_id;
	}

	// Generate attachment metadata
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload_result['file'] );
	wp_update_attachment_metadata( $attachment_id, $attach_data );

	if ( 'content_embed' === $context && ! $target_id ) {
		update_post_meta( $attachment_id, '_extrachill_content_embed_pending_parent', 1 );
	}

	// Assign to target based on context
	$old_attachment_id = extrachill_api_media_assign( $context, $target_id, $attachment_id );
	if ( is_wp_error( $old_attachment_id ) ) {
		wp_delete_attachment( $attachment_id, true );
		return $old_attachment_id;
	}

	// Delete old attachment if replaced
	if ( $old_attachment_id && $old_attachment_id !== $attachment_id ) {
		wp_delete_attachment( $old_attachment_id, true );
	}

	return rest_ensure_response(
		array(
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
			'context'       => $context,
			'target_id'     => $target_id,
			'attachment'    => wp_prepare_attachment_for_js( $attachment_id ),
		)
	);
}

/**
 * Assign uploaded attachment to target based on context
 *
 * @return int|null|WP_Error Old attachment ID if replaced, null otherwise, or save error
 */
function extrachill_api_media_assign( $context, $target_id, $attachment_id ) {
	$old_attachment_id = null;

	switch ( $context ) {
		case 'user_avatar':
			$old_attachment_id = get_user_option( 'custom_avatar_id', $target_id );
			update_user_option( $target_id, 'custom_avatar_id', $attachment_id, true );
			extrachill_api_media_refresh_avatar_snapshot( $target_id );
			break;

		case 'artist_profile':
			$old_attachment_id = get_post_thumbnail_id( $target_id );
			set_post_thumbnail( $target_id, $attachment_id );
			break;

		case 'artist_header':
			$old_attachment_id = get_post_meta( $target_id, '_artist_profile_header_image_id', true );
			update_post_meta( $target_id, '_artist_profile_header_image_id', $attachment_id );
			break;

		case 'link_page_profile':
		case 'link_page_background':
			$field  = 'link_page_profile' === $context ? 'profile_image_id' : 'background_image_id';
			$result = extrachill_api_media_link_page_ability(
				'save-link-page-settings',
				array(
					'artist_id' => $target_id,
					$field      => $attachment_id,
				)
			);
			/* Retain previous media: it may still be referenced by other content. */
			return is_wp_error( $result ) ? $result : null;

		case 'content_embed':
			// No assignment needed, attachment is already created
			break;
	}

	return $old_attachment_id ? (int) $old_attachment_id : null;
}

/**
 * Refresh the users-owned avatar URL snapshot after custom_avatar_id changes.
 *
 * @param int $user_id User ID.
 */
function extrachill_api_media_refresh_avatar_snapshot( $user_id ) {
	if ( function_exists( 'extrachill_users_refresh_avatar_snapshot' ) ) {
		extrachill_users_refresh_avatar_snapshot( (int) $user_id );
	}
}

/** Run an artist post or permission operation in the owning blog context. */
function extrachill_api_media_on_artist_blog( callable $callback ) {
	return function_exists( 'ec_with_blog' ) && function_exists( 'ec_get_blog_id' )
		? ec_with_blog( (int) ec_get_blog_id( 'artist' ), $callback )
		: $callback();
}

/** Execute an artist ability while keeping Link Page attachments on their storage blog. */
function extrachill_api_media_link_page_ability( string $name, array $input ) {
	$ability_name = 'extrachill/' . $name;
	$ability      = function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name ) ? wp_get_ability( $ability_name ) : null;
	if ( $ability ) {
		return extrachill_api_media_on_artist_blog( static function () use ( $ability, $input ) {
			return $ability->execute( $input );
		} );
	}
	if ( function_exists( 'ec_cross_site_rest_request_http' ) ) {
		$read = 'get-link-page-data' === $name;
		return ec_cross_site_rest_request_http(
			'artist',
			$read ? 'GET' : 'POST',
			'/wp-abilities/v1/abilities/extrachill/' . $name . '/run',
			array( ( $read ? 'query' : 'body' ) => array( 'input' => $input ) )
		);
	}
	return new WP_Error( 'ability_not_found', 'Link Page media ability is unavailable.', array( 'status' => 500 ) );
}

/**
 * Handle media deletion (DELETE)
 */
function extrachill_api_media_delete_handler( WP_REST_Request $request ) {
	$context   = $request->get_param( 'context' );
	$target_id = $request->get_param( 'target_id' );

	if ( in_array( $context, array( 'link_page_profile', 'link_page_background' ), true ) ) {
		if ( ! function_exists( 'ec_with_link_page_storage_blog' ) ) {
			return new WP_Error( 'dependency_missing', 'Link Page storage is unavailable.', array( 'status' => 500 ) );
		}
		return ec_with_link_page_storage_blog(
			static function () use ( $context, $target_id ) {
				$data = extrachill_api_media_link_page_ability( 'get-link-page-data', array( 'artist_id' => $target_id ) );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				$field         = 'link_page_profile' === $context ? 'profile_image_id' : 'background_image_id';
				$attachment_id = isset( $data[ $field ] ) ? (int) $data[ $field ] : 0;
				if ( ! $attachment_id ) {
					return new WP_Error( 'no_image', 'No image is assigned for this context.', array( 'status' => 404 ) );
				}
				$result = extrachill_api_media_unassign( $context, $target_id );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				/* Clear the reference without deleting potentially shared media. */
				return rest_ensure_response(
					array(
						'deleted'   => true,
						'context'   => $context,
						'target_id' => $target_id,
					)
				);
			}
		);
	}

	if ( in_array( $context, array( 'artist_profile', 'artist_header' ), true ) ) {
		return extrachill_api_media_on_artist_blog( static function () use ( $context, $target_id ) {
			return extrachill_api_media_delete_assignment( $context, $target_id );
		} );
	}
	return extrachill_api_media_delete_assignment( $context, $target_id );
}

/** Clear and delete an attachment in its owning blog context. */
function extrachill_api_media_delete_assignment( $context, $target_id ) {
	// Get current attachment ID and clear assignment
	$attachment_id = extrachill_api_media_unassign( $context, $target_id );
	if ( is_wp_error( $attachment_id ) ) {
		return $attachment_id;
	}

	if ( ! $attachment_id ) {
		return new WP_Error(
			'no_image',
			'No image is assigned for this context.',
			array( 'status' => 404 )
		);
	}

	// Delete the attachment
	$deleted = wp_delete_attachment( $attachment_id, true );

	if ( ! $deleted ) {
		return new WP_Error(
			'delete_failed',
			'Failed to delete attachment.',
			array( 'status' => 500 )
		);
	}

	return rest_ensure_response(
		array(
			'deleted'   => true,
			'context'   => $context,
			'target_id' => $target_id,
		)
	);
}

/**
 * Unassign image from target based on context
 *
 * @return int|null|WP_Error Attachment ID that was unassigned, null if retained, or save error
 */
function extrachill_api_media_unassign( $context, $target_id ) {
	$attachment_id = null;

	switch ( $context ) {
		case 'user_avatar':
			$attachment_id = get_user_option( 'custom_avatar_id', $target_id );
			delete_user_option( $target_id, 'custom_avatar_id', true );
			extrachill_api_media_refresh_avatar_snapshot( $target_id );
			break;

		case 'artist_profile':
			$attachment_id = get_post_thumbnail_id( $target_id );
			delete_post_thumbnail( $target_id );
			break;

		case 'artist_header':
			$attachment_id = get_post_meta( $target_id, '_artist_profile_header_image_id', true );
			delete_post_meta( $target_id, '_artist_profile_header_image_id' );
			break;

		case 'link_page_profile':
		case 'link_page_background':
			return extrachill_api_media_assign( $context, $target_id, 0 );
	}

	return $attachment_id ? (int) $attachment_id : null;
}
