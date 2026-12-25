<?php
/**
 * Events breadcrumb integration tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/RenderedPageFixtures.php';

/** Verifies breadcrumb labels for Events archives and virtual routes. */
final class BreadcrumbsTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}
	use RenderedPageFixtures;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		// The sandbox boots on the main site, so register the routes Events registers on init.
		extrachill_events_router_rewrite_rules();
		extrachill_events_discovery_rewrite_rules();
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** The trail the theme prints after the root links on the current page. */
	private function trail(): string {
		return apply_filters( 'extrachill_breadcrumbs_override_trail', '' );
	}

	/** The location directory identifies its destination. */
	public function test_location_directory_has_destination_specific_breadcrumb(): void {
		$this->go_to( add_query_arg( 'ec_events_location_index', '1', home_url( '/' ) ) );

		$this->assertSame( '<span>Live Music by Location</span>', $this->trail() );
	}

	/** The all-events page identifies its destination. */
	public function test_all_events_page_has_destination_specific_breadcrumb(): void {
		$this->go_to( add_query_arg( 'ec_events_router', 'all', home_url( '/' ) ) );

		$this->assertSame( '<span>All Live Music Events</span>', $this->trail() );
	}

	/** Ordinary taxonomy archives retain the queried term label. */
	public function test_taxonomy_archive_keeps_term_breadcrumb(): void {
		$this->visit_term( 'location', $this->create_term( 'location', 'Charleston' ) );

		$this->assertSame( '<span>Charleston</span>', $this->trail() );
	}
}
