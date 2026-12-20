<?php
/**
 * Public routing, rendering lifecycle, SEO, and cache projection.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

defined( 'EC_LINK_PAGES_REWRITE_VERSION' ) || define( 'EC_LINK_PAGES_REWRITE_VERSION', '20260823' );

/**
 * Return the public Link Page host (bare domain, no scheme).
 *
 * Defaults to the storage site's own domain, so the runtime works on any
 * install. A host site can serve pages on a dedicated domain instead.
 *
 * @return string
 */
function ec_link_page_public_host() {
	$default = '';
	$blog_id = function_exists( 'ec_get_link_page_storage_blog_id' ) ? (int) ec_get_link_page_storage_blog_id() : 0;
	$home    = $blog_id && function_exists( 'get_home_url' ) ? get_home_url( $blog_id ) : home_url();
	if ( '' !== $home ) {
		$default = (string) wp_parse_url( $home, PHP_URL_HOST );
	}
	/**
	 * Filter the public Link Page host.
	 *
	 * @param string $host Bare host name.
	 */
	$host = (string) apply_filters( 'ec_link_page_public_host', $default );
	return strtolower( preg_replace( '/^www\./', '', trim( $host ) ) );
}

/** Return the public Link Page base URL with a trailing slash. */
function ec_link_page_public_base_url() {
	$host = ec_link_page_public_host();
	return '' === $host ? '' : 'https://' . $host . '/';
}

/**
 * Slug of the Link Page served at the public root, or '' for none.
 *
 * That page's own slug 301s to the root.
 *
 * @return string
 */
function ec_link_page_root_slug() {
	return sanitize_title( (string) apply_filters( 'ec_link_page_root_slug', '' ) );
}

/** Whether the current request uses the public Link Page host. */
function ec_is_link_page_public_host( $host = null ) {
	$host   = null === $host ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) : $host;
	$host   = strtolower( preg_replace( '/:\d+$/', '', (string) $host ) );
	$public = ec_link_page_public_host();
	return '' !== $public && in_array( $host, array( $public, 'www.' . $public ), true );
}

/**
 * Answer whether a browser host may record a pageview for a Link Page.
 *
 * Analytics owns the gate and must not encode any domain name; this runtime
 * owns the public hosts it serves, so it answers for its own posts only. The
 * answer is deliberately narrow: the host must be one this runtime serves AND
 * the post must be a Link Page. Route views (post ID zero) are never claimed —
 * Analytics keeps those first-party.
 *
 * Accepting the host does not admit the write on its own: Analytics still
 * validates a signed proof bound to host, path, route family and post.
 *
 * @param bool   $allowed Whether the host is already accepted.
 * @param string $host    Lowercase browser host.
 * @param int    $post_id Post being recorded, or zero for a route view.
 * @return bool
 */
function ec_answer_link_page_pageview_origin_host( $allowed, $host, $post_id ) {
	if ( $allowed ) {
		return true;
	}
	$post_id = (int) $post_id;
	if ( $post_id <= 0 || ! ec_is_link_page_public_host( $host ) ) {
		return false;
	}
	return ec_link_page_post_type( get_current_blog_id() ) === get_post_type( $post_id );
}

/** Return one canonical public URL. */
function ec_get_link_page_public_url( $link_page_id ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return '';
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		return ec_with_link_page_storage_blog(
			static function () use ( $link_page_id ) {
				return ec_get_link_page_public_url( $link_page_id );
			}
		);
	}
	if ( ec_link_page_post_type( get_current_blog_id() ) !== get_post_type( $link_page_id ) ) {
		return '';
	}
	$slug = get_post_field( 'post_name', $link_page_id );
	$slug = is_scalar( $slug ) ? (string) $slug : '';
	$base = ec_link_page_public_base_url();
	return $slug && $base ? $base . rawurlencode( $slug ) . '/' : '';
}

/** Return a private tool URL for a published Link Page on the storage blog. */
function ec_get_link_page_tool_url( $link_page_id, $tool ) {
	if ( ! ec_is_link_page_tool( $tool ) ) {
		return '';
	}
	$url = ec_with_link_page_storage_blog(
		static fn() => 'publish' === get_post_field( 'post_status', $link_page_id ) ? ec_get_link_page_public_url( $link_page_id ) : ''
	);
	// The public URL builder can double-encode WordPress's stored percent escapes.
	return is_string( $url ) && '' !== $url ? str_replace( '%25', '%', $url ) . $tool : '';
}

/** Return the owner-configured public query variable. */
function ec_get_link_page_public_query_var() {
	$query_var = apply_filters( 'ec_link_page_public_query_var', 'link_page' );
	return is_string( $query_var ) && preg_match( '/^[a-z0-9_]+$/', $query_var ) ? $query_var : 'link_page';
}

/** Return owner-configured public query variables. */
function ec_get_link_page_public_query_vars() {
	$vars = apply_filters( 'ec_link_page_public_query_vars', array( ec_get_link_page_public_query_var() ) );
	return array_values( array_unique( array_filter( array_map( 'sanitize_key', is_array( $vars ) ? $vars : array() ) ) ) );
}

