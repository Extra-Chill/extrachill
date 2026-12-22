<?php
/**
 * Single-event contextual bridge tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/** Verifies which exploration links an event offers and in what order. */
final class SingleEventNetworkBridgeTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var int Event under test. */
	private int $event_id;

	/** Create the event whose terms drive the bridge. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->event_id = $this->create_event();
	}

	/** Tag the event with its venue or location. */
	private function add_term( string $taxonomy ): WP_Term {
		$term_id = $this->create_term( $taxonomy, 'venue' === $taxonomy ? 'The Pour House' : 'Charleston' );
		wp_set_object_terms( $this->event_id, array( $term_id ), $taxonomy );
		return get_term( $term_id, $taxonomy );
	}

	/** Publish coverage of the event's artist on the main site. */
	private function publish_coverage(): string {
		$artist_id = $this->create_term( 'artist', 'Bridge Band' );
		wp_set_object_terms( $this->event_id, array( $artist_id ), 'artist' );

		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$main_term = $this->create_term( 'artist', 'Bridge Band' );
		$post_id   = self::factory()->post->create();
		wp_set_object_terms( $post_id, array( $main_term ), 'artist' );
		restore_current_blog();
		extrachill_cross_site_links_flush_cache_group();

		return get_term( $artist_id, 'artist' )->slug;
	}

	private function network_cards(): array {
		return array(
			array( 'site_key' => 'main', 'label' => 'Blog Posts', 'url' => 'https://example.com/coverage' ),
			array( 'site_key' => 'artist', 'label' => 'Artist Platform', 'url' => 'https://artist.example/band' ),
			array( 'site_key' => 'community', 'label' => 'Forum Discussions', 'url' => 'https://community.example/band' ),
		);
	}

	public function test_upcoming_events_prioritize_profile_then_discussion_then_coverage(): void {
		$args = ec_events_network_bridge_args( $this->event_id, 'upcoming' );

		$this->assertSame( $this->event_id, $args['post_id'] );
		$this->assertSame( array( 'artist', 'main', 'community' ), $args['allowed_site_keys'] );
		$this->assertSame( array( 'artist', 'events', 'community', 'main' ), $args['slot_order'] );
		$this->assertSame( 'Keep Exploring', $args['heading_text'] );
		$this->assertSame( 'ec_events_network_bridge_v2_current_', $args['cache_prefix'] );
	}

	public function test_past_events_prioritize_discovery_then_coverage_profile_and_discussion(): void {
		$args = ec_events_network_bridge_args( $this->event_id, 'past' );

		$this->assertSame( array( 'venue', 'events', 'main', 'artist', 'community' ), $args['slot_order'] );
		$this->assertSame( 'ec_events_network_bridge_v2_past_', $args['cache_prefix'] );
	}

	public function test_upcoming_and_ongoing_cards_include_nearby_shows_and_are_bounded_to_three(): void {
		$location = $this->add_term( 'location' );
		$this->add_term( 'venue' );
		foreach ( array( 'upcoming', 'ongoing' ) as $timing ) {
			$cards = ec_events_network_bridge_order_cards( ec_events_network_bridge_args( $this->event_id, $timing ), $this->network_cards() );

			$this->assertCount( 3, $cards );
			$this->assertSame( array( 'artist', 'events', 'community' ), array_column( $cards, 'site_key' ) );
			$this->assertSame( 'Profile', $cards[0]['label'] );
			$this->assertSame( 'More Shows', $cards[1]['label'] );
			$this->assertSame( 'Charleston', $cards[1]['term_name'] );
			$this->assertSame( get_term_link( $location ), $cards[1]['url'] );
			$this->assertTrue( $cards[1]['is_same_site'] );
		}
	}

	public function test_past_cards_without_local_terms_prioritize_coverage(): void {
		$cards = ec_events_network_bridge_order_cards( ec_events_network_bridge_args( $this->event_id, 'past' ), $this->network_cards() );

		$this->assertCount( 3, $cards );
		$this->assertSame( array( 'main', 'artist', 'community' ), array_column( $cards, 'site_key' ) );
		$this->assertSame( array( 'Coverage', 'Profile', 'Discussions' ), array_column( $cards, 'label' ) );
	}

	public function test_past_without_network_cards_offers_venue_and_location(): void {
		$venue    = $this->add_term( 'venue' );
		$location = $this->add_term( 'location' );
		$cards    = ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) );

		$this->assertSame( array( 'venue', 'events' ), array_column( $cards, 'site_key' ) );
		$this->assertSame( array( get_term_link( $venue ), get_term_link( $location ) ), array_column( $cards, 'url' ) );
		$this->assertSame( array( 'Upcoming Shows', 'More Shows' ), array_column( $cards, 'label' ) );
		$this->assertSame( array( 'The Pour House', 'Charleston' ), array_column( $cards, 'term_name' ) );
		$this->assertSame( array( true, true ), array_column( $cards, 'is_same_site' ) );
	}

	public function test_past_discovery_precedes_coverage_and_is_capped_at_three(): void {
		$this->add_term( 'venue' );
		$this->add_term( 'location' );
		$slug = $this->publish_coverage();

		$cards = ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) );

		$this->assertCount( 3, $cards );
		$this->assertSame( array( 'venue', 'events', 'main' ), array_column( $cards, 'site_key' ) );
		$this->assertSame( 'Coverage', $cards[2]['label'] );
		$this->assertSame( 'Bridge Band', $cards[2]['term_name'] );
		$this->assertStringContainsString( $slug, $cards[2]['url'] );

		// Relabeling is local to the event: the shared network card keeps its label.
		$args   = ec_events_network_bridge_args( $this->event_id, 'past' );
		$shared = extrachill_network_bridge_get_cards( $args['post_id'], $args['taxonomies'], $args['allowed_site_keys'], $args['allowed_site_keys'], $args['utm_source'], $args['cache_prefix'] );
		$this->assertSame( array( 'Blog Posts' ), array_column( $shared, 'label' ) );
	}

	public function test_past_cards_are_capped_when_every_slot_is_filled(): void {
		$this->add_term( 'venue' );
		$this->add_term( 'location' );
		$cards = ec_events_network_bridge_order_cards( ec_events_network_bridge_args( $this->event_id, 'past' ), $this->network_cards() );

		$this->assertSame( array( 'venue', 'events', 'main' ), array_column( $cards, 'site_key' ) );
	}

	public function test_past_without_any_destinations_is_empty(): void {
		$this->assertSame( array(), ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) ) );
	}

	public function test_missing_local_slots_do_not_hide_other_discovery(): void {
		$this->add_term( 'location' );
		$cards = ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) );
		$this->assertSame( array( 'events' ), array_column( $cards, 'site_key' ) );

		wp_set_object_terms( $this->event_id, array(), 'location' );
		$this->add_term( 'venue' );
		$cards = ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) );
		$this->assertSame( array( 'venue' ), array_column( $cards, 'site_key' ) );
	}

	public function test_invalid_terms_and_links_are_skipped(): void {
		foreach ( array( 'venue', 'location' ) as $taxonomy ) {
			foreach ( array( false, new WP_Error( 'missing' ), array( false ), array( new WP_Error( 'missing' ) ) ) as $terms ) {
				$filter = static fn( $found, $post_id, $requested ) => $taxonomy === $requested ? $terms : $found;
				add_filter( 'get_the_terms', $filter, 10, 3 );
				$this->assertSame( array(), ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) ) );
				remove_filter( 'get_the_terms', $filter, 10 );
			}

			$this->add_term( $taxonomy );
			foreach ( array( '', false, new WP_Error( 'missing_link' ) ) as $url ) {
				$filter = static fn() => $url;
				add_filter( 'term_link', $filter );
				$this->assertSame( array(), ec_events_network_bridge_cards( ec_events_network_bridge_args( $this->event_id, 'past' ) ) );
				remove_filter( 'term_link', $filter );
			}
			wp_set_object_terms( $this->event_id, array(), $taxonomy );
		}
	}
}
