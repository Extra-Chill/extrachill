<?php
/**
 * Extra Chill answers for the owner-neutral Link Pages runtime.
 *
 * extrachill-link-pages ships no Extra Chill specifics: the title suffix,
 * footer credit, click-tracking endpoint and network tag manager come from
 * the host site through filters and actions. This file is that host
 * integration for extrachill.link, so pages render the same with or
 * without an owner plugin loaded (extrachill-link-pages#36).
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

defined( 'EC_LINK_PAGES_GTM_CONTAINER_ID' ) || define( 'EC_LINK_PAGES_GTM_CONTAINER_ID', 'GTM-NXKDLFD' );

/**
 * Suffix every Link Page title with the public host.
 *
 * @return string
 */
function ec_network_link_page_title_suffix() {
	return ' | extrachill.link';
}
add_filter( 'ec_link_page_title_suffix', 'ec_network_link_page_title_suffix' );

/**
 * Footer credit shown on every Link Page.
 *
 * @return string
 */
function ec_network_link_page_footer_html() {
	return '<a href="https://extrachill.com/power/?utm_source=linkpage&amp;utm_medium=footer&amp;utm_campaign=power" rel="noopener">Powered by Extra Chill</a>';
}
add_filter( 'ec_link_page_footer_html', 'ec_network_link_page_footer_html' );

/**
 * Network click-tracking endpoint (extrachill-api analytics).
 *
 * Same URL the artist owner projection supplied, so behaviour is unchanged
 * for artist pages and every other owner gets tracking for free.
 *
 * @param string $url Existing endpoint.
 * @return string
 */
function ec_network_link_page_click_tracking_url( $url ) {
	if ( '' !== (string) $url ) {
		return $url;
	}
	// Post the beacon to the site that serves the page. Telemetry
	// validation only accepts a source host belonging to the site that
	// handles the request, so extrachill.link pages post to extrachill.link
	// itself (its own REST API).
	return 'https://extrachill.link/wp-json/extrachill/v1/analytics/click';
}
add_filter( 'ec_link_page_click_tracking_url', 'ec_network_link_page_click_tracking_url' );

/** Network Google Tag Manager container, head snippet. */
function ec_network_link_page_gtm_head() {
	$id = (string) EC_LINK_PAGES_GTM_CONTAINER_ID;
	if ( ! preg_match( '/^GTM-[A-Z0-9]+$/', $id ) ) {
		return;
	}
	// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Link Pages render an isolated minimal head.
	echo "<!-- Google Tag Manager --><script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . esc_js( $id ) . "');</script><!-- End Google Tag Manager -->";
}
add_action( 'ec_link_page_public_head', 'ec_network_link_page_gtm_head' );

/** Network Google Tag Manager container, no-script fallback. */
function ec_network_link_page_gtm_body() {
	$id = (string) EC_LINK_PAGES_GTM_CONTAINER_ID;
	if ( ! preg_match( '/^GTM-[A-Z0-9]+$/', $id ) ) {
		return;
	}
	echo '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . esc_attr( $id ) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>';
}
add_action( 'ec_link_page_public_body_open', 'ec_network_link_page_gtm_body' );

/**
 * Resolve the artist profile ID behind a Link Page owner reference.
 *
 * @param string $owner_reference Normalized owner reference.
 * @return int Artist profile ID, or 0 when the owner is not an artist.
 */
function ec_network_link_page_artist_owner_id( $owner_reference ) {
	if ( ! function_exists( 'ec_parse_link_page_owner_reference' ) ) {
		return 0;
	}
	$owner = ec_parse_link_page_owner_reference( (string) $owner_reference );
	if ( is_wp_error( $owner ) || 'post' !== $owner['kind'] || 'artist_profile' !== $owner['subtype'] || (int) ec_get_blog_id( 'artist' ) !== (int) $owner['blog_id'] ) {
		return 0;
	}
	return (int) $owner['object_id'];
}