/** Return owner-configured public route exclusions. */
function ec_get_link_page_public_exclusions() {
	$excluded = apply_filters( 'ec_link_page_public_exclusions', array( 'wp-login', 'wp-admin', 'admin' ) );
	return array_values( array_unique( array_filter( array_map( 'sanitize_title', is_array( $excluded ) ? $excluded : array() ) ) ) );
}

/**
 * Keep the Link Page post type out of core's posts sitemap.
 *
 * Its permalinks are internal (/link-page/slug/); the public URLs are
 * listed by ec_link_page_sitemap_urls() in the custom provider instead.
 *
 * @param array|mixed $post_types Post types in the core sitemap (other filters may pass anything).
 * @return array|mixed
 */
function ec_exclude_link_page_from_core_sitemap( $post_types ) {
	if ( is_array( $post_types ) ) {
		unset( $post_types[ ec_link_page_post_type( get_current_blog_id() ) ] );
	}
	return $post_types;
}

/** Return every public cache key for one page. */
function ec_link_page_public_urls( $link_page_id ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return array();
	}
	if ( get_current_blog_id() !== $storage_blog_id ) {
		$result = ec_with_link_page_storage_blog(
			static function () use ( $link_page_id ) {
				return ec_link_page_public_urls( $link_page_id );
			}
		);
		return is_wp_error( $result ) ? array() : $result;
	}
	$url = ec_get_link_page_public_url( $link_page_id );
	if ( ! $url ) {
		return array();
	}
	$urls = array( $url );
	foreach ( ec_read_link_page_tabs( $link_page_id ) as $tab ) {
		// Purge the slug URL even if it just became a redirect to the bare URL.
		$urls[] = $url . $tab['slug'] . '/';
	}
	$root_slug = ec_link_page_root_slug();
	if ( '' !== $root_slug && get_post_field( 'post_name', $link_page_id ) === $root_slug ) {
		$urls[] = ec_link_page_public_base_url();
	}
	return $urls;
}

/** Add host-owned URLs to Extra Chill Cache targeted invalidation. */
function ec_link_page_cache_post_change_urls( $urls, $post_id, $post_type ) {
	return ec_link_page_post_type( get_current_blog_id() ) === $post_type ? ec_link_page_public_urls( $post_id ) : $urls;
}

/** Register the historical query variable and host-only catch-all. */
function ec_register_link_page_public_rewrites() {
	$query_var = ec_get_link_page_public_query_var();
	add_rewrite_tag( '%' . $query_var . '%', '([^&]+)' );
	if ( ! ec_is_link_page_public_host() ) {
		return;
	}
	$excluded = ec_get_link_page_public_exclusions();
	foreach ( get_posts(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	) as $page_id ) {
		$slug = get_post_field( 'post_name', $page_id );
		$slug = is_scalar( $slug ) ? (string) $slug : '';
		if ( $slug ) {
			$excluded[] = preg_quote( $slug, '/' );
		}
	}
	add_rewrite_rule(
		'^(?!' . implode(
			'|',
			array_map(
				static function ( $slug ) {
					return preg_quote( $slug, '/' );
				},
				array_unique( $excluded )
			)
		) . ')([^/.]+)/?$', // Slugs never contain a dot, so robots.txt, favicon.ico etc. stay with core.
		'index.php?' . $query_var . '=$matches[1]',
		'top'
	);
}

/** Preserve public query variables. */
function ec_add_link_page_public_query_vars( $vars ) {
	foreach ( ec_get_link_page_public_query_vars() as $var ) {
		$vars[] = $var;
	}
	return array_values( array_unique( $vars ) );
}

/** Terminate successful redirect processing in production. */
function ec_terminate_link_page_request( $url, $status ) {
	if ( apply_filters( 'ec_link_page_terminate_request', true, $url, $status ) ) {
		exit;
	}
}

/** Version-gated soft rewrite flush. */
function ec_maybe_flush_link_page_public_rewrites() {
	if ( EC_LINK_PAGES_REWRITE_VERSION === get_option( 'ec_link_pages_rewrite_version' ) ) {
		return;
	}
	flush_rewrite_rules( false );
	update_option( 'ec_link_pages_rewrite_version', EC_LINK_PAGES_REWRITE_VERSION );
}

/** Disable core canonical guessing on the public host. */
function ec_prevent_link_page_public_canonical_redirect( $redirect_url, $requested_url ) {
	// Judge by the host that was requested. SERVER_NAME is the web server's
	// configured name (with nginx, the vhost's first server_name), which does
	// not identify the public Link Page host on a shared vhost.
	$host = (string) wp_parse_url( (string) $requested_url, PHP_URL_HOST );
	if ( '' === $host ) {
		$host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) );
	}
	return ec_is_link_page_public_host( $host ) ? false : $redirect_url;
}

