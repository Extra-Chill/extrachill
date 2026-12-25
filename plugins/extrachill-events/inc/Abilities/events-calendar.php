<?php
/**
 * Events Calendar Ability
 *
 * Returns paginated date-grouped calendar events with optional
 * taxonomy, geo-proximity, scope, and search filtering.
 *
 * Delegates to the data-machine-events/get-calendar-page ability
 * and transforms the result into a consumer-friendly shape.
 *
 * @package ExtraChillEvents
 * @since   0.19.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EXTRACHILL_EVENTS_CALENDAR_DATE_PATTERN' ) ) {
	define( 'EXTRACHILL_EVENTS_CALENDAR_DATE_PATTERN', '^\\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\\d|3[01])$' );
}

add_action( 'wp_abilities_api_init', 'extrachill_events_register_calendar_ability' );

/**
 * Register extrachill/events-calendar ability.
 */
function extrachill_events_register_calendar_ability(): void {

	wp_register_ability(
		'extrachill/events-calendar',
		array(
			'label'               => __( 'Events Calendar', 'extrachill-events' ),
			'description'         => __( 'Returns paginated date-grouped calendar events with optional taxonomy, geo, scope, and search filtering.', 'extrachill-events' ),
			'category'            => 'extrachill-events',
			'input_schema'        => array(
				'type'                 => 'object',
				// Unknown keys must fail validation instead of being silently ignored (extrachill#2097).
				'additionalProperties' => false,
				'properties'           => array(
					'page'       => array(
						'type'        => 'integer',
						'description' => 'Page number (1-indexed).',
						'default'     => 1,
						'minimum'     => 1,
					),
					'month'      => array(
						'type'        => 'string',
						'description' => 'Visible month in YYYY-MM format.',
						'pattern'     => '^\\d{4}-(0[1-9]|1[0-2])$',
					),
					'date'       => array(
						'type'        => 'string',
						'description' => 'Single day in YYYY-MM-DD format: returns only events on that date, in calendar order (priority events first). Equivalent to date_start = date_end = date; cannot be combined with date_start or date_end.',
						'pattern'     => EXTRACHILL_EVENTS_CALENDAR_DATE_PATTERN,
					),
					'date_start' => array(
						'type'        => 'string',
						'description' => 'Inclusive start date in YYYY-MM-DD format. Intersected with month and scope.',
						'pattern'     => EXTRACHILL_EVENTS_CALENDAR_DATE_PATTERN,
					),
					'date_end'   => array(
						'type'        => 'string',
						'description' => 'Inclusive end date in YYYY-MM-DD format. Intersected with month and scope.',
						'pattern'     => EXTRACHILL_EVENTS_CALENDAR_DATE_PATTERN,
					),
					'venue'      => array(
						'type'        => 'string',
						'description' => 'Filter by venue taxonomy slug. An unknown slug returns an invalid_venue error.',
					),
					'venue_id'   => array(
						'type'        => 'integer',
						'description' => 'Filter by an exact venue term ID. Narrows the public listing like the venue slug filter.',
						'minimum'     => 1,
					),
					'promoter'   => array(
						'type'        => 'string',
						'description' => 'Filter by promoter taxonomy slug. An unknown slug returns an invalid_promoter error.',
					),
					'location'   => array(
						'type'        => 'string',
						'description' => 'Filter by location taxonomy slug. An unknown slug returns an invalid_location error.',
					),
					'event_type' => array(
						'type'        => 'string',
						'description' => 'Filter by event type taxonomy slug. An unknown slug returns an invalid_event_type error.',
					),
					'scope'      => array(
						'type'        => 'string',
						'description' => 'Time-window scope.',
						'enum'        => array( 'today', 'tonight', 'this-weekend', 'this-week' ),
					),
					'lat'        => array(
						'type'        => 'number',
						'description' => 'Latitude for geo filtering.',
					),
					'lng'        => array(
						'type'        => 'number',
						'description' => 'Longitude for geo filtering.',
					),
					'radius'     => array(
						'type'        => 'integer',
						'description' => 'Radius in miles for geo filtering.',
						'default'     => 25,
					),
					'search'     => array(
						'type'        => 'string',
						'description' => 'Free-text search query.',
					),
					'past'       => array(
						'type'        => 'boolean',
						'description' => 'Include past events.',
						'default'     => false,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'dates'         => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'date'   => array( 'type' => 'string' ),
								'label'  => array( 'type' => 'string' ),
								'events' => array( 'type' => 'array' ),
							),
						),
					),
					'total'         => array( 'type' => 'integer' ),
					'page'          => array( 'type' => 'integer' ),
					'has_more'      => array( 'type' => 'boolean' ),
					'suggestions'   => array(
						'type'        => 'array',
						'description' => 'Close artist/venue/city names when a search found few or no events (ranked, from extrachill/search-term-suggestions).',
						'items'       => array( 'type' => 'object' ),
					),
					'fallback'      => array(
						'type'        => 'boolean',
						'description' => 'True when the search as typed found nothing and these results are for fallback_term instead.',
					),
					'fallback_term' => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'The close match the results are for, when fallback is true.',
					),
					'notice'        => array(
						'type'        => 'string',
						'description' => 'Plain-language notice to show with fallback results.',
					),
				),
			),
			'execute_callback'    => 'extrachill_events_ability_calendar',
			// Public read: every filter (including venue_id) only narrows the
			// published listing, so no venue authorization applies (extrachill#2189).
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * Execute the events-calendar ability.
 *
 * @param array $input Input matching input_schema.
 * @return array|WP_Error Calendar response or error.
 */
