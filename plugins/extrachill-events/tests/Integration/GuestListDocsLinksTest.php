<?php
/**
 * Guest list screens link to the docs page that explains them.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/GuestListFixtures.php';
require_once dirname( __DIR__ ) . '/Support/RenderedPageFixtures.php';

/** Renders each host screen of a show whose guest list is off. */
final class GuestListDocsLinksTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use GuestListFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** Event whose host is signed in. */
	private int $event;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		$this->event = $this->create_event( array( 'post_title' => 'Example show' ), '+3 days' );
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->assertFalse( extrachill_events_has_guest_list_page( $this->event ) );
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Assert exactly one help link with the expected URL, tracking and label. */
	private function assert_docs_link( string $html, string $slug, string $track ): void {
		$link = '<a href="' . esc_url( ec_get_site_url( 'docs' ) . '/events-calendar/' . $slug ) . '" data-ec-track="docs-help-' . $track . '">How does this work?</a>';
		$this->assertSame( 1, substr_count( $html, $link ), 'Missing or duplicated docs link: ' . $track );
	}

	public function test_admin_meta_box_links_hosting_a_guest_list(): void {
		$html = $this->capture( fn() => extrachill_events_render_guest_list_management( $this->event ) );
		$this->assert_docs_link( $html, 'hosting-a-guest-list', 'hosting-a-guest-list-admin' );
	}

	public function test_setup_links_hosting_a_guest_list_and_inviting_bands(): void {
		$html = $this->capture( fn() => extrachill_events_render_guest_list_setup( $this->event ) );
		$this->assert_docs_link( $html, 'hosting-a-guest-list', 'hosting-a-guest-list' );
		$this->assert_docs_link( $html, 'inviting-bands-to-the-guest-list', 'inviting-bands-to-the-guest-list' );
	}

	public function test_door_links_working_the_door(): void {
		$html = $this->capture( fn() => extrachill_events_render_guest_list_door( $this->event ) );
		$this->assert_docs_link( $html, 'working-the-door', 'working-the-door' );
	}
}