/** Send a public redirect without terminating testable control flow. */
function ec_link_page_public_redirect( $url, $status = 301, $safe = false ) {
	$url    = esc_url_raw( $url, array( 'http', 'https' ) );
	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	if ( ! $url || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'invalid_link_page_redirect_url', 'The Link Page redirect target must use HTTP or HTTPS.' );
	}
	if ( $safe ) {
		$redirected = wp_safe_redirect( $url, $status );
	} else {
		$redirected = wp_redirect( $url, $status ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Owner projections may intentionally target an external URL.
	}
	if ( ! $redirected ) {
		return new WP_Error( 'link_page_redirect_failed', 'The Link Page redirect headers could not be sent.' );
	}
	ec_terminate_link_page_request( $url, $status );
	return true;
}

/** Resolve the host path into the main query before HEAD exits. */
function ec_resolve_link_page_public_query() {
	if ( ( defined( 'EXTRCH_LINKPAGE_DEV' ) && EXTRCH_LINKPAGE_DEV ) || ! ec_is_link_page_public_host() ) {
		return;
	}
	global $wp_query;
	unset( $GLOBALS['ec_link_page_tab_route'], $GLOBALS['ec_link_page_edit_request'], $GLOBALS['ec_link_page_tool_route'] );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parse before sanitizing so percent-encoded slugs are preserved.
	$request    = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
	$path       = trim( (string) wp_parse_url( $request, PHP_URL_PATH ), '/' );
	$child_path = ec_link_page_split_child_path( $path );
	$tool       = ec_is_link_page_tool( $child_path[1] ?? '' ) ? $child_path[1] : '';
	$tab_path   = $tool ? null : $child_path;
	// Leave core-owned routes (sitemaps, robots.txt, feeds, favicon) to core.
	if ( ( function_exists( 'get_query_var' ) && '' !== (string) get_query_var( 'sitemap' ) )
		|| ( function_exists( 'is_robots' ) && is_robots() )
		|| ( ! $child_path && function_exists( 'is_feed' ) && is_feed() )
		|| ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
		return;
	}
	$special = apply_filters( 'ec_link_page_public_special_route', null, $path );
	if ( is_array( $special ) && ! empty( $special['url'] ) ) {
		$redirected = ec_link_page_public_redirect( $special['url'], isset( $special['status'] ) ? (int) $special['status'] : 302, ! empty( $special['safe'] ) );
		if ( is_wp_error( $redirected ) ) {
			status_header( 500 );
		}
		return;
	}
	if ( 'edit' === $path ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy navigation.
		$legacy_id = isset( $_GET['link_page'] ) && is_string( $_GET['link_page'] ) ? absint( wp_unslash( $_GET['link_page'] ) ) : 0;
		$url       = $legacy_id ? ec_get_link_page_tool_url( $legacy_id, 'edit' ) : '';
		if ( $url ) {
			ec_link_page_public_redirect( $url, 301 );
			return;
		}
		nocache_headers();
		$GLOBALS['ec_link_page_edit_request'] = true;
		$wp_query->is_404                     = false;
		status_header( 200 );
		return;
	}
	$root_slug = ec_link_page_root_slug();
	$root      = '' === $path || ( '' !== $root_slug && $root_slug === $path );
	if ( '' !== $root_slug && $root_slug === $path ) {
		$redirected = ec_link_page_public_redirect( ec_link_page_public_base_url(), 301 );
		if ( is_wp_error( $redirected ) ) {
			status_header( 500 );
		}
		return;
	}
	$slug = $child_path[0] ?? ( $root ? $root_slug : $path );
	// Do not turn an unmatched multi-segment path into a valid page slug.
	$slug     = $tool ? sanitize_title( rawurldecode( $slug ) ) : $slug;
	$resolved = ec_with_link_page_storage_blog(
		static function () use ( $slug ) {
			$ids = get_posts(
				array(
					'name'        => $slug,
					'post_type'   => ec_link_page_post_type( get_current_blog_id() ),
					'post_status' => 'publish',
					'numberposts' => 1,
					'fields'      => 'ids',
				)
			);
			return empty( $ids ) ? null : get_post( $ids[0] );
		}
	);
	if ( is_wp_error( $resolved ) ) {
		status_header( 500 );
		return;
	}
	$non_singular_flags = array( 'is_home', 'is_front_page', 'is_page', 'is_archive', 'is_posts_page', 'is_search', 'is_feed', 'is_paged', 'is_attachment', 'is_privacy_policy' );
	if ( ! $resolved ) {
		if ( $tab_path && function_exists( 'is_feed' ) && is_feed() ) {
			return;
		}
		// Unknown slugs are a real 404, never a (browser-cached) redirect home:
		// the slug may be claimed later, and redirect-to-home is a soft 404.
		if ( is_object( $wp_query ) && method_exists( $wp_query, 'set_404' ) ) {
			$wp_query->set_404();
		} else {
			// Standalone query stubs lack the core method.
			foreach ( $non_singular_flags as $flag ) {
				$wp_query->{$flag} = false;
			}
			$wp_query->is_404 = true;
		}
		status_header( 404 );
		nocache_headers();
		return;
	}
	if ( $tool ) {
		$GLOBALS['ec_link_page_tool_route'] = array(
			'tool'         => $tool,
			'link_page_id' => (int) $resolved->ID,
		);
		if ( 'edit' === $tool ) {
			$GLOBALS['ec_link_page_edit_request'] = true;
		}
		$wp_query->is_404 = false;
		status_header( 200 );
		nocache_headers();
		return;
	}
	if ( $tab_path ) {
		$tabs = ec_read_link_page_tabs( $resolved->ID );
		$tab  = array_column( $tabs, null, 'slug' )[ $tab_path[1] ] ?? null;
		// A tab with nothing to show is left out of the bar; its URL falls back to the page.
		$visible = $tab ? ec_link_page_visible_tabs( $resolved->ID, $tabs ) : array();
		if ( ! $tab || ! in_array( $tab['id'], array_column( $visible, 'id' ), true ) ) {
			$base = $slug === $root_slug ? ec_link_page_public_base_url() : ec_get_link_page_public_url( $resolved->ID );
			ec_link_page_public_redirect( $base, 302 );
			return;
		}
		$tabs    = $visible;
		$default = ec_link_page_default_tab( $resolved->ID, $tabs );
		if ( ( $default['id'] ?? null ) === $tab['id'] ) {
			// This alias is canonical today, but the owner can pick another default.
			nocache_headers();
			$redirected = ec_link_page_public_redirect( ec_get_link_page_tab_url( $resolved->ID, $tab, $tabs ), 301 );
			if ( is_wp_error( $redirected ) ) {
				status_header( 500 );
			}
			return;
		}
		$GLOBALS['ec_link_page_tab_route'] = array(
			'link_page_id' => (int) $resolved->ID,
			'tab'          => $tab,
		);
	}
	$post                    = $resolved;
	$wp_query->posts         = array( $post );
	$wp_query->post          = $post;
	$wp_query->post_count    = 1;
	$wp_query->found_posts   = 1;
	$wp_query->max_num_pages = 1;
	$wp_query->current_post  = -1;
	$wp_query->is_single     = true;
	$wp_query->is_singular   = true;
	$wp_query->is_404        = false;
	// The request may have parsed as the blog home (no rewrite rule matches
	// the bare slug on a dedicated site); clear every non-singular flag so
	// is_home()/is_front_page() do not misreport the resolved Link Page.
	foreach ( $non_singular_flags as $flag ) {
		$wp_query->{$flag} = false;
	}
	$wp_query->query_vars['name']      = $slug;
	$wp_query->query_vars['post_type'] = ec_link_page_post_type( get_current_blog_id() );
	$wp_query->queried_object_id       = (int) $post->ID;
	$wp_query->queried_object          = $post;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- deliberate: completes the faked singular main query; setup_postdata() alone does not set the $post global, and consumers such as the network view tracker read get_the_ID().
	$GLOBALS['post'] = $post;
	setup_postdata( $post );
	status_header( 200 );
	$data = ec_read_link_page_persistence( $post->ID );
	if ( ! is_wp_error( $data ) && ec_link_page_has_configured_redirect( $data ) ) {
		$redirected = ec_link_page_public_redirect( $data['settings']['redirect_target_url'], 302 );
		if ( is_wp_error( $redirected ) ) {
			status_header( 500 );
		}
	}
}

