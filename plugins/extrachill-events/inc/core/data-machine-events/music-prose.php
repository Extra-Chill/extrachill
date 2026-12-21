<?php
/**
 * Artist tour and local history prose for Event Details.
 *
 * @package ExtraChillEvents
 */

use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Venue_Taxonomy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supply section HTML; Data Machine Events owns the surrounding prose wrapper.
 */
final class ExtraChill_Events_Music_Prose {

	private const TOUR_LIMIT = 4;
	private const PAST_LIMIT = 8;
	private const MAX_LINKS  = 3;

	/** Register the music prose filter. */
	public static function register(): void {
		add_filter( 'data_machine_events_prose_sections', array( self::class, 'append_sections' ), 10, 3 );
	}

	/**
	 * Append music prose after the default venue section, when data is available.
	 *
	 * @param array<string,string> $sections Existing section HTML keyed by ID.
	 * @param int                  $post_id  Current event ID.
	 * @param array                $context  Pre-resolved venue term ID and data.
	 * @return array<string,string>
	 */
	public static function append_sections( array $sections, int $post_id, array $context ): array {
		if ( $post_id < 1 || ! defined( 'DATA_MACHINE_EVENTS_POST_TYPE' )
			|| DATA_MACHINE_EVENTS_POST_TYPE !== get_post_type( $post_id )
			|| ! function_exists( 'data_machine_events_query_events' )
			|| ! class_exists( EventDatesTable::class ) || ! class_exists( Venue_Taxonomy::class ) ) {
			return $sections;
		}

		$data = self::payload( $post_id, $context );
		if ( empty( $data ) ) {
			return $sections;
		}

		$artist = esc_html( $data['artist'] );
		$links  = array();
		foreach ( $data['upcoming'] as $row ) {
			$link = self::event_link( $row );
			if ( '' !== $link ) {
				$date    = date_i18n( get_option( 'date_format' ), $row['date'] );
				$links[] = $link . ' (' . esc_html( $date ) . ')';
			}
			if ( self::MAX_LINKS === count( $links ) ) {
				break;
			}
		}

		if ( $links ) {
			$list = array_pop( $links );
			if ( $links ) {
				$list = implode( ', ', $links ) . ' ' . esc_html__( 'and', 'extrachill-events' ) . ' ' . $list;
			}
			$paragraph = sprintf(
				/* translators: 1: artist name, 2: linked upcoming event list. */
				__( '%1$s has more upcoming shows on the calendar, including %2$s.', 'extrachill-events' ),
				$artist,
				$list
			);
			$artist_url = esc_url( $data['artist_url'] );
			if ( '' !== $artist_url ) {
				$paragraph .= ' <a href="' . $artist_url . '">' . sprintf(
					/* translators: %s: artist name. */
					esc_html__( 'See all upcoming %s shows.', 'extrachill-events' ),
					$artist
				) . '</a>';
			}
			// Tour dates lead the prose, ahead of the venue section.
			$sections = array(
				'tour' => self::section(
					'tour',
					/* translators: %s: artist name. */
					sprintf( __( 'More from %s', 'extrachill-events' ), $data['artist'] ),
					$paragraph
				),
			) + $sections;
		}

		if ( ! empty( $data['recent'] ) ) {
			$link = self::event_link( $data['recent'] );
			if ( '' !== $link ) {
				$sections['artist_history'] = self::section(
					'artist-city',
					/* translators: 1: artist name, 2: city name. */
					sprintf( __( '%1$s in %2$s', 'extrachill-events' ), $data['artist'], $data['city'] ),
					sprintf(
						/* translators: 1: artist name, 2: city, 3: linked past event, 4: venue name. */
						__( '%1$s has a history in %2$s — most recently %3$s at %4$s.', 'extrachill-events' ),
						$artist,
						esc_html( $data['city'] ),
						$link,
						esc_html( $data['recent']['venue'] )
					)
				);
			}
		}

		return $sections;
	}

	/**
	 * Cache data, not translated HTML, using the calendar's invalidation key.
	 *
	 * @param int   $post_id Current event ID.
	 * @param array $context Pre-resolved venue details.
	 * @return array
	 */
	private static function payload( int $post_id, array $context ): array {
		if ( ! class_exists( CalendarCache::class ) ) {
			return self::build_payload( $post_id, $context );
		}

		$key    = 'extrachill-events-music-prose-' . $post_id . '_' . CalendarCache::get_generation();
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$data = self::build_payload( $post_id, $context );
		set_transient( $key, $data, HOUR_IN_SECONDS );
		return $data;
	}

