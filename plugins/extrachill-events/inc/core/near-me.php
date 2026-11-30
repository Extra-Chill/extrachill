<?php
/**
 * Near Me Page
 *
 * Hooks into the /near-me/ page to provide geolocation-based event discovery.
 * Uses browser Geolocation API to detect user location, then the dynamic
 * events-map block fetches nearby venues via REST and the calendar block
 * syncs automatically via geo-sync.
 *
 * Flow:
 * 1. Page loads: loading spinner; the `extrachill/events` near-me-location
 *    piece asks the browser for its location.
 * 2. Geolocation granted: the store navigates to the server-rendered
 *    `/near-me/?lat=&lng=` URL through the Interactivity router, which swaps
 *    the detect region and the calendar region; the map recenters on the user.
 * 3. Map fires bounds-changed → calendar geo-sync re-fetches events.
 * 4. User pans/zooms map → everything updates reactively (no page reload)
 * 5. Geolocation denied: city grid fallback.
 *
 * The map viewport IS the radius. Zooming in/out controls which venues
 * and events are visible. No separate radius control needed.
 *
 * @package ExtraChillEvents
 * @since 0.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interactivity-calendar-router.php';

/**
 * Check if the current page is the Near Me page on the events site.
 *
 * @return bool
 */
function extrachill_events_is_near_me_page(): bool {
	if ( ! is_page( 'near-me' ) ) {
		return false;
	}

	$events_blog_id = ec_get_blog_id( 'events' );
	return (int) get_current_blog_id() === $events_blog_id;
}

/**
 * Get sanitized geo params from the URL.
 *
 * Used for direct-link support: ?lat=X&lng=Y still works for shareable URLs.
 *
 * @return array{lat: float|null, lng: float|null}
 */
function extrachill_events_get_geo_params(): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only geo params from a public, shareable URL (no state change); values are sanitized with floatval() and range-validated below.
	$lat = isset( $_GET['lat'] ) ? floatval( wp_unslash( $_GET['lat'] ) ) : null;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only geo params from a public, shareable URL (no state change); values are sanitized with floatval() and range-validated below.
	$lng = isset( $_GET['lng'] ) ? floatval( wp_unslash( $_GET['lng'] ) ) : null;

	// Validate coordinates.
	if ( null !== $lat && ( $lat < -90 || $lat > 90 ) ) {
		$lat = null;
	}
	if ( null !== $lng && ( $lng < -180 || $lng > 180 ) ) {
		$lng = null;
	}

	return array(
		'lat' => $lat,
		'lng' => $lng,
	);
}

// --- SEO ---

/**
 * Custom title for the Near Me page.
 *
 * @hook document_title_parts
 */
function extrachill_events_near_me_title( array $title_parts ): array {
	if ( ! extrachill_events_is_near_me_page() ) {
		return $title_parts;
	}

	$title_parts['title'] = 'Live Music Near Me — Find Concerts & Shows Tonight';

	return $title_parts;
}
add_filter( 'document_title_parts', 'extrachill_events_near_me_title', 1000 );

/**
 * Provide meta description for the Near Me page via extrachill-seo filter.
 *
 * @hook extrachill_seo_meta_description
 * @param string $description Default description from extrachill-seo.
 * @return string Near Me description or pass-through.
 */
function extrachill_events_near_me_description( string $description ): string {
	if ( ! extrachill_events_is_near_me_page() ) {
		return $description;
	}

	return 'Find live music near you tonight. Discover concerts, shows, and events at venues near your location. Browse by city or let us detect where you are.';
}
add_filter( 'extrachill_seo_meta_description', 'extrachill_events_near_me_description' );

// --- Geolocation ---

/**
 * Enqueue the Near Me styles.
 *
 * Geolocation behavior is the `extrachill/events` near-me-location piece,
 * enqueued by extrachill_events_near_me_content() with the markup it drives.
 *
 * @hook wp_enqueue_scripts
 */
function extrachill_events_near_me_scripts() {
	if ( ! extrachill_events_is_near_me_page() ) {
		return;
	}

	wp_enqueue_style(
		'extrachill-events-near-me',
		EXTRACHILL_EVENTS_PLUGIN_URL . 'assets/css/near-me.css',
		array(),
		EXTRACHILL_EVENTS_VERSION
	);
}
add_action( 'wp_enqueue_scripts', 'extrachill_events_near_me_scripts' );

/**
 * Server state of the Near Me location UI (`state.nearMe`).
 *
 * The first paint is rendered from this state; the store mutates it as the
 * browser location resolves.
 *
 * @param bool $has_location       Whether the URL carries coordinates.
 * @param bool $has_account_market Whether the account market scopes results.
 * @return array<string, mixed> State.
 */
