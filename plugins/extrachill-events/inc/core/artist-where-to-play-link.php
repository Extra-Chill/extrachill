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
 * - Artist platform: reads the home city from any blog through the site
 *   contract (extrachill_events_artist_home_city_for_term(), contract.php).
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

// Home-city resolution (extrachill_events_artist_home_city() and helpers)
// lives in the site contract so other blogs can call it in-process.
require_once dirname( __DIR__, 2 ) . '/contract.php';

/** CTA id for where-to-play link clicks (EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK). */
const EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA = 'where_to_play_link';

/** Surfaces that may render the link (EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES). */
const EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES = array(
	'events_artist_archive',
	'artist_claim_confirmation',
	'artist_platform_manage',
);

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