/** Base URL of the network REST API on the artist site. */
function ec_network_link_page_artist_api_base() {
	$base = ec_get_site_url( 'artist' );
	return $base ? $base . '/wp-json/extrachill/v1' : '';
}

/**
 * Artist direct-subscriber endpoint for artist-owned Link Pages.
 *
 * @param string $url             Existing endpoint.
 * @param int    $link_page_id    Link Page ID.
 * @param string $owner_reference Owner reference.
 * @return string
 */
function ec_network_link_page_subscribe_url( $url, $link_page_id, $owner_reference ) {
	unset( $link_page_id );
	if ( '' !== (string) $url ) {
		return $url;
	}
	$artist_id = ec_network_link_page_artist_owner_id( $owner_reference );
	$base      = ec_network_link_page_artist_api_base();
	return $artist_id && $base ? $base . '/artists/' . $artist_id . '/subscribe' : '';
}
add_filter( 'ec_link_page_subscribe_url', 'ec_network_link_page_subscribe_url', 20, 3 );

/**
 * Edit-button endpoints for artist-owned Link Pages.
 *
 * @param mixed  $endpoints       Filter input, normalized to an array.
 * @param int    $link_page_id    Link Page ID.
 * @param string $owner_reference Owner reference.
 * @return array
 */
function ec_network_link_page_management_endpoints( $endpoints, $link_page_id, $owner_reference ) {
	unset( $link_page_id );
	if ( is_array( $endpoints ) && ! empty( $endpoints['permissions_url'] ) ) {
		return $endpoints;
	}
	$artist_id = ec_network_link_page_artist_owner_id( $owner_reference );
	$base      = ec_network_link_page_artist_api_base();
	if ( ! $artist_id || ! $base || ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) ) {
		return is_array( $endpoints ) ? $endpoints : array();
	}
	return array(
		'permissions_url'   => $base . '/artists/' . $artist_id . '/permissions',
		'session_url'       => ec_network_link_session_token_url(),
		'handoff_url'       => ec_network_link_session_url( 'ec_link_session_start' ),
		'network_url'       => ec_get_site_url( 'main' ),
		'editor_cookie'     => EC_LINK_EDITOR_HINT_COOKIE,
		'signed_out_cookie' => ec_network_link_signed_out_cookie(),
	);
}
add_filter( 'ec_link_page_management_endpoints', 'ec_network_link_page_management_endpoints', 20, 3 );

/**
 * Send extrachill.link/join to artist signup.
 *
 * The public Link Pages host serves no signup of its own yet
 * (extrachill-link-pages#27), so /join forwards to the artist site's login
 * with the join context. Lives here rather than in an owner plugin so it
 * works on the dedicated Link Pages site, where owner plugins are not active.
 *
 * @param mixed  $route Existing special route.
 * @param string $path  Requested public path.
 * @return mixed
 */
function ec_network_link_page_join_route( $route, $path ) {
	if ( null !== $route || 'join' !== $path ) {
		return $route;
	}
	$artist = ec_get_site_url( 'artist' );
	if ( ! $artist ) {
		return $route;
	}
	return array(
		'url'    => $artist . '/login?from_join=true',
		'status' => 301,
		'safe'   => false,
	);
}
add_filter( 'ec_link_page_public_special_route', 'ec_network_link_page_join_route', 20, 2 );

add_filter( 'ec_link_page_public_host', 'ec_network_link_page_public_host' );

/**
 * The Extra Chill Link Page is served at the public root.
 *
 * @return string
 */
function ec_network_link_page_root_slug() {
	return 'extra-chill';
}
add_filter( 'ec_link_page_root_slug', 'ec_network_link_page_root_slug' );