function extrachill_events_ability_calendar( array $input ): array|\WP_Error {
	$delegate_input = extrachill_events_build_calendar_delegate_input( $input );
	if ( is_wp_error( $delegate_input ) ) {
		return $delegate_input;
	}

	$ability = wp_get_ability( 'data-machine-events/get-calendar-page' );
	if ( ! $ability ) {
		return new \WP_Error(
			'ability_unavailable',
			__( 'Calendar ability is not registered.', 'extrachill-events' ),
			array( 'status' => 500 )
		);
	}

	$result = $ability->execute( $delegate_input );

	if ( is_wp_error( $result ) ) {
		return new \WP_Error(
			'calendar_error',
			$result->get_error_message(),
			array( 'status' => 500 )
		);
	}

	$response = extrachill_events_transform_calendar_response( $result );

	if ( empty( $delegate_input['event_search'] ) || ! function_exists( 'extrachill_events_calendar_apply_search_fallback' ) ) {
		return $response;
	}

	// Offer close names on thin results or retry the full search on zero results.
	return extrachill_events_calendar_apply_search_fallback(
		$response,
		(string) $delegate_input['event_search'],
		static function ( string $corrected ) use ( $ability, $delegate_input ) {
			$retry = $ability->execute( array_merge( $delegate_input, array( 'event_search' => $corrected ) ) );

			return is_wp_error( $retry ) ? $retry : extrachill_events_transform_calendar_response( $retry );
		},
		array(
			'fallback'        => ! empty( $result['fallback'] ),
			'corrected_query' => (string) ( $result['corrected_query'] ?? '' ),
		)
	);
}

/**
 * Translate events-calendar input into get-calendar-page input.
 *
 * Every accepted parameter is either honored or rejected: an unresolvable
 * taxonomy slug or an inverted date range returns a 400 error instead of
 * silently widening the query to the whole calendar (extrachill#2097).
 *
 * @param array $input Input matching input_schema.
 * @return array|WP_Error Delegate input or validation error.
 */
function extrachill_events_build_calendar_delegate_input( array $input ): array|\WP_Error {
	$delegate_input = array(
		'paged'        => (int) ( $input['page'] ?? 1 ),
		'include_html' => false,
		'include_gaps' => false,
		'past'         => ! empty( $input['past'] ),
	);

	if ( ! empty( $input['scope'] ) ) {
		$delegate_input['scope'] = sanitize_text_field( $input['scope'] );
	}

	if ( ! empty( $input['month'] ) ) {
		$delegate_input['month'] = sanitize_text_field( $input['month'] );
	}

	if ( ! empty( $input['date'] ) && ( ! empty( $input['date_start'] ) || ! empty( $input['date_end'] ) ) ) {
		return new \WP_Error(
			'invalid_date_combination',
			__( 'date cannot be combined with date_start or date_end.', 'extrachill-events' ),
			array( 'status' => 400 )
		);
	}

	foreach ( array( 'date', 'date_start', 'date_end' ) as $date_key ) {
		if ( empty( $input[ $date_key ] ) ) {
			continue;
		}

		$date = sanitize_text_field( (string) $input[ $date_key ] );
		$obj  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $obj || $obj->format( 'Y-m-d' ) !== $date ) {
			return new \WP_Error(
				'invalid_' . $date_key,
				/* translators: 1: parameter name, 2: supplied value. */
				sprintf( __( '%1$s must be a valid YYYY-MM-DD date; got "%2$s".', 'extrachill-events' ), $date_key, $date ),
				array( 'status' => 400 )
			);
		}

		// A single day is the one-day range date_start = date_end = date
		// (extrachill#2189); get-calendar-page keeps its normal day ordering,
		// so priority events still lead the day.
		if ( 'date' === $date_key ) {
			$delegate_input['date_start'] = $date;
			$delegate_input['date_end']   = $date;
			continue;
		}

		$delegate_input[ $date_key ] = $date;
	}

	if ( isset( $delegate_input['date_start'], $delegate_input['date_end'] ) && $delegate_input['date_start'] > $delegate_input['date_end'] ) {
		return new \WP_Error(
			'invalid_date_range',
			__( 'date_start must be on or before date_end.', 'extrachill-events' ),
			array( 'status' => 400 )
		);
	}

	if ( ! empty( $input['search'] ) ) {
		$delegate_input['event_search'] = sanitize_text_field( $input['search'] );
	}

	// Build taxonomy filter from slug params.
	$tax_filter = array();
	if ( ! empty( $input['venue_id'] ) ) {
		$tax_filter['venue'] = array( absint( $input['venue_id'] ) );
	}

	$mappings = array(
		'venue'      => 'venue',
		'promoter'   => 'promoter',
		'location'   => 'location',
		'event_type' => 'event_type',
	);

	foreach ( $mappings as $param => $taxonomy ) {
		if ( 'venue' === $taxonomy && isset( $tax_filter['venue'] ) ) {
			continue;
		}
		$slug = $input[ $param ] ?? '';
		if ( empty( $slug ) ) {
			continue;
		}

		$slug = sanitize_text_field( $slug );
		$term = get_term_by( 'slug', $slug, $taxonomy );
		if ( ! $term ) {
			return new \WP_Error(
				'invalid_' . $param,
				/* translators: 1: parameter name, 2: taxonomy slug. */
				sprintf( __( 'Unknown %1$s slug "%2$s".', 'extrachill-events' ), $param, $slug ),
				array(
					'status' => 400,
					'param'  => $param,
					'slug'   => $slug,
				)
			);
		}

		$tax_filter[ $taxonomy ] = array( (int) $term->term_id );
	}

	if ( ! empty( $tax_filter ) ) {
		$delegate_input['tax_filter'] = $tax_filter;
	}

	// Geo params.
	if ( isset( $input['lat'] ) && isset( $input['lng'] ) ) {
		$delegate_input['geo_lat']    = (float) $input['lat'];
		$delegate_input['geo_lng']    = (float) $input['lng'];
		$delegate_input['geo_radius'] = (int) ( $input['radius'] ?? 25 );
	}

	return $delegate_input;
}

