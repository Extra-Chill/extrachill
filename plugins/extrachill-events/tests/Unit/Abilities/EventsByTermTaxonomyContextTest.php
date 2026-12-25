<?php
/**
 * Events-by-term taxonomy context tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Reads events through the real Data Machine Events ability this plugin adds relationships to. */
final class EventsByTermTaxonomyContextTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	private const ABILITY = 'data-machine-events/events-by-term';

	/** Upcoming events of an artist, as the ability returns them. */
	private function upcoming_events( int $artist ): array {
		$result = wp_get_ability( self::ABILITY )->execute(
			array(
				'taxonomy' => 'artist',
				'term_id'  => $artist,
			)
		);
		$this->assertNotWPError( $result );
		$this->assertSame( array(), $result['past'] );
		return $result['upcoming'];
	}

	public function test_enriches_assigned_relationships_without_changing_existing_row_fields(): void {
		$artist   = $this->create_term( 'artist', 'The Band' );
		$venue    = $this->create_term( 'venue', 'The Royal American' );
		$city     = $this->create_city( 'Charleston' );
		$festival = $this->create_term( 'festival', 'High Water Festival' );
		$event_id = $this->create_event(
			array( 'post_title' => 'A Show' ),
			'+3 days',
			array(
				'artist'   => $artist,
				'venue'    => $venue,
				'location' => $city,
				'festival' => $festival,
			)
		);

		$events = $this->upcoming_events( $artist );
		$this->assertCount( 1, $events );
		$row = $events[0];
		$this->assertSame( $event_id, $row['event_id'] );
		$this->assertSame( 'A Show', $row['title'] );
		$this->assertSame( 'The Royal American', $row['venue_name'] );
		$this->assertSame(
			array(
				'name' => 'The Royal American',
				'slug' => 'the-royal-american',
				'url'  => get_term_link( $venue, 'venue' ),
			),
			$row['relationships']['venue']
		);
		$this->assertSame( 'charleston', $row['relationships']['location']['slug'] );
		$this->assertSame( 'Charleston, South Carolina', $row['relationships']['location']['display'] );
		$this->assertSame( 'High Water Festival', $row['relationships']['festival']['name'] );
	}

	public function test_returns_null_relationships_when_event_has_no_assigned_terms(): void {
		$artist = $this->create_term( 'artist', 'The Band' );
		$this->create_event( array(), '+3 days', array( 'artist' => $artist ) );

		$events = $this->upcoming_events( $artist );
		$this->assertCount( 1, $events );
		$this->assertSame(
			array(
				'venue'    => null,
				'location' => null,
				'festival' => null,
			),
			$events[0]['relationships']
		);
	}

	public function test_declares_relationship_fields_for_both_result_scopes(): void {
		// The sandbox may build its ability registry before this plugin loads, so run the registration filter here.
		$args = apply_filters( 'wp_register_ability_args', array( 'output_schema' => wp_get_ability( self::ABILITY )->get_output_schema() ), self::ABILITY );

		$properties = $args['output_schema']['properties'];
		$this->assertSame( array( 'object', 'null' ), $properties['upcoming']['items']['properties']['relationships']['properties']['venue']['type'] );
		$this->assertSame( 'string', $properties['past']['items']['properties']['relationships']['properties']['location']['properties']['display']['type'] );
	}
}
