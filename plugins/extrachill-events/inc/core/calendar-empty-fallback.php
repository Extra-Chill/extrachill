<?php
/**
 * Empty taxonomy archive fallbacks for the events calendar (extrachill#2296).
 *
 * About 7% of initial archive landings render zero events and dead-end the
 * visitor. data-machine-events exposes a generic hook that fires when the
 * calendar renders an empty result:
 *
 *     apply_filters( 'data_machine_events_calendar_empty_fallback',
 *         array( 'html' => '', 'count' => 0 ),
 *         array( 'archive_context' => [...], 'query_args' => [...], 'scope' => '...' ) );
 *
 * This module answers it for three archive types, using only existing data
 * primitives and existing signup surfaces:
 *
 *   - venue:    "No upcoming shows at {venue}.", nearby upcoming shows (geo
 *               radius via Geo_Query when the venue has coordinates, else the
 *               venue's location term), past shows at the venue, and a link
 *               to the venue show-updates signup already in the header.
 *   - artist:   past shows, plus same-genre upcoming shows in the city of the
 *               artist's most recent show. No notify/follow surface: artists
 *               are not a registered entity subscription.
 *   - location: nearest cities with upcoming shows (canonical upcoming-count
 *               rows) and the existing archive Local Scene digest prompt.
 *
 * `count` is the number of events/locations shown, which data-machine-events
 * reports as `fallback_count` in calendar analytics. When data-machine-events
 * does not fire the hook yet, nothing here runs.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_EVENTS_FALLBACK_LIMIT        = 6;
const EXTRACHILL_EVENTS_FALLBACK_GEO_RADIUS   = 25;
const EXTRACHILL_EVENTS_FALLBACK_GEO_VENUES   = 8;
const EXTRACHILL_EVENTS_FALLBACK_GENRE_SAMPLE = 30;

/**
 * Answer the calendar's empty-result fallback for taxonomy archives.
 *
 * @hook data_machine_events_calendar_empty_fallback
 * @param mixed $fallback Fallback so far: array{html:string,count:int}.
 * @param mixed $context  Render context: archive_context, query_args, scope.
 * @return array{html:string,count:int}
 */
function extrachill_events_calendar_empty_fallback( $fallback, $context = array() ): array {
	$fallback = is_array( $fallback ) ? $fallback : array();
	$fallback = array(
		'html'  => (string) ( $fallback['html'] ?? '' ),
		'count' => max( 0, (int) ( $fallback['count'] ?? 0 ) ),
	);
	if ( '' !== $fallback['html'] || ! is_array( $context ) || extrachill_events_calendar_fallback_is_narrowed( $context ) ) {
		return $fallback;
	}

	$archive  = is_array( $context['archive_context'] ?? null ) ? $context['archive_context'] : array();
	$taxonomy = (string) ( $archive['taxonomy'] ?? '' );
	$term_id  = absint( $archive['term_id'] ?? 0 );
	if ( $term_id < 1 || ! in_array( $taxonomy, array( 'venue', 'artist', 'location' ), true ) ) {
		return $fallback;
	}

	$term = get_term( $term_id, $taxonomy );
	if ( ! $term instanceof WP_Term ) {
		return $fallback;
	}

	switch ( $taxonomy ) {
		case 'venue':
			$built = extrachill_events_calendar_venue_fallback( $term );
			break;
		case 'artist':
			$built = extrachill_events_calendar_artist_fallback( $term );
			break;
		default:
			$built = extrachill_events_calendar_location_fallback( $term );
	}

	return '' === $built['html'] ? $fallback : $built;
}
add_filter( 'data_machine_events_calendar_empty_fallback', 'extrachill_events_calendar_empty_fallback', 10, 2 );

/**
 * Whether the visitor narrowed the query (search, dates, past scope).
 *
 * "No upcoming shows at X" is only true for the unfiltered archive; a
 * search or date window that misses is a different empty state.
 *
 * @param array $context Render context.
 * @return bool
 */
