<?php
/**
 * Conditional venue binding for venue-owned Instagram flows.
 *
 * @package ExtraChillEvents
 */

namespace ExtraChillEvents\Core;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueParameterProvider;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;

/** Resolve the bound venue before Data Machine validates or deduplicates the event. */
final class InstagramVenueUpsert extends EventUpsert {
	/** Apply the default before delegating to the normal event upsert. */
	protected function executeUpsert( array $parameters, array $handler_config ): array {
		$parameters['engine'] = self::bindVenue( $parameters['engine'], $parameters, (int) ( $handler_config['extrachill_default_venue'] ?? 0 ) );
		return parent::executeUpsert( $parameters, $handler_config );
	}

	/** Build the per-event engine data consumed by Data Machine's venue resolver. */
	public static function bindVenue( EngineData $engine, array $parameters, int $bound_id ): EngineData {
		$venue = $bound_id > 0 ? Venue_Taxonomy::get_venue_data( $bound_id ) : array();
		if ( $venue && self::usesDefaultVenue( VenueParameterProvider::mergeEngineOverParameters( $parameters, $engine->all() ), $venue ) ) {
			/* Scope the explicit ID and canonical fields to this call. An Instagram
			 * post can produce multiple events, including ones at other venues.
			 */
			return new EngineData(
				array(
					'venue_term_id' => $bound_id,
					'venue'         => $venue['name'],
					'venueAddress'  => $venue['address'],
					'venueCity'     => $venue['city'],
					'venueState'    => $venue['state'],
					'venueCountry'  => $venue['country'],
					'venueZip'      => $venue['zip'],
				) + $engine->all(),
				$parameters['job_id'] ?? 0
			);
		}

		return $engine;
	}

	/** Compare only to the bound term; never use name similarity to decide an off-site show. */
	private static function usesDefaultVenue( array $event, array $venue ): bool {
		$address      = trim( (string) ( $event['venueAddress'] ?? '' ) );
		$city         = Venue_Taxonomy::normalize_geographic_value( (string) ( $event['venueCity'] ?? '' ), 'city' );
		$home         = Venue_Taxonomy::normalize_geographic_value( (string) $venue['city'], 'city' );
		$country      = Venue_Taxonomy::normalize_geographic_value( (string) ( $event['venueCountry'] ?? '' ), 'country' );
		$home_country = Venue_Taxonomy::normalize_geographic_value( (string) $venue['country'], 'country' );
		if ( ( '' !== $city && '' !== $home && $city !== $home )
			|| ( '' !== $country && '' !== $home_country && $country !== $home_country )
			|| Venue_Taxonomy::states_conflict( (string) ( $event['venueState'] ?? '' ), (string) $venue['state'], $country, $home_country ) ) {
			return false;
		}

		$name = trim( (string) ( $event['venue'] ?? '' ) );
		if ( Venue_Taxonomy::address_has_street_component( $address ) ) {
			if ( ! Venue_Taxonomy::address_has_street_component( $venue['address'] )
				|| Venue_Taxonomy::normalize_address_for_matching( $address ) !== Venue_Taxonomy::normalize_address_for_matching( $venue['address'] ) ) {
				return false;
			}
			if ( '' === $city || $city === $home ) {
				return true;
			}
		}

		return '' === $name || Venue_Taxonomy::normalize_venue_name_for_matching( $name ) === Venue_Taxonomy::normalize_venue_name_for_matching( $venue['name'] );
	}
}
