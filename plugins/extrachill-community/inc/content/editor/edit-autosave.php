<?php
/**
 * bbPress Edit-Flow Autosave via WP Core /autosaves
 *
 * Issue #37: route topic/reply EDIT autosaves through WordPress core's native
 * `/wp/v2/<cpt>/<id>/autosaves` REST endpoint (per-user isolation, dedupe and
 * snapshot semantics built in) instead of the custom drafts table.
 *
 * The custom drafts table (draft-storage.php / draft-abilities.php) still owns
 * the new-topic / new-reply COMPOSE case, where no parent post exists yet and
 * bbPress validation runs at insert-time. This file only handles the narrow
 * remaining case core can serve cleanly: a logged-in user editing an existing
 * topic or reply they can edit. Scope = ONLY the gap (RULES.md: do not build a
 * unified abstraction that swallows the working compose path).
 *
 * How it works:
 *  1. bbPress `topic` / `reply` CPTs ship with `show_in_rest = false`, so core's
 *     autosaves controller is never registered for them. We flip `show_in_rest`
 *     to true only for the front-end edit page and the REST requests for an
 *     edit record or its autosaves. Collections remain off on REST requests.
 *  2. On an authorized edit page, we preload core's post type metadata and
 *     inject `postEntity = { type, id }` into the Blocks Everywhere settings.
 *     This lets core-data build its normal entity config without changing
 *     what the network's `/wp/v2/types` endpoint returns.
 *
 * Both core controllers enforce `edit_post` on the parent record. Autosave
 * writes use core's per-user revision handling.
 *
 * @package ExtraChillCommunity
 * @subpackage ForumFeatures\Content\Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Identify the outer REST request before WordPress parses its rewrite rules.
 *
 * @return string Route including its leading slash, or an empty string.
 */
function extrachill_community_edit_rest_route() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against exact routes below; core authenticates REST requests.
	$route = $_POST['rest_route'] ?? $_GET['rest_route'] ?? null;
	if ( null !== $route ) {
		if ( ! is_string( $route ) ) {
			return '/';
		}
		$route = untrailingslashit( wp_unslash( $route ) );
		return '' !== $route ? $route : '/';
	}

	if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare URL paths without changing their structure.
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
	$root = wp_parse_url( rest_url() );
	if ( ! is_string( $path ) || empty( $root['path'] ) || isset( $root['query'] ) ) {
		return '';
	}

	$prefix = trailingslashit( $root['path'] );
	if ( untrailingslashit( $prefix ) === $path ) {
		return '/';
	}

	if ( 0 !== strpos( $path, $prefix ) ) {
		return '';
	}
	$route = untrailingslashit( substr( $path, strlen( $prefix ) - 1 ) );
	return '' !== $route ? $route : '/';
}

/**
 * Enable the type for a matching edit record or autosaves REST request.
 *
 * At CPT registration time, check the route rather than post permissions.
 * Core checks edit_post after REST authentication and route matching.
 *
 * @param array  $args Registration arguments.
 * @param string $cpt  bbPress post type name (also the default REST base).
 * @return array
 */
function extrachill_community_scope_edit_rest( $args, $cpt ) {
	$route = extrachill_community_edit_rest_route();
	$base  = '#^/wp/v2/' . preg_quote( $cpt, '#' ) . '/[0-9]+';
	if ( preg_match( $base . '/autosaves(?:/[0-9]+)?$#D', $route ) ) {
		$args['show_in_rest'] = true;
	} elseif ( preg_match( $base . '$#D', $route ) && 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact match only; core checks the REST nonce and permissions.
		if ( 'edit' === ( $_GET['context'] ?? '' ) ) {
			$args['show_in_rest'] = true;
			add_filter( 'rest_request_before_callbacks', 'extrachill_community_require_edit_record_context', 10, 3 );
		}
	}

	return $args;
}

/**
 * Keep the extra record exposure read-only and in edit context, even if the
 * REST request overrides the original method or parameters.
 *
 * @param mixed           $response Prior response.
 * @param array           $handler  Matched route handler (unused).
 * @param WP_REST_Request $request  Matched request.
 * @return mixed
 */
function extrachill_community_require_edit_record_context( $response, $handler, $request ) {
	if ( $request->get_route() === extrachill_community_edit_rest_route()
		&& ( 'GET' !== $request->get_method() || 'edit' !== $request->get_param( 'context' ) ) ) {
		return new WP_Error( 'rest_forbidden_context', __( 'This route is only available for reading an edit record.', 'extra-chill-community' ), array( 'status' => 403 ) );
	}

	return $response;
}

