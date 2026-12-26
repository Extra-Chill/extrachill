<?php
/** Bootstrap the native-process WordPress concurrency proof. */

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
require_once __DIR__ . '/booking-attachment-mysql-bootstrap.php';
require_once getenv( 'WP_TESTS_DIR' ) . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		// Load the shared ticket contract and currency units without booting the full Network plugin.
		require_once __DIR__ . '/../../../extrachill-network/inc/commerce/currency.php';
		require_once __DIR__ . '/../../../extrachill-network/inc/commerce/ticket-service-contract.php';
		// Saving a booking configuration purges the venue page from the page cache.
		require_once __DIR__ . '/../../../extrachill-cache/inc/cache-store.php';
		// Booking notifications fall back to the network bot as their actor.
		require_once __DIR__ . '/../../../extrachill-users/inc/core/network-bot-user.php';
		// Events depends on the network team store owned by extrachill-users.
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamMembershipRepository.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamInvitationToken.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamOnboardingAdapter.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamClaimMessages.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamOnboardingAdapters.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamOnboardingRepository.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamOnboardingService.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/TeamInvitationDeliveryWorker.php';
		require __DIR__ . '/../../../extrachill-users/inc/teams/db.php';
		require __DIR__ . '/../../../extrachill-events/extrachill-events.php';
		require dirname( __DIR__, 2 ) . '/extrachill-booking.php';
	}
);

require getenv( 'WP_TESTS_DIR' ) . '/includes/bootstrap.php';

$dme_directory = rtrim( (string) getenv( 'DME_PLUGIN_DIR' ), '/\\' );
if ( '' === $dme_directory ) {
	throw new RuntimeException( 'The native hold proof requires DME_PLUGIN_DIR.' );
}
foreach (
	array(
		'/inc/Core/DateTimeParser.php',
		'/inc/Core/EventDateOnly.php',
		'/inc/Core/EventSpanGuard.php',
		'/inc/Core/EventDatesTable.php',
		'/inc/Core/Event_Post_Type.php',
		'/inc/Core/Venue_Taxonomy.php',
		'/inc/Abilities/AbilityCategories.php',
		'/inc/Abilities/VenueIntervalOverlapAbilities.php',
		'/inc/public-api.php',
	) as $relative_path
) {
	$file = $dme_directory . $relative_path;
	if ( ! is_file( $file ) ) {
		throw new RuntimeException( 'The native hold proof requires the current DME public overlap contract: ' . $relative_path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test bootstrap failure, never rendered as HTML.
	}
	require_once $file;
}
DataMachineEvents\Core\EventDatesTable::create_table();
if ( ! DataMachineEvents\Core\EventDatesTable::table_exists() ) {
	throw new RuntimeException( 'The native hold proof requires the DME event dates table.' );
}
if ( ! function_exists( 'data_machine_events_query_venue_interval_overlaps' ) ) {
	throw new RuntimeException( 'The native hold proof requires the DME venue interval-overlap function.' );
}
