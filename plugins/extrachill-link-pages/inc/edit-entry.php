<?php
/**
 * Owner-neutral editing entry on the public Link Page host (/edit).
 *
 * The shell requires a local WordPress session (the theme header reflects it)
 * and reaches the owner's API with a short-lived bearer token from the host's
 * same-origin `token_url`. Owner adapters answer which pages a user may edit
 * through `ec_link_page_editor_configuration`.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Host-supplied endpoints for the /edit shell.
 *
 * @return array{configuration_url:string,token_url:string}
 */
function ec_get_link_page_edit_endpoints() {
	/**
	 * Endpoints for the /edit shell. With no configuration_url, /edit
	 * reports that editing is unavailable.
	 *
	 * Callbacks should return an array; any other value is discarded.
	 *
	 * @param array|mixed $endpoints `configuration_url` (GET with a bearer
	 *                               token, returns the editor configuration)
	 *                               and `token_url` (same-origin GET that
	 *                               returns {token, expires_at} for the
	 *                               signed-in user).
	 * @param int         $link_page_id Link Page being edited, 0 when none.
	 */
	$endpoints = apply_filters( 'ec_link_page_edit_endpoints', array(), ec_link_page_tool_id() );
	$endpoints = is_array( $endpoints ) ? $endpoints : array();
	$clean     = static function ( $key ) use ( $endpoints ) {
		return esc_url_raw( (string) ( $endpoints[ $key ] ?? '' ), array( 'https', 'http' ) );
	};
	return array(
		'configuration_url' => $clean( 'configuration_url' ),
		'token_url'         => $clean( 'token_url' ),
	);
}

/** Whether the current request is the /edit shell. */
function ec_is_link_page_edit_request() {
	return ! empty( $GLOBALS['ec_link_page_edit_request'] );
}

/** ID selected by the private route, never by its query string. */
function ec_link_page_tool_id() {
	return (int) ( $GLOBALS['ec_link_page_tool_route']['link_page_id'] ?? 0 );
}

/** Sign-in URL for either shell, preserving its resolved destination. */
function ec_link_page_tool_login_url() {
	$id   = ec_link_page_tool_id();
	$tool = $GLOBALS['ec_link_page_tool_route']['tool'] ?? 'edit';
	$url  = $id ? ec_get_link_page_tool_url( $id, $tool ) : ec_link_page_public_base_url() . 'edit';
	return apply_filters( 'ec_link_page_edit_login_url', wp_login_url( $url ), $id, $url );
}

/** Redirect to the local login when no network session adapter takes over. */
function ec_link_page_tool_require_login() {
	if ( ( ! ec_link_page_tool_id() && ! ec_is_link_page_edit_request() ) || is_user_logged_in() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The session adapter has already attempted this return.
	if ( isset( $_GET['ec_link_sso'] ) ) {
		return;
	}
	ec_link_page_public_redirect( ec_link_page_tool_login_url(), 302, true );
}
add_action( 'template_redirect', 'ec_link_page_tool_require_login', 7 );

/**
 * Build the editor configuration for the current user.
 *
 * Owner adapters answer `ec_link_page_editor_configuration`; they may list
 * `scripts` (adapter bundles to load, in order) for hosts that are not the
 * owner's own site. `apiRoot` is the REST root that serves the adapter's
 * calls: the site answering this request.
 *
 * @param mixed $input Ability input: optional `link_page_id`.
 * @return array
 */
function ec_get_link_page_editor_configuration_for_user( $input ) {
	$link_page_id  = is_array( $input ) ? absint( $input['link_page_id'] ?? 0 ) : 0;
	$configuration = apply_filters( 'ec_link_page_editor_configuration', null, array( 'link_page_id' => $link_page_id ), null );
	if ( ! is_array( $configuration ) || empty( $configuration['adapter'] ) || empty( $configuration['identities'] ) ) {
		return array( 'available' => false );
	}
	$scripts = array();
	foreach ( (array) ( $configuration['scripts'] ?? array() ) as $script ) {
		$src = is_array( $script ) ? esc_url_raw( (string) ( $script['src'] ?? '' ), array( 'https', 'http' ) ) : '';
		if ( '' !== $src ) {
			$scripts[] = array( 'src' => $src );
		}
	}
	$configuration['scripts']   = $scripts;
	$configuration['apiRoot']   = esc_url_raw( rest_url() );
	$configuration['available'] = true;
	return $configuration;
}

/** Advertise the layout controls only to eligible viewers in either editor mount. */
function ec_link_page_layout_editor_configuration( $configuration ) {
	if ( ! is_array( $configuration ) ) {
		return $configuration;
	}
	unset( $configuration['pageLayout'], $configuration['sourceSections'] );
	// One-switch sections (such as Upcoming Shows) are free for every owner.
	$toggles = function_exists( 'ec_link_page_toggle_sources' ) ? array_map( 'ec_link_page_section_source_editor_descriptor', ec_link_page_toggle_sources() ) : array();
	if ( $toggles ) {
		$configuration['sourceSections'] = $toggles;
	}
	if ( ec_link_page_tabs_available() ) {
		$configuration['pageLayout'] = array(
			'presets' => array_map( static fn( $preset ) => $preset['label'], ec_link_page_tab_presets() ),
			'sources' => array_map( 'ec_link_page_section_source_editor_descriptor', ec_link_page_feed_sources() ),
		);
	}
	return $configuration;
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'ec_link_page_editor_configuration', 'ec_link_page_layout_editor_configuration', PHP_INT_MAX );
}

