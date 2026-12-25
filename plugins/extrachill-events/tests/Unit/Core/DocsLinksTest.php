<?php
/**
 * Events screens link to the docs page that explains them.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/RenderedPageFixtures.php';

/** Renders each screen and finds its docs link. */
final class DocsLinksTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	public function test_builds_events_calendar_doc_url(): void {
		$url = extrachill_events_docs_url( 'add-your-tour' );
		$this->assertMatchesRegularExpression( '#^https://[^/]+/events-calendar/add-your-tour$#', $url );
		$this->assertSame( untrailingslashit( ec_get_site_url( 'docs' ) ) . '/events-calendar/add-your-tour', $url );
	}

	public function test_slug_is_sanitized(): void {
		$this->assertStringEndsWith( '/events-calendar/venue-booking-inquiries', extrachill_events_docs_url( 'Venue Booking Inquiries' ) );
	}

	/** Shop docs use their own section on the same docs site. */
	public function test_builds_shop_doc_url(): void {
		$this->assertStringEndsWith( '/shop/selling-event-tickets', extrachill_events_docs_url( 'selling-event-tickets', 'Shop' ) );
	}

	/** @dataProvider screen_links */
	public function test_screen_links_its_doc( string $screen, string $slug ): void {
		$html = $this->$screen();
		$this->assertSame( 1, substr_count( $html, 'href="' . esc_url( ec_get_site_url( 'docs' ) . '/events-calendar/' . $slug ) . '"' ), $html );
	}

	public static function screen_links(): array {
		return array(
			'submit form, logged out' => array( 'submit_form', 'add-your-tour' ),
			'submit form, logged in'  => array( 'signed_in_submit_form', 'add-your-tour' ),
			// Booking UI lives in the sibling extrachill-booking plugin.
			'venue booking button'    => array( 'venue_booking_button', 'venue-booking-inquiries' ),
			'home search'             => array( 'home_search', 'finding-live-music' ),
		);
	}

	/** The event submission block without its landing content. */
	private function submit_form(): string {
		return $this->capture(
			static function (): void {
				$attributes = array( 'landing' => false );
				require EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/event-submission/render.php';
			}
		);
	}

	/** The event submission block for a member. */
	private function signed_in_submit_form(): string {
		wp_set_current_user( $this->create_user() );
		return $this->submit_form();
	}

	/** The booking button on the page of a venue that takes inquiries. */
	private function venue_booking_button(): string {
		$venue  = $this->create_term( 'venue', 'The Royal American' );
		$config = array_merge( ( new VenueBookingConfig() )->defaults(), array( 'enabled' => true ) );
		update_term_meta( $venue, VenueBookingConfig::META_KEY, $config );
		return $this->capture( static fn() => extrachill_events_render_venue_archive_booking_action( get_term( $venue, 'venue' ) ) );
	}

	/** The homepage search panel. */
	private function home_search(): string {
		$this->go_to( home_url( '/' ) );
		return $this->capture( static fn() => extrachill_events_render_home_market_router( array() ) );
	}

	/** The running plugin loaded the helper; this test never requires it. */
	public function test_helper_is_loaded_with_public_experience(): void {
		$this->assertTrue( class_exists( \ExtraChillEvents\Providers\PublicExperienceProvider::class, false ) );
		$this->assertContains( realpath( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/docs-links.php' ), array_map( 'realpath', get_included_files() ) );
	}
}
