<?php
/**
 * Bounded events-graph reads for the "Where should my band play?" lookup.
 *
 * Every query here is bounded so a request never runs an unbounded
 * GROUP BY over the ~194k-event catalog:
 * - reference reads are scoped to one artist term and capped by LIMIT;
 * - city reads are scoped to one location subtree, the
 *   `datamachine_event_dates` window, the matched artist/genre terms, and
 *   capped by LIMIT;
 * - per-venue and per-event reads take an explicit, already-capped ID list.
 *
 * Runs on the Events site; callers switch blogs first when needed.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/WhereToPlayGraphInterface.php';
require_once dirname( __DIR__ ) . '/FlowLocationGuard.php';
require_once dirname( __DIR__ ) . '/location-normalizer.php';

use ExtraChillEvents\Core\FlowLocationGuard;

/** Reads the artist, venue, location, genre and promoter graph. */
class WhereToPlayGraph implements WhereToPlayGraphInterface {

	/** Event post type owned by data-machine-events. */
	public const POST_TYPE = 'data_machine_events';

	/** Venue tier term meta. */
	public const TIER_META_KEY = '_venue_tier';

	/**
	 * Resolve an Events-site artist term by slug.
	 *
	 * @param string $slug Artist slug.
	 * @return array|null { term_id, name, slug }
	 */
	public function resolve_artist( string $slug ): ?array {
		return $this->resolve_term( 'artist', $slug );
	}

	/**
	 * Resolve a city and its descendant location terms.
	 *
	 * Accepts a slug (`charleston`), a bare name (`Charleston`), `City, ST`
	 * (`Charleston, SC`), `City, State` (`Portland, Oregon`) or `City ST`.
	 * Same-name location terms are disambiguated by their parent state
	 * term; anything unresolved falls back to the exact-slug lookup, so a
	 * bare ambiguous name keeps today's slug behavior (`portland` → Oregon).
	 *
	 * @param string $input City slug or label.
	 * @return array|null { term_id, name, slug, term_ids }
	 */
	public function resolve_city( string $input ): ?array {
		$city = $this->resolve_city_term( $input );
		if ( null === $city ) {
			return null;
		}
		$children         = get_term_children( $city['term_id'], 'location' );
		$city['term_ids'] = array_values( array_unique( array_merge( array( $city['term_id'] ), is_array( $children ) ? array_map( 'intval', $children ) : array() ) ) );
		return $city;
	}

	/**
	 * Split a city label into its city part and an optional state.
	 *
	 * Pure: `Charleston, SC` and `Charleston, South Carolina` both yield
	 * { city: Charleston, state: SC }. `City ST` (no comma) is tolerated
	 * for a two-letter state code. An unknown trailing `, Xyz` is dropped
	 * from the city part but yields no state.
	 *
	 * @param string $input City label.
	 * @return array{city:string,state:string} state is a two-letter code or ''.
	 */
	public static function parse_city_input( string $input ): array {
		$input = trim( (string) preg_replace( '/\s+/', ' ', $input ) );
		$map   = extrachill_events_get_state_abbreviation_map();

		$comma = strrpos( $input, ',' );
		if ( false !== $comma ) {
			$city  = trim( substr( $input, 0, $comma ), " \t,-" );
			$state = self::state_code( trim( substr( $input, $comma + 1 ), " \t." ), $map );
			if ( '' !== $city ) {
				return array(
					'city'  => $city,
					'state' => $state,
				);
			}
			return array(
				'city'  => trim( $input, " \t," ),
				'state' => '',
			);
		}

		if ( preg_match( '/^(.+?)\s+([A-Za-z]{2})$/', $input, $m ) && isset( $map[ strtoupper( $m[2] ) ] ) ) {
			return array(
				'city'  => trim( $m[1] ),
				'state' => strtoupper( $m[2] ),
			);
		}

		return array(
			'city'  => $input,
			'state' => '',
		);
	}

	/**
	 * Normalize a state abbreviation or full name to its two-letter code.
	 *
	 * @param string                $state State label.
	 * @param array<string, string> $map   Abbreviation => full name.
	 * @return string Two-letter code, or '' when unknown.
	 */
	private static function state_code( string $state, array $map ): string {
		if ( '' === $state ) {
			return '';
		}
		$upper = strtoupper( $state );
		if ( isset( $map[ $upper ] ) ) {
			return $upper;
		}
		foreach ( $map as $code => $name ) {
			if ( 0 === strcasecmp( $name, $state ) ) {
				return (string) $code;
			}
		}
		return '';
	}

