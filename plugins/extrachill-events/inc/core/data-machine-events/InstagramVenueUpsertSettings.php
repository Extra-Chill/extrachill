<?php
/**
 * Register the venue default as a validated Data Machine handler setting.
 *
 * @package ExtraChillEvents
 */

namespace ExtraChillEvents\Core;

use DataMachineEvents\Steps\Upsert\Events\EventUpsertSettings;

/** Stores the default separately from Data Machine's authoritative venue ID. */
final class InstagramVenueUpsertSettings extends EventUpsertSettings {
	public static function get_fields( array $current_config = array() ): array {
		return parent::get_fields( $current_config ) + array(
			'extrachill_default_venue' => array(
				'type'        => 'number',
				'label'       => __( 'Instagram default venue term ID', 'extrachill-events' ),
				'description' => __( 'Use only for a venue-owned Instagram flow. Does not override off-site shows.', 'extrachill-events' ),
			),
		);
	}

	public static function sanitize( array $raw_settings ): array {
		$settings = parent::sanitize( $raw_settings );
		$term_id  = (int) ( $raw_settings['extrachill_default_venue'] ?? 0 );
		if ( $term_id > 0 ) {
			$settings['extrachill_default_venue'] = $term_id;
		}
		return $settings;
	}
}