/**
 * Whether an owner has actually configured a usable redirect target.
 *
 * Toggling the redirect setting on without saving a destination is a
 * half-finished edit, not a server fault: the page must still render. Only a
 * genuinely usable target may short-circuit rendering into a redirect.
 *
 * @param array|mixed $data Link Page persistence payload; anything else is treated as unconfigured.
 * @return bool
 */
function ec_link_page_has_configured_redirect( $data ) {
	if ( ! is_array( $data ) || empty( $data['settings']['redirect_enabled'] ) ) {
		return false;
	}
	$target = $data['settings']['redirect_target_url'] ?? '';
	return is_string( $target ) && '' !== $target && false !== filter_var( $target, FILTER_VALIDATE_URL );
}

/** Use the standalone shell for host routes and direct CPT requests. */
function ec_link_page_public_template( $template ) {
	global $wp_query;
	if ( function_exists( 'ec_is_link_page_edit_request' ) && ec_is_link_page_edit_request() ) {
		return EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/edit-shell.php';
	}
	if ( 'analytics' === ( $GLOBALS['ec_link_page_tool_route']['tool'] ?? '' ) ) {
		return EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/analytics-shell.php';
	}
	$link_page_post_type = ec_link_page_post_type( get_current_blog_id() );
	$resolved            = ! empty( $wp_query->posts[0] ) && get_post_type( $wp_query->posts[0] ) === $link_page_post_type;
	if ( $resolved && ( ec_is_link_page_public_host() || is_singular( $link_page_post_type ) ) ) {
		return EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/single-link-page.php';
	}
	return $template;
}