/** Register the editor configuration ability. */
function ec_register_link_page_editor_configuration_ability() {
	wp_register_ability(
		'extrachill/get-link-page-editor-configuration',
		array(
			'label'               => 'Get Link Page editor configuration',
			'description'         => 'Return the Link Page editor configuration (owner adapter, editable identities, adapter scripts) for the current user.',
			'category'            => 'site',
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'link_page_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
			'execute_callback'    => 'ec_get_link_page_editor_configuration_for_user',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}
add_action( 'wp_abilities_api_init', 'ec_register_link_page_editor_configuration_ability' );

/** Enqueue the /edit shell assets. */
function ec_enqueue_link_page_edit_shell() {
	if ( ! is_user_logged_in() || ! ec_enqueue_link_page_editor() ) {
		return false;
	}
	wp_enqueue_script( 'wp-api-fetch' );
	$path = 'assets/js/link-page-edit-shell.js';
	$file = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . $path;
	wp_enqueue_script( 'extrachill-link-page-edit-shell', plugins_url( $path, EXTRACHILL_LINK_PAGES_PLUGIN_FILE ), array( 'wp-api-fetch', 'extrachill-link-page-editor-view-script' ), file_exists( $file ) ? (string) filemtime( $file ) : EXTRACHILL_LINK_PAGES_VERSION, true );
	$endpoints = ec_get_link_page_edit_endpoints();
	wp_add_inline_script(
		'extrachill-link-page-edit-shell',
		'window.ecLinkPageEditShell = ' . wp_json_encode(
			array(
				'configurationUrl' => $endpoints['configuration_url'],
				'tokenUrl'         => $endpoints['token_url'],
				'joinUrl'          => ec_link_page_public_base_url() . 'join/',
				'linkPageId'       => ec_link_page_tool_id(),
			)
		) . ';',
		'before'
	);
	return true;
}

/**
 * Title for the /edit shell.
 *
 * @param string $title Existing title.
 * @return string
 */
function ec_link_page_edit_document_title( $title ) {
	if ( 'analytics' === ( $GLOBALS['ec_link_page_tool_route']['tool'] ?? '' ) ) {
		return 'Link Page Analytics';
	}
	return ec_is_link_page_edit_request() ? 'Edit your link page' : $title;
}

/**
 * Keep the /edit shell out of search results.
 *
 * @param array $robots Robots directives.
 * @return array
 */
function ec_link_page_edit_robots( $robots ) {
	if ( ec_is_link_page_edit_request() || ec_link_page_tool_id() ) {
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
	}
	return $robots;
}

/**
 * Let analytics record pageviews of the /edit shell on the public host.
 *
 * The host is a custom domain, where route views are off by default; without
 * this the editor screen is invisible in analytics (#1445).
 *
 * @param bool $allowed Whether the route view is tracked.
 * @return bool
 */
function ec_link_page_edit_allow_route_view( $allowed ) {
	return ec_is_link_page_edit_request() ? true : (bool) $allowed;
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'extrachill_analytics_custom_host_route_view_allowed', 'ec_link_page_edit_allow_route_view' );
	add_filter( 'pre_get_document_title', 'ec_link_page_edit_document_title', 20 );
	add_filter( 'wp_robots', 'ec_link_page_edit_robots' );
}