/**
 * Endpoints for the extrachill.link /edit shell.
 *
 * Each page's owner adapter runs on its canonical owner's site. The bare
 * editor keeps its default destination. The shell reaches the APIs with
 * a short-lived bearer token minted from the local Link Pages session, so no
 * editor call depends on a cross-site loopback.
 *
 * @param mixed $endpoints Existing endpoints.
 * @param int   $link_page_id Resolved page, or 0 for the bare editor.
 * @return mixed
 */
function ec_network_link_page_edit_endpoints( $endpoints, $link_page_id = 0 ) {
	if ( ! empty( $endpoints['configuration_url'] ) ) {
		return $endpoints;
	}
	$owner = $link_page_id && function_exists( 'ec_get_link_page_owner' ) ? ec_get_link_page_owner( $link_page_id ) : null;
	$base  = $link_page_id ? '' : ec_network_link_page_artist_api_base();
	$url   = is_array( $owner )
		? get_rest_url( (int) $owner['blog_id'], 'extrachill/v1/link-pages/editor-configuration' )
		: ( $base ? $base . '/link-pages/editor-configuration' : '' );
	if ( ! $url ) {
		return $endpoints;
	}
	return array(
		'configuration_url' => $url,
		'token_url'         => ec_network_link_session_token_url( true ),
	);
}
add_filter( 'ec_link_page_edit_endpoints', 'ec_network_link_page_edit_endpoints', 10, 2 );

/** Run the read ability where the Link Page's owner provider is loaded. */
function ec_network_link_page_analytics_config( $config, $link_page_id ) {
	if ( ! function_exists( 'ec_get_link_page_owner' ) ) {
		return $config;
	}
	$owner = ec_get_link_page_owner( $link_page_id );
	if ( is_wp_error( $owner ) || empty( $owner['blog_id'] ) || get_current_blog_id() === (int) $owner['blog_id'] ) {
		return $config;
	}
	$config['endpoint'] = get_rest_url( (int) $owner['blog_id'], 'wp-abilities/v1/abilities/extrachill/get-link-page-analytics/run' );
	$config['tokenUrl'] = ec_network_link_session_token_url( true );
	unset( $config['nonce'] );
	return $config;
}
add_filter( 'ec_link_page_analytics_dashboard_config', 'ec_network_link_page_analytics_config', 10, 2 );

/** Point explicit sign-in requests at the network, preserving the page ID. */
function ec_network_link_page_edit_login_url( $url, $link_page_id, $destination = '' ) {
	if ( ! ec_get_site_url( 'link_pages' ) ) {
		return $url;
	}
	$return = add_query_arg( 'ec_link_sso', '1', '' !== $destination ? $destination : trailingslashit( ec_get_site_url( 'link_pages' ) ) . 'edit' );
	if ( ! $destination && $link_page_id ) {
		$return = add_query_arg( 'link_page', $link_page_id, $return );
	}
	return ec_network_link_session_url( 'ec_link_session_start', array(
		'return' => rawurlencode( $return ),
		'login'  => '1',
	) );
}
add_filter( 'ec_link_page_edit_login_url', 'ec_network_link_page_edit_login_url', 10, 3 );

/** Automatically sign in for owner tools, without looping if cookies are rejected. */
function ec_network_link_page_require_edit_session() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation; the SSO validates its own state.
	if ( ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) || ! function_exists( 'ec_is_link_page_edit_request' ) || ( ! ec_is_link_page_edit_request() && ( ! function_exists( 'ec_link_page_tool_id' ) || ! ec_link_page_tool_id() ) ) ) {
		return;
	}
	if ( is_user_logged_in() ) {
		ec_network_link_editor_hint_remember();
		return;
	}
	if ( isset( $_GET['ec_link_sso'] ) ) {
		return;
	}
	$url = function_exists( 'ec_link_page_tool_login_url' ) ? ec_link_page_tool_login_url() : ec_network_link_page_edit_login_url( '', 0 );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $url ) {
		nocache_headers();
		wp_safe_redirect( add_query_arg( 'auto', '1', $url ) );
		exit;
	}
}
add_action( 'template_redirect', 'ec_network_link_page_require_edit_session', 6 );

