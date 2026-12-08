<?php
/**
 * "Where should you play next?" links from artist surfaces (extrachill#2332).
 *
 * Points artists at the live booking-intel lookup (/where-to-play/, see
 * inc/templates/where-to-play.php) with their own artist and home city
 * prefilled, so the page runs the lookup on arrival.
 *
 * - Events artist archive: a small secondary link after the claim CTA, for
 *   claimed and unclaimed artists alike.
 * - Claim confirmation: the same link, hidden inside the claim container
 *   until the claim script reports a submitted claim.
 * - Artist platform: builds the same URL through
 *   extrachill_events_where_to_play_url() when this plugin is loaded.
 *
 * Artist pages are page-cached for logged-out visitors, so nothing here reads
 * the visitor. The home city is the artist's most frequent event city, then
 * the claimed profile's Local Scene, and is cached per term.
 *
 * Clicks are tracked by the analytics plugin's delegated CTA listener:
 * `data-ec-track` names the CTA and `data-ec-track-placement` carries the
 * surface from a fixed enum. No names, emails or URLs are added.
 *
 * Links carry rel="nofollow" so crawlers do not fan out across lookups
 * (extrachill#2358).
 *
 * Only extrachill theme design-system classes are used. See
 * ArtistWhereToPlayLinkTest.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/artist-claim-term-state.php';

/** CTA id for where-to-play link clicks (EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK). */
const EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA = 'where_to_play_link';

/** Surfaces that may render the link (EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES). */
const EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES = array(
	'events_artist_archive',
	'artist_claim_confirmation',
	'artist_platform_manage',
);

/** Transient prefix for an artist term's computed home city. */
const EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX = 'ec_artist_home_city_';

/** How long a computed home city is reused. */
const EXTRACHILL_EVENTS_ARTIST_HOME_CITY_TTL = 12 * 3600;

/**
 * URL of the where-to-play lookup for an artist, with an optional city.
 *
 * Works from any network site: the Events site URL comes from the network
 * site map when available. `city` is omitted when empty, so the page
 * prefills the artist only.
 *
 * @param string $artist_slug Events artist term slug (or profile slug).
 * @param string $city        City label such as "Charleston, SC", or ''.
 * @return string
 */
function extrachill_events_where_to_play_url( string $artist_slug, string $city = '' ): string {
	$base = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'events' ) : '';
	if ( '' === $base ) {
		$base = (string) home_url( '/' );
	}
	$args = array( 'artist' => sanitize_title( $artist_slug ) );
	$city = trim( sanitize_text_field( $city ) );
	if ( '' !== $city ) {
		$args['city'] = $city;
	}
	return rtrim( $base, '/' ) . '/where-to-play/?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}

/**
 * Read the lookup params from a query array (the page passes $_GET).
 *
 * The lookup runs only when both are present; one param only prefills.
 *
 * @param array $query Raw query args.
 * @return array{artist:string,city:string,run:bool}
 */
function extrachill_events_where_to_play_params( array $query ): array {
	$read   = static function ( string $key ) use ( $query ): string {
		if ( ! isset( $query[ $key ] ) || ! is_scalar( $query[ $key ] ) ) {
			return '';
		}
		return trim( sanitize_text_field( wp_unslash( (string) $query[ $key ] ) ) );
	};
	$artist = $read( 'artist' );
	$city   = $read( 'city' );
	return array(
		'artist' => $artist,
		'city'   => $city,
		'run'    => '' !== $artist && '' !== $city,
	);
}

/**
 * What the artist field shows: the reference's display name after a
 * successful lookup (links pass a slug), else what was submitted.
 *
 * @param string $artist Submitted artist value.
 * @param mixed  $result Lookup result, WP_Error or null.
 * @return string
 */
function extrachill_events_where_to_play_artist_field( string $artist, $result ): string {
	if ( is_array( $result ) && isset( $result['reference']['name'] ) && '' !== (string) $result['reference']['name'] ) {
		return (string) $result['reference']['name'];
	}
	return $artist;
}

/**
 * Pick the most frequent city-depth location from per-location show counts.
 *
 * Ties go to the lower term ID, so the pick is stable across renders.
 *
 * @param array<int,int> $counts  location term ID => show count.
 * @param callable       $is_city Receives a term ID, returns whether it is a city.
 * @return int Location term ID, or 0.
 */
