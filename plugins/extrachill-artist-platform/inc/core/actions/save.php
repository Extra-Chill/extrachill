<?php
/**
 * Centralized Save System
 *
 * WordPress native form processing with data preparation, file handling, and security validation.
 * Preparation functions sanitize, handler functions execute, action hooks trigger sync.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/profile-image.php';
require_once plugin_dir_path( __FILE__ ) . '../filters/upload.php';

/**
 * Handle link page save operations (links, CSS, settings, files)
 */
function ec_handle_link_page_save( $link_page_id, $save_data = array(), $files_data = array() ) {

	if ( ! $link_page_id || get_post_type( $link_page_id ) !== extrachill_artist_platform_link_page_post_type() ) {
		return new WP_Error( 'invalid_link_page', 'Invalid link page ID' );
	}
	return ec_handle_external_artist_link_page_save( $link_page_id, $save_data, $files_data );
}

/** Save generic fields through standalone and retain artist-owned side effects. */
function ec_handle_external_artist_link_page_save( $link_page_id, $save_data, $files_data = array() ) {
	$owner = ec_get_link_page_owner( $link_page_id );
	if ( is_wp_error( $owner ) || 'post' !== $owner['kind'] || 'artist_profile' !== $owner['subtype'] ) {
		return new WP_Error( 'invalid_artist_link_page_owner', 'The Link Page is not canonically owned by an artist.' );
	}
	$artist_id = (int) $owner['object_id'];

	$generic_keys            = array( 'links', 'allow_empty', 'css_vars', 'bio', 'display_title', 'default_tab_id', 'link_expiration_enabled', 'redirect_enabled', 'redirect_target_url', 'youtube_embed_enabled', 'meta_pixel_id', 'google_tag_id', 'google_tag_manager_id', 'social_icons_position', 'profile_image_shape', 'background_image_id' );
	$generic                 = array_intersect_key( $save_data, array_flip( $generic_keys ) );
	$artist_files            = $files_data;
	$new_background_image_id = 0;
	$old_background_image_id = 0;
	if ( ! empty( $files_data['link_page_background_image_upload']['tmp_name'] ) ) {
		unset( $artist_files['link_page_background_image_upload'] );
		if ( (int) ( $files_data['link_page_background_image_upload']['size'] ?? 0 ) <= 5 * 1024 * 1024 ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			$uploaded = media_handle_upload( 'link_page_background_image_upload', $link_page_id );
			if ( is_numeric( $uploaded ) ) {
				$new_background_image_id        = (int) $uploaded;
				$old_background_image_id        = (int) get_post_meta( $link_page_id, '_link_page_background_image_id', true );
				$generic['background_image_id'] = $new_background_image_id;
			}
		}
	}

	$result = ec_save_link_page_persistence_composed(
		$link_page_id,
		$generic,
		static function ( $finalized_link_page_id ) use ( $artist_id, $save_data, $artist_files ) {
			return ec_finalize_external_artist_link_page_save( $finalized_link_page_id, $artist_id, $save_data, $artist_files );
		}
	);
	if ( is_wp_error( $result ) ) {
		if ( $new_background_image_id ) {
			wp_delete_attachment( $new_background_image_id, true );
		}
		return $result;
	}
	if ( $old_background_image_id && $old_background_image_id !== $new_background_image_id ) {
		do_action( 'ec_delete_old_bg_image', $old_background_image_id );
	}
	return true;
}

