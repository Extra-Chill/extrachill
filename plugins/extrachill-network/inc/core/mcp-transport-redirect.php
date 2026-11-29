<?php
/**
 * Advertise MCP on public sites and route main-site transport requests to auth.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Run before the Link Pages resolver (5) and WordPress canonical redirects (10).
add_action( 'template_redirect', 'ec_serve_mcp_server_card', 0 );
add_action( 'template_redirect', 'ec_redirect_mcp_transport_to_auth', 0 );
add_filter( 'wp_headers', 'ec_add_mcp_link_header' );
add_filter( 'wp_native_auth_oauth_protected_resource_metadata', 'ec_use_auth_as_oauth_authorization_server' );

/**
 * Whether the current site publishes MCP discovery information.
 *
 * @return bool
 */
function ec_is_mcp_discovery_site(): bool {
	return in_array( ec_get_blog_slug_by_id( get_current_blog_id() ), array( 'main', 'link_pages' ), true );
}

/**
 * Resolve the main site's MCP connection guide and friendly transport alias.
 *
 * @return string|null Landing URL, or null when main is not configured.
 */
function ec_get_mcp_landing_url(): ?string {
	$main_url = ec_get_site_url( 'main' );
	return $main_url ? untrailingslashit( $main_url ) . '/mcp/' : null;
}

/**
 * Resolve the MCP transport endpoint on auth.
 *
 * @param string $auth_url Auth site URL.
 * @return string
 */
function ec_get_mcp_auth_endpoint( string $auth_url ): string {
	return untrailingslashit( $auth_url ) . '/wp-json/extrachill-mcp/v1/mcp';
}

/**
 * Build the same server card for both discovery URLs on either public site.
 *
 * @param string $request_uri Request URI, including any query string.
 * @param string $method      HTTP request method.
 * @return array<string, mixed>|null Server card, or null for unrelated requests.
 */
function ec_get_mcp_server_card( string $request_uri, string $method ): ?array {
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || ! ec_is_mcp_discovery_site() ) {
		return null;
	}

	$path = wp_parse_url( $request_uri, PHP_URL_PATH );
	if ( ! in_array( $path, array( '/.well-known/mcp', '/.well-known/mcp.json' ), true ) ) {
		return null;
	}

	$auth_url    = ec_get_site_url( 'auth' );
	$landing_url = ec_get_mcp_landing_url();
	if ( ! $auth_url || ! $landing_url ) {
		return null;
	}

	return array(
		'name'           => 'Extra Chill',
		'description'    => 'Access Extra Chill artist profiles, link pages, events, community, shop, and newsletter via the extrachill-ability-search and extrachill-ability-call MCP tools.',
		'endpoint'       => ec_get_mcp_auth_endpoint( $auth_url ),
		'endpoint_alias' => $landing_url,
		'transport'      => 'streamable-http',
		'authorization'  => array(
			'protected_resource_metadata' => untrailingslashit( $auth_url ) . '/.well-known/oauth-protected-resource',
			'dynamic_client_registration' => true,
			'grant_types_supported'       => array( 'urn:ietf:params:oauth:grant-type:device_code' ),
		),
		'documentation'  => $landing_url,
	);
}

/**
 * Serve discovery JSON before canonical or Link Pages redirects can run.
 *
 * @return void
 */
function ec_serve_mcp_server_card(): void {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used for exact method comparisons.
	$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used for exact path comparisons, never emitted.
	$card = ec_get_mcp_server_card( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), $method );
	if ( null === $card ) {
		return;
	}

	if ( 'HEAD' === $method ) {
		// Match wp_send_json() headers without writing the card body.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
			status_header( 200 );
		}
		exit;
	}

	wp_send_json( $card, 200 );
}

/**
 * Advertise the connection guide in front-end responses, including HEAD.
 *
 * @param array<string, string> $headers Response headers.
 * @return array<string, string>
 */
function ec_add_mcp_link_header( array $headers ): array {
	if ( ! ec_is_mcp_discovery_site() ) {
		return $headers;
	}

	$landing_url = ec_get_mcp_landing_url();
	if ( $landing_url ) {
		$link            = sprintf( '<%s>; rel="mcp"', esc_url_raw( $landing_url ) );
		$headers['Link'] = empty( $headers['Link'] ) ? $link : $headers['Link'] . ', ' . $link;
	}

	return $headers;
}

/**
 * Redirect MCP transport requests to the auth site's MCP endpoint.
 *
 * @return void
 */
function ec_redirect_mcp_transport_to_auth() {
	$main_blog_id = ec_get_blog_id( 'main' );
	if ( null === $main_blog_id || (int) get_current_blog_id() !== (int) $main_blog_id ) {
		return;
	}

	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}

	$request_uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	$target      = ec_get_mcp_transport_redirect_url(
		$request_uri,
		$_SERVER['REQUEST_METHOD'] ?? 'GET',
		$_SERVER['HTTP_ACCEPT'] ?? ''
	);
	if ( ! $target ) {
		return;
	}

	wp_safe_redirect( $target, 307 );
	exit;
}

/**
 * Resolve a main-site MCP transport request to its auth endpoint URL.
 *
 * @param string $request_uri Request URI, including any query string.
 * @param string $method      HTTP request method.
 * @param string $accept      HTTP Accept header.
 * @return string|null Redirect target, or null when this is not MCP transport.
 */
function ec_get_mcp_transport_redirect_url( $request_uri, $method, $accept ) {
	$path = wp_parse_url( $request_uri, PHP_URL_PATH );
	if ( ! is_string( $path ) || ! in_array( $path, array( '/mcp', '/mcp/' ), true ) ) {
		return null;
	}

	$method       = strtoupper( (string) $method );
	$is_transport = in_array( $method, array( 'POST', 'DELETE' ), true )
		|| ( 'GET' === $method && false !== stripos( (string) $accept, 'text/event-stream' ) );
	if ( ! $is_transport ) {
		return null;
	}

	$auth_url = ec_get_site_url( 'auth' );
	if ( ! $auth_url ) {
		return null;
	}

	$query  = wp_parse_url( $request_uri, PHP_URL_QUERY );
	$target = ec_get_mcp_auth_endpoint( $auth_url );
	return is_string( $query ) && '' !== $query ? $target . '?' . $query : $target;
}

/**
 * Advertise auth as the only OAuth authorization server on every site.
 *
 * Auth issues every token the network uses, and bearer auth accepts those
 * tokens on every site. `resource` keeps naming the site that serves the
 * document: RFC 9728 section 3.3 requires clients to reject a document
 * whose `resource` differs from the URL it was fetched from.
 *
 * @param array<string, mixed> $metadata RFC 9728 protected-resource metadata.
 * @return array<string, mixed>
 */
function ec_use_auth_as_oauth_authorization_server( $metadata ) {
	$auth_url = ec_get_site_url( 'auth' );
	if ( ! is_array( $metadata ) || ! $auth_url ) {
		return $metadata;
	}

	$metadata['authorization_servers'] = array( untrailingslashit( $auth_url ) );
	return $metadata;
}