function extrachill_events_pick_home_city_term( array $counts, callable $is_city ): int {
	$best_id    = 0;
	$best_count = 0;
	foreach ( $counts as $term_id => $count ) {
		$term_id = (int) $term_id;
		$count   = (int) $count;
		if ( $term_id < 1 || $count < 1 || ! $is_city( $term_id ) ) {
			continue;
		}
		if ( $count > $best_count || ( $count === $best_count && $term_id < $best_id ) ) {
			$best_id    = $term_id;
			$best_count = $count;
		}
	}
	return $best_id;
}

/**
 * Published-show counts per location for one Events artist term.
 *
 * One grouped read over term relationships, capped.
 *
 * @param int $artist_term_id Events artist term ID.
 * @return array<int,int> location term ID => show count.
 */
function extrachill_events_artist_location_counts( int $artist_term_id ): array {
	global $wpdb;
	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb|null $wpdb
	 */
	if ( $artist_term_id < 1 || ! is_object( $wpdb ) ) {
		return array();
	}
	$post_type = defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ? DATA_MACHINE_EVENTS_POST_TYPE : 'data_machine_events';
	// Table names come from $wpdb; all values are bound.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached by the caller per term.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// @phpstan-ignore argument.type (Table names are trusted $wpdb core properties; every variable value is placeholder-bound.)
			"SELECT lt.term_id AS term_id, COUNT(DISTINCT p.ID) AS shows
			FROM {$wpdb->term_relationships} ar
			JOIN {$wpdb->term_taxonomy} att ON att.term_taxonomy_id = ar.term_taxonomy_id
			JOIN {$wpdb->posts} p ON p.ID = ar.object_id
			JOIN {$wpdb->term_relationships} lr ON lr.object_id = ar.object_id
			JOIN {$wpdb->term_taxonomy} lt ON lt.term_taxonomy_id = lr.term_taxonomy_id
			WHERE att.taxonomy = 'artist' AND att.term_id = %d
			AND lt.taxonomy = 'location'
			AND p.post_type = %s AND p.post_status = 'publish'
			GROUP BY lt.term_id
			ORDER BY shows DESC
			LIMIT 25",
			$artist_term_id,
			$post_type
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	$counts = array();
	foreach ( (array) $rows as $row ) {
		$row                             = (array) $row;
		$counts[ (int) $row['term_id'] ] = (int) $row['shows'];
	}
	return $counts;
}

/**
 * Whether a location term is a city (country > state > city).
 *
 * @param int $term_id Location term ID.
 */
function extrachill_events_location_is_city( int $term_id ): bool {
	$ancestors = get_ancestors( $term_id, 'location', 'taxonomy' );
	return count( $ancestors ) >= 2;
}

/**
 * The lookup's city label for a location term: "City, ST" when the parent is
 * a US state, else the city name. Accepted by WhereToPlayGraph::resolve_city().
 *
 * @param int $term_id Location term ID.
 * @return string
 */
function extrachill_events_location_city_label( int $term_id ): string {
	$term = get_term( $term_id, 'location' );
	if ( ! $term instanceof WP_Term ) {
		return '';
	}
	$name   = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
	$parent = (int) $term->parent > 0 ? get_term( (int) $term->parent, 'location' ) : null;
	if ( ! $parent instanceof WP_Term || ! function_exists( 'extrachill_events_get_state_abbreviation_map' ) ) {
		return $name;
	}
	$code = array_search( html_entity_decode( (string) $parent->name, ENT_QUOTES, 'UTF-8' ), extrachill_events_get_state_abbreviation_map(), true );
	return false === $code ? $name : $name . ', ' . $code;
}

/**
 * The claimed artist profile's hometown, when the term is bound to one.
 *
 * Reads the profile's Local Scene (an Events location slug), else its
 * legacy free-text city, from the artist blog.
 *
 * @param WP_Term $term Events artist term.
 * @return string
 */