/** Persist and compensate only Artist-owned save state inside the runtime lock. */
function ec_finalize_external_artist_link_page_save( $link_page_id, $artist_id, $save_data, $files_data = array() ) {
	$snapshots = array();
	foreach ( array( '_link_page_subscribe_display_mode', '_link_page_subscribe_description', '_link_page_profile_image_id' ) as $meta_key ) {
		$snapshots[ $meta_key ] = ec_artist_snapshot_owned_meta( $link_page_id, $meta_key );
	}
	$old_socials   = isset( $save_data['social_icons'] ) ? extrachill_artist_platform_social_links()->get( $artist_id ) : array();
	$old_thumbnail = ec_artist_profile_thumbnail( $artist_id );
	$result        = true;
	foreach ( array(
		'subscribe_display_mode' => '_link_page_subscribe_display_mode',
		'subscribe_description'  => '_link_page_subscribe_description',
	) as $key => $meta_key ) {
		if ( array_key_exists( $key, $save_data ) ) {
			$value = null === $save_data[ $key ] ? '' : sanitize_text_field( wp_unslash( (string) $save_data[ $key ] ) );
			if ( ! ec_write_link_page_meta( $link_page_id, $meta_key, $value, '' === $value ) ) {
				$result = new WP_Error( 'artist_link_page_save_failed', 'Artist subscription settings could not be persisted.' );
				break;
			}
		}
	}
	if ( ! is_wp_error( $result ) && isset( $save_data['social_icons'] ) && is_array( $save_data['social_icons'] ) ) {
		$social_result = extrachill_artist_platform_social_links()->save( $artist_id, $save_data['social_icons'], true );
		if ( is_wp_error( $social_result ) || false === $social_result ) {
			$result = is_wp_error( $social_result ) ? $social_result : new WP_Error( 'artist_social_save_failed', 'Artist social links could not be persisted.' );
		}
	}
	if ( ! is_wp_error( $result ) && array_key_exists( 'profile_image_id', $save_data ) ) {
		$image_id = absint( $save_data['profile_image_id'] );
		$result   = ec_artist_set_profile_image_from_page( $artist_id, $image_id );
		if ( ! is_wp_error( $result ) ) {
			if ( ! ec_write_link_page_meta( $link_page_id, '_link_page_profile_image_id', $image_id, ! $image_id ) ) {
				$result = new WP_Error( 'artist_profile_image_save_failed', 'The Link Page profile image could not be persisted.' );
			}
		}
	}
	if ( ! is_wp_error( $result ) && ( ! empty( $files_data ) || isset( $save_data['remove_profile_image'] ) ) ) {
		$upload_error = ec_handle_link_page_file_uploads( $link_page_id, $files_data, $save_data );
		if ( $upload_error ) {
			$result = new WP_Error( 'upload_error', 'File upload error', array( 'error_code' => $upload_error ) );
		}
	}
	if ( is_wp_error( $result ) ) {
		$restored = ec_artist_restore_owned_meta_snapshots( $link_page_id, $snapshots );
		if ( isset( $save_data['social_icons'] ) ) {
			$social_restore = extrachill_artist_platform_social_links()->save( $artist_id, is_array( $old_socials ) ? $old_socials : array(), true );
			$restored       = ! is_wp_error( $social_restore ) && false !== $social_restore && $restored;
		}
		if ( array_key_exists( 'profile_image_id', $save_data ) || ! empty( $files_data ) || isset( $save_data['remove_profile_image'] ) ) {
			$thumbnail_restored = ec_artist_profile_thumbnail( $artist_id, $old_thumbnail );
			$restored           = ! is_wp_error( $thumbnail_restored ) && $restored;
		}
		return $restored ? $result : new WP_Error( 'artist_link_page_save_compensation_failed', 'The failed artist Link Page save could not be compensated.', array( 'cause' => $result->get_error_code() ) );
	}
	// The editor already holds the exact page lock, including via REST.
	do_action( 'ec_link_page_save', $link_page_id, true );
	return true;
}

/**
 * Link page save completion handler
 *
 * Triggered by ec_link_page_save action to complete the save process
 * by triggering the sync action for associated artist profile.
 *
 * @param int  $link_page_id The saved Link Page ID.
 * @param bool $composed     Whether the editor holds the page's composed save lock.
 * @return void
 */