	/**
	 * Resolve the city term itself (without descendants).
	 *
	 * @param string $input City slug or label.
	 * @return array|null { term_id, name, slug }
	 */
	private function resolve_city_term( string $input ): ?array {
		$input = trim( $input );
		if ( '' === $input ) {
			return null;
		}

		$parsed = self::parse_city_input( $input );
		if ( '' !== $parsed['city'] ) {
			$candidates = get_terms(
				array(
					'taxonomy'   => 'location',
					'name'       => $parsed['city'],
					'hide_empty' => false,
					'number'     => 25,
				)
			);
			if ( is_array( $candidates ) && ! empty( $candidates ) ) {
				$picked = FlowLocationGuard::pickLocationCandidate(
					$candidates,
					$parsed['state'],
					null,
					static function ( $candidate ): string {
						if ( (int) $candidate->parent <= 0 ) {
							return '';
						}
						$parent = get_term( (int) $candidate->parent, 'location' );
						return ( $parent && ! is_wp_error( $parent ) ) ? (string) $parent->name : '';
					},
					static fn() => null
				);
				if ( is_object( $picked ) ) {
					return self::term_row( $picked );
				}
			}
		}

		$term = $this->resolve_term( 'location', $input );
		if ( null === $term && $parsed['city'] !== $input ) {
			$term = $this->resolve_term( 'location', $parsed['city'] );
		}
		return $term;
	}

