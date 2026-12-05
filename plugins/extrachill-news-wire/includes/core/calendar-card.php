<?php
/**
 * "On the calendar" card for single Festival Wire posts.
 *
 * Links a wire story to the Events calendar listings (dates, venue, tickets)
 * for the festivals and artists it is tagged with, and links the story's
 * artist terms to their network artist / events / blog pages.
 *
 * Reuses existing primitives only — no new REST namespace, no parallel lookup:
 *  - `extrachill_get_cross_site_term_links()` (extrachill-network) gates which
 *    terms have upcoming events (it reads the Events bulk upcoming-count cache)
 *    and supplies the artist destination links.
 *  - `data-machine-events/events-by-term` (Events-owned ability), called through
 *    `ec_cross_site_rest_request()` against the events site, supplies the rows.
 *
 * The assembled result is cached per post in a transient keyed by the post's
 * festival + artist term IDs, so a wire page view never triggers an uncached
 * cross-blog query.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maximum events shown in the card.
 */
const EC_WIRE_CALENDAR_CARD_MAX_EVENTS = 3;

/**
 * Maximum terms per taxonomy considered for lookups (bounds cross-site work).
 */
const EC_WIRE_CALENDAR_CARD_MAX_TERMS = 4;

/**
 * Cache lifetime (seconds) for a fully resolved card.
 */
const EC_WIRE_CALENDAR_CARD_TTL = 3600;

/**
 * Cache lifetime (seconds) when an events lookup failed (retry soon).
 */
const EC_WIRE_CALENDAR_CARD_FAILURE_TTL = 300;

/**
 * Transport timeout (seconds) for the decorative events lookup.
 */
const EC_WIRE_CALENDAR_CARD_TIMEOUT = 3;

/**
 * Site keys an artist term may link out to, in display order.
 */
const EC_WIRE_CALENDAR_CARD_ARTIST_SITES = array( 'artist', 'events', 'main' );

/**
 * Get a post's terms for a taxonomy, bounded and error-safe.
 *
 * @param int    $post_id  Post ID.
 * @param string $taxonomy Taxonomy slug.
 * @return WP_Term[]
 */
function ec_wire_calendar_card_terms( $post_id, $taxonomy ) {
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return array();
	}

	$terms = get_the_terms( $post_id, $taxonomy );
	if ( empty( $terms ) || is_wp_error( $terms ) ) {
		return array();
	}

	return array_slice( array_values( $terms ), 0, EC_WIRE_CALENDAR_CARD_MAX_TERMS );
}

/**
 * Resolve (cached) calendar card data for a wire post.
 *
 * @param int $post_id Post ID.
 * @return array{events: array[], artists: array[]}
 */
function ec_wire_calendar_card_get_data( $post_id ) {
	$empty   = array(
		'events'  => array(),
		'artists' => array(),
	);
	$post_id = (int) $post_id;
	if ( $post_id < 1 ) {
		return $empty;
	}

	$terms_by_taxonomy = array(
		'festival' => ec_wire_calendar_card_terms( $post_id, 'festival' ),
		'artist'   => ec_wire_calendar_card_terms( $post_id, 'artist' ),
	);
	if ( empty( $terms_by_taxonomy['festival'] ) && empty( $terms_by_taxonomy['artist'] ) ) {
		return $empty;
	}

	$signature = array();
	foreach ( $terms_by_taxonomy as $taxonomy => $terms ) {
		$signature[ $taxonomy ] = wp_list_pluck( $terms, 'term_id' );
	}
	$cache_key = 'ec_wire_calendar_card_' . $post_id . '_' . md5( (string) wp_json_encode( $signature ) );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) && isset( $cached['events'], $cached['artists'] ) ) {
		return $cached;
	}

	$failed = false;
	$data   = array(
		'events'  => ec_wire_calendar_card_resolve_events( $terms_by_taxonomy, $failed ),
		'artists' => ec_wire_calendar_card_resolve_artist_links( $terms_by_taxonomy['artist'] ),
	);

	set_transient( $cache_key, $data, $failed ? EC_WIRE_CALENDAR_CARD_FAILURE_TTL : EC_WIRE_CALENDAR_CARD_TTL );

	return $data;
}

/**
 * Whether the network says a term has upcoming events on the events site.
 *
 * @param WP_Term $term     Term.
 * @param string  $taxonomy Taxonomy slug.
 * @return bool
 */