function ec_handle_link_page_save_completion( $link_page_id, $composed = false ) {
	if ( class_exists( \ExtraChillArtistPlatform\Artist_Link_Pages::class ) && \ExtraChillArtistPlatform\Artist_Link_Pages::is_refreshing_snapshot() ) {
		return;
	}
	$artist_id = ec_get_artist_for_link_page( $link_page_id );
	if ( $artist_id ) {
		$blog = (int) ec_get_blog_id( 'artist' );
		ec_with_blog(
			$blog,
			static function () use ( $artist_id, $composed ) {
				if ( 'artist_profile' === get_post_type( $artist_id ) ) {
					do_action( 'ec_artist_platform_sync', $artist_id, $composed );
				}
			}
		);
	}
}
add_action( 'ec_link_page_save', 'ec_handle_link_page_save_completion', 10, 2 );

/**
 * Process social icon form fields (social_type[], social_url[]) into structured array
 */
function ec_process_social_form_fields( $post_data ) {
	$social_data = array();

	$social_types = isset( $post_data['social_type'] ) ? $post_data['social_type'] : array();
	$social_urls  = isset( $post_data['social_url'] ) ? $post_data['social_url'] : array();

	// Process each social icon - use foreach to preserve DOM/submission order
	foreach ( $social_types as $social_idx => $social_type ) {
		$social_type = sanitize_text_field( $social_type );
		$social_url  = isset( $social_urls[ $social_idx ] ) ? esc_url_raw( wp_unslash( $social_urls[ $social_idx ] ) ) : '';

		// Skip empty social icons
		if ( empty( $social_type ) && empty( $social_url ) ) {
			continue;
		}

		// Only add if we have both type and URL
		if ( ! empty( $social_type ) && ! empty( $social_url ) ) {
			$social_data[] = array(
				'type' => $social_type,
				'url'  => $social_url,
			);
		}
	}

	return $social_data;
}

/**
 * Process individual link form fields into structured array
 *
 * Converts nested form field arrays into structured link data with
 * sections, individual links, and expiration times. Handles complex
 * multi-dimensional form structure from drag-and-drop interface.
 *
 * @param array $post_data $_POST array containing form fields
 * @return array Structured links array with sections and links
 */
function ec_process_link_form_fields( $post_data ) {
	$links_data = array();

	// Check for section titles
	$section_titles = isset( $post_data['link_section_title'] ) ? $post_data['link_section_title'] : array();

	// Check for link texts and URLs
	$link_texts   = isset( $post_data['link_text'] ) ? $post_data['link_text'] : array();
	$link_urls    = isset( $post_data['link_url'] ) ? $post_data['link_url'] : array();
	$link_expires = isset( $post_data['link_expires_at'] ) ? $post_data['link_expires_at'] : array();
	$link_ids     = isset( $post_data['link_id'] ) ? $post_data['link_id'] : array();

	// Process each section - use foreach to preserve DOM/submission order
	foreach ( $section_titles as $section_idx => $section_title_value ) {
		$section_data = array(
			'section_title' => sanitize_text_field( wp_unslash( $section_title_value ) ),
			'links'         => array(),
		);

		// Process links for this section
		if ( isset( $link_texts[ $section_idx ] ) && is_array( $link_texts[ $section_idx ] ) ) {
			foreach ( $link_texts[ $section_idx ] as $link_idx => $link_text ) {
				$link_url  = isset( $link_urls[ $section_idx ][ $link_idx ] ) ? esc_url_raw( wp_unslash( $link_urls[ $section_idx ][ $link_idx ] ) ) : '';
				$link_text = sanitize_text_field( wp_unslash( $link_text ) );

				// Skip empty links
				if ( empty( $link_text ) && empty( $link_url ) ) {
					continue;
				}

				$link_data = array(
					'link_text' => $link_text,
					'link_url'  => $link_url,
					'id'        => isset( $link_ids[ $section_idx ][ $link_idx ] ) ? sanitize_text_field( $link_ids[ $section_idx ][ $link_idx ] ) : '',
				);

				// Add expiration if available
				if ( isset( $link_expires[ $section_idx ][ $link_idx ] ) ) {
					$expires_at = sanitize_text_field( wp_unslash( $link_expires[ $section_idx ][ $link_idx ] ) );
					if ( ! empty( $expires_at ) ) {
						$link_data['expires_at'] = $expires_at;
					}
				}

				$section_data['links'][] = $link_data;
			}
		}

		// Only add section if it has content
		if ( ! empty( $section_data['section_title'] ) || ! empty( $section_data['links'] ) ) {
			$links_data[] = $section_data;
		}
	}

	return $links_data;
}