	/**
	 * The reference artist's events in a date window, newest first.
	 *
	 * @param int    $artist_id Artist term ID.
	 * @param string $since     Window start (Y-m-d H:i:s).
	 * @param string $until     Window end (Y-m-d H:i:s).
	 * @param int    $limit     Row cap.
	 * @return int[] Event post IDs.
	 */
	public function reference_events( int $artist_id, string $since, string $until, int $limit ): array {
		global $wpdb;

		$dates = $wpdb->prefix . 'datamachine_event_dates';
		// Table names come from $wpdb; all values are bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				JOIN {$dates} ed ON ed.post_id = p.ID
				JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND tt.taxonomy = 'artist' AND tt.term_id = %d
				AND ed.start_datetime >= %s AND ed.start_datetime <= %s
				ORDER BY ed.start_datetime DESC
				LIMIT %d",
				self::POST_TYPE,
				$artist_id,
				$since,
				$until,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Terms of one taxonomy attached to a capped list of events.
	 *
	 * @param int[]  $event_ids Event post IDs (already capped by the caller).
	 * @param string $taxonomy  Taxonomy slug.
	 * @return array<int,array<int,array>> event_id => term_id => { term_id, name, slug }
	 */
	public function event_terms( array $event_ids, string $taxonomy ): array {
		global $wpdb;

		$event_ids = array_values( array_filter( array_map( 'intval', $event_ids ) ) );
		if ( empty( $event_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		// Generated placeholders; every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id AS event_id, t.term_id, t.name, t.slug
				FROM {$wpdb->term_relationships} tr
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tt.taxonomy = %s AND tr.object_id IN ($placeholders)",
				$taxonomy,
				...$event_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->event_id ][ (int) $row->term_id ] = array(
				'term_id' => (int) $row->term_id,
				'name'    => html_entity_decode( (string) $row->name, ENT_QUOTES, 'UTF-8' ),
				'slug'    => (string) $row->slug,
			);
		}
		return $map;
	}

	/**
	 * Artists who played a capped list of venues in the window.
	 *
	 * Bounded by the venue list, the date window and LIMIT.
	 *
	 * @param int[]  $venue_ids Venue term IDs.
	 * @param string $since     Window start.
	 * @param string $until     Window end.
	 * @param int[]  $exclude   Artist term IDs to skip.
	 * @param int    $limit     Row cap.
	 * @return int[] Artist term IDs, most shared rooms first.
	 */
	public function shared_venue_artists( array $venue_ids, string $since, string $until, array $exclude, int $limit ): array {
		global $wpdb;

		$venue_ids = array_values( array_filter( array_map( 'intval', $venue_ids ) ) );
		if ( empty( $venue_ids ) ) {
			return array();
		}
		$exclude = array_values( array_filter( array_map( 'intval', $exclude ) ) );
		$exclude = empty( $exclude ) ? array( 0 ) : $exclude;

		$dates       = $wpdb->prefix . 'datamachine_event_dates';
		$venue_holes = implode( ',', array_fill( 0, count( $venue_ids ), '%d' ) );
		$skip_holes  = implode( ',', array_fill( 0, count( $exclude ), '%d' ) );
		// Generated placeholders; every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT a_tt.term_id FROM {$wpdb->posts} p
				JOIN {$dates} ed ON ed.post_id = p.ID
				JOIN {$wpdb->term_relationships} v_tr ON v_tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} v_tt ON v_tt.term_taxonomy_id = v_tr.term_taxonomy_id
				JOIN {$wpdb->term_relationships} a_tr ON a_tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} a_tt ON a_tt.term_taxonomy_id = a_tr.term_taxonomy_id
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND ed.start_datetime >= %s AND ed.start_datetime <= %s
				AND v_tt.taxonomy = 'venue' AND v_tt.term_id IN ($venue_holes)
				AND a_tt.taxonomy = 'artist' AND a_tt.term_id NOT IN ($skip_holes)
				GROUP BY a_tt.term_id
				ORDER BY COUNT(DISTINCT v_tt.term_id) DESC, a_tt.term_id ASC
				LIMIT %d",
				self::POST_TYPE,
				$since,
				$until,
				...array_merge( $venue_ids, $exclude, array( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * City events in the window that carry a matched artist or genre.
	 *
	 * @param int[]  $location_ids City location term IDs.
	 * @param string $since        Window start.
	 * @param string $until        Window end.
	 * @param int[]  $artist_ids   Similar artist term IDs.
	 * @param int[]  $genre_ids    Reference genre term IDs.
	 * @param int    $limit        Row cap.
	 * @return array<int,array> event_id => { event_id, title, start, url }
	 */
	public function city_events( array $location_ids, string $since, string $until, array $artist_ids, array $genre_ids, int $limit ): array {
		global $wpdb;

		$location_ids = array_values( array_filter( array_map( 'intval', $location_ids ) ) );
		$artist_ids   = array_values( array_filter( array_map( 'intval', $artist_ids ) ) );
		$genre_ids    = array_values( array_filter( array_map( 'intval', $genre_ids ) ) );
		if ( empty( $location_ids ) || ( empty( $artist_ids ) && empty( $genre_ids ) ) ) {
			return array();
		}
		$artist_ids = empty( $artist_ids ) ? array( 0 ) : $artist_ids;
		$genre_ids  = empty( $genre_ids ) ? array( 0 ) : $genre_ids;

		$dates          = $wpdb->prefix . 'datamachine_event_dates';
		$location_holes = implode( ',', array_fill( 0, count( $location_ids ), '%d' ) );
		$artist_holes   = implode( ',', array_fill( 0, count( $artist_ids ), '%d' ) );
		$genre_holes    = implode( ',', array_fill( 0, count( $genre_ids ), '%d' ) );
		// Generated placeholders; every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID AS event_id, p.post_title, ed.start_datetime
				FROM {$wpdb->posts} p
				JOIN {$dates} ed ON ed.post_id = p.ID
				JOIN {$wpdb->term_relationships} l_tr ON l_tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} l_tt ON l_tt.term_taxonomy_id = l_tr.term_taxonomy_id
				JOIN {$wpdb->term_relationships} m_tr ON m_tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} m_tt ON m_tt.term_taxonomy_id = m_tr.term_taxonomy_id
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND ed.start_datetime >= %s AND ed.start_datetime <= %s
				AND l_tt.taxonomy = 'location' AND l_tt.term_id IN ($location_holes)
				AND ( ( m_tt.taxonomy = 'artist' AND m_tt.term_id IN ($artist_holes) )
					OR ( m_tt.taxonomy = 'genre' AND m_tt.term_id IN ($genre_holes) ) )
				ORDER BY ed.start_datetime DESC
				LIMIT %d",
				self::POST_TYPE,
				$since,
				$until,
				...array_merge( $location_ids, $artist_ids, $genre_ids, array( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$events = array();
		foreach ( (array) $rows as $row ) {
			$event_id            = (int) $row->event_id;
			$events[ $event_id ] = array(
				'event_id' => $event_id,
				'title'    => html_entity_decode( (string) $row->post_title, ENT_QUOTES, 'UTF-8' ),
				'start'    => (string) $row->start_datetime,
				'url'      => (string) get_permalink( $event_id ),
			);
		}
		return $events;
	}

	/**
	 * Show counts in the window for a capped venue list.
	 *
	 * @param int[]  $venue_ids Venue term IDs (capped by the caller).
	 * @param string $since     Window start.
	 * @param string $until     Window end.
	 * @return array<int,int> venue_id => shows.
	 */
	public function venue_show_counts( array $venue_ids, string $since, string $until ): array {
		global $wpdb;

		$venue_ids = array_values( array_filter( array_map( 'intval', $venue_ids ) ) );
		if ( empty( $venue_ids ) ) {
			return array();
		}

		$dates        = $wpdb->prefix . 'datamachine_event_dates';
		$placeholders = implode( ',', array_fill( 0, count( $venue_ids ), '%d' ) );
		// Generated placeholders; every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id AS venue_id, COUNT(DISTINCT p.ID) AS shows
				FROM {$wpdb->posts} p
				JOIN {$dates} ed ON ed.post_id = p.ID
				JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE p.post_type = %s AND p.post_status = 'publish'
				AND ed.start_datetime >= %s AND ed.start_datetime <= %s
				AND tt.taxonomy = 'venue' AND tt.term_id IN ($placeholders)
				GROUP BY tt.term_id",
				self::POST_TYPE,
				$since,
				$until,
				...$venue_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->venue_id ] = (int) $row->shows;
		}
		return $counts;
	}