	/**
	 * Load a bounded upcoming slice and the newest linkable show in the city.
	 *
	 * @param int   $post_id Current event ID.
	 * @param array $context Pre-resolved venue details.
	 * @return array
	 */
	private static function build_payload( int $post_id, array $context ): array {
		$artists = get_the_terms( $post_id, 'artist' );
		if ( is_wp_error( $artists ) || empty( $artists[0]->name ) ) {
			return array();
		}

		$artist     = $artists[0];
		$artist_url = get_term_link( $artist );
		$artist_id  = (int) $artist->term_id;
		$venue_data = $context['venue_data'] ?? array();
		if ( empty( $venue_data ) ) {
			$venue_id = (int) ( $context['venue_term_id'] ?? 0 );
			if ( $venue_id < 1 ) {
				$venues   = get_the_terms( $post_id, 'venue' );
				$venue_id = ( is_wp_error( $venues ) || empty( $venues[0] ) ) ? 0 : (int) $venues[0]->term_id;
			}
			$venue_data = $venue_id > 0 ? Venue_Taxonomy::get_venue_data( $venue_id ) : array();
		}
		$city = trim( (string) ( $venue_data['city'] ?? '' ) );

		$upcoming = array();
		foreach ( self::event_ids( $artist_id, $post_id, 'upcoming', self::TOUR_LIMIT, 'ASC' ) as $id ) {
			$row = self::event_row( $id );
			if ( $row ) {
				$upcoming[] = $row;
			}
		}

		return array(
			'artist'     => $artist->name,
			'artist_url' => is_string( $artist_url ) ? $artist_url : '',
			'city'       => $city,
			'upcoming'   => $upcoming,
			'recent'     => '' === $city ? array() : self::recent_in_city( $artist_id, $post_id, $city ),
		);
	}

	/**
	 * Find the most recent linkable past event from the artist's venue-city slice.
	 *
	 * @param int    $artist_id Artist term ID.
	 * @param int    $post_id   Current event ID to exclude.
	 * @param string $city      Current venue city.
	 * @return array
	 */
	private static function recent_in_city( int $artist_id, int $post_id, string $city ): array {
		$ids = self::event_ids( $artist_id, $post_id, 'past', self::PAST_LIMIT, 'DESC' );
		if ( ! $ids ) {
			return array();
		}

		// Prime venue relationships in bulk; repeated venues share one data lookup.
		_prime_post_caches( $ids, true, false );
		$venue_cache = array();
		foreach ( $ids as $id ) {
			$venues = get_the_terms( $id, 'venue' );
			if ( is_wp_error( $venues ) || empty( $venues ) ) {
				continue;
			}
			$venue_id = (int) $venues[0]->term_id;
			if ( ! isset( $venue_cache[ $venue_id ] ) ) {
				$venue_cache[ $venue_id ] = Venue_Taxonomy::get_venue_data( $venue_id );
			}
			$venue = $venue_cache[ $venue_id ];
			if ( 0 !== strcasecmp( $city, trim( (string) ( $venue['city'] ?? '' ) ) ) ) {
				continue;
			}
			$row = self::event_row( $id );
			if ( $row ) {
				$row['venue'] = (string) ( $venue['name'] ?? '' );
				return $row;
			}
		}

		return array();
	}

	/**
	 * Query bounded event IDs through the canonical Data Machine Events query.
	 *
	 * @param int    $artist_id Artist term ID.
	 * @param int    $post_id   Current event ID to exclude.
	 * @param string $scope     Date scope.
	 * @param int    $limit     Maximum row count.
	 * @param string $order     Date ordering.
	 * @return int[]
	 */
	private static function event_ids( int $artist_id, int $post_id, string $scope, int $limit, string $order ): array {
		$result = data_machine_events_query_events(
			array(
				'scope'       => $scope,
				'tax_filters' => array( 'artist' => array( $artist_id ) ),
				'exclude'     => array( $post_id ),
				'per_page'    => $limit,
				'fields'      => 'ids',
				'order'       => $order,
			)
		);
		return array_map( 'intval', (array) ( $result['posts'] ?? array() ) );
	}

	/**
	 * Resolve a published, dated and linkable event.
	 *
	 * @param int $post_id Candidate event ID.
	 * @return array
	 */
	private static function event_row( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return array();
		}

		$url   = get_permalink( $post );
		$title = get_the_title( $post );
		$dates = EventDatesTable::get( $post_id );
		$date  = empty( $dates->start_datetime ) ? false : strtotime( (string) $dates->start_datetime );
		if ( '' === esc_url( $url ) || '' === $title || false === $date ) {
			return array();
		}

		return array(
			'url'   => $url,
			'title' => $title,
			'date'  => $date,
		);
	}

	/**
	 * Format a linked event title.
	 *
	 * @param array $row Hydrated event data.
	 * @return string
	 */
	private static function event_link( array $row ): string {
		$url = esc_url( $row['url'] );
		if ( '' === $url ) {
			return '';
		}

		return '<a href="' . $url . '">' . esc_html( $row['title'] ) . '</a>';
	}

	/**
	 * Retain the existing Event Details section classes (no new CSS).
	 *
	 * @param string $id        Section class modifier.
	 * @param string $heading   Plain text heading.
	 * @param string $paragraph Paragraph HTML.
	 * @return string
	 */
	private static function section( string $id, string $heading, string $paragraph ): string {
		return '<section class="event-prose-section event-prose--' . esc_attr( $id ) . '">'
			. '<h2 class="event-prose-heading">' . esc_html( $heading ) . '</h2>'
			. '<p>' . wp_kses_post( $paragraph ) . '</p></section>';
	}
}