/**
 * Prepare save data from POST array for link pages
 *
 * Sanitizes and validates all form data for link page saves.
 * Processes links, social icons, CSS variables, advanced settings,
 * and converts form values to appropriate storage formats.
 *
 * @param array $post_data $_POST array from form submission
 * @return array Prepared and sanitized save data
 */
function ec_prepare_link_page_save_data( $post_data ) {
	$save_data = array();

	// Links data - Process individual form fields instead of JSON
	$save_data['links'] = ec_process_link_form_fields( $post_data );

	// Social icons data - Process individual form fields instead of JSON
	$save_data['social_icons'] = ec_process_social_form_fields( $post_data );

	// CSS variables - Read directly from form inputs (no JSON intermediary)
	$css_vars = array();

	// Colors
	if ( isset( $post_data['link_page_button_color'] ) ) {
		$css_vars['--link-page-button-bg-color'] = sanitize_hex_color( $post_data['link_page_button_color'] );
	}
	if ( isset( $post_data['link_page_text_color'] ) ) {
		$css_vars['--link-page-text-color'] = sanitize_hex_color( $post_data['link_page_text_color'] );
	}
	if ( isset( $post_data['link_page_link_text_color'] ) ) {
		$css_vars['--link-page-link-text-color'] = sanitize_hex_color( $post_data['link_page_link_text_color'] );
	}
	if ( isset( $post_data['link_page_hover_color'] ) ) {
		$css_vars['--link-page-button-hover-bg-color'] = sanitize_hex_color( $post_data['link_page_hover_color'] );
	}
	if ( isset( $post_data['link_page_button_border_color'] ) ) {
		$css_vars['--link-page-button-border-color'] = sanitize_hex_color( $post_data['link_page_button_border_color'] );
	}

	// Background
	if ( isset( $post_data['link_page_background_type'] ) ) {
		$bg_type = sanitize_text_field( $post_data['link_page_background_type'] );
		if ( in_array( $bg_type, array( 'color', 'gradient', 'image' ), true ) ) {
			$css_vars['--link-page-background-type'] = $bg_type;
		}
	}
	if ( isset( $post_data['link_page_background_color'] ) ) {
		$css_vars['--link-page-background-color'] = sanitize_hex_color( $post_data['link_page_background_color'] );
	}
	if ( isset( $post_data['link_page_background_gradient_start'] ) ) {
		$css_vars['--link-page-background-gradient-start'] = sanitize_hex_color( $post_data['link_page_background_gradient_start'] );
	}
	if ( isset( $post_data['link_page_background_gradient_end'] ) ) {
		$css_vars['--link-page-background-gradient-end'] = sanitize_hex_color( $post_data['link_page_background_gradient_end'] );
	}
	if ( isset( $post_data['link_page_background_gradient_direction'] ) ) {
		$direction = sanitize_text_field( $post_data['link_page_background_gradient_direction'] );
		if ( in_array( $direction, array( 'to right', 'to bottom', '135deg' ), true ) ) {
			$css_vars['--link-page-background-gradient-direction'] = $direction;
		}
	}

	// Typography
	if ( isset( $post_data['link_page_title_font_family'] ) ) {
		$css_vars['--link-page-title-font-family'] = sanitize_text_field( $post_data['link_page_title_font_family'] );
	}
	if ( isset( $post_data['link_page_title_font_size'] ) ) {
		// Convert slider value (0-100) to em using original formula
		$slider_percentage                       = absint( $post_data['link_page_title_font_size'] );
		$font_size_min_em                        = 0.8;
		$font_size_max_em                        = 3.5;
		$em_value                                = $font_size_min_em + ( $font_size_max_em - $font_size_min_em ) * ( $slider_percentage / 100 );
		$css_vars['--link-page-title-font-size'] = round($em_value, 2) . 'em';
	}
	if ( isset( $post_data['link_page_body_font_family'] ) ) {
		$css_vars['--link-page-body-font-family'] = sanitize_text_field( $post_data['link_page_body_font_family'] );
	}
	// Removed body font size processing - uses theme default font size

	// Button styling
	if ( isset( $post_data['link_page_button_radius'] ) ) {
		$button_radius                         = absint( $post_data['link_page_button_radius'] );
		$css_vars['--link-page-button-radius'] = $button_radius . 'px';
	}

	// Profile image settings
	if ( isset( $post_data['link_page_profile_img_size'] ) ) {
		$profile_size                             = absint( $post_data['link_page_profile_img_size'] );
		$css_vars['--link-page-profile-img-size'] = $profile_size . '%';
	}
	if ( isset( $post_data['link_page_profile_img_shape'] ) ) {
		$profile_shape = sanitize_text_field( $post_data['link_page_profile_img_shape'] );
		if ( in_array( $profile_shape, array( 'circle', 'square', 'rectangle' ), true ) ) {
			$css_vars['--link-page-profile-img-shape'] = $profile_shape;
		}
	}

	// Overlay
	if ( isset( $post_data['link_page_overlay_toggle_present'] ) ) {
		$css_vars['overlay'] = isset( $post_data['link_page_overlay_toggle'] ) && '1' === $post_data['link_page_overlay_toggle'] ? '1' : '0';
	}

	if ( ! empty( $css_vars ) ) {
		$save_data['css_vars'] = $css_vars;
	}

	// Advanced settings
	$save_data['link_expiration_enabled'] = isset( $post_data['link_expiration_enabled_advanced'] ) && '1' === $post_data['link_expiration_enabled_advanced'] ? '1' : '0';
	$save_data['redirect_enabled']        = isset( $post_data['link_page_redirect_enabled'] ) && '1' === $post_data['link_page_redirect_enabled'] ? '1' : '0';

	if ( '1' === $save_data['redirect_enabled'] && isset( $post_data['link_page_redirect_target_url'] ) ) {
		$save_data['redirect_target_url'] = esc_url_raw( wp_unslash( $post_data['link_page_redirect_target_url'] ) );
	}

	// YouTube embed (inverted logic - checkbox disables feature)
	$save_data['youtube_embed_enabled'] = isset( $post_data['disable_youtube_inline_embed'] ) && '1' === $post_data['disable_youtube_inline_embed'] ? '0' : '1';

	// Tracking IDs: the Link Pages runtime validates the format on save and
	// rejects malformed values instead of silently discarding them.
	if ( isset( $post_data['link_page_meta_pixel_id'] ) ) {
		$save_data['meta_pixel_id'] = trim( sanitize_text_field( wp_unslash( $post_data['link_page_meta_pixel_id'] ) ) );
	}

	if ( isset( $post_data['link_page_google_tag_id'] ) ) {
		$save_data['google_tag_id'] = trim( sanitize_text_field( wp_unslash( $post_data['link_page_google_tag_id'] ) ) );
	}

	// UI settings
	if ( isset( $post_data['link_page_social_icons_position'] ) ) {
		$position                           = sanitize_text_field( $post_data['link_page_social_icons_position'] );
		$save_data['social_icons_position'] = in_array( $position, array( 'above', 'below' ), true ) ? $position : 'above';
	}

	// Subscription settings
	if ( isset( $post_data['link_page_subscribe_display_mode'] ) ) {
		$mode                                = sanitize_text_field( $post_data['link_page_subscribe_display_mode'] );
		$save_data['subscribe_display_mode'] = in_array( $mode, array( 'icon_modal', 'inline_form', 'disabled' ), true ) ? $mode : '';
	}

	if ( isset( $post_data['link_page_subscribe_description'] ) ) {
		$description                        = trim( wp_unslash( $post_data['link_page_subscribe_description'] ) );
		$save_data['subscribe_description'] = '' !== $description ? $description : '';
	}

	// Profile image removal
	if ( isset( $post_data['remove_link_page_profile_image'] ) ) {
		$save_data['remove_profile_image'] = '1' === $post_data['remove_link_page_profile_image'];
	}

	return $save_data;
}

