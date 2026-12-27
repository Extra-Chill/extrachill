<?php
/**
 * Event location entity: venue name, room, address, URL and coordinates.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;

use function ExtraChill\SEO\Schema\ec_seo_parse_geo_coordinates;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class SchemaEventLocationTest extends SchemaTestCase {

	private function build_with_venue( array $meta, string $room = '' ): array {
		$post = $this->event(
			array(
				'startDate' => '2026-10-21',
				'venue'     => 'Old Venue Name',
			)
		);
		$this->assign( $post, 'venue', array( 'Lo-Fi Brewing' => $meta + array( '_venue_city' => 'Charleston' ) ) );
		if ( '' !== $room ) {
			update_post_meta( $post->ID, '_event_room', $room );
		}
		$schema = $this->build( $post );
		$this->assertSame( 'Charleston', $schema['location']['address']['addressLocality'] );
		return $schema;
	}

	public function test_location_prefers_venue_term_to_block_name_when_room_is_not_set(): void {
		$location = $this->build_with_venue( array() )['location'];

		$this->assertSame( 'Lo-Fi Brewing', $location['name'] );
		$this->assertArrayNotHasKey( 'containedInPlace', $location );
	}

	public function test_location_places_room_inside_assigned_venue(): void {
		$location = $this->build_with_venue( array(), 'Listening Room' )['location'];

		$this->assertSame( 'Place', $location['@type'] );
		$this->assertSame( 'Listening Room', $location['name'] );
		$this->assertSame(
			array(
				'@type' => 'Place',
				'name'  => 'Lo-Fi Brewing',
			),
			$location['containedInPlace']
		);
	}

	public function test_room_uses_block_venue_when_no_term_is_assigned(): void {
		$post = $this->event( array( 'startDate' => '2026-10-21', 'venue' => 'Some Hall' ) );
		update_post_meta( $post->ID, '_event_room', 'Upstairs' );

		$location = $this->build( $post )['location'];

		$this->assertSame( 'Upstairs', $location['name'] );
		$this->assertSame( 'Some Hall', $location['containedInPlace']['name'] );
	}

	public function test_room_without_a_venue_has_no_containing_place(): void {
		$post = $this->event();
		update_post_meta( $post->ID, '_event_room', 'Upstairs' );

		$location = $this->build( $post )['location'];

		$this->assertSame( 'Upstairs', $location['name'] );
		$this->assertArrayNotHasKey( 'containedInPlace', $location );
	}

	public function test_location_carries_venue_url_and_geo(): void {
		$schema = $this->build_with_venue(
			array(
				'_venue_website'     => 'https://lofibrewing.com',
				'_venue_coordinates' => '32.8337927, -79.9536861',
			)
		);

		$this->assertSame( 'https://lofibrewing.com', $schema['location']['url'] );
		$this->assertSame(
			array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => '32.8337927',
				'longitude' => '-79.9536861',
			),
			$schema['location']['geo']
		);
	}

	public function test_location_omits_url_and_geo_when_venue_lacks_them(): void {
		$schema = $this->build_with_venue( array() );

		$this->assertArrayNotHasKey( 'url', $schema['location'] );
		$this->assertArrayNotHasKey( 'geo', $schema['location'] );
	}

	public function test_malformed_coordinates_produce_no_geo(): void {
		foreach ( array( '32.8', '32.8,', 'a,b', '1,2,3', '' ) as $bad ) {
			$this->assertNull( ec_seo_parse_geo_coordinates( $bad ), "coordinates {$bad}" );
		}

		$schema = $this->build_with_venue( array( '_venue_coordinates' => '32.8' ) );
		$this->assertArrayNotHasKey( 'geo', $schema['location'] );
	}

	public function test_plugin_claims_single_event_ownership(): void {
		$this->assertFalse( apply_filters( 'data_machine_events_output_event_schema', true, $this->event()->ID ) );
	}
}
