<?php
/**
 * Public upcoming shows for an owned Link Page.
 *
 * @package ExtraChillEvents
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_events_register_upcoming_shows_for_owner_ability' );

/** Register the shared artist, venue and promoter shows adapter. */
function extrachill_events_register_upcoming_shows_for_owner_ability(): void {
	wp_register_ability(
		'extrachill-events/upcoming-shows-for-owner',
		array(
			'label'               => __( 'Upcoming Shows for Owner', 'extrachill-events' ),
			'description'         => __( 'Return public upcoming events for a supported Link Page owner.', 'extrachill-events' ),
			'category'            => 'extrachill-events',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'owner_reference' ),
				'properties' => array(
					'owner_reference' => array( 'type' => 'string' ),
					'limit'           => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 25,
						'default' => 10,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'owner_type' => array(
						'type' => 'string',
						'enum' => array( '', 'artist', 'venue', 'promoter' ),
					),
					'upcoming'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'event_id'     => array( 'type' => 'integer' ),
								'title'        => array( 'type' => 'string' ),
								'permalink'    => array( 'type' => 'string' ),
								'venue_name'   => array( 'type' => 'string' ),
								'date_iso'     => array( 'type' => 'string' ),
								'date_display' => array( 'type' => 'string' ),
								'time_display' => array( 'type' => 'string' ),
								'artist_names' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								// Present only when the show has a native ticket offer.
								'ticket_offer' => array(
									'type'       => 'object',
									'properties' => array(
										'state' => array(
											'type' => 'string',
											'enum' => array( 'open', 'sold_out', 'cancelled' ),
										),
										'label' => array( 'type' => 'string' ),
										'url'   => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
			'execute_callback'    => 'extrachill_events_ability_upcoming_shows_for_owner',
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
 * Resolve an owner to its Events-site term and return its upcoming shows.
 *
 * Each show carries the Events By Artist fields (including `time_display`,
 * empty when the start time is unknown and `ticket_offer` when the show has
 * native tickets) plus `artist_names` in lineup order.
 * `owner_type` (`artist`, `venue` or `promoter`) lets renderers pick a
 * subtitle that does not repeat the owner.
 *
 * @param array $input Owner reference and optional limit.
 * @return array{owner_type:string,upcoming:array}
 */
function extrachill_events_ability_upcoming_shows_for_owner( array $input ): array {
	$empty = array(
		'owner_type' => '',
		'upcoming'   => array(),
	);
	if ( ! function_exists( 'ec_parse_link_page_owner_reference' ) || ! function_exists( 'ec_get_blog_id' ) ) {
		return $empty;
	}

	$owner = ec_parse_link_page_owner_reference( $input['owner_reference'] ?? '' );
	if ( ! is_array( $owner ) ) {
		return $empty;
	}

	$taxonomy = $owner['subtype'];
	$term_id  = $owner['object_id'];
	if ( 'post' === $owner['kind'] && 'artist_profile' === $taxonomy && (int) ec_get_blog_id( 'artist' ) === $owner['blog_id'] && function_exists( 'ec_get_artist_identity' ) ) {
		$identity = ec_get_artist_identity( array( 'profile_id' => $owner['object_id'] ) );
		if ( empty( $identity['binding_valid'] ) || 'publish' !== $identity['status'] ) {
			return $empty;
		}

		// Read-only, like the original Link Pages artist feed.
		$mapped = extrachill_events_resolve_artist_term( $identity['term_id'], false );
		if ( is_wp_error( $mapped ) ) {
			return $empty;
		}
		$taxonomy = 'artist';
		$term_id  = $mapped['term_id'];
	} elseif ( 'term' !== $owner['kind'] || (int) ec_get_blog_id( 'events' ) !== $owner['blog_id'] || ! in_array( $taxonomy, array( 'venue', 'promoter' ), true ) ) {
		return $empty;
	}

	// The delegate validates that the exact term ID exists in this taxonomy.
	$result = extrachill_events_query_events_by_term(
		array(
			'taxonomy' => $taxonomy,
			'term_id'  => $term_id,
			'scope'    => 'upcoming',
			'limit'    => max( 1, min( 25, (int) ( $input['limit'] ?? 10 ) ) ),
		),
		true
	);

	return is_wp_error( $result ) ? $empty : array(
		'owner_type' => $taxonomy,
		'upcoming'   => $result['upcoming'] ?? array(),
	);
}