/** Redirect direct CPT requests to the public host or a configured temporary target. */
function ec_redirect_direct_link_page_request() {
	if ( ! empty( $GLOBALS['ec_link_page_tool_route'] ) || ! is_singular( ec_link_page_post_type( get_current_blog_id() ) ) ) {
		return;
	}
	$post = get_queried_object();
	if ( ! $post || empty( $post->ID ) ) {
		return;
	}
	$data = ec_read_link_page_persistence( $post->ID );
	if ( ! is_wp_error( $data ) && ec_link_page_has_configured_redirect( $data ) ) {
		$redirected = ec_link_page_public_redirect( $data['settings']['redirect_target_url'], 302 );
		if ( is_wp_error( $redirected ) ) {
			status_header( 500 );
		}
		return;
	}
	if ( ! ec_is_link_page_public_host() && ! ( defined( 'EXTRCH_LINKPAGE_DEV' ) && EXTRCH_LINKPAGE_DEV ) ) {
		$url = ec_get_link_page_public_url( $post->ID );
		if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
			$url .= '?' . sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) );
		}
		$redirected = ec_link_page_public_redirect( $url, 301, true );
		if ( is_wp_error( $redirected ) ) {
			status_header( 500 );
		}
	}
}

/**
 * Generic public style handles owned by this runtime.
 *
 * @return array<string, string> Style handle => plugin-relative path.
 */
function ec_link_page_public_style_handles() {
	return array(
		'extrch-link-page'            => 'assets/css/extrch-links.css',
		// The public shell and draft preview both bypass the theme's enqueue.
		'extrch-link-page-components' => 'build/components.css',
		'extrch-custom-social-icons'  => 'assets/css/custom-social-icons.css',
	);
}

/**
 * Register (not enqueue) the public style handles early.
 *
 * Owner adapters attach per-page CSS (e.g. local @font-face rules) with
 * wp_add_inline_style( 'extrch-link-page', ... ) from their projection
 * `assets` callback, which runs while the projection is resolved — before the
 * minimal-head hook enqueues these styles. wp_add_inline_style() silently
 * drops data for an unregistered handle, so the handles must exist first.
 */