function ec_wire_calendar_card_term_has_upcoming( $term, $taxonomy ) {
	if ( ! function_exists( 'extrachill_get_cross_site_term_links' ) ) {
		return false;
	}

	foreach ( (array) extrachill_get_cross_site_term_links( $term, $taxonomy ) as $link ) {
		if ( is_array( $link ) && 'events' === ( $link['site_key'] ?? '' ) && (int) ( $link['count'] ?? 0 ) > 0 ) {
			return true;
		}
	}

	return false;
}

/**
 * Collect upcoming events for the post's festival and artist terms.
 *
 * Festival matches come first; rows are de-duplicated by permalink, sorted by
 * start date and capped.
 *
 * @param array $terms_by_taxonomy Map of taxonomy => WP_Term[].
 * @param bool  $failed            Set to true when any lookup failed.
 * @return array[] Normalized event rows.
 */
function ec_wire_calendar_card_resolve_events( array $terms_by_taxonomy, &$failed ) {
	if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
		return array();
	}

	$events = array();
	foreach ( $terms_by_taxonomy as $taxonomy => $terms ) {
		foreach ( $terms as $term ) {
			if ( count( $events ) >= EC_WIRE_CALENDAR_CARD_MAX_EVENTS ) {
				break 2;
			}
			if ( ! ec_wire_calendar_card_term_has_upcoming( $term, $taxonomy ) ) {
				continue;
			}

			$rows = ec_wire_calendar_card_request_events( $taxonomy, (string) $term->slug );
			if ( is_wp_error( $rows ) ) {
				$failed = true;
				continue;
			}

			foreach ( $rows as $row ) {
				$event = ec_wire_calendar_card_normalize_event( $row );
				if ( $event && ! isset( $events[ $event['url'] ] ) ) {
					$events[ $event['url'] ] = $event;
				}
			}
		}
	}

	$events = array_values( $events );
	usort(
		$events,
		static function ( $a, $b ) {
			return strcmp( $a['date_iso'], $b['date_iso'] );
		}
	);

	return array_slice( $events, 0, EC_WIRE_CALENDAR_CARD_MAX_EVENTS );
}

/**
 * Run the Events-owned events-by-term ability on the events site.
 *
 * @param string $taxonomy  Taxonomy slug.
 * @param string $term_slug Term slug.
 * @return array[]|WP_Error Upcoming rows or a transport error.
 */
function ec_wire_calendar_card_request_events( $taxonomy, $term_slug ) {
	// The ability lives only in the events site's plugin stack.
	$force_loopback = static function () {
		return true;
	};

	add_filter( 'ec_cross_site_use_http_loopback', $force_loopback, 10 );
	try {
		$result = ec_cross_site_rest_request(
			'events',
			'GET',
			'/wp-abilities/v1/abilities/data-machine-events/events-by-term/run',
			array(
				'query'   => array(
					'input' => array(
						'taxonomy'  => $taxonomy,
						'term_slug' => $term_slug,
						'scope'     => 'upcoming',
						'limit'     => EC_WIRE_CALENDAR_CARD_MAX_EVENTS,
					),
				),
				'timeout' => EC_WIRE_CALENDAR_CARD_TIMEOUT,
			)
		);
	} finally {
		remove_filter( 'ec_cross_site_use_http_loopback', $force_loopback, 10 );
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result ) ) {
		return new WP_Error( 'ec_wire_calendar_card_invalid_response', 'Unexpected events-by-term response.' );
	}

	return isset( $result['upcoming'] ) && is_array( $result['upcoming'] ) ? $result['upcoming'] : array();
}

/**
 * Normalize one events-by-term row for rendering.
 *
 * @param mixed $row Owner row.
 * @return array|null Normalized row, or null when unusable.
 */
function ec_wire_calendar_card_normalize_event( $row ) {
	if ( ! is_array( $row ) ) {
		return null;
	}

	$title = isset( $row['title'] ) ? trim( wp_strip_all_tags( (string) $row['title'] ) ) : '';
	$url   = isset( $row['permalink'] ) ? (string) $row['permalink'] : '';
	if ( '' === $title || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
		return null;
	}

	$relationships = isset( $row['relationships'] ) && is_array( $row['relationships'] ) ? $row['relationships'] : array();

	$venue = '';
	if ( ! empty( $relationships['venue']['name'] ) ) {
		$venue = (string) $relationships['venue']['name'];
	} elseif ( ! empty( $row['venue_name'] ) ) {
		$venue = (string) $row['venue_name'];
	}

	$city = '';
	if ( ! empty( $relationships['location']['display'] ) ) {
		$city = (string) $relationships['location']['display'];
	} elseif ( ! empty( $relationships['location']['name'] ) ) {
		$city = (string) $relationships['location']['name'];
	}

	return array(
		'title'    => html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ),
		'url'      => $url,
		'date'     => isset( $row['date_display'] ) ? (string) $row['date_display'] : '',
		'date_iso' => isset( $row['date_iso'] ) ? (string) $row['date_iso'] : '',
		'venue'    => $venue,
		'city'     => $city,
	);
}