/**
 * Central function to handle all artist profile save operations
 *
 * Processes and saves artist profile data including post title/content,
 * meta fields, file uploads, and member management. Triggers post-save
 * synchronization via action hooks.
 *
 * @param int $artist_id The artist profile ID
 * @param array $save_data Array of prepared save data
 * @param array $files_data $_FILES array if applicable
 * @return bool|WP_Error True on success, WP_Error on failure
 */
function ec_handle_artist_profile_save( $artist_id, $save_data = array(), $files_data = array() ) {

	if ( ! $artist_id || get_post_type( $artist_id ) !== 'artist_profile' ) {
		return new WP_Error( 'invalid_artist_profile', 'Invalid artist profile ID' );
	}

	$result = ArtistDataSyncManager::during_managed_save(
		$artist_id,
		static function () use ( $artist_id, $save_data, $files_data ) {
			return ec_persist_artist_profile_save( $artist_id, $save_data, $files_data );
		}
	);
	if ( ! is_wp_error( $result ) ) {
		/**
		 * Fires after the editor has persisted the full artist profile save.
		 *
		 * @since 1.0.0
		 * @param int $artist_id The ID of the saved artist profile.
		 */
		do_action( 'ec_artist_profile_save', $artist_id );
	}
	return $result;
}

/**
 * Persist an editor profile save before firing its completion hook.
 *
 * @param int   $artist_id Artist profile ID.
 * @param array $save_data Prepared profile data.
 * @param array $files_data Uploaded files.
 * @return true|WP_Error
 */