/** Send the Link Pages theme header's login link through the same SSO. */
function ec_network_link_page_header_login_url( $url ) {
	return ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) ? ec_network_link_page_edit_login_url( $url, 0 ) : $url;
}
add_filter( 'ec_users_avatar_menu_login_url', 'ec_network_link_page_header_login_url' );

/**
 * Same-origin endpoint that turns the local Link Pages session into an API token.
 *
 * @param bool $edit Whether the token is for a whole /edit session.
 * @return string
 */
function ec_network_link_session_token_url( bool $edit = false ): string {
	$args = array( 'action' => 'ec_link_session_token' );
	if ( $edit ) {
		$args['purpose'] = 'edit';
	}
	return add_query_arg( $args, admin_url( 'admin-ajax.php' ) );
}

/**
 * Seconds a minted token lives.
 *
 * @param bool $edit Whether the token is for a whole /edit session.
 * @return int 0 keeps the wp-native default.
 */
function ec_network_link_session_token_ttl( bool $edit ): int {
	if ( ! $edit ) {
		return 0;
	}
	/**
	 * Lifetime in seconds of tokens minted for the extrachill.link editor.
	 * The shell refreshes them from the session before they expire.
	 *
	 * @param int $ttl Default two hours.
	 */
	return max( 0, (int) apply_filters( 'ec_link_session_edit_token_ttl', 2 * HOUR_IN_SECONDS ) );
}

/**
 * Mint a short-lived wp-native bearer for the signed-in Link Pages user.
 *
 * The response never reaches another origin: admin-ajax only echoes CORS for
 * the site's own origins, and the required custom header forces a preflight
 * for any cross-origin caller. Cacheable public HTML stays anonymous; only
 * this private, no-store response knows who is signed in.
 */