/**
 * Detect whether the current request URI is a bbPress front-end edit page for a
 * given post type, by inspecting the raw request URI.
 *
 * The `show_in_rest` filters below fire while CPTs are registered on `init`
 * (priority 0 via `bbp_register`), which runs *before* the main query is parsed.
 * bbPress's `bbp_is_topic_edit()` / `bbp_is_reply_edit()` read
 * `$wp_query->bbp_is_*_edit`, which is only populated during `parse_query` —
 * i.e. AFTER `init`. So those helpers return false at registration time and
 * cannot be relied on to flip `show_in_rest`. We inspect the raw request URI
 * instead, just as we do for the editor's REST routes.
 *
 * bbPress front-end edit URLs use the `edit` rewrite endpoint and resolve to
 * `/<rewrite-slug>/<id-or-slug>/edit` (pretty: `/reply/<id>/edit`,
 * `/t/<slug>/edit`). The non-pretty fallback carries `?<post_type>=…&edit=1`.
 * Either signal, scoped to the post type's rewrite slug, means an edit page is
 * being rendered for that post type.
 *
 * @param string $post_type    The bbPress CPT slug (topic/reply post type name).
 * @param string $rewrite_slug The CPT's front-end rewrite slug (e.g. `reply`, `t`).
 * @return bool
 */
