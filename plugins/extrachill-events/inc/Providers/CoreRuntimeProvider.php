<?php
/**
 * Shared Events runtime prerequisites.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/** Loads core services shared by multiple feature providers. */
final class CoreRuntimeProvider {

	/**
	 * Whether shared runtime files have loaded.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Register shared qualification and service-authority prerequisites once. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		// Canonical load site for RecurringScheduleGate. Shared by Events services
		// and by extrachill-booking, which relies on the class, never an Events path.
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/RecurringScheduleGate.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/GenreSync.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/genre-sync.php';
		extrachill_events_init_genre_sync();
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/priority-boost-service-authority.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ticket-service-authority.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdict.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdictsTable.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyVerdictResolver.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/PlatformDetector.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyFingerprinter.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/VenueExpansionRunner.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/EventSourceRampEvaluator.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/RsvpPassesTable.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/GuestListPartiesTable.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ArtistCoverageSync.php';
		\ExtraChillEvents\Core\ArtistCoverageSync::register();
		self::load_operator_services();
	}

	/**
	 * Load the services behind the extrachill-cli operator commands.
	 *
	 * The `wp extrachill events|venues|artists` adapters live in
	 * extrachill-cli; the qualification, flow, location, and classification
	 * logic they call stays here. Loading declares classes only.
	 */
	private static function load_operator_services(): void {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyCohortDeriver.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifyStatsReport.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowOps.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowHelpers.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/VenueRequalifier.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowLocationGuard.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowLocationRepairer.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/LocationIntegrityAuditor.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/QualifiedRootLocation.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/RootLocationRepair.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/RootLocationReconciler.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/GenreProjectionBackfill.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/VenueTierClassifier.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ArtistGenreClassifier.php';
	}
}
