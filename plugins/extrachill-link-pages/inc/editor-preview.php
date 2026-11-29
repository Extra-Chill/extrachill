<?php
/**
 * Read-only draft rendering for the Link Page editor.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Register the editor preview ability; transport is owned by Extra Chill API. */
function ec_register_link_page_editor_preview_ability() {
	wp_register_ability(
		'extrachill/render-link-page-draft',
		array(
			'label'               => 'Render Link Page draft',
			'description'         => 'Render unsaved Link Page changes using the public template without saving them.',
			'category'            => 'site',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'link_page_id', 'draft', 'dirty_areas' ),
				'properties' => array(
					'link_page_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'draft'        => array(
						'type'                 => 'object',
						'additionalProperties' => true,
					),
					'dirty_areas'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array( 'html' => array( 'type' => 'string' ) ),
			),
			'permission_callback' => 'is_user_logged_in',
			'execute_callback'    => 'ec_render_link_page_editor_draft',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}
add_action( 'wp_abilities_api_init', 'ec_register_link_page_editor_preview_ability' );

/** Authorize the exact page as for saving, then render in canonical storage context. */
function ec_render_link_page_editor_draft( $input ) {
	return ec_with_link_page_storage_blog(
		static function () use ( $input ) {
			$prepared = ec_prepare_link_page_operation( (int) $input['link_page_id'], 'save' );
			if ( is_wp_error( $prepared ) ) {
				return new WP_Error( 'link_page_preview_forbidden', 'You are not allowed to preview changes to this Link Page.', array( 'status' => 403 ) );
			}
			$link_page_id = $prepared['resolved']['link_page_id'];
			$data         = ec_read_link_page_persistence( $link_page_id );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$data = ec_apply_link_page_editor_draft( $data, $input['draft'], $input['dirty_areas'], $prepared['resolved']['owner'] );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			return ec_render_link_page_preview_document( $link_page_id, $data );
		}
	);
}

/** Overlay only the areas that the editor would save. Never allocate persistent IDs. */
function ec_apply_link_page_editor_draft( $data, $draft, $dirty_areas, $owner ) {
	$page     = (array) ( $draft['page'] ?? array() );
	$identity = (array) ( $draft['identity'] ?? array() );
	$dirty    = array_fill_keys( $dirty_areas, true );
	if ( isset( $dirty['bio'] ) && is_string( $page['bio'] ?? null ) ) {
		$data['bio'] = sanitize_text_field( wp_unslash( $page['bio'] ) );
	}
	if ( isset( $dirty['links'] ) && is_array( $page['links'] ?? null ) ) {
		$links = ec_normalize_link_page_links( $page['links'], 0, array(), $data['link_sections'], true );
		if ( is_wp_error( $links ) ) {
			return $links;
		}
		$data['link_sections'] = $links;
	}
	if ( isset( $dirty['styles'] ) && is_array( $page['styles'] ?? null ) ) {
		$styles = $page['styles'];
		// These values are resolved from attachment IDs and settings, not styles.
		unset( $styles['--link-page-background-image-url'], $styles['--link-page-profile-img-shape'], $styles['_link_page_profile_img_shape'] );
		$vars = ec_sanitize_link_page_css_vars( $styles, $data['css_vars'] );
		if ( is_wp_error( $vars ) ) {
			return $vars;
		}
		$data['css_vars']                    = array_replace( $data['css_vars'], $vars );
		$data['settings']['overlay_enabled'] = '1' === (string) $data['css_vars']['overlay'];
	}
	if ( isset( $dirty['settings'] ) && is_array( $page['settings'] ?? null ) ) {
		$settings = $page['settings'];
		// Only settings which affect markup are needed. Redirects and tracking are never run.
		foreach ( array( 'profile_image_shape', 'social_icons_position', 'subscribe_description' ) as $field ) {
			if ( is_string( $settings[ $field ] ?? null ) ) {
				$data['settings'][ $field ] = sanitize_text_field( wp_unslash( $settings[ $field ] ) );
			}
		}
		if ( in_array( $settings['subscribe_display_mode'] ?? '', array( 'icon_modal', 'inline_form', 'disabled' ), true ) ) {
			$data['settings']['subscribe_display_mode'] = $settings['subscribe_display_mode'];
		}
		if ( array_key_exists( 'youtube_embed_enabled', $settings ) ) {
			$data['settings']['youtube_embed_enabled'] = ! empty( $settings['youtube_embed_enabled'] );
		}
	}
	if ( isset( $dirty['background'] ) && is_numeric( $page['backgroundImageId'] ?? null ) ) {
		$data['background_image_id']                          = absint( $page['backgroundImageId'] );
		$data['background_image_url']                         = $data['background_image_id'] ? (string) wp_get_attachment_url( $data['background_image_id'] ) : '';
		$data['css_vars']['--link-page-background-image-url'] = $data['background_image_url'];
	}
	if ( isset( $dirty['identity'] ) ) {
		if ( is_string( $identity['name'] ?? null ) ) {
			$data['_draft_identity']['name'] = sanitize_text_field( wp_unslash( $identity['name'] ) );
		}
		if ( is_numeric( $identity['imageId'] ?? null ) ) {
			$image_id                             = absint( $identity['imageId'] );
			$data['_draft_identity']['image_url'] = $image_id ? (string) ec_link_page_preview_owner_image_url( $owner['blog_id'], $image_id ) : '';
		}
	}
	if ( isset( $dirty['socials'] ) && is_array( $draft['socials'] ?? null ) ) {
		// New social rows do not affect the public page until they have a URL.
		$socials = ec_sanitize_link_page_social_links(
			array_filter(
				$draft['socials'],
				static function ( $social ) {
					return is_array( $social ) && is_string( $social['url'] ?? null ) && '' !== trim( $social['url'] );
				}
			)
		);
		if ( is_wp_error( $socials ) ) {
			return $socials;
		}
		$data['social_links']   = $socials;
		$data['_draft_socials'] = true;
	}
	return $data;
}