function ec_persist_artist_profile_save( $artist_id, $save_data, $files_data ) {
	if ( array_key_exists( 'local_scene', $save_data ) ) {
		$scene = extrachill_artist_platform_set_local_scene( $artist_id, $save_data['local_scene'] );
		if ( is_wp_error( $scene ) ) {
			return $scene;
		}
	}

	// Prepare post update data
	$post_data           = array( 'ID' => $artist_id );
	$perform_post_update = false;

	// Handle title update
	if ( isset( $save_data['post_title'] ) && ! empty( $save_data['post_title'] ) ) {
		$current_title = get_the_title( $artist_id );
		if ( $current_title !== $save_data['post_title'] ) {
			$post_data['post_title'] = $save_data['post_title'];
			$perform_post_update     = true;
		}
	}

	// Handle content (bio) update
	if ( isset( $save_data['post_content'] ) ) {
		$current_content = get_post_field( 'post_content', $artist_id );
		if ( $current_content !== $save_data['post_content'] ) {
			$post_data['post_content'] = $save_data['post_content'];
			$perform_post_update       = true;
		}
	}

	// Perform post update if needed
	if ( $perform_post_update ) {
		$update_result = wp_update_post( $post_data, true );
		if ( is_wp_error( $update_result ) ) {
			return $update_result;
		}
	}

	// Handle meta data updates
	$meta_fields = array(
		'local_city' => '_local_city',
	);

	foreach ( $meta_fields as $key => $meta_key ) {
		if ( array_key_exists( $key, $save_data ) ) {
			if ( '' === $save_data[ $key ] || null === $save_data[ $key ] ) {
				delete_post_meta( $artist_id, $meta_key );
			} else {
				update_post_meta( $artist_id, $meta_key, $save_data[ $key ] );
			}
		}
	}

	// Genres resolve to closed-vocabulary taxonomy terms (never free text).
	if ( array_key_exists( 'genres', $save_data ) ) {
		$genre_result = ec_artist_set_genres( $artist_id, $save_data['genres'] );
		if ( is_wp_error( $genre_result ) ) {
			return $genre_result;
		}
	}

	// Handle file uploads if present
	if ( ! empty( $files_data ) ) {
		ec_handle_artist_profile_file_uploads( $artist_id, $files_data );
	}

	// Handle member management
	if ( isset( $save_data['remove_member_ids'] ) && ! empty( $save_data['remove_member_ids'] ) ) {
		$current_user_id    = get_current_user_id();
		$user_ids_to_remove = array_filter( array_map( 'absint', explode( ',', $save_data['remove_member_ids'] ) ) );

		foreach ( $user_ids_to_remove as $user_id_to_remove ) {
			// array_filter() above already dropped the 0s absint() yields for empty fragments.
			if ( $user_id_to_remove !== $current_user_id ) {
				if ( ! function_exists( 'ec_remove_artist_membership' ) ) {
					return new WP_Error( 'membership_dependency_missing', 'Artist membership management is unavailable.' );
				}
				if ( ! ec_remove_artist_membership( $user_id_to_remove, $artist_id ) ) {
					$membership_failure = ec_get_artist_membership_failure();
					return $membership_failure ? $membership_failure : new WP_Error( 'artist_member_removal_failed', 'An artist member could not be fully removed. Retry to reconcile the relationship.' );
				}
			}
		}
	}

	return true;
}

