<?php
/**
 * Events ability registration.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/** Registers Events-owned abilities after the WordPress ability API loads. */
final class AbilitiesProvider {

	/**
	 * Whether the lifecycle hook has registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Whether abilities have initialized.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/** Register the ability lifecycle hook once. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		// Internal commerce mail lookup is also needed outside authenticated ability requests.
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/CommerceSellerNotifications.php';
		add_action( 'plugins_loaded', array( self::class, 'initialize' ), 25 );
	}

	/** Load and instantiate the established ability groups when the API exists. */
	public static function initialize(): void {
		if ( self::$initialized || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::$initialized = true;
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/register.php';

		$abilities = array(
			'EventRoundupAbilities',
			'EventLocationAlignmentAbilities',
			'LocationEventAbilities',
		);

		$abilities = array_merge(
			$abilities,
			array(
				'VenueMembershipAbilities',
				'VenueOnboardingAbilities',
				'DoorAccessAbilities',
				'VenueCalendarFeedAbilities',
				'VenuePartnerKeyAbilities',
				'PartnerVenueEventsAbilities',
				'VenueProfileAbilities',
				'VenueGraphicsAbilities',
				'ManagedVenueVoicesAbilities',
				'CommerceSellerAbilities',
			)
		);

		if ( class_exists( '\\ExtraChillEvents\\Core\\PromoterAuthorityRepository' ) ) {
			$abilities[] = 'PromoterAuthorityAbilities';
			$abilities[] = 'PromoterWorkspaceAbilities';
		}

		$abilities = array_merge(
			$abilities,
			array(
				'PriorityTermAbilities',
				'PriorityEventAbilities',
				'TicketAbilities',
				'TicketSalesAbilities',
				'ShowTicketReportAbilities',
				'EventPerkAbilities',
				'ManagedEventAbilities',
				'RsvpPassAbilities',
				'GuestListPartyAbilities',
				'GuestListImageAbilities',
				'OwnerGuestListAbilities',
				'LocalSceneDigestGuestAbilities',
				'VenueShowUpdatesAbilities',
				'CityAbilities',
				'VenueDiscoveryAbilities',
				'VenueQualificationAbilities',
				'VenueAddAbilities',
				'VenueExpansionAbilities',
				'UncoveredVenuesAbilities',
				'EventSubmissionAbilities',
				'PendingEventSubmissionsAbility',
				'EventSubmissionReviewReportAbility',
				'MarketReportAbilities',
				'WhereToPlayAbilities',
				'VenueContactAbilities',
				'EventSourceRampAbilities',
				'EventTimeAuditAbilities',
				'FestivalTermRepairAbilities',
				'QualifyDigestAbilities',
				'ArtistUrlImportAbilities',
				'ArtistCoverageAbilities',
			)
		);

		$abilities = apply_filters( 'extrachill_events_ability_classes', $abilities );

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/FlowLocationGuard.php';
		foreach ( $abilities as $ability ) {
			$class = '\\ExtraChillEvents\\Abilities\\' . $ability;
			if ( ! class_exists( $class, false ) ) {
				require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/' . $ability . '.php';
			}
			new $class();
		}
	}
}
