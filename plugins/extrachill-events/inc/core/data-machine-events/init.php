<?php
/**
 * DataMachine Events Integration Loader
 *
 * Loads all integration modules and initializes their hooks.
 *
 * @package ExtraChillEvents
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/taxonomy-registration.php';
require_once __DIR__ . '/configuration.php';
require_once __DIR__ . '/ability-capabilities.php';
require_once __DIR__ . '/event-type-vocabulary.php';
require_once __DIR__ . '/music-ingestion.php';
require_once __DIR__ . '/music-prose.php';
require_once __DIR__ . '/festival-names.php';
require_once __DIR__ . '/festival-duplicate-strategy.php';
require_once __DIR__ . '/festival-term-repair.php';
require_once __DIR__ . '/festival-series-check.php';
require_once __DIR__ . '/festivals.php';
require_once __DIR__ . '/venue-tier-vocabulary.php';
require_once __DIR__ . '/import-lockout.php';
require_once __DIR__ . '/badge-styling.php';
require_once __DIR__ . '/button-styling.php';
require_once __DIR__ . '/archive-title.php';
require_once __DIR__ . '/event-type-titles.php';
require_once __DIR__ . '/post-meta.php';
require_once __DIR__ . '/assets.php';
require_once __DIR__ . '/promoter-badges.php';
require_once __DIR__ . '/venue-promos.php';

/**
 * Initialize all DataMachine Events integrations
 */
function extrachill_events_init_data_machine_integration() {
	extrachill_events_init_taxonomy_registration();
	extrachill_events_init_event_type_vocabulary();
	extrachill_events_init_music_ingestion();
	ExtraChill_Events_Music_Prose::register();
	extrachill_events_init_venue_tier_vocabulary();
	extrachill_events_init_import_lockout();
	extrachill_events_init_badge_styling();
	extrachill_events_init_button_styling();
	extrachill_events_init_archive_title();
	extrachill_events_init_event_type_titles();
	extrachill_events_init_post_meta();
	extrachill_events_init_assets();
	extrachill_events_init_promoter_badges();
	extrachill_events_init_venue_promos();
}

/**
 * Initialize the festival rules, whichever plugin loads first.
 *
 * Runs even when Data Machine Events has not loaded yet.
 */
function extrachill_events_init_festival_rules(): void {
	ExtraChill_Events_Festivals::register();
}