/** Read an owner attachment on the owner's site, never from a client-supplied URL. */
function ec_link_page_preview_owner_image_url( $blog_id, $attachment_id ) {
	if ( get_current_blog_id() === (int) $blog_id ) {
		return wp_get_attachment_url( $attachment_id );
	}
	switch_to_blog( (int) $blog_id );
	try {
		return wp_get_attachment_url( $attachment_id );
	} finally {
		restore_current_blog();
	}
}

/** Prepare and render the same document as public, without live scripts or telemetry hooks. */
function ec_render_link_page_preview_document( $link_page_id, $data ) {
	$styles = wp_styles();
	// Isolate the iframe's asset queue from the REST request and other renders.
	$GLOBALS['wp_styles'] = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
	try {
		return ec_capture_link_page_preview_document( $link_page_id, $data );
	} finally {
		$GLOBALS['wp_styles'] = $styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the caller's queue.
	}
}

/** Resolve the projection and capture the shared document. */
function ec_capture_link_page_preview_document( $link_page_id, $data ) {
	$public_url = ec_get_link_page_public_url( $link_page_id );
	ec_register_link_page_public_styles();
	foreach ( array_merge( array_keys( ec_link_page_public_style_handles() ), array( 'extrch-font-awesome' ) ) as $handle ) {
		wp_enqueue_style( $handle );
	}
	$projection = ec_resolve_link_page_public_projection(
		$link_page_id,
		array(
			'method' => 'GET',
			'host'   => (string) wp_parse_url( $public_url, PHP_URL_HOST ),
			'uri'    => (string) wp_parse_url( $public_url, PHP_URL_PATH ),
		),
		$data
	);
	if ( is_wp_error( $projection ) ) {
		return $projection;
	}
	$projection = ec_prepare_link_page_public_render( $projection, $data );
	if ( is_wp_error( $projection ) ) {
		return $projection;
	}
	$is_editor_preview = true;
	ob_start();
	try {
		require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/link-page-document.php';
		return array( 'html' => (string) ob_get_contents() );
	} finally {
		ob_end_clean();
	}
}

/** Print public styles and draft-dependent fonts without running public head hooks. */
function ec_render_link_page_preview_head( $data, $projection ) {
	echo '<meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">';
	echo '<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; frame-src \'none\'; object-src \'none\'; form-action \'none\'; base-uri \'none\'">';
	echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
	echo ec_link_page_css_variables_style_block( $data['css_vars'], 'extrch-link-page-custom-vars' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by generator.
	ec_enqueue_link_page_font_values( $data['css_vars'] );
	wp_styles()->do_items();
	echo $projection['_rendered_components']['head']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output.
}
