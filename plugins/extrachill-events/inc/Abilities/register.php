<?php
/**
 * Events-Domain Abilities Registration
 *
 * Registers the extrachill-events ability category and loads all
 * events-domain ability files.  Each file self-registers on the
 * wp_abilities_api_init hook.
 *
 * @package ExtraChillEvents
 * @since   0.19.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_categories_init', 'extrachill_events_register_abilities_category' );

/**
 * Register the events-domain ability category.
 */
function extrachill_events_register_abilities_category(): void {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	// The wp_abilities_api_categories_init action can fire more than once per
	// request on multisite; guard against re-registering an already-registered
	// category to avoid a _doing_it_wrong notice.
	if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'extrachill-events' ) ) {
		return;
	}

	wp_register_ability_category(
		'extrachill-events',
		array(
			'label'       => __( 'Extra Chill Events', 'extrachill-events' ),
			'description' => __( 'Events calendar, filters, geocoding, venue lookup, submissions, and upcoming-count queries.', 'extrachill-events' ),
		)
	);
}

// Load ability files — each self-registers on wp_abilities_api_init.
// Note: events-submit was removed as a pure pass-through wrapper around
// extrachill/submit-event. extrachill-api now calls the underlying ability
// directly. See Extra-Chill/extrachill-events#104.
require_once __DIR__ . '/events-calendar.php';
require_once __DIR__ . '/events-filters.php';
require_once __DIR__ . '/events-locations.php';
require_once __DIR__ . '/events-geocode.php';
require_once __DIR__ . '/events-upcoming-counts.php';
require_once __DIR__ . '/events-list-venues.php';
require_once __DIR__ . '/events-get-venue.php';
require_once __DIR__ . '/events-public-entity-projections.php';
require_once __DIR__ . '/events-check-venue-duplicate.php';
require_once __DIR__ . '/events-by-artist.php';
require_once __DIR__ . '/events-tonight.php';
require_once __DIR__ . '/upcoming-shows-for-owner.php';
