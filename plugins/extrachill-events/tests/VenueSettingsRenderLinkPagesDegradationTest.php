<?php
/**
 * Regression coverage for #899: /venue-settings/ fatalled for every venue
 * team member whenever `ec_link_page_editor_is_available()` was true but
 * `LinkPagesProvider::validate_runtime()` had failed (leaving
 * `\ExtraChillEvents\Core\VenueLinkPages` unloaded), because
 * `blocks/venue-settings/render.php` referenced that class unconditionally.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

final class VenueSettingsRenderLinkPagesDegradationTest extends TestCase {
	/** Run the page in a process where Link Pages is configured active but its code is absent. */
	private function render(): array {
		$output  = array();
		$status  = 0;
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/venue-settings-render-degrades-without-link-pages.php' );
		exec( $command, $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Isolated PHP render fixture.
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true );
		$this->assertIsArray( $result );
		return $result;
	}

	/** An active plugin whose code is not loaded is refused, and promoter authority cannot be revoked without it. */
	public function test_runtime_that_is_not_loaded_fails_closed(): void {
		$result = $this->render();
		$this->assertSame( 'venue_link_pages_runtime_incomplete', $result['runtime_error'] );
		$this->assertSame( 'promoter_link_page_runtime_unavailable', $result['revocation_error'] );
	}

	/** A failed Link Pages provider must degrade the tab, never fatal the console. */
	public function test_render_degrades_link_page_status_instead_of_fatalling(): void {
		$result = $this->render();

		$this->assertSame( 1, $result['venue_count'] );
		$this->assertSame( 'unavailable', $result['link_page_status'] );
		$this->assertSame(
			array(
				'selling_tickets'  => 'https://docs.extrachill.com/shop/selling-event-tickets',
				'fees_and_payouts' => 'https://docs.extrachill.com/shop/fees-payouts-and-taxes',
				'working_the_door' => 'https://docs.extrachill.com/events-calendar/working-the-door',
				'managing_a_venue' => 'https://docs.extrachill.com/events-calendar/managing-a-venue',
			),
			$result['docs_urls']
		);
		// Owners without a local role still need methods for the REST runner.
		$this->assertSame(
			array(
				'extrachill/list-seller-ticket-sales' => 'GET',
				'extrachill/cancel-show-ticket-sales' => 'DELETE',
			),
			$result['ability_methods']
		);
	}
}