function extrachill_events_near_me_state( bool $has_location, bool $has_account_market ): array {
	/**
	 * Milliseconds to wait for scoped results before offering the city grid.
	 *
	 * @param int $timeout_ms Timeout in milliseconds.
	 */
	$timeout_ms = (int) apply_filters( 'extrachill_events_near_me_scoped_results_timeout_ms', 10000 );

	return array(
		'hasLocation'      => $has_location,
		'hasAccountMarket' => $has_account_market,
		'pageUrl'          => (string) get_permalink(),
		'timeoutMs'        => $timeout_ms > 0 ? $timeout_ms : 10000,
		'pending'          => ! ( $has_location || $has_account_market ),
		'detectDisplay'    => $has_location ? 'none' : null,
		'loadingDisplay'   => $has_location ? 'none' : 'flex',
		'spinnerDisplay'   => null,
		'citiesDisplay'    => $has_location ? 'none' : 'block',
		'status'           => __( 'Detecting your location...', 'extrachill-events' ),
		'retryUrl'         => '',
		'messages'         => array(
			'found'    => __( 'Found you! Loading nearby events...', 'extrachill-events' ),
			'area'     => __( 'Loading events for that area...', 'extrachill-events' ),
			'fallback' => __( "We couldn't determine your location. Choose a city or search an area.", 'extrachill-events' ),
			'timeout'  => __( "We found you, but couldn't load nearby shows. Pick a city below or try again.", 'extrachill-events' ),
		),
	);
}

// --- Map Block Filters ---

/**
 * Set map center to user location on the Near Me page.
 *
 * Only applies when URL has geo params (direct link / shareable URL).
 * On first visit without params, the map starts empty and JS centers it
 * after geolocation resolves.
 *
 * @hook data_machine_events_map_center
 */
function extrachill_events_near_me_map_center( $center, array $context ) {
	unset( $context );
	if ( ! extrachill_events_is_near_me_page() ) {
		return $center;
	}

	$geo = extrachill_events_get_geo_params();

	if ( null !== $geo['lat'] && null !== $geo['lng'] ) {
		return array(
			'lat' => $geo['lat'],
			'lon' => $geo['lng'],
		);
	}

	return $center;
}
add_filter( 'data_machine_events_map_center', 'extrachill_events_near_me_map_center', 10, 2 );

/**
 * Pass user location to the map block for the blue dot marker.
 *
 * Only applies when URL has geo params.
 *
 * @hook data_machine_events_map_user_location
 */
function extrachill_events_near_me_user_location( $user_location, array $context ) {
	unset( $context );
	if ( ! extrachill_events_is_near_me_page() ) {
		return $user_location;
	}

	$geo = extrachill_events_get_geo_params();

	if ( null !== $geo['lat'] && null !== $geo['lng'] ) {
		return array(
			'lat' => $geo['lat'],
			'lon' => $geo['lng'],
		);
	}

	return $user_location;
}
add_filter( 'data_machine_events_map_user_location', 'extrachill_events_near_me_user_location', 10, 2 );

/**
 * Enable location search input on the EventsMap block for the Near Me page.
 *
 * The location search is a data-machine-events block feature (block attribute).
 * We just enable it here for the near-me context.
 *
 * @hook data_machine_events_map_show_location_search
 */
function extrachill_events_near_me_location_search( bool $show, array $context ): bool {
	unset( $context );
	if ( extrachill_events_is_near_me_page() ) {
		return true;
	}
	return $show;
}
add_filter( 'data_machine_events_map_show_location_search', 'extrachill_events_near_me_location_search', 10, 2 );

// --- Content: Loading State + City Grid Fallback ---

/**
 * Inject loading state, city grid fallback, and block wrapper.
 *
 * The blocks always render (map in dynamic mode starts empty, calendar
 * starts with all events). When geolocation resolves, the store navigates
 * to the scoped URL, whose server render hides the detect UI and scopes the
 * calendar.
 *
 * When URL already has geo params (shareable link), the detect UI is hidden
 * and blocks render with server-side data immediately.
 *
 * @hook the_content
 */
