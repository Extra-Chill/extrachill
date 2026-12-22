<?php
/**
 * Related events through the theme's shared renderer.
 *
 * Runs on real WordPress with stored events and the real theme renderer. The
 * renderer is loaded per test rather than at bootstrap, so the first test can
 * cover a site whose theme does not provide it.
 *
 * @package ExtraChillEvents\Tests
 */

declare( strict_types=1 );

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/** Verifies the related-events sections and cards. */
final class RelatedEventsRenderTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Render one related-events section with the theme renderer. */
	private function render( string $taxonomy, int $event_id ): string {
		require_once WP_PLUGIN_DIR . '/extrachill-theme/inc/single/related-posts.php';
		ob_start();
		do_action( 'extrachill_custom_related_posts_display', $taxonomy, $event_id );
		return (string) ob_get_clean();
	}

	/** Store an event whose details block carries the given attributes. */
	private function detailed_event( array $attributes, string $title = 'Detailed Event', array $terms = array() ): WP_Post {
		return get_post(
			$this->create_event(
				array(
					'post_title'   => $title,
					'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode( $attributes ) . ' /-->',
				),
				'',
				$terms
			)
		);
	}

	/** Give an event a featured image and return its URL. */
	private function add_thumbnail( int $event_id ): string {
		$attachment = self::factory()->attachment->create_object(
			'related-event.jpg',
			$event_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		update_post_meta( $event_id, '_thumbnail_id', $attachment );
		return (string) wp_get_attachment_url( $attachment );
	}

	public function test_degrades_without_theme_renderer(): void {
		$venue   = $this->create_term( 'venue', 'The Hall' );
		$current = $this->create_event( array(), '+2 days', array( 'venue' => $venue ) );
		$this->create_event( array(), '+3 days', array( 'venue' => $venue ) );

		$this->assertFalse( function_exists( 'extrachill_render_related_tax_section' ), 'The theme renderer must not be loaded yet for the degrade path.' );

		ob_start();
		ec_events_render_related_posts( 'venue', $current );
		$this->assertSame( '', ob_get_clean(), 'Related events must render nothing when the theme renderer is unavailable.' );
	}

	public function test_venue_section_feeds_resolved_data_to_shared_renderer(): void {
		$venue   = $this->create_term( 'venue', 'The Hall' );
		$current = $this->create_event( array(), '+2 days', array( 'venue' => $venue ) );
		$start   = array(
			'startDate' => '2099-10-02',
			'startTime' => '19:30:00',
		);
		$event   = $this->detailed_event( $start, 'Event With Media', array( 'venue' => $venue ) );
		$image   = $this->add_thumbnail( $event->ID );
		$plain   = $this->detailed_event( array_merge( $start, array( 'startDate' => '2099-10-03' ) ), 'Event Without Media', array( 'venue' => $venue ) );
		$badges  = data_machine_events_render_taxonomy_badges( $event->ID );

		$html = $this->render( 'venue', $current );

		$this->assertStringContainsString( '<h3 class="related-tax-header">More at <a href="' . esc_url( get_term_link( $venue, 'venue' ) ) . '">The Hall</a></h3>', $html );
		$this->assertSame( 2, substr_count( $html, '<div class="related-tax-card">' ) );
		$this->assertStringContainsString( '<h4 class="related-tax-title">', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( get_permalink( $event ) ) . '">Event With Media</a>', $html );
		$this->assertStringContainsString( '<img src="' . esc_url( $image ) . '" alt="Event With Media" loading="lazy">', $html );
		$this->assertSame( 1, substr_count( $html, 'class="related-tax-thumb"' ), 'An event without an image has no thumbnail.' );
		$this->assertNotSame( '', $badges );
		$this->assertStringContainsString( $badges, $html );
		$this->assertStringContainsString( ec_icon( 'calendar' ), $html );
		$this->assertStringContainsString( ec_icon( 'clock' ), $html );
		$this->assertSame( 2, substr_count( $html, 'More Info</a>' ) );
		$this->assertStringContainsString( '<a href="' . esc_url( get_permalink( $plain ) ) . '">Event Without Media</a>', $html );
	}

	public function test_undated_event_item_has_no_meta_rows(): void {
		$event = get_post( $this->create_event( array( 'post_title' => 'Undated Event' ) ) );
		$item  = ec_events_related_item( $event );

		$this->assertSame( $event->ID, $item['id'] );
		$this->assertSame( 'block', $item['layout'] );
		$this->assertSame( get_permalink( $event ), $item['permalink'] );
		$this->assertSame( 'Undated Event', $item['title'] );
		$this->assertSame( '', $item['thumb_html'] );
		$this->assertStringNotContainsString( 'ec-related-meta-item', $item['meta_html'] );
		$this->assertStringContainsString( 'More Info</a>', $item['meta_html'] );
	}

	public function test_location_section_uses_in_and_skips_the_same_venue(): void {
		$city    = $this->create_term( 'location', 'Charleston County' );
		$venue   = $this->create_term( 'venue', 'The Hall' );
		$current = $this->create_event(
			array(),
			'+2 days',
			array(
				'location' => $city,
				'venue'    => $venue,
			)
		);
		$this->create_event(
			array( 'post_title' => 'Same Venue Show' ),
			'+3 days',
			array(
				'location' => $city,
				'venue'    => $venue,
			)
		);
		$this->create_event(
			array( 'post_title' => 'Other Venue Show' ),
			'+4 days',
			array(
				'location' => $city,
				'venue'    => $this->create_term( 'venue', 'The Other Hall' ),
			)
		);

		$html = $this->render( 'location', $current );

		$this->assertStringContainsString( 'More in <a ', $html );
		$this->assertStringContainsString( 'Other Venue Show', $html );
		$this->assertStringNotContainsString( 'Same Venue Show', $html );
	}

	public function test_venue_section_lists_the_next_three_events_at_the_venue(): void {
		$venue   = $this->create_term( 'venue', 'The Hall' );
		$current = $this->create_event( array( 'post_title' => 'Current Show' ), '+2 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'Fourth Show' ), '+6 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'Second Show' ), '+4 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'First Show' ), '+3 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'Third Show' ), '+5 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'Past Show' ), '-3 days', array( 'venue' => $venue ) );
		$this->create_event( array( 'post_title' => 'Elsewhere Show' ), '+3 days', array( 'venue' => $this->create_term( 'venue', 'The Other Hall' ) ) );

		preg_match_all( '/">([A-Z][a-z]+ Show)<\/a>/', $this->render( 'venue', $current ), $titles );

		$this->assertSame( array( 'First Show', 'Second Show', 'Third Show' ), $titles[1] );
	}

	public function test_date_only_event_shows_date_without_time(): void {
		$item = ec_events_related_item(
			$this->detailed_event(
				array(
					'startDate' => '2099-10-03',
					'dateOnly'  => true,
				)
			)
		);

		$this->assertStringContainsString( '<span>Sat, Oct 3, 2099</span>', $item['meta_html'] );
		$this->assertStringNotContainsString( '12:00 AM', $item['meta_html'] );
		$this->assertStringNotContainsString( ec_icon( 'clock' ), $item['meta_html'] );
		$this->assertSame( 1, substr_count( $item['meta_html'], 'ec-related-meta-item' ), 'Date-only events render only the date row.' );
	}

	public function test_real_midnight_event_keeps_twelve_am(): void {
		$item = ec_events_related_item(
			$this->detailed_event(
				array(
					'startDate' => '2099-10-04',
					'startTime' => '00:00:00',
				)
			)
		);

		$this->assertStringContainsString( '<span>Sun, Oct 4, 2099</span>', $item['meta_html'] );
		$this->assertStringContainsString( '<span>12:00 AM</span>', $item['meta_html'] );
	}

	public function test_meta_html_composes_rows_and_more_info(): void {
		$post      = get_post( $this->create_event() );
		$meta_html = ec_events_related_meta_html( $post, 'Fri, Oct 2, 2026', '7:30 PM' );

		$this->assertStringContainsString( '<div class="ec-related-meta-item">', $meta_html );
		$this->assertStringContainsString( '<span>Fri, Oct 2, 2026</span>', $meta_html );
		$this->assertStringContainsString( '<span>7:30 PM</span>', $meta_html );
		$this->assertSame( 2, substr_count( $meta_html, 'ec-related-meta-item' ), 'Date and time must render as two meta rows.' );
		$this->assertStringContainsString( 'class="data-machine-more-info-button button-tertiary button-small">More Info</a>', $meta_html );

		$dateless = ec_events_related_meta_html( $post, '', '' );
		$this->assertStringNotContainsString( 'ec-related-meta-item', $dateless );
		$this->assertStringContainsString( 'More Info</a>', $dateless );
	}
}