function extrachill_community_uri_is_frontend_edit_for( $post_type, $rewrite_slug ) {
	if ( empty( $post_type ) || empty( $rewrite_slug ) || ! isset( $_SERVER['REQUEST_URI'] ) || '' !== extrachill_community_edit_rest_route() ) {
		return false;
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parse URL structure before matching the edit path.
	$uri       = wp_unslash( $_SERVER['REQUEST_URI'] );
	$path      = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
	$edit_slug = function_exists( 'bbp_get_edit_slug' ) ? bbp_get_edit_slug() : 'edit';

	// Pretty permalink: `/<rewrite-slug>/…/<edit-slug>` (optionally trailingslashed).
	$pattern = '#/' . preg_quote( $rewrite_slug, '#' ) . '/[^/]+/' . preg_quote( $edit_slug, '#' ) . '/?$#';
	if ( preg_match( $pattern, $path ) ) {
		return true;
	}

	// Non-pretty fallback: `?<post_type>=…&<edit-slug>=1`.
	$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
	if ( '' !== $query ) {
		parse_str( $query, $params );
		if ( ! empty( $params[ $edit_slug ] ) && isset( $params[ $post_type ] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Detect whether the current front-end request is a logged-in user editing an
 * existing topic.
 *
 * Combines the query-aware bbPress helper (correct once the query is parsed)
 * with a URI fallback (needed at `init`-time CPT registration, before the query
 * is parsed — see extrachill_community_uri_is_frontend_edit_for()).
 *
 * @return bool
 */
function extrachill_community_is_frontend_topic_edit() {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	if ( function_exists( 'bbp_is_topic_edit' ) && bbp_is_topic_edit() ) {
		return true;
	}

	if ( ! function_exists( 'bbp_get_topic_post_type' ) || ! function_exists( 'bbp_get_topic_slug' ) ) {
		return false;
	}

	return extrachill_community_uri_is_frontend_edit_for(
		bbp_get_topic_post_type(),
		bbp_get_topic_slug()
	);
}

/**
 * Detect whether the current front-end request is a logged-in user editing an
 * existing reply.
 *
 * @return bool
 */
function extrachill_community_is_frontend_reply_edit() {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	if ( function_exists( 'bbp_is_reply_edit' ) && bbp_is_reply_edit() ) {
		return true;
	}

	if ( ! function_exists( 'bbp_get_reply_post_type' ) || ! function_exists( 'bbp_get_reply_slug' ) ) {
		return false;
	}

	return extrachill_community_uri_is_frontend_edit_for(
		bbp_get_reply_post_type(),
		bbp_get_reply_slug()
	);
}

/**
 * Conditionally enable `show_in_rest` for the topic CPT.
 *
 * Only flips on for the edit page render or the editor's record/autosaves
 * requests.
 *
 * @param array $args register_post_type args for the topic CPT.
 * @return array
 */
function extrachill_community_enable_topic_rest_for_autosave( $args ) {
	if ( ! function_exists( 'bbp_get_topic_post_type' ) ) {
		return $args;
	}

	if ( extrachill_community_is_frontend_topic_edit() ) {
		$args['show_in_rest'] = true;
		return $args;
	}

	return extrachill_community_scope_edit_rest( $args, bbp_get_topic_post_type() );
}
add_filter( 'bbp_register_topic_post_type', 'extrachill_community_enable_topic_rest_for_autosave', 20 );

/**
 * Conditionally enable `show_in_rest` for the reply CPT.
 *
 * @param array $args register_post_type args for the reply CPT.
 * @return array
 */
function extrachill_community_enable_reply_rest_for_autosave( $args ) {
	if ( ! function_exists( 'bbp_get_reply_post_type' ) ) {
		return $args;
	}

	if ( extrachill_community_is_frontend_reply_edit() ) {
		$args['show_in_rest'] = true;
		return $args;
	}

	return extrachill_community_scope_edit_rest( $args, bbp_get_reply_post_type() );
}
add_filter( 'bbp_register_reply_post_type', 'extrachill_community_enable_reply_rest_for_autosave', 20 );

/**
 * Inject `postEntity` into the Blocks Everywhere editor settings on edit pages.
 *
 * When present, BE's PostEntityShell wraps the editor in core's
 * <EditorProvider> + <AutosaveMonitor>, activating the native
 * `/wp/v2/<cpt>/<id>/autosaves` path for the post being edited. Absent on
 * compose pages, so the custom drafts table continues to own new-topic /
 * new-reply autosave untouched.
 *
 * Runs at priority 30, after the endpoint configuration filter (priority 20)
 * in inc/core/assets.php, so it composes cleanly with the existing bbpress
 * settings sub-object.
 *
 * @param array $settings Blocks Everywhere editor settings.
 * @return array
 */
function extrachill_community_configure_edit_post_entity( $settings ) {
	if ( extrachill_community_is_frontend_topic_edit()
		&& function_exists( 'bbp_get_topic_id' )
		&& function_exists( 'bbp_get_topic_post_type' ) ) {
		$topic_id = (int) bbp_get_topic_id();
		if ( $topic_id > 0 && current_user_can( 'edit_post', $topic_id ) ) {
			$settings['postEntity'] = array(
				'type' => bbp_get_topic_post_type(),
				'id'   => $topic_id,
			);
			extrachill_community_preload_edit_post_type( $settings['postEntity']['type'] );
		}
		return $settings;
	}

	if ( extrachill_community_is_frontend_reply_edit()
		&& function_exists( 'bbp_get_reply_id' )
		&& function_exists( 'bbp_get_reply_post_type' ) ) {
		$reply_id = (int) bbp_get_reply_id();
		if ( $reply_id > 0 && current_user_can( 'edit_post', $reply_id ) ) {
			$settings['postEntity'] = array(
				'type' => bbp_get_reply_post_type(),
				'id'   => $reply_id,
			);
			extrachill_community_preload_edit_post_type( $settings['postEntity']['type'] );
		}
	}

	return $settings;
}
add_filter( 'blocks_everywhere_editor_settings', 'extrachill_community_configure_edit_post_entity', 30 );

/**
 * Preload core-data's type discovery and the edited type's feature metadata.
 *
 * Like the wp-admin block editor, use apiFetch's preload middleware so core-data
 * builds its own config. Only the authorized edit page gets this response;
 * external /types requests do not opt in. The edit-context type lookup provides
 * supports.autosave. Serialize it after the caller's per-record edit check:
 * bbPress participants may edit their own record without the type-wide edit
 * capability required by the /types/{type}?context=edit controller.
 *
 * @param string $type Authorized record's post type.
 */
function extrachill_community_preload_edit_post_type( $type ) {
	$post_type = get_post_type_object( $type );
	if ( ! $post_type || ! $post_type->show_in_rest ) {
		return;
	}

	$preload = rest_preload_api_request( array(), '/wp/v2/types?context=view' );
	$path    = '/wp/v2/types/' . $type;
	$request = new WP_REST_Request( 'GET', $path );
	$request->set_query_params( array( 'context' => 'edit' ) );

	$controller = new WP_REST_Post_Types_Controller();
	$response   = $controller->prepare_item_for_response( $post_type, $request );

	$preload[ $path . '?context=edit' ] = array(
		'body'    => rest_get_server()->response_to_data( $response, false ),
		'headers' => $response->get_headers(),
	);

	wp_add_inline_script(
		'wp-api-fetch',
		'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ' . wp_json_encode( $preload, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ' ) );',
		'after'
	);
}