	/**
	 * Name, slug, link and tier for a capped venue list.
	 *
	 * @param int[] $venue_ids Venue term IDs.
	 * @return array<int,array> venue_id => { name, slug, url, tier }
	 */
	public function venue_details( array $venue_ids ): array {
		$venue_ids = array_values( array_filter( array_map( 'intval', $venue_ids ) ) );
		if ( empty( $venue_ids ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'               => 'venue',
				'include'                => $venue_ids,
				'hide_empty'             => false,
				'number'                 => count( $venue_ids ),
				'update_term_meta_cache' => true,
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$url                         = get_term_link( $term );
			$out[ (int) $term->term_id ] = array(
				'name' => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
				'slug' => (string) $term->slug,
				'url'  => is_wp_error( $url ) ? '' : (string) $url,
				'tier' => sanitize_key( (string) get_term_meta( (int) $term->term_id, self::TIER_META_KEY, true ) ),
			);
		}
		return $out;
	}

	/**
	 * Public archive links for a capped artist list.
	 *
	 * @param int[] $artist_ids Artist term IDs.
	 * @return array<int,string> artist_id => URL.
	 */
	public function artist_urls( array $artist_ids ): array {
		$out = array();
		foreach ( array_values( array_filter( array_map( 'intval', $artist_ids ) ) ) as $artist_id ) {
			$url               = get_term_link( $artist_id, 'artist' );
			$out[ $artist_id ] = is_wp_error( $url ) ? '' : (string) $url;
		}
		return $out;
	}

	/**
	 * Resolve a term by slug.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug.
	 * @return array|null
	 */
	private function resolve_term( string $taxonomy, string $slug ): ?array {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}
		$term = get_term_by( 'slug', $slug, $taxonomy );
		if ( ! $term ) {
			return null;
		}
		return self::term_row( $term );
	}

	/**
	 * Shape a term object as { term_id, name, slug }.
	 *
	 * @param object $term Term-like object.
	 * @return array
	 */
	private static function term_row( $term ): array {
		$vars = get_object_vars( $term );
		return array(
			'term_id' => (int) ( $vars['term_id'] ?? 0 ),
			'name'    => html_entity_decode( (string) ( $vars['name'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
			'slug'    => (string) ( $vars['slug'] ?? '' ),
		);
	}
}
