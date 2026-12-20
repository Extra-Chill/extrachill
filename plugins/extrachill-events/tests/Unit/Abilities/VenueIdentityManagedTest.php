<?php
/**
 * Venue expansion regressions against the real DME resolver and metadata writer (#2724).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\VenueDiscoveryAbilities;
use ExtraChillEvents\Core\VenueExpansionRunner;

/** Existing venue identity and geography must survive Places discovery. */
final class VenueIdentityManagedTest extends WP_UnitTestCase {

	/**
	 * Resolve the Places record against the stored venue.
	 *
	 * @dataProvider placesVenues
	 * @param string $stored_name    Existing term name.
	 * @param array  $stored         Existing term geography.
	 * @param string $places_name    Places display name.
	 * @param array  $places         Places geography.
	 * @param bool   $expected_match Whether the term represents the same venue.
	 */
	public function test_discovery_uses_geography_to_resolve_known_venues( string $stored_name, array $stored, string $places_name, array $places, bool $expected_match ): void {
		$term_id = $this->createVenue( $stored_name, $stored );
		$find    = new ReflectionMethod( VenueDiscoveryAbilities::class, 'findKnownVenueId' );

		$this->assertSame( $expected_match ? $term_id : 0, $find->invoke( new VenueDiscoveryAbilities(), $places_name, $places, null ) );
	}

	/** Places names from the issue compared with the stored venue geography. */
	public static function placesVenues(): array {
		return array(
			'Richmond is not Kansas City'     => array(
				'The Music Hall',
				array(
					'address' => '301 W 13th St',
					'city'    => 'Kansas City',
					'state'   => 'MO',
					'zip'     => '64105',
				),
				'Richmond Music Hall',
				array(
					'address' => '619 E Main St',
					'city'    => 'Richmond',
					'state'   => 'VA',
					'zip'     => '23219',
				),
				false,
			),
			'Pawleys Island is not San Diego' => array(
				'The House',
				array(
					'city'  => 'San Diego',
					'state' => 'CA',
				),
				'Pawleys Tap House & Grill',
				array(
					'city'  => 'Pawleys Island',
					'state' => 'SC',
				),
				false,
			),
			'Bluebird spelling variant'       => array(
				'Bluebird Theatre',
				array(
					'address' => '3317 E Colfax Ave',
					'city'    => 'Denver',
					'state'   => 'CO',
					'zip'     => '80206',
				),
				'Bluebird Theater',
				array(
					'address' => '3317 E Colfax Ave',
					'city'    => 'Denver',
					'state'   => 'CO',
					'zip'     => '80206',
				),
				true,
			),
		);
	}

	/** A geographic conflict refuses the entire enrichment. */
	public function test_enrichment_preserves_existing_geography(): void {
		$term_id = $this->createVenue(
			'The Music Hall',
			array(
				'city'    => 'Kansas City',
				'state'   => 'MO',
				'country' => 'US',
			)
		);
		$enrich  = new ReflectionMethod( VenueExpansionRunner::class, 'enrichKnownVenue' );
		$runner  = new VenueExpansionRunner();
		$website = 'https://example.com/venue';

		$conflicts = array(
			'city'    => 'Richmond',
			'state'   => 'VA',
			'country' => 'CA',
		);
		foreach ( $conflicts as $field => $conflict ) {
			$result = $enrich->invoke(
				$runner,
				$term_id,
				array(
					$field    => $conflict,
					'website' => $website,
				)
			);
			$this->assertWPError( $result );
			$this->assertSame( 'known_venue_geography_conflict', $result->get_error_code() );
			$this->assertSame( '', get_term_meta( $term_id, '_venue_website', true ) );
		}

		$this->assertSame( 'Kansas City', get_term_meta( $term_id, '_venue_city', true ) );
		$this->assertSame( 'MO', get_term_meta( $term_id, '_venue_state', true ) );
		$this->assertSame( 'US', get_term_meta( $term_id, '_venue_country', true ) );
	}

	/**
	 * Create a real venue term with DME geography.
	 *
	 * @param string $name      Term name.
	 * @param array  $geography Geographic metadata keyed by field name.
	 */
	private function createVenue( string $name, array $geography ): int {
		if ( ! taxonomy_exists( 'venue' ) ) {
			register_taxonomy( 'venue', 'data_machine_events' );
		}
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => $name,
			)
		);
		$this->assertNotWPError( $term_id );
		foreach ( $geography as $field => $value ) {
			update_term_meta( $term_id, '_venue_' . $field, $value );
		}
		return $term_id;
	}
}