function extrachill_events_near_me_content( string $content ): string {
	if ( ! extrachill_events_is_near_me_page() ) {
		return $content;
	}

	$geo                = extrachill_events_get_geo_params();
	$has_location       = null !== $geo['lat'] && null !== $geo['lng'];
	$account_market     = extrachill_events_is_exploring_all_markets() ? null : extrachill_events_get_account_market();
	$has_account_market = null !== $account_market && null !== $account_market['lat'] && null !== $account_market['lon'];
	$state              = extrachill_events_near_me_state( $has_location, $has_account_market );

	extrachill_events_calendar_router_enqueue();
	extrachill_events_interactivity_enqueue(
		'near-me-location',
		array( array( 'id' => extrachill_events_interactivity_module_id( 'calendar-router' ) ) )
	);
	if ( function_exists( 'wp_interactivity_state' ) ) {
		wp_interactivity_state( EXTRACHILL_EVENTS_STORE, array( 'nearMe' => $state ) );
	}

	ob_start();
	extrachill_events_render_account_market_context();
	$html = (string) ob_get_clean();

	// Router region: the store navigates to the server-rendered ?lat=&lng=
	// URL, which swaps this region and the calendar region.
	$region = sprintf(
		'<div class="near-me-location" data-wp-interactive="%1$s" data-wp-router-region="extrachill-events/near-me" data-wp-init="callbacks.initNearMe">',
		esc_attr( EXTRACHILL_EVENTS_STORE )
	);

	// Detection UI — hidden when URL already has location.
	$region .= '<div class="near-me-detect" data-wp-style--display="state.nearMe.detectDisplay">';
	$region .= '<div class="near-me-loading" role="status" aria-live="polite" data-wp-style--display="state.nearMe.loadingDisplay">';
	$region .= '<div class="near-me-spinner" aria-hidden="true" data-wp-style--display="state.nearMe.spinnerDisplay"></div>';
	$region .= '<p class="near-me-status" data-wp-text="state.nearMe.status">' . esc_html( $state['status'] ) . '</p>';
	// The scoped URL renders nearby results server-side, so retrying is a
	// plain link to it. Hidden until scoped results time out.
	$region .= '<a class="near-me-retry" hidden data-wp-bind--hidden="!state.nearMe.retryUrl" data-wp-bind--href="state.nearMe.retryUrl">' . esc_html__( 'Try again', 'extrachill-events' ) . '</a>';
	$region .= '</div>';
	$region .= '</div>';

	// City browsing remains available while browser location is unresolved.
	// Uses the same upcoming-count source and ordering as the events home
	// "Active scenes" block (inc/home/location-badges.php): the
	// extrachill/events-upcoming-counts ability and its inventory cache.
	// The render path runs on the events site, so the owning ability is
	// called directly instead of dispatching an internal REST request at
	// itself; /extrachill/v1/events/upcoming-counts remains the HTTP surface
	// for external consumers and mirrors this exact ability call.
	$ability = wp_get_ability( 'extrachill/events-upcoming-counts' );
	$results = $ability
		? $ability->execute( array( 'taxonomy' => 'location' ) )
		: new WP_Error(
			'ability_unavailable',
			__( 'extrachill/events-upcoming-counts ability is not available.', 'extrachill-events' )
		);

	$locations = is_wp_error( $results )
		? array()
		: extrachill_events_near_me_city_rows( (array) $results );

	if ( ! empty( $locations ) ) {
		$region .= '<div class="near-me-cities" data-wp-style--display="state.nearMe.citiesDisplay">';
		$region .= '<h2>' . esc_html__( 'Browse by City', 'extrachill-events' ) . '</h2>';
		$region .= '<div class="near-me-city-grid">';

		foreach ( $locations as $location ) {
			$region .= sprintf(
				'<a href="%s" class="near-me-city-card"><span class="near-me-city-name">%s</span><span class="near-me-city-count">%d events</span></a>',
				esc_url( $location['url'] ),
				esc_html( $location['name'] ),
				$location['count']
			);
		}

		$region .= '</div>';
		$region .= '</div>';
	}

	$region .= '</div>';
	$html   .= extrachill_events_interactivity_render( $region );

	// Noscript fallback — show city discovery but never the unscoped calendar.
	$html .= '<noscript><style>.near-me-loading{display:none!important}.near-me-cities{display:block!important}</style></noscript>';

	// Keep the map's area search available, but conceal an unscoped calendar.
	// The calendar block inside is the `extrachill-events/calendar` region.
	$results_class = $state['pending'] ? 'near-me-results is-location-pending' : 'near-me-results';
	$html         .= '<div class="' . esc_attr( $results_class ) . '">' . $content . '</div>';

	return $html;
}
add_filter( 'the_content', 'extrachill_events_near_me_content' );

// --- Secondary Header ---

/**
 * Add Near Me link to secondary header.
 *
 * @hook extrachill_secondary_header_items
 */
function extrachill_events_near_me_header_item( array $items ): array {
	$events_blog_id = ec_get_blog_id( 'events' );
	if ( (int) get_current_blog_id() !== $events_blog_id ) {
		return $items;
	}

	$items[] = array(
		'url'      => home_url( '/near-me' ),
		'label'    => __( 'Near Me', 'extrachill-events' ),
		'priority' => 5,
	);
	return $items;
}
add_filter( 'extrachill_secondary_header_items', 'extrachill_events_near_me_header_item' );
