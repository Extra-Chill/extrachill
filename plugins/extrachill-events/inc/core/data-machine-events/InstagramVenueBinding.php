<?php
/**
 * Adapt Data Machine's existing event upsert tool for bound Instagram flows.
 *
 * @package ExtraChillEvents
 */

namespace ExtraChillEvents\Core;

use DataMachine\Abilities\HandlerAbilities;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;
use DataMachineEvents\Steps\Upsert\Events\EventUpsertSettings;

final class InstagramVenueBinding {
	public static function register(): void {
		add_filter( 'datamachine_handler_settings', array( self::class, 'registerSettings' ), 20 );
		add_filter( 'datamachine_tools', array( self::class, 'wrapTool' ), 20 );

		// If the optional Data Machine plugin is loaded, it may have cached the stock settings.
		if ( class_exists( HandlerAbilities::class ) ) {
			HandlerAbilities::clearCache();
		}
	}

	/** Extend the handler settings used for flow validation and sanitization. */
	public static function registerSettings( array $settings ): array {
		if ( ( $settings['upsert_event'] ?? null ) instanceof EventUpsertSettings ) {
			require_once __DIR__ . '/InstagramVenueUpsertSettings.php';
			$settings['upsert_event'] = new InstagramVenueUpsertSettings();
		}
		return $settings;
	}

	/** Keep the stock tool schema and execution contract; substitute only the configured class. */
	public static function wrapTool( array $tools ): array {
		$key     = '__handler_tools_upsert_event';
		$factory = $tools[ $key ]['_handler_callable'] ?? null;
		if ( ! is_callable( $factory ) ) {
			return $tools;
		}

		$tools[ $key ]['_handler_callable'] = static function ( array $tools, string $handler, array $config, array $engine ) use ( $factory ): array {
			$tools = $factory( $tools, $handler, $config, $engine );
			if ( EventUpsert::class === ( $tools['upsert_event']['class'] ?? '' ) && ! empty( $tools['upsert_event']['handler_config']['extrachill_default_venue'] ) ) {
				require_once __DIR__ . '/InstagramVenueUpsert.php';
				$tools['upsert_event']['class'] = InstagramVenueUpsert::class;
			}
			return $tools;
		};
		return $tools;
	}
}