/**
 * Transform calendar ability result into consumer-friendly shape.
 *
 * @param array $result Raw result from data-machine-events/get-calendar-page.
 * @return array Transformed response.
 */
function extrachill_events_transform_calendar_response( array $result ): array {
	$dates      = array();
	$serializer = new \DataMachineEvents\Api\Controllers\Calendar();

	foreach ( $result['paged_date_groups'] ?? array() as $group ) {
		$date_obj = date_create( $group['date'] );
		$label    = $date_obj ? $date_obj->format( 'l, F j, Y' ) : $group['date'];

		$events = array();
		foreach ( $group['events'] ?? array() as $event ) {
			$full       = $serializer->serialize_occurrence( $event );
			$occurrence = \DataMachineEvents\Api\Serializers\CalendarOccurrence::serialize( $full );
			// The portable contract omits the original listing; only the full occurrence carries it.
			$source                        = $full['event']['source'] ?? null;
			$occurrence['event']['source'] = empty( $source['url'] ) ? null : $source;
			$events[]                      = extrachill_events_transform_calendar_event( $occurrence );
		}

		$dates[] = array(
			'date'   => $group['date'],
			'label'  => $label,
			'events' => $events,
		);
	}

	return array(
		'dates'    => $dates,
		'total'    => $result['total_event_count'] ?? 0,
		'page'     => $result['current_page'] ?? 1,
		'has_more' => ( $result['current_page'] ?? 1 ) < ( $result['max_pages'] ?? 1 ),
	);
}

/**
 * Adapt one canonical calendar occurrence without discarding its context.
 *
 * @param array $occurrence Canonical DME calendar occurrence contract.
 * @return array Adapted event.
 */
function extrachill_events_transform_calendar_event( array $occurrence ): array {
	$event    = $occurrence['event'];
	$date     = $event['date'];
	$post_id  = (int) $event['id'];
	$datetime = '' !== $date['start_date']
		? $date['start_date'] . 'T' . ( '' !== $date['start_time'] ? $date['start_time'] : '00:00:00' )
		: '';

	$end_datetime = null;
	if ( '' !== $date['end_date'] ) {
		$end_datetime = $date['end_date'] . 'T' . ( '' !== $date['end_time'] ? $date['end_time'] : '23:59:59' );
	}
	$ticket_url = $event['ticket']['url'];
	if ( '' === $ticket_url ) {
		$ticket_url = (string) get_post_meta( $post_id, '_datamachine_ticket_url', true );
	}

	return array(
		'id'                 => $post_id,
		'title'              => $event['title'],
		'datetime'           => $datetime,
		'end_datetime'       => $end_datetime,
		'venue'              => null === $event['venue'] ? null : extrachill_events_transform_venue_detail( $event['venue'] ),
		'organizer'          => $event['organizer'],
		'performer'          => $event['performer'],
		'taxonomies'         => $event['taxonomies'],
		'status'             => $event['status'],
		'occurrence_context' => $occurrence['occurrence']['display_context'],
		'occurrence_display' => $occurrence['occurrence']['display'],
		'ticket_url'         => '' !== $ticket_url ? $ticket_url : null,
		'permalink'          => get_permalink( $post_id ),
		'source'             => $event['source'] ?? null,
	);
}
