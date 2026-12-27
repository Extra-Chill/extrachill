<?php
/**
 * Tonight's shows, one per city, from real events on the Events site.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\DigestFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';

final class EventsTonightAbilityTest extends WP_UnitTestCase {

	use DigestFixtures;

	/** Noon on a fixed day, on the site's clock. */
	private function noon(): DateTimeImmutable {
		return new DateTimeImmutable( '2030-07-15 12:00', wp_timezone() );
	}

	/** Create a show on that day, with an artist, at its own venue. */
	private function tonight( string $title, int $city_id, string $time = '20:00', array $attrs = array(), array $terms = array() ): int {
		return $this->create_show(
			$title,
			array_filter(
				$terms + array(
					'artist'   => $this->create_term( 'artist', $title ),
					'venue'    => $this->create_venue( $title . ' Hall' ),
					'location' => $city_id,
				)
			),
			new DateTimeImmutable( '2030-07-15 ' . $time ),
			$attrs
		);
	}

	private function titles( ?DateTimeImmutable $now = null ): array {
		return array_column( extrachill_events_get_tonight( $now ?? $this->noon() )['items'], 'title' );
	}

	public function test_a_show_carries_its_venue_time_and_city(): void {
		$venue_id = $this->create_venue( 'Hart Bar' );
		$city_id  = $this->create_city( 'Austin', 'Texas' );
		$event_id = $this->tonight( 'Rent Is Due at Hart Bar', $city_id, '19:30', array(), array( 'venue' => $venue_id ) );

		$this->assertSame(
			array(
				'schema_version' => '1',
				'items'          => array(
					array(
						'title'         => 'Rent Is Due',
						'canonical_url' => get_permalink( $event_id ),
						'timestamp'     => '2030-07-15T19:30:00-05:00',
						'venue'         => 'Hart Bar',
						'city'          => 'Austin',
						'city_slug'     => get_term( $city_id )->slug,
					),
				),
			),
			extrachill_events_get_tonight( $this->noon() )
		);
	}

	public function test_only_scheduled_evening_shows_with_an_artist_qualify(): void {
		$city = $this->create_city( 'Austin', 'Texas' );
		$this->tonight( 'Matinee', $city, '14:00' );
		$this->tonight( 'Cancelled', $city, '20:00', array( 'eventStatus' => 'EventCancelled' ) );
		$this->tonight( 'No Artist', $city, '20:00', array(), array( 'artist' => 0 ) );
		$this->tonight( 'Two Cities', $city, '20:00', array(), array( 'location' => array( $city, $this->create_city( 'Denver', 'Colorado' ) ) ) );
		$this->tonight( 'Tomorrow', $city, '20:00', array( 'startDate' => '2030-07-16' ) );
		$this->assertSame( array(), $this->titles() );

		$this->tonight( 'Real Show', $city );
		$this->assertSame( array( 'Real Show' ), $this->titles() );
	}

	public function test_shows_leave_once_they_start_on_the_venues_clock(): void {
		$this->tonight( 'Eight In Chicago', $this->create_city( 'Chicago', 'Illinois' ) );
		$chicago = new DateTimeZone( 'America/Chicago' );
		$this->assertSame( array( 'Eight In Chicago' ), $this->titles( new DateTimeImmutable( '2030-07-15 19:59', $chicago ) ) );
		$this->assertSame( array(), $this->titles( new DateTimeImmutable( '2030-07-15 20:00', $chicago ) ) );
	}

	public function test_each_city_gets_one_show_favoring_small_rooms(): void {
		$austin = $this->create_city( 'Austin', 'Texas' );
		$hall   = $this->create_venue( 'Big Hall' );
		$club   = $this->create_venue( 'Small Club' );
		update_term_meta( $hall, '_venue_tier', 'concert_hall' );
		update_term_meta( $club, '_venue_tier', 'club' );
		$this->tonight( 'Big Show', $austin, '19:00', array(), array( 'venue' => $hall ) );
		$this->tonight( 'Club Show', $austin, '21:00', array(), array( 'venue' => $club ) );
		$this->tonight( 'Denver Show', $this->create_city( 'Denver', 'Colorado' ) );

		$this->assertEqualsCanonicalizing( array( 'Club Show', 'Denver Show' ), $this->titles() );
		$this->assertSame( $this->titles(), $this->titles(), 'The order holds all day.' );
	}
}
