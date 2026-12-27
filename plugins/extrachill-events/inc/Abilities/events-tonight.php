<?php
/**
 * Tonight's shows, one per city.
 *
 * Feeds the `events-tonight` owner projection the main site's homepage reads.
 *
 * @package ExtraChillEvents
 */

declare( strict_types=1 );

use ExtraChillEvents\Core\WhereToPlay\WhereToPlayRanker;

defined( 'ABSPATH' ) || exit;

/** Busiest cities that take turns leading the list, reshuffled each day. */
const EXTRACHILL_EVENTS_TONIGHT_LEAD_CITIES = 12;

add_action( 'wp_abilities_api_init', 'extrachill_events_register_tonight_ability' );

/**
 * Register the tonight ability.
 */
function extrachill_events_register_tonight_ability(): void {
	wp_register_ability(
		'extrachill-events/events-tonight',
		array(
			'label'               => __( 'Shows Tonight', 'extrachill-events' ),
			'description'         => __( 'Return one show that has not started yet tonight for each city, favoring small rooms. The busiest cities take turns leading the list.', 'extrachill-events' ),
			'category'            => 'extrachill-events',
			'input_schema'        => array(
				'type'    => 'object',
				'default' => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'schema_version' => array( 'type' => 'string' ),
					'items'          => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'title'         => array( 'type' => 'string' ),
								'canonical_url' => array( 'type' => 'string' ),
								'timestamp'     => array(
									'type'        => 'string',
									'description' => __( 'Start time in the venue timezone, with its offset.', 'extrachill-events' ),
								),
								'venue'         => array( 'type' => 'string' ),
								'city'          => array( 'type' => 'string' ),
								'city_slug'     => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			'execute_callback'    => static fn(): array => extrachill_events_get_tonight(),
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
 * Collect tonight's shows, one per city, on the current (Events) blog.
 *
 * "Tonight" is 5 PM to midnight on the venue's clock. The day turns over at
 * 4 AM site time, so West Coast shows still count after midnight in the East.
 *
 * @param DateTimeImmutable|null $now Current time. Defaults to the real time.
 * @return array{schema_version:string,items:array[]}
 */
function extrachill_events_get_tonight( ?DateTimeImmutable $now = null ): array {
	$now   = $now ?? current_datetime();
	$day   = $now->setTimezone( wp_timezone() )->modify( '-4 hours' )->format( 'Y-m-d' );
	$query = data_machine_events_query_events(
		array(
			'date_start' => $day,
			'date_end'   => $day,
			'time_start' => '17:00:00',
			'time_end'   => '23:59:59',
			'per_page'   => -1,
		)
	);

	$priority_events = array_map( 'absint', extrachill_get_priority_event_ids() );
	$priority_venues = array_map( 'absint', ec_get_priority_venue_ids() );
	$cities          = array();
	foreach ( $query['posts'] as $post ) {
		$show = extrachill_events_tonight_show( $post, $day, $now );
		if ( null === $show ) {
			continue;
		}
		$show['rank'] = array(
			in_array( $post->ID, $priority_events, true ) ? 0 : 1,
			in_array( $show['venue_id'], $priority_venues, true ) ? 0 : 1,
			-1 * ( WhereToPlayRanker::TIER_WEIGHTS[ $show['tier'] ] ?? WhereToPlayRanker::TIER_WEIGHTS[''] ),
			$show['start'],
			$post->ID,
		);

		$cities[ $show['item']['city_slug'] ][] = $show;
	}

	$rows = array();
	foreach ( $cities as $slug => $shows ) {
		usort( $shows, static fn( $a, $b ) => $a['rank'] <=> $b['rank'] );
		$rows[] = array(
			'item'  => $shows[0]['item'],
			'slug'  => (string) $slug,
			'count' => count( $shows ),
		);
	}
	usort( $rows, static fn( $a, $b ) => array( $b['count'], $a['slug'] ) <=> array( $a['count'], $b['slug'] ) );

	$lead = array_splice( $rows, 0, EXTRACHILL_EVENTS_TONIGHT_LEAD_CITIES );
	usort( $lead, static fn( $a, $b ) => crc32( $day . $a['slug'] ) <=> crc32( $day . $b['slug'] ) );

	return array(
		'schema_version' => '1',
		'items'          => array_column( array_merge( $lead, $rows ), 'item' ),
	);
}

/**
 * Read one event as a show starting later tonight.
 *
 * Only shows with a named artist, one venue, one city and a known start time
 * qualify, so placeholders, sports and long-running exhibits stay out.
 *
 * @param WP_Post           $post Event.
 * @param string            $day  Tonight's date.
 * @param DateTimeImmutable $now  Current time.
 * @return array|null Show, or null when it does not qualify.
 */
function extrachill_events_tonight_show( WP_Post $post, string $day, DateTimeImmutable $now ): ?array {
	$artists = get_the_terms( $post, 'artist' );
	$venues  = get_the_terms( $post, 'venue' );
	$cities  = get_the_terms( $post, 'location' );
	if ( ! is_array( $artists ) || ! is_array( $venues ) || 1 !== count( $venues ) || ! is_array( $cities ) || 1 !== count( $cities ) ) {
		return null;
	}

	$data = data_machine_events_parse_event_data( $post );
	if ( ! is_array( $data ) || ! in_array( (string) ( $data['eventStatus'] ?? '' ), array( '', 'EventScheduled', 'EventRescheduled' ), true ) ) {
		return null;
	}
	$time     = substr( (string) ( $data['startTime'] ?? '' ), 0, 5 );
	$timezone = (string) ( $data['venueTimezone'] ?? '' );
	if ( ( $data['startDate'] ?? '' ) !== $day || $time < '17:00' || extrachill_events_is_date_only( $data, (int) $post->ID ) || ! in_array( $timezone, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) ) {
		return null;
	}
	$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $day . ' ' . $time, new DateTimeZone( $timezone ) );
	if ( ! $start || $start <= $now ) {
		return null;
	}

	$decode = static fn( string $text ): string => trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	$venue  = $decode( $venues[0]->name );
	$title  = $decode( get_the_title( $post ) );
	// The venue has its own place on the card.
	$suffix = ' at ' . $venue;
	if ( strlen( $title ) > strlen( $suffix ) && str_ends_with( strtolower( $title ), strtolower( $suffix ) ) ) {
		$title = substr( $title, 0, -strlen( $suffix ) );
	}

	return array(
		'item'     => array(
			'title'         => $title,
			'canonical_url' => (string) get_permalink( $post ),
			'timestamp'     => $start->format( DATE_ATOM ),
			'venue'         => $venue,
			'city'          => $decode( $cities[0]->name ),
			'city_slug'     => $cities[0]->slug,
		),
		'start'    => $start->getTimestamp(),
		'venue_id' => (int) $venues[0]->term_id,
		'tier'     => (string) get_term_meta( $venues[0]->term_id, '_venue_tier', true ),
	);
}