function extrachill_events_artist_profile_city( WP_Term $term ): string {
	if ( ! function_exists( 'ec_get_blog_id' ) ) {
		return '';
	}
	$state      = extrachill_events_artist_claim_term_state( (int) $term->term_id );
	$profile_id = is_array( $state ) ? (int) $state['artist_id'] : 0;
	$blog_id    = (int) ec_get_blog_id( 'artist' );
	if ( $profile_id < 1 || $blog_id < 1 ) {
		return '';
	}
	switch_to_blog( $blog_id );
	try {
		$scene  = (string) get_post_meta( $profile_id, '_local_support_scene', true );
		$legacy = (string) get_post_meta( $profile_id, '_local_city', true );
	} finally {
		restore_current_blog();
	}
	if ( '' !== $scene ) {
		$location = get_term_by( 'slug', sanitize_title( $scene ), 'location' );
		if ( $location instanceof WP_Term ) {
			return extrachill_events_location_city_label( (int) $location->term_id );
		}
	}
	return trim( sanitize_text_field( $legacy ) );
}

/**
 * An artist's home city for the lookup, cached per term.
 *
 * Most frequent event city first, then the claimed profile's hometown,
 * else '' (the link then prefills the artist only).
 *
 * @param WP_Term $term Events artist term.
 * @return string
 */
function extrachill_events_artist_home_city( WP_Term $term ): string {
	$key    = EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX . (int) $term->term_id;
	$cached = get_transient( $key );
	if ( is_array( $cached ) && isset( $cached['city'] ) ) {
		return (string) $cached['city'];
	}

	$city_id = extrachill_events_pick_home_city_term(
		extrachill_events_artist_location_counts( (int) $term->term_id ),
		'extrachill_events_location_is_city'
	);
	$city    = $city_id > 0 ? extrachill_events_location_city_label( $city_id ) : '';
	if ( '' === $city ) {
		$city = extrachill_events_artist_profile_city( $term );
	}

	set_transient( $key, array( 'city' => $city ), EXTRACHILL_EVENTS_ARTIST_HOME_CITY_TTL );
	return $city;
}

/**
 * The prefilled lookup URL for an Events artist term.
 *
 * @param WP_Term $term Events artist term.
 * @return string
 */
function extrachill_events_artist_where_to_play_url( WP_Term $term ): string {
	return extrachill_events_where_to_play_url( (string) $term->slug, extrachill_events_artist_home_city( $term ) );
}

/**
 * The link markup. Identical for every visitor.
 *
 * rel="nofollow" keeps crawlers from fanning out across artist x city
 * lookups (extrachill#2358, see where-to-play-crawl-guard.php).
 *
 * @param string $url     Lookup URL.
 * @param string $surface One of EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES.
 * @param string $label   Link text (already translated).
 * @return string '' for an unknown surface.
 */
function extrachill_events_where_to_play_link( string $url, string $surface, string $label ): string {
	if ( ! in_array( $surface, EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES, true ) || '' === $url ) {
		return '';
	}
	return '<a class="button-3 button-small" href="' . esc_url( $url ) . '" rel="nofollow" data-ec-track="' . esc_attr( EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA ) . '" data-ec-track-placement="' . esc_attr( $surface ) . '">' . esc_html( $label ) . '</a>';
}

/**
 * Archive markup for one artist term.
 *
 * @param WP_Term $term Events artist term.
 * @return string
 */
function extrachill_events_artist_where_to_play_markup( WP_Term $term ): string {
	if ( 'artist' !== $term->taxonomy ) {
		return '';
	}
	$link = extrachill_events_where_to_play_link(
		extrachill_events_artist_where_to_play_url( $term ),
		'events_artist_archive',
		__( 'Where should you play next?', 'extrachill-events' )
	);
	return '' === $link ? '' : '<p>' . $link . '</p>';
}

/**
 * The claim-confirmation next step, hidden until the claim script reveals it.
 *
 * @param WP_Term $term Events artist term.
 * @return string
 */
function extrachill_events_artist_claim_next_step_markup( WP_Term $term ): string {
	$link = extrachill_events_where_to_play_link(
		extrachill_events_artist_where_to_play_url( $term ),
		'artist_claim_confirmation',
		__( 'Next: find rooms that book acts like you', 'extrachill-events' )
	);
	return '' === $link ? '' : '<p hidden data-artist-claim-next>' . $link . '</p>';
}

/**
 * Render the link in the artist archive header, after the claim CTA.
 *
 * @hook extrachill_events_artist_archive_actions
 * @param mixed $term Events artist term.
 */
function extrachill_events_render_artist_where_to_play_link( $term ): void {
	if ( ! $term instanceof WP_Term ) {
		return;
	}
	echo extrachill_events_artist_where_to_play_markup( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
}
add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_where_to_play_link', 20 );
