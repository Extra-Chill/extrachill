<?php
/**
 * Optional Data Machine Events integration.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/** Registers the sibling plugin adapter only when its public API is present. */
final class DataMachineEventsProvider {

	/**
	 * Whether the optional adapter has initialized.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Register the optional integration without gating unrelated features. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Providers/EventPublicationEmailProvider.php';
		\ExtraChillEvents\Providers\EventPublicationEmailProvider::register();
		// The binding filters are lazy; install them even if Data Machine Events
		// loads after us. Flow validation and tool resolution happen later.
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/data-machine-events/InstagramVenueBinding.php';
		\ExtraChillEvents\Core\InstagramVenueBinding::register();
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/data-machine-events/init.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/data-machine-events/headless-renderer.php';
		extrachill_events_init_headless_renderer();
		extrachill_events_init_festival_rules();
		if ( defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ) {
			extrachill_events_init_data_machine_integration();
		}
	}
}
