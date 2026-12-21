<?php
/**
 * Canonical artist to Events-site artist adapter.
 *
 * @package ExtraChillEvents
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/core/ArtistMappingLock.php';

const EXTRACHILL_EVENTS_ARTIST_TERM_META = '_extrachill_events_artist_term_id';

add_action( 'wp_abilities_api_init', 'extrachill_events_register_events_by_artist_ability' );

/**
 * Register the Extra Chill artist-specific event lookup adapter.
 */
function extrachill_events_register_events_by_artist_ability(): void {
	wp_register_ability(
		'extrachill-events/events-by-artist',
		array(
			'label'               => __( 'Events By Canonical Artist', 'extrachill-events' ),
			'description'         => __( 'Resolve a canonical Extra Chill artist to its Events-site artist term and return the artist events.', 'extrachill-events' ),
			'category'            => 'extrachill-events',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'artist_term_id' ),
				'properties' => array(
					'artist_term_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Canonical main-site artist term ID.', 'extrachill-events' ),
					),
					'allow_mapping'  => array(
						'type'        => 'boolean',
						'description' => 'Allow lazy artist mapping. Set false for read-only projections.',
						'default'     => true,
					),
					'scope'          => array(
						'type' => 'string',
						'enum' => array( 'upcoming', 'past', 'all' ),
					),
					'limit'          => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'taxonomy'  => array( 'type' => 'string' ),
					'term_id'   => array( 'type' => 'integer' ),
					'term_slug' => array( 'type' => 'string' ),
					'found'     => array( 'type' => 'boolean' ),
					'upcoming'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
					'past'      => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			),
			'execute_callback'    => 'extrachill_events_ability_events_by_artist',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => false,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * Resolve a canonical artist and delegate its event lookup to Data Machine Events.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_events_ability_events_by_artist( array $input ) {
	$artist_term_id = absint( $input['artist_term_id'] ?? 0 );
	if ( $artist_term_id < 1 ) {
		return new WP_Error( 'missing_artist_identity', __( 'A canonical artist_term_id is required.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$resolved = extrachill_events_resolve_artist_term( $artist_term_id, $input['allow_mapping'] ?? true );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}

	$delegate_input = array(
		'taxonomy' => 'artist',
		'term_id'  => $resolved['term_id'],
	);
	if ( isset( $input['scope'] ) ) {
		$delegate_input['scope'] = sanitize_key( $input['scope'] );
	}
	if ( isset( $input['limit'] ) ) {
		$delegate_input['limit'] = absint( $input['limit'] );
	}

	return extrachill_events_query_events_by_term( $delegate_input );
}

/**
 * Run the canonical term query and event hydration in Events-site context.
 *
 * Each upcoming event also carries its current native `ticket_offer`, when it
 * has one, so off-site listings render the Events-owned price and status
 * without another cross-site call.
 *
 * @param array $input Local taxonomy, term ID and optional scope and limit.
 * @param bool  $with_lineups Add each upcoming event's `artist_names`, in lineup order.
 * @return array|WP_Error
 */
function extrachill_events_query_events_by_term( array $input, bool $with_lineups = false ) {
	$ability = wp_get_ability( 'data-machine-events/events-by-term' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_unavailable', __( 'The events-by-term ability is not available.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id < 1 ) {
		return new WP_Error( 'events_site_unresolved', __( 'Could not resolve the Events site.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	$result = $ability->execute( $input );
	if ( $with_lineups && is_array( $result ) ) {
		foreach ( $result['upcoming'] ?? array() as $index => $event ) {
			$result['upcoming'][ $index ]['artist_names'] = extrachill_events_event_artist_names( (int) ( $event['event_id'] ?? 0 ) );
		}
	}
	if ( is_array( $result ) && ! empty( $result['upcoming'] ) && is_array( $result['upcoming'] ) ) {
		$result['upcoming'] = extrachill_events_attach_ticket_offers( $result['upcoming'] );
	}
	return $result;
}

/**
 * Add each show's current listing offer, on the current (Events) blog.
 *
 * Reads the same public summary the calendar cards use
 * (`extrachill/get-calendar-ticket-offers`), so price formatting, sold-out
 * and cancelled copy have one owner. Shows without an offer (no native
 * tickets, past, or unpublished) are left unchanged. `ticket_offer` is
 * `state` (`open`, `sold_out` or `cancelled`), `label` (for example
 * "Buy tickets — USD 30.00" or "Sold out") and `url`: the show's checkout
 * when open, otherwise the event page.
 *
 * @param array[] $shows Upcoming event rows with `event_id` and `permalink`.
 * @return array[]
 */
function extrachill_events_attach_ticket_offers( array $shows ): array {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/get-calendar-ticket-offers' ) : null;
	$ids     = array();
	foreach ( $shows as $show ) {
		$id = absint( $show['event_id'] ?? 0 );
		if ( $id > 0 ) {
			$ids[ $id ] = $id;
		}
	}
	if ( ! $ability || ! $ids ) {
		return $shows;
	}

	$batch  = class_exists( \ExtraChillEvents\Abilities\TicketAbilities::class ) ? \ExtraChillEvents\Abilities\TicketAbilities::CALENDAR_BATCH_SIZE : 30;
	$offers = array();
	foreach ( array_chunk( array_values( $ids ), $batch ) as $chunk ) {
		$result = $ability->execute( array( 'events' => $chunk ) );
		foreach ( is_array( $result ) && is_array( $result['offers'] ?? null ) ? $result['offers'] : array() as $offer ) {
			if ( is_array( $offer ) && is_string( $offer['url'] ?? null ) && in_array( $offer['state'] ?? '', array( 'open', 'sold_out', 'cancelled' ), true ) && '' !== (string) ( $offer['label'] ?? '' ) ) {
				$offers[ untrailingslashit( $offer['url'] ) ] = $offer;
			}
		}
	}

	foreach ( $shows as $index => $show ) {
		$permalink = (string) ( $show['permalink'] ?? '' );
		$offer     = '' === $permalink ? null : ( $offers[ untrailingslashit( $permalink ) ] ?? null );
		if ( ! $offer ) {
			continue;
		}
		$shows[ $index ]['ticket_offer'] = array(
			'state' => $offer['state'],
			'label' => (string) $offer['label'],
			// The event page opens its ticket panel for this anchor.
			'url'   => 'open' === $offer['state'] ? $permalink . '#buy-tickets' : $permalink,
		);
	}
	return $shows;
}

/**
 * Read an event's artist names in lineup order, on the current (Events) blog.
 *
 * @param int $event_id Event post ID.
 * @return string[]
 */
function extrachill_events_event_artist_names( int $event_id ): array {
	if ( $event_id < 1 ) {
		return array();
	}
	$names = wp_get_object_terms(
		$event_id,
		'artist',
		array(
			'fields'  => 'names',
			'orderby' => 'term_order',
		)
	);
	if ( ! is_array( $names ) ) {
		return array();
	}
	$names = array_map( static fn( $name ) => html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ), $names );
	return array_values( array_filter( $names, static fn( $name ) => '' !== trim( $name ) ) );
}

/**
 * Resolve a canonical artist term to its Events term.
 *
 * @param int  $artist_term_id Canonical artist term ID.
 * @param bool $allow_mapping Whether to create a missing mapping.
 * @return array{term_id:int,term_slug:string}|WP_Error
 */
function extrachill_events_resolve_artist_term( int $artist_term_id, bool $allow_mapping = true ) {
	return ec_artist_resolve_events_term( $artist_term_id, $allow_mapping );
}