function extrachill_events_calendar_fallback_is_narrowed( array $context ): bool {
	if ( 'past' === ( $context['scope'] ?? '' ) ) {
		return true;
	}
	$query = is_array( $context['query_args'] ?? null ) ? $context['query_args'] : array();
	foreach ( array( 'search_term', 'event_search', 'date_start', 'date_end' ) as $key ) {
		if ( ! empty( $query[ $key ] ) && is_scalar( $query[ $key ] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Read events for a local term through the data-machine-events primitive.
 *
 * @param string $taxonomy Taxonomy.
 * @param int    $term_id  Term ID.
 * @param string $scope    upcoming|past.
 * @param int    $limit    Max events.
 * @return array<int,array> Hydrated events (event_id, title, permalink, venue_name, date_iso, date_display).
 */
function extrachill_events_calendar_fallback_term_events( string $taxonomy, int $term_id, string $scope, int $limit ): array {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'data-machine-events/events-by-term' ) : null;
	if ( ! $ability || $term_id < 1 ) {
		return array();
	}
	$result = $ability->execute(
		array(
			'taxonomy' => $taxonomy,
			'term_id'  => $term_id,
			'scope'    => $scope,
			'limit'    => $limit,
		)
	);
	if ( ! is_array( $result ) || ! is_array( $result[ $scope ] ?? null ) ) {
		return array();
	}
	return array_values( array_filter( $result[ $scope ], 'is_array' ) );
}

/**
 * First location term attached to any of the given events.
 *
 * @param array $events Hydrated events.
 * @return WP_Term|null
 */
function extrachill_events_calendar_fallback_events_location( array $events ): ?WP_Term {
	foreach ( $events as $event ) {
		$terms = get_the_terms( (int) ( $event['event_id'] ?? 0 ), 'location' );
		if ( is_array( $terms ) && isset( $terms[0] ) ) {
			return $terms[0];
		}
	}
	return null;
}

/**
 * Venue archive fallback.
 *
 * @param WP_Term $venue Venue term.
 * @return array{html:string,count:int}
 */
function extrachill_events_calendar_venue_fallback( WP_Term $venue ): array {
	$past   = extrachill_events_calendar_fallback_term_events( 'venue', (int) $venue->term_id, 'past', EXTRACHILL_EVENTS_FALLBACK_LIMIT );
	$nearby = extrachill_events_calendar_fallback_nearby_venue_events( $venue, $past );

	/* translators: %s: Venue name. */
	$html  = extrachill_events_calendar_fallback_intro( sprintf( __( 'No upcoming shows at %s.', 'extrachill-events' ), $venue->name ) );
	$html .= extrachill_events_calendar_fallback_event_list( $nearby['heading'], $nearby['events'], 'venue_nearby' );
	/* translators: %s: Venue name. */
	$html .= extrachill_events_calendar_fallback_event_list( sprintf( __( 'Past shows at %s', 'extrachill-events' ), $venue->name ), $past, 'venue_past' );

	if ( function_exists( 'extrachill_events_render_venue_show_updates_control' ) ) {
		$html .= sprintf(
			'<p class="ec-button-row"><a class="button-secondary button-small" href="#ec-venue-show-updates" data-ec-track="calendar-fallback-venue-updates">%s</a></p>',
			/* translators: %s: Venue name. */
			esc_html( sprintf( __( 'Get show updates from %s', 'extrachill-events' ), $venue->name ) )
		);
	}

	return array(
		'html'  => extrachill_events_calendar_fallback_wrap( 'venue', $html ),
		'count' => count( $nearby['events'] ) + count( $past ),
	);
}

/**
 * Upcoming shows near a venue: geo radius first, then its location term.
 *
 * @param WP_Term $venue Venue term.
 * @param array   $past  The venue's past events (used to resolve its location).
 * @return array{heading:string,events:array}
 */
function extrachill_events_calendar_fallback_nearby_venue_events( WP_Term $venue, array $past ): array {
	$coords    = function_exists( 'extrachill_events_get_venue_coordinates' ) ? extrachill_events_get_venue_coordinates( (int) $venue->term_id ) : null;
	$geo_class = '\DataMachineEvents\Blocks\Calendar\Geo_Query';
	if ( $coords && class_exists( $geo_class ) ) {
		$venue_ids = array_diff( array_map( 'intval', (array) $geo_class::get_venue_ids_within_radius( (float) $coords['lat'], (float) $coords['lon'], EXTRACHILL_EVENTS_FALLBACK_GEO_RADIUS ) ), array( (int) $venue->term_id ) );
		$events    = array();
		foreach ( array_slice( array_values( $venue_ids ), 0, EXTRACHILL_EVENTS_FALLBACK_GEO_VENUES ) as $venue_id ) {
			$events = array_merge( $events, extrachill_events_calendar_fallback_term_events( 'venue', $venue_id, 'upcoming', 3 ) );
		}
		if ( $events ) {
			usort(
				$events,
				static fn( array $a, array $b ): int => strcmp( (string) ( $a['date_iso'] ?? '' ), (string) ( $b['date_iso'] ?? '' ) )
			);
			return array(
				'heading' => __( 'Upcoming shows nearby', 'extrachill-events' ),
				'events'  => array_slice( $events, 0, EXTRACHILL_EVENTS_FALLBACK_LIMIT ),
			);
		}
	}

	$location = extrachill_events_calendar_fallback_events_location( $past );
	if ( null === $location ) {
		return array(
			'heading' => '',
			'events'  => array(),
		);
	}
	return array(
		/* translators: %s: Location name. */
		'heading' => sprintf( __( 'Upcoming shows in %s', 'extrachill-events' ), $location->name ),
		'events'  => extrachill_events_calendar_fallback_term_events( 'location', (int) $location->term_id, 'upcoming', EXTRACHILL_EVENTS_FALLBACK_LIMIT ),
	);
}

/**
 * Artist archive fallback.
 *
 * @param WP_Term $artist Artist term.
 * @return array{html:string,count:int}
 */
function extrachill_events_calendar_artist_fallback( WP_Term $artist ): array {
	$past    = extrachill_events_calendar_fallback_term_events( 'artist', (int) $artist->term_id, 'past', EXTRACHILL_EVENTS_FALLBACK_LIMIT );
	$similar = array();
	$where   = extrachill_events_calendar_fallback_events_location( $past );
	$genres  = array();
	foreach ( $past as $event ) {
		$terms = get_the_terms( (int) ( $event['event_id'] ?? 0 ), 'genre' );
		foreach ( is_array( $terms ) ? $terms : array() as $genre ) {
			$genres[ (int) $genre->term_id ] = true;
		}
	}
	if ( null !== $where && $genres ) {
		foreach ( extrachill_events_calendar_fallback_term_events( 'location', (int) $where->term_id, 'upcoming', EXTRACHILL_EVENTS_FALLBACK_GENRE_SAMPLE ) as $event ) {
			$terms = get_the_terms( (int) ( $event['event_id'] ?? 0 ), 'genre' );
			$match = array_filter( is_array( $terms ) ? $terms : array(), static fn( WP_Term $genre ): bool => isset( $genres[ (int) $genre->term_id ] ) );
			if ( $match ) {
				$similar[] = $event;
			}
			if ( count( $similar ) >= EXTRACHILL_EVENTS_FALLBACK_LIMIT ) {
				break;
			}
		}
	}

	/* translators: %s: Artist name. */
	$html = extrachill_events_calendar_fallback_intro( sprintf( __( 'No upcoming shows for %s.', 'extrachill-events' ), $artist->name ) );
	/* translators: %s: Artist name. */
	$html .= extrachill_events_calendar_fallback_event_list( sprintf( __( 'Past shows by %s', 'extrachill-events' ), $artist->name ), $past, 'artist_past' );
	if ( null !== $where ) {
		/* translators: %s: Location name. */
		$html .= extrachill_events_calendar_fallback_event_list( sprintf( __( 'Similar upcoming shows in %s', 'extrachill-events' ), $where->name ), $similar, 'artist_similar' );
	}

	$count = count( $past ) + count( $similar );
	return array(
		'html'  => $count > 0 ? extrachill_events_calendar_fallback_wrap( 'artist', $html ) : '',
		'count' => $count,
	);
}

/**
 * Location archive fallback.
 *
 * @param WP_Term $location Location term.
 * @return array{html:string,count:int}
 */
function extrachill_events_calendar_location_fallback( WP_Term $location ): array {
	$cities = extrachill_events_calendar_fallback_nearest_cities( $location );

	/* translators: %s: Location name. */
	$html = extrachill_events_calendar_fallback_intro( sprintf( __( 'No upcoming shows in %s yet.', 'extrachill-events' ), $location->name ) );
	if ( $cities ) {
		$items = '';
		foreach ( $cities as $city ) {
			$items .= sprintf(
				'<li><a href="%1$s" data-ec-track="calendar-fallback-location">%2$s</a> <span>%3$s</span></li>',
				esc_url( (string) $city['url'] ),
				esc_html( (string) $city['name'] ),
				/* translators: %d: Upcoming show count. */
				esc_html( sprintf( _n( '%d upcoming show', '%d upcoming shows', (int) $city['count'], 'extrachill-events' ), (int) $city['count'] ) )
			);
		}
		$html .= sprintf(
			'<section class="ec-surface-card ec-card-padding" data-calendar-fallback-section="location_nearby"><h3>%1$s</h3><ul>%2$s</ul></section>',
			esc_html__( 'Nearby cities with upcoming shows', 'extrachill-events' ),
			$items
		);
	}

	// Reuse the archive Local Scene digest prompt, moved up into the empty
	// state instead of rendering again below the calendar.
	if ( function_exists( 'extrachill_events_render_archive_scene_cta' ) ) {
		ob_start();
		extrachill_events_render_archive_scene_cta();
		$cta = (string) ob_get_clean();
		if ( '' !== trim( $cta ) ) {
			$html .= $cta;
			remove_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta', 10 );
		}
	}

	return array(
		'html'  => extrachill_events_calendar_fallback_wrap( 'location', $html ),
		'count' => count( $cities ),
	);
}

/**
 * Nearest other cities that have upcoming shows.
 *
 * Rows come from the canonical upcoming-count primitive (already limited to
 * terms with upcoming events) shaped by the Near Me city-row helper. With
 * coordinates they are ordered by distance; otherwise by upcoming count.
 *
 * @param WP_Term $location Location term.
 * @return array<int,array{term_id:int,name:string,slug:string,count:int,url:string}>
 */
function extrachill_events_calendar_fallback_nearest_cities( WP_Term $location ): array {
	if ( ! function_exists( 'extrachill_events_query_upcoming_counts' ) || ! function_exists( 'extrachill_events_near_me_city_rows' ) ) {
		return array();
	}
	$rows = extrachill_events_query_upcoming_counts( 'location' );
	if ( ! is_array( $rows ) ) {
		return array();
	}
	$cities = array_values(
		array_filter(
			extrachill_events_near_me_city_rows( $rows, 500 ),
			static fn( array $city ): bool => (int) $city['term_id'] !== (int) $location->term_id
		)
	);

	$origin = function_exists( 'extrachill_events_get_location_coordinates' ) ? extrachill_events_get_location_coordinates( (int) $location->term_id ) : null;
	if ( $origin ) {
		$distance = array();
		foreach ( $cities as $city ) {
			$coords                             = extrachill_events_get_location_coordinates( (int) $city['term_id'] );
			$distance[ (int) $city['term_id'] ] = $coords ? extrachill_events_calendar_fallback_distance( $origin, $coords ) : PHP_FLOAT_MAX;
		}
		usort(
			$cities,
			static fn( array $a, array $b ): int => $distance[ (int) $a['term_id'] ] <=> $distance[ (int) $b['term_id'] ]
		);
	}

	return array_slice( $cities, 0, EXTRACHILL_EVENTS_FALLBACK_LIMIT );
}

/**
 * Great-circle distance in miles between two lat/lon points (ranking only).
 *
 * @param array $a Point with lat, lon.
 * @param array $b Point with lat, lon.
 * @return float
 */
function extrachill_events_calendar_fallback_distance( array $a, array $b ): float {
	$lat1 = deg2rad( (float) $a['lat'] );
	$lat2 = deg2rad( (float) $b['lat'] );
	$dlat = $lat2 - $lat1;
	$dlon = deg2rad( (float) $b['lon'] - (float) $a['lon'] );
	$h    = sin( $dlat / 2 ) ** 2 + cos( $lat1 ) * cos( $lat2 ) * sin( $dlon / 2 ) ** 2;
	return 3958.8 * 2 * asin( min( 1.0, sqrt( $h ) ) );
}

/**
 * Intro notice line.
 *
 * @param string $message Message.
 * @return string
 */
function extrachill_events_calendar_fallback_intro( string $message ): string {
	return sprintf( '<p class="notice notice-info"><strong>%s</strong></p>', esc_html( $message ) );
}

/**
 * Render a compact event list section, or nothing when empty.
 *
 * @param string $heading Section heading.
 * @param array  $events  Hydrated events.
 * @param string $section Section key for markup hooks.
 * @return string
 */
function extrachill_events_calendar_fallback_event_list( string $heading, array $events, string $section ): string {
	if ( ! $events ) {
		return '';
	}
	$items = '';
	foreach ( $events as $event ) {
		$meta   = array_filter( array( (string) ( $event['date_display'] ?? '' ), (string) ( $event['venue_name'] ?? '' ) ) );
		$items .= sprintf(
			'<li><a href="%1$s" data-ec-track="calendar-fallback-event">%2$s</a>%3$s</li>',
			esc_url( (string) ( $event['permalink'] ?? '' ) ),
			esc_html( (string) ( $event['title'] ?? '' ) ),
			$meta ? ' <span>' . esc_html( implode( ', ', $meta ) ) . '</span>' : ''
		);
	}
	return sprintf(
		'<section class="ec-surface-card ec-card-padding" data-calendar-fallback-section="%1$s"><h3>%2$s</h3><ul>%3$s</ul></section>',
		esc_attr( $section ),
		esc_html( $heading ),
		$items
	);
}

/**
 * Wrap fallback sections in one tracked container.
 *
 * @param string $type Archive type.
 * @param string $html Inner markup (already escaped).
 * @return string
 */
function extrachill_events_calendar_fallback_wrap( string $type, string $html ): string {
	return sprintf(
		'<div class="ec-form-stack" data-calendar-empty-fallback="%1$s" data-ec-track-placement="calendar_empty_fallback">%2$s</div>',
		esc_attr( $type ),
		$html
	);
}