/**
 * Artist profile save completion handler
 *
 * Triggered by ec_artist_profile_save action to complete the save process
 * by triggering cross-system synchronization.
 *
 * @param int $artist_id The saved artist profile ID
 * @return void
 */
function ec_handle_artist_profile_save_completion( $artist_id ) {
	// Trigger sync action directly
	do_action( 'ec_artist_platform_sync', $artist_id );
}
add_action( 'ec_artist_profile_save', 'ec_handle_artist_profile_save_completion', 10, 1 );


/**
 * Prepare save data from POST array for artist profiles
 *
 * Sanitizes and validates all form data for artist profile saves.
 * Handles title, bio, genres, location, forum settings, and member
 * management data with proper sanitization.
 *
 * @param array $post_data $_POST array from form submission
 * @return array Prepared and sanitized save data
 */
function ec_prepare_artist_profile_save_data( $post_data ) {
	$save_data = array();

	// Title (required)
	if ( isset( $post_data['artist_title'] ) ) {
		$save_data['post_title'] = sanitize_text_field( $post_data['artist_title'] );
	}

	// Bio (Content)
	if ( isset( $post_data['artist_bio'] ) ) {
		$save_data['post_content'] = wp_kses_post( wp_unslash( $post_data['artist_bio'] ) );
	}

	// Genres (closed vocabulary; the save resolves names/slugs through the
	// network genre resolver and assigns taxonomy terms)
	if ( isset( $post_data['genres'] ) ) {
		$save_data['genres'] = ec_artist_normalize_genre_input( $post_data['genres'] );
	}

	// Local Scene (City)
	if ( isset( $post_data['local_scene'] ) ) {
		$save_data['local_scene'] = sanitize_text_field( $post_data['local_scene'] );
	}

	if ( isset( $post_data['local_city'] ) ) {
		$save_data['local_city'] = sanitize_text_field( $post_data['local_city'] );
	}

	// Member Management
	if ( isset( $post_data['remove_member_ids'] ) ) {
		$save_data['remove_member_ids'] = sanitize_text_field( $post_data['remove_member_ids'] );
	}

	return $save_data;
}

/**
 * Admin post handler for link page form submissions
 *
 * Handles secure form submission processing with nonce verification,
 * permission checks, data preparation, and save execution. Redirects
 * back to management interface with appropriate feedback.
 *
 * @return void Dies on error, redirects on success
 */