function ec_network_link_session_token() {
	nocache_headers();
	$user_id = get_current_user_id();
	if ( ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) || '1' !== ( $_SERVER['HTTP_X_EC_LINK_SESSION'] ?? '' ) ) {
		wp_send_json( array(), 400 );
	}
	if ( ! $user_id || (int) wp_validate_auth_cookie( '', 'logged_in' ) !== $user_id ) {
		wp_send_json( array(), 401 );
	}
	if ( ! function_exists( 'wp_native_auth_generate_access_token' ) ) {
		wp_send_json( array(), 503 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only TTL selector.
	$ttl    = ec_network_link_session_token_ttl( 'edit' === ( $_GET['purpose'] ?? '' ) );
	$extend = static function ( $default_ttl ) use ( $ttl ) {
		return $ttl > 0 ? $ttl : $default_ttl;
	};
	add_filter( 'wp_native_auth_access_token_ttl', $extend, 99 );
	try {
		$token = wp_native_auth_generate_access_token( $user_id, wp_generate_uuid4() );
	} finally {
		remove_filter( 'wp_native_auth_access_token_ttl', $extend, 99 );
	}
	if ( ! is_array( $token ) || empty( $token['token'] ) ) {
		wp_send_json( array(), 503 );
	}
	wp_send_json(
		array(
			'token'      => (string) $token['token'],
			'expires_at' => (int) ( $token['expires_at'] ?? 0 ),
		)
	);
}
add_action( 'wp_ajax_ec_link_session_token', 'ec_network_link_session_token' );
add_action( 'wp_ajax_nopriv_ec_link_session_token', 'ec_network_link_session_token' );

/**
 * What a /join visitor can be getting a Link Page for.
 *
 * Extra Chill Link Pages have three owner kinds: artists (artist platform),
 * venues and promoters (Events). Onboarding asks one question from this list
 * (extrachill-users ec_onboarding_join_intents); the first is pre-selected.
 *
 * @param mixed $intents Filter input, normalized to an array.
 * @return array
 */
function ec_network_onboarding_join_intents( $intents ) {
	$intents   = is_array( $intents ) ? $intents : array();
	$intents[] = array(
		'id'    => 'artist',
		'label' => __( 'Me or my act (music, comedy, any performer)', 'extrachill-network' ),
		'roles' => array( 'artist' ),
	);
	$intents[] = array(
		'id'    => 'venue',
		'label' => __( 'A venue I run or book', 'extrachill-network' ),
		'roles' => array( 'professional' ),
	);
	$intents[] = array(
		'id'    => 'promoter',
		'label' => __( 'Shows or a series I promote for other acts', 'extrachill-network' ),
		'roles' => array( 'professional' ),
	);
	return $intents;
}
add_filter( 'ec_onboarding_join_intents', 'ec_network_onboarding_join_intents' );

/**
 * Where a user lands after onboarding from extrachill.link/join.
 *
 * - artist (and legacy role-only answers): edit an existing artist Link Page
 *   on extrachill.link, else create an artist.
 * - venue / promoter: their Link Pages live in the Events workspace, which is
 *   gated by the venue_booking feature tier. Eligible venue members go there;
 *   everyone else, including promoters, requests a Link Page through the
 *   contact form with the topic preselected.
 *
 * Runs wherever onboarding runs (the community site), so it resolves
 * through network-active APIs only.
 *
 * @param string   $redirect_url Default destination.
 * @param int      $user_id      User ID.
 * @param string[] $roles        Roles chosen during onboarding.
 * @param string   $intent       Join intent ID, or '' for legacy role-only onboarding.
 * @return string
 */
function ec_network_onboarding_join_destination( $redirect_url, $user_id, $roles, $intent = '' ) {
	if ( 'venue' === $intent || 'promoter' === $intent ) {
		// Venue and promoter Link Pages live in the Events workspace, gated by
		// the venue_booking feature tier. Eligible venue members go straight to
		// the workspace; everyone else, including promoters, requests a Link Page.
		if ( 'venue' === $intent && function_exists( 'ec_feature_available' ) && ec_feature_available( 'venue_booking', (int) $user_id ) ) {
			$events = ec_get_site_url( 'events' );
			if ( $events ) {
				return $events . '/venue-settings#tab-link-page';
			}
		}
		$subject = 'venue' === $intent ? 'venue-link-page' : 'promoter-link-page';
		return add_query_arg( 'subject', $subject, ec_get_site_url( 'main' ) . '/contact-us/' );
	}
	if ( ! array_intersect( array( 'artist', 'professional' ), (array) $roles ) ) {
		return $redirect_url;
	}
	$artist_blog_id = (int) ec_get_blog_id( 'artist' );
	$can_edit_here  = function_exists( 'ec_get_link_page_id_for_owner' ) && function_exists( 'ec_get_link_page_tool_url' ) && function_exists( 'ec_get_link_page_edit_endpoints' )
		&& '' !== ( ec_get_link_page_edit_endpoints()['configuration_url'] ?? '' );
	if ( $can_edit_here && $artist_blog_id && function_exists( 'ec_get_artists_for_user' ) ) {
		foreach ( (array) ec_get_artists_for_user( (int) $user_id ) as $artist_id ) {
			$link_page_id = ec_get_link_page_id_for_owner( 'post:' . $artist_blog_id . ':artist_profile:' . (int) $artist_id );
			if ( ! is_wp_error( $link_page_id ) && (int) $link_page_id > 0 ) {
				$url = ec_get_link_page_tool_url( (int) $link_page_id, 'edit' );
				if ( $url ) {
					return $url;
				}
			}
		}
	}
	$artist_site = ec_get_site_url( 'artist' );
	return $artist_site ? $artist_site . '/create-artist' : $redirect_url;
}
add_filter( 'ec_onboarding_join_destination', 'ec_network_onboarding_join_destination', 10, 4 );