function ec_register_link_page_public_styles() {
	if ( ! function_exists( 'wp_register_style' ) ) {
		return;
	}
	foreach ( ec_link_page_public_style_handles() as $handle => $path ) {
		$file  = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . $path;
		$mtime = file_exists( $file ) ? filemtime( $file ) : false;
		wp_register_style( $handle, plugins_url( $path, EXTRACHILL_LINK_PAGES_PLUGIN_FILE ), array(), false !== $mtime ? (string) $mtime : EXTRACHILL_LINK_PAGES_VERSION );
	}
	wp_register_style( 'extrch-font-awesome', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css', array(), '6.7.2' );
}

/** Enqueue generic assets through the historical minimal-head hook. */
function ec_enqueue_link_page_minimal_assets( $link_page_id, $owner = null ) {
	unset( $owner );
	ec_register_link_page_public_styles();
	foreach ( array_keys( ec_link_page_public_style_handles() ) as $handle ) {
		wp_enqueue_style( $handle );
	}
	wp_enqueue_style( 'extrch-font-awesome' );
	foreach ( array(
		'extrch-public-tracking'   => 'assets/js/link-page-public-tracking.js',
		'extrch-link-page-youtube' => 'assets/js/link-page-youtube-embed.js',
	) as $handle => $path ) {
		$file  = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . $path;
		$mtime = file_exists( $file ) ? filemtime( $file ) : false;
		wp_enqueue_script( $handle, plugins_url( $path, EXTRACHILL_LINK_PAGES_PLUGIN_FILE ), array(), false !== $mtime ? (string) $mtime : EXTRACHILL_LINK_PAGES_VERSION, true );
	}
	// The runtime owns the font catalog and emits Google Fonts links / local
	// @font-face rules itself, so typography renders with no owner plugin
	// loaded (extrachill-link-pages#37).
	ec_enqueue_link_page_fonts( $link_page_id );
}

/**
 * Register the `extrachill-link-pages` store (share, subscribe and tabs).
 *
 * The dialogs are theme `extrachill/ui` modals; this module only adds the
 * Link Page business actions. Tab links navigate through core's
 * `@wordpress/interactivity-router`, imported on first use, so swapped tab
 * content is hydrated like the first paint. Registration is idempotent.
 */
function ec_register_link_page_script_modules() {
	if ( ! function_exists( 'wp_register_script_module' ) ) {
		return;
	}
	$path = 'assets/js/link-page-store.js';
	$file = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . $path;
	wp_register_script_module(
		'extrachill-link-pages/store',
		plugins_url( $path, EXTRACHILL_LINK_PAGES_PLUGIN_FILE ),
		array(
			array( 'id' => '@wordpress/interactivity' ),
			array(
				'id'     => '@wordpress/interactivity-router',
				'import' => 'dynamic',
			),
		),
		file_exists( $file ) ? (string) filemtime( $file ) : EXTRACHILL_LINK_PAGES_VERSION
	);
}

/**
 * Enqueue the share and subscribe store and seed its translated labels.
 *
 * Public so hosts that render a subscribe form outside a Link Page can reuse
 * the same behavior instead of shipping a copy.
 */
function ec_link_page_enqueue_public_store() {
	if ( ! function_exists( 'wp_enqueue_script_module' ) ) {
		return;
	}
	ec_register_link_page_script_modules();
	wp_enqueue_script_module( 'extrachill-link-pages/store' );
	if ( function_exists( 'wp_interactivity_state' ) ) {
		wp_interactivity_state(
			'extrachill-link-pages',
			array(
				'copyLabel'      => __( 'Copy Link', 'extrachill-link-pages' ),
				'copiedLabel'    => __( 'Copied!', 'extrachill-link-pages' ),
				'copyErrorLabel' => __( 'Error', 'extrachill-link-pages' ),
			)
		);
	}
}

/**
 * Render a Link Page dialog through the theme's `extrachill/ui` modal.
 *
 * The theme owns modal mechanics on every network site, including the Link
 * Page host. This runtime also renders without the theme (standalone tests,
 * other hosts), so it then prints the same closed `ec-modal` shell, inert.
 *
 * @param array $args extrachill_ui_modal() arguments (`id`, `header`,
 *                    `content`, `close_label`, `initial_focus`, `content_attributes`).
 * @return string Dialog HTML.
 */
function ec_link_page_modal( array $args ) {
	if ( function_exists( 'extrachill_ui_modal' ) ) {
		return extrachill_ui_modal( $args );
	}
	$id         = (string) ( $args['id'] ?? '' );
	$attributes = '';
	foreach ( (array) ( $args['content_attributes'] ?? array() ) as $name => $value ) {
		$attributes .= ' ' . esc_attr( (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
	}
	return sprintf(
		'<div id="%1$s" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="%2$s" hidden><div class="ec-modal__backdrop" aria-hidden="true"></div><div class="ec-modal__content"%3$s><div class="ec-modal__header">%4$s<button type="button" data-modal-close aria-label="%5$s">&times;</button></div><div class="ec-modal__body">%6$s</div></div></div>',
		esc_attr( $id ),
		esc_attr( (string) ( $args['labelledby'] ?? $id . '-title' ) ),
		$attributes,
		(string) ( $args['header'] ?? '' ),
		esc_attr( (string) ( $args['close_label'] ?? '' ) ),
		(string) ( $args['content'] ?? '' )
	);
}

/**
 * Attributes that make an element open a Link Page dialog.
 *
 * @param string $modal_id Dialog id.
 * @param array  $payload  Data the dialog's store reads (share URL and title).
 * @return string Escaped attribute string, or '' without the theme.
 */
function ec_link_page_modal_trigger_attributes( $modal_id, array $payload = array() ) {
	if ( ! function_exists( 'extrachill_ui_modal_trigger_attributes' ) ) {
		return '';
	}
	return extrachill_ui_modal_trigger_attributes( $modal_id, $payload );
}

/**
 * Print script modules for the isolated public shell.
 *
 * The shell skips wp_head()/wp_footer(), where core prints the import map,
 * enqueued modules (the theme's `extrachill/ui` pieces, this plugin's store
 * and `@wordpress/interactivity`) and the Interactivity state, so it prints
 * them here after the classic footer scripts.
 */
function ec_print_link_page_script_modules() {
	if ( ! function_exists( 'wp_script_modules' ) ) {
		return;
	}
	$modules = wp_script_modules();
	foreach ( array( 'print_import_map', 'print_script_module_preloads', 'print_enqueued_script_modules', 'print_script_module_data' ) as $printer ) {
		if ( method_exists( $modules, $printer ) ) {
			$modules->$printer();
		}
	}
}

/** Make a CSS custom-property name or value safe to print inside a <style> element. */
function ec_link_page_css_declaration_text( $text ) {
	$text = (string) $text;
	$text = str_replace( array( '</', '<!--', '-->' ), array( '<\\/', '', '' ), $text );
	return str_replace( array( '{', '}', ';' ), '', $text );
}

/** Generate the historical CSS variable block. */
function ec_link_page_css_variables_style_block( $css_vars, $element_id = 'link-page-custom-vars' ) {
	if ( ! is_array( $css_vars ) || empty( $css_vars ) ) {
		return '';
	}
	// Keep the optional stop out of comma-separated CSS when it is disabled.
	$css_vars['--link-page-background-gradient-colors'] = ec_link_page_gradient_colors( $css_vars );
	$output = '<style id="' . esc_attr( $element_id ) . '">:root {';
	foreach ( $css_vars as $key => $value ) {
		if ( null !== $value && false !== $value ) {
			// This is a CSS context, not HTML: HTML entity escaping would turn
			// quoted font families ("'Loft Sans'") into invalid declarations
			// ("&#039;Loft Sans&#039;") that browsers drop. Neutralise the only
			// sequences that can break out of the style element instead.
			$output .= ec_link_page_css_declaration_text( $key ) . ':' . ec_link_page_css_declaration_text( $value ) . ';';
		}
	}
	/* Use an image layer below the text, leaving the base and hover colors intact. */
	$sheen = 'gloss' === ( $css_vars['--link-page-button-finish'] ?? 'flat' )
		? 'linear-gradient(to bottom, rgba(255,255,255,.45), rgba(255,255,255,.12) 48%, transparent 50%)'
		: 'none';
	return $output . '--link-page-button-sheen:' . $sheen . ';}</style>';
}

/** Render one section with the historical DOM contract. */
function ec_render_link_page_section( $section, $link_page_id, $youtube_enabled ) {
	$featured_seen = false;
	return ec_render_link_page_section_with_featured( $section, $link_page_id, $youtube_enabled, $featured_seen );
}

/** Render with page-scoped featured state, keeping the public three-argument API. */
function ec_render_link_page_section_with_featured( $section, $link_page_id, $youtube_enabled, &$featured_seen ) {
	if ( ! is_array( $section ) ) {
		return '';
	}
	if ( 'feed' === ( $section['type'] ?? '' ) ) {
		return ec_render_link_page_feed( $section, $link_page_id );
	}
	ob_start();
	if ( ! empty( $section['section_title'] ) ) {
		echo '<div class="extrch-link-page-section-title">' . esc_html( $section['section_title'] ) . '</div>';
	}
	echo '<div class="extrch-link-page-links">';
	foreach ( $section['links'] ?? array() as $link ) {
		if ( empty( $link['link_url'] ) || empty( $link['link_text'] ) ) {
			continue;
		}
		$featured      = ! $featured_seen && ! empty( $link['featured'] );
		$featured_seen = $featured_seen || $featured;
		$thumbnail_url = $featured ? ec_link_page_thumbnail_url( $link['thumbnail_url'] ?? '' ) : '';
		$youtube       = $youtube_enabled && ( false !== strpos( $link['link_url'], 'youtube.com' ) || false !== strpos( $link['link_url'], 'youtu.be' ) );
		require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/components/single-link.php';
	}
	echo '</div>';
	return ob_get_clean();
}

/** Render the minimal public head. */
function ec_render_link_page_public_head( $link_page_id, $data, $projection ) {
	echo '<meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">';
	echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
	/**
	 * Suffix appended to every Link Page title (e.g. ' | example.link').
	 *
	 * @param string $suffix       Title suffix. Default empty.
	 * @param int    $link_page_id Link Page ID.
	 */
	$title_suffix = (string) apply_filters( 'ec_link_page_title_suffix', '', $link_page_id );
	$tab          = ec_link_page_active_route_tab( $link_page_id );
	$title        = ( $tab ? $tab['label'] . ' | ' : '' ) . $projection['display_title'] . $title_suffix;
	echo '<title>' . esc_html( $title ) . '</title>';
	$seo = array_merge(
		array(
			'title'       => $projection['display_title'] . $title_suffix,
			'description' => $projection['bio'],
			'canonical'   => ec_get_link_page_public_url( $link_page_id ),
			'image'       => $projection['profile_img_url'],
			'image_alt'   => $projection['display_title'],
			'og_type'     => 'profile',
		),
		$projection['seo']
	);
	if ( $tab ) {
		$seo['title'] = $title;
	}
	$tabs   = ec_link_page_visible_tabs( $link_page_id, ec_read_link_page_tabs( $link_page_id ) );
	$active = $tab ?? ec_link_page_default_tab( $link_page_id, $tabs );
	if ( $active ) {
		$seo['canonical'] = ec_get_link_page_tab_url( $link_page_id, $active, $tabs );
	}
	// Tab navigation swaps the body only; the store copies this per-document
	// value onto the canonical link after each swap.
	if ( function_exists( 'wp_interactivity_state' ) ) {
		wp_interactivity_state( 'extrachill-link-pages', array( 'canonicalUrl' => esc_url_raw( (string) $seo['canonical'] ) ) );
	}
	$schema_override = null;
	if ( ! empty( $seo['schema'] ) && is_array( $seo['schema'] ) && function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
		$schema_override = static function () use ( $seo ) {
			return $seo['schema'];
		};
		add_filter( 'extrachill_seo_schema_graph', $schema_override, PHP_INT_MAX );
	}
	if ( function_exists( 'ExtraChill\SEO\Core\ec_seo_render_head' ) ) {
		\ExtraChill\SEO\Core\ec_seo_render_head( $seo );
	} else {
		$description = $seo['description'] ? $seo['description'] : 'All important links in one place.';
		echo '<meta name="description" content="' . esc_attr( wp_strip_all_tags( $description ) ) . '">';
		echo '<link rel="canonical" href="' . esc_url( $seo['canonical'] ) . '">';
	}
	if ( $schema_override ) {
		remove_filter( 'extrachill_seo_schema_graph', $schema_override, PHP_INT_MAX );
	} elseif ( ! empty( $seo['schema'] ) && is_array( $seo['schema'] ) ) {
		echo '<script type="application/ld+json">' . wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $seo['schema'],
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		) . '</script>';
	}
	$icon = get_site_icon_url( 32 );
	if ( $icon ) {
		echo '<link rel="icon" href="' . esc_url( $icon ) . '" sizes="32x32" />';
		echo '<link rel="icon" href="' . esc_url( $icon ) . '" sizes="192x192" />';
		echo '<link rel="apple-touch-icon" href="' . esc_url( $icon ) . '">';
	}
	echo ec_link_page_css_variables_style_block( $data['css_vars'], 'extrch-link-page-custom-vars' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by generator.
	echo $projection['_rendered_components']['head']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output.
	$legacy_arguments = ! empty( $projection['legacy_head_arguments'] ) ? $projection['legacy_head_arguments'] : array( $projection['_context']['owner'] );
	do_action( 'extrachill_artist_link_page_minimal_head', $link_page_id, ...$legacy_arguments ); // Historical hook name.
	/**
	 * Fires in the Link Page head for site-level integrations.
	 *
	 * @param int $link_page_id Link Page ID.
	 */
	do_action( 'ec_link_page_public_head', $link_page_id );
	wp_print_styles();
	$meta_id = (string) ( $data['settings']['meta_pixel_id'] ?? '' );
	if ( '' !== $meta_id && true === ec_validate_link_page_ad_tracking_id( $meta_id ) ) {
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Per-page tracking ID must be emitted in the isolated minimal head.
		echo '<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version="2.0";n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,"script","https://connect.facebook.net/en_US/fbevents.js");fbq("init","' . esc_js( $meta_id ) . '");fbq("track","PageView");</script>';
		echo '<noscript><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=' . esc_attr( $meta_id ) . '&ev=PageView&noscript=1"></noscript>';
	}
	$tag_id = (string) ( $data['settings']['google_tag_id'] ?? '' );
	if ( '' !== $tag_id && true === ec_validate_link_page_analytics_tag_id( $tag_id ) ) {
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Per-page tracking ID must be emitted in the isolated minimal head.
		echo '<script async src="https://www.googletagmanager.com/gtag/js?id=' . esc_attr( $tag_id ) . '"></script><script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("js",new Date());gtag("config","' . esc_js( $tag_id ) . '");</script>';
	}
}

/** Add all published local records to the SEO sitemap. */
function ec_link_page_sitemap_urls( $urls ) {
	$storage_blog_id = ec_get_link_page_storage_blog_id();
	if ( ! $storage_blog_id ) {
		return $urls;
	}
	// List Link Pages only in the sitemap of the site that stores and
	// serves them, unless that site has sitemaps disabled (then fall back to
	// the requesting site so the pages stay discoverable).
	if ( get_current_blog_id() !== $storage_blog_id ) {
		$storage_public = function_exists( 'get_blog_option' ) ? (int) get_blog_option( $storage_blog_id, 'blog_public', 1 ) : 1;
		if ( $storage_public > 0 ) {
			return $urls;
		}
		$result = ec_with_link_page_storage_blog(
			static function () use ( $urls ) {
				return ec_link_page_sitemap_urls( $urls );
			}
		);
		return is_wp_error( $result ) ? $urls : $result;
	}
	foreach ( get_posts(
		array(
			'post_type'      => ec_link_page_post_type( get_current_blog_id() ),
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	) as $page_id ) {
		$urls[] = array(
			'loc'     => ec_get_link_page_public_url( $page_id ),
			'lastmod' => get_the_modified_date( 'c', $page_id ),
		);
	}
	return $urls;
}

add_action( 'init', 'ec_register_link_page_public_styles', 20 );
add_action( 'init', 'ec_register_link_page_script_modules', 20 );
add_action( 'init', 'ec_register_link_page_public_rewrites', 25 );
add_action( 'init', 'ec_maybe_flush_link_page_public_rewrites', 30 );
add_action( 'template_redirect', 'ec_resolve_link_page_public_query', 5 );
add_action( 'template_redirect', 'ec_redirect_direct_link_page_request', 10 );
add_action( 'extrachill_artist_link_page_minimal_head', 'ec_enqueue_link_page_minimal_assets', 10, 2 ); // Historical hook name.
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'query_vars', 'ec_add_link_page_public_query_vars' );
	add_filter( 'redirect_canonical', 'ec_prevent_link_page_public_canonical_redirect', 10, 2 );
	// PHP_INT_MAX: the link page shell is a terminal template decision. Theme
	// routers (e.g. the Extra Chill theme's extrachill_route_templates at
	// priority 10) replace the template unconditionally for is_single(), and
	// any plugin registered at the default priority loses to whichever
	// callback runs last. A resolved link page must win regardless of the
	// active theme, or the site chrome renders around a link page.
	add_filter( 'template_include', 'ec_link_page_public_template', PHP_INT_MAX );
	add_filter( 'extrachill_analytics_pageview_origin_host_allowed', 'ec_answer_link_page_pageview_origin_host', 10, 3 );
	add_filter( 'extrachill_seo_sitemap_urls', 'ec_link_page_sitemap_urls' );
	add_filter( 'wp_sitemaps_post_types', 'ec_exclude_link_page_from_core_sitemap' );
	add_filter( 'extrachill_cache_post_change_urls', 'ec_link_page_cache_post_change_urls', 10, 3 );
}
