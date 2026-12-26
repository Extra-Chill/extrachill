<?php
/**
 * Studio's Compose editor, which writes articles on the main site.
 *
 * GET, POST /extrachill/v1/studio/compose/posts
 * GET, POST /extrachill/v1/studio/compose/posts/{id}
 * GET, POST /extrachill/v1/studio/compose/posts/{id}/autosaves
 * GET, POST /extrachill/v1/studio/compose/media
 * GET       /extrachill/v1/studio/compose/media/{id}
 *
 * extrachill-studio owns the access check and the handlers, which forward each
 * request to the main site (inc/compose/rest.php).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_studio_compose_routes' );

/** Register the Compose routes where Studio, which runs only on some sites, is loaded. */
function extrachill_api_register_studio_compose_routes() {
	if ( ! function_exists( 'ec_studio_compose_permission_check' ) ) {
		return;
	}

	$id_args = array(
		'id' => array(
			'required'          => true,
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		),
	);

	register_rest_route(
		'extrachill/v1',
		'/studio/compose/posts',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'ec_studio_compose_list_drafts',
				'permission_callback' => 'ec_studio_compose_permission_check',
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'ec_studio_compose_create_post',
				'permission_callback' => 'ec_studio_compose_permission_check',
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/studio/compose/posts/(?P<id>\d+)',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'ec_studio_compose_get_post',
				'permission_callback' => 'ec_studio_compose_permission_check',
				'args'                => $id_args,
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'ec_studio_compose_update_post',
				'permission_callback' => 'ec_studio_compose_permission_check',
				'args'                => $id_args,
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/studio/compose/posts/(?P<id>\d+)/autosaves',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'ec_studio_compose_list_autosaves',
				'permission_callback' => 'ec_studio_compose_permission_check',
				'args'                => $id_args,
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'ec_studio_compose_create_autosave',
				'permission_callback' => 'ec_studio_compose_permission_check',
				'args'                => $id_args,
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/studio/compose/media',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'ec_studio_compose_list_media',
				'permission_callback' => 'ec_studio_compose_permission_check',
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'ec_studio_compose_upload_media',
				'permission_callback' => 'ec_studio_compose_permission_check',
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/studio/compose/media/(?P<id>\d+)',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'ec_studio_compose_get_media_item',
				'permission_callback' => 'ec_studio_compose_permission_check',
				'args'                => $id_args,
			),
		)
	);
}
