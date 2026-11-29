<?php
/**
 * Badge Styling
 *
 * Map data-machine-events badges to theme badge classes for festival/location/venue styling.
 *
 * Uses data-machine-events' public integration API (DATA_MACHINE_EVENTS_POST_TYPE
 * constant + documented filters) so this code survives internal class refactors
 * in DM-events.
 *
 * @package ExtraChillEvents
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Initialize badge styling hooks
 */
function extrachill_events_init_badge_styling() {
	if ( ! defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ) {
		return;
	}

	add_filter( 'data_machine_events_badge_wrapper_classes', 'extrachill_events_add_wrapper_classes', 10, 2 );
	add_filter( 'data_machine_events_badge_classes', 'extrachill_events_add_badge_classes', 10, 4 );
	add_filter( 'data_machine_events_excluded_taxonomies', 'extrachill_events_exclude_taxonomies', 10, 2 );
}

/**
 * Add theme-compatible wrapper class to badge container
 *
 * @param array $wrapper_classes Default wrapper classes from data-machine-events.
 * @param int   $post_id         Event post ID.
 * @return array Enhanced wrapper classes with theme compatibility.
 */
function extrachill_events_add_wrapper_classes( $wrapper_classes, $post_id ) {
	unset( $post_id );
	$wrapper_classes[] = 'taxonomy-badges';
	return $wrapper_classes;
}

/**
 * Map festival/location taxonomies to theme badge classes
 *
 * Preserves theme override classes and adds the generated palette fallback.
 *
 * @param array   $badge_classes  Default badge classes from data-machine-events.
 * @param string  $taxonomy_slug  Taxonomy name (festival, venue, location, etc.).
 * @param WP_Term $term           The taxonomy term object.
 * @param int     $post_id        Event post ID.
 * @return array Enhanced badge classes with taxonomy-specific styling.
 */
function extrachill_events_add_badge_classes( $badge_classes, $taxonomy_slug, $term, $post_id ) {
	unset( $post_id );
	$badge_classes[] = 'taxonomy-badge';

	switch ( $taxonomy_slug ) {
		case 'festival':
			$badge_classes[] = 'festival-badge';
			$badge_classes[] = 'festival-' . esc_attr( $term->slug );
			break;

		case 'location':
			$badge_classes[] = 'location-badge';
			$badge_classes[] = 'location-' . esc_attr( $term->slug );
			break;

		case 'venue':
			$badge_classes[] = 'venue-badge';
			$badge_classes[] = 'venue-' . esc_attr( $term->slug );
			break;

		case 'genre':
			$badge_classes[] = 'genre-badge';
			$badge_classes[] = 'genre-' . esc_attr( $term->slug );
			break;
	}

	if ( function_exists( 'extrachill_taxonomy_badge_palette_class' ) && '' !== $term->slug ) {
		$badge_classes[] = extrachill_taxonomy_badge_palette_class( $taxonomy_slug, $term->slug );
	}

	return $badge_classes;
}

/**
 * Exclude taxonomies from badge and modal display
 *
 * Artist taxonomy excluded everywhere to prevent redundant display with
 * artist-specific metadata.
 *
 * Badge (card) display additionally hides event_type: "Concert" is the type
 * on the overwhelming majority of events, so the chip is clutter on a card
 * and carries almost no information per event (#833). Users narrow by type
 * through the filter modal instead.
 *
 * Modal display exposes location, genre, and event_type: location is the
 * calendar's primary geographic filter, genre is the derived artist fact
 * surfaced by the genre projection (Extra-Chill/extrachill-events#828), and
 * event_type is a small closed vocabulary that fits the modal; the remaining
 * taxonomies are hidden as redundant or noisy in the filter modal.
 *
 * @param array  $excluded Array of taxonomy slugs to exclude.
 * @param string $context  Context identifier: 'badge', 'modal'.
 * @return array Enhanced exclusion array.
 */
function extrachill_events_exclude_taxonomies( $excluded, $context = '' ) {
	$excluded[] = 'artist';

	if ( 'modal' !== $context ) {
		$excluded[] = 'event_type';
		return array_values( array_unique( $excluded ) );
	}

	if ( ! defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ) {
		return array_values( array_unique( $excluded ) );
	}

	$taxonomies = get_object_taxonomies( DATA_MACHINE_EVENTS_POST_TYPE, 'names' );
	if ( empty( $taxonomies ) ) {
		return array_values( array_unique( $excluded ) );
	}

	foreach ( $taxonomies as $taxonomy_slug ) {
		if ( in_array( $taxonomy_slug, array( 'location', 'genre', 'event_type' ), true ) ) {
			continue;
		}

		$excluded[] = $taxonomy_slug;
	}

	return array_values( array_unique( $excluded ) );
}