function ec_admin_post_save_link_page() {
	// Verify nonce
	if ( ! isset( $_POST['ec_save_link_page_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ec_save_link_page_nonce'] ) ), 'ec_save_link_page_action' ) ) {
		wp_die( esc_html__( 'Security check failed.', 'extrachill-artist-platform' ) );
	}

	// Check user is logged in
	if ( ! is_user_logged_in() ) {
		wp_die( esc_html__( 'Permission denied: You must be logged in to save changes.', 'extrachill-artist-platform' ) );
	}

	// Get link page and artist IDs directly from form data
	$link_page_id = isset( $_POST['link_page_id'] ) ? absint( $_POST['link_page_id'] ) : 0;
	$artist_id    = isset( $_POST['artist_id'] ) ? absint( $_POST['artist_id'] ) : 0;

	if ( ! $link_page_id || get_post_type( $link_page_id ) !== extrachill_artist_platform_link_page_post_type() ) {
		wp_die( esc_html__( 'Invalid link page.', 'extrachill-artist-platform' ) );
	}

	// Check user permissions
	if ( ! ec_can_manage_artist( get_current_user_id(), $artist_id ) ) {
		wp_die( esc_html__( 'Permission denied: You do not have access to manage this artist.', 'extrachill-artist-platform' ) );
	}
	if ( ! function_exists( 'extrachill_artist_platform_ability_link_page_belongs_to_artist' ) || ! extrachill_artist_platform_ability_link_page_belongs_to_artist( $artist_id, $link_page_id ) ) {
		wp_die( esc_html__( 'Permission denied: This Link Page does not belong to the submitted artist.', 'extrachill-artist-platform' ) );
	}

	// Prepare and save data using centralized functions
	$save_data = ec_prepare_link_page_save_data( $_POST );
	$result    = ec_handle_link_page_save( $link_page_id, $save_data, $_FILES );

	if ( is_wp_error( $result ) ) {
		// Handle upload errors with centralized notice system
		$error_data     = $result->get_error_data();
		$error_messages = array(
			'background_image_size' => __( 'Background image file size exceeds the 5MB limit.', 'extrachill-artist-platform' ),
			'profile_image_size'    => __( 'Profile image file size exceeds the 5MB limit.', 'extrachill-artist-platform' ),
			'upload_failed'         => __( 'Profile image upload failed. Please try again.', 'extrachill-artist-platform' ),
			'general'               => __( 'An error occurred while saving. Please try again.', 'extrachill-artist-platform' ),
		);
		$error_code     = isset( $error_data['error_code'] ) ? $error_data['error_code'] : 'general';
		$message        = isset( $error_messages[ $error_code ] ) ? $error_messages[ $error_code ] : $error_messages['general'];
		if ( in_array( $result->get_error_code(), array( 'invalid_link_page_ad_tracking_id', 'invalid_link_page_analytics_tag_id' ), true ) ) {
			$message = $result->get_error_message();
		}
		extrachill_set_notice( $message, 'error' );

		$manage_page = get_page_by_path( 'manage-link-page' );
		$base_url    = $manage_page ? get_permalink( $manage_page ) : home_url( '/manage-link-page' );
		wp_safe_redirect( $base_url );
		exit;
	}

	// Success - set notice and redirect
	extrachill_set_notice( __( 'Link page updated successfully!', 'extrachill-artist-platform' ), 'success' );
	$manage_page = get_page_by_path( 'manage-link-page' );
	$base_url    = $manage_page ? get_permalink( $manage_page ) : home_url( '/manage-link-page' );
	wp_safe_redirect( $base_url );
	exit;
}
add_action( 'template_redirect', 'ec_handle_link_page_form_submission' );

function ec_handle_link_page_form_submission() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the nonce is verified inside ec_admin_post_save_link_page() before any data is processed.
	if ( 'POST' === $_SERVER['REQUEST_METHOD'] &&
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the nonce is verified inside ec_admin_post_save_link_page() before any data is processed.
		isset( $_POST['action'] ) &&
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the nonce is verified inside ec_admin_post_save_link_page() before any data is processed.
		'ec_save_link_page' === $_POST['action'] ) {
		ec_admin_post_save_link_page();
	}
}