/**
 * Resolve network destination links for the post's artist terms.
 *
 * @param WP_Term[] $artists Artist terms.
 * @return array[] Link arrays consumable by extrachill_cross_site_link_button().
 */
function ec_wire_calendar_card_resolve_artist_links( array $artists ) {
	if ( empty( $artists ) || ! function_exists( 'extrachill_get_cross_site_term_links' ) ) {
		return array();
	}

	$links = array();
	foreach ( $artists as $term ) {
		$by_site = array();
		foreach ( (array) extrachill_get_cross_site_term_links( $term, 'artist' ) as $link ) {
			$site_key = is_array( $link ) ? (string) ( $link['site_key'] ?? '' ) : '';
			if ( in_array( $site_key, EC_WIRE_CALENDAR_CARD_ARTIST_SITES, true ) && ! empty( $link['url'] ) ) {
				$by_site[ $site_key ] = $link;
			}
		}

		foreach ( EC_WIRE_CALENDAR_CARD_ARTIST_SITES as $site_key ) {
			if ( isset( $by_site[ $site_key ] ) ) {
				$links[] = $by_site[ $site_key ];
			}
		}
	}

	return $links;
}

/**
 * Tag an outbound URL for cross-site click measurement when the helper exists.
 *
 * @param string $url      URL.
 * @param string $site_key Destination site key.
 * @return string
 */
function ec_wire_calendar_card_tag_url( $url, $site_key ) {
	if ( function_exists( 'extrachill_network_bridge_tag_url' ) ) {
		return (string) extrachill_network_bridge_tag_url( $url, $site_key, 'extrachill_wire' );
	}

	return $url;
}

/**
 * Render the calendar card and artist links for a wire post.
 *
 * Renders nothing when there are no matching upcoming events and no artist
 * destinations.
 *
 * @param int $post_id Post ID.
 */
function ec_wire_render_calendar_card( $post_id ) {
	$data = ec_wire_calendar_card_get_data( $post_id );

	if ( ! empty( $data['events'] ) ) {
		echo '<section class="related-tax-section festival-wire-calendar-card" aria-labelledby="wire-calendar-card-header">';
		echo '<h3 class="related-tax-header" id="wire-calendar-card-header">' . esc_html__( 'On the calendar', 'extrachill' ) . '</h3>';
		echo '<ul class="festival-wire-calendar-events">';
		foreach ( $data['events'] as $event ) {
			$meta = array_filter( array( $event['date'], implode( ', ', array_filter( array( $event['venue'], $event['city'] ) ) ) ) );
			echo '<li class="festival-wire-calendar-event">';
			printf(
				'<a class="festival-wire-calendar-event-link" href="%s">%s</a>',
				esc_url( ec_wire_calendar_card_tag_url( $event['url'], 'events' ) ),
				esc_html( $event['title'] )
			);
			if ( ! empty( $meta ) ) {
				echo '<span class="festival-wire-calendar-event-meta">' . esc_html( implode( ' · ', $meta ) ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '</section>';
	}

	if ( ! empty( $data['artists'] ) && function_exists( 'extrachill_cross_site_link_button' ) ) {
		echo '<section class="related-tax-section festival-wire-artist-links" aria-labelledby="wire-artist-links-header">';
		echo '<h3 class="related-tax-header" id="wire-artist-links-header">' . esc_html__( 'Artists in this story', 'extrachill' ) . '</h3>';
		echo '<div class="ec-cross-site-links">';
		foreach ( $data['artists'] as $link ) {
			$link['url'] = ec_wire_calendar_card_tag_url( (string) $link['url'], (string) ( $link['site_key'] ?? '' ) );
			extrachill_cross_site_link_button( $link, 'festival-wire-artist-link' );
		}
		echo '</div>';
		echo '</section>';
	}
}

/**
 * Hook: render the calendar card on single wire posts, before the network bridge.
 */
function ec_wire_calendar_card() {
	if ( ! is_singular( 'festival_wire' ) ) {
		return;
	}

	ec_wire_render_calendar_card( (int) get_the_ID() );
}
add_action( 'extrachill_after_post_content', 'ec_wire_calendar_card', 5 );
