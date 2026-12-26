<?php
/**
 * Calendar query analytics: the script config and the labeled filter button.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/RenderedPageFixtures.php';

/** @covers ::extrachill_events_attach_calendar_analytics */
final class CalendarAnalyticsTest extends WP_UnitTestCase {
	use RenderedPageFixtures;

	private const HANDLE = 'extrachill-events-calendar-analytics';
	private const BUTTON = '<button class="data-machine-taxonomy-modal-trigger">Filter</button>';

	/** @var string|null Request URI before this test. */
	private ?string $request_uri = null;

	public function set_up(): void {
		parent::set_up();
		// The sandbox mounts extrachill-analytics without activating it; load only what the calendar calls.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/route-classifier.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/assets.php';
		$this->start_page_request();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back unchanged.
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_URI'] = $this->request_uri;
		$this->end_page_request();
		parent::tear_down();
	}

	/** The config printed for the calendar script. */
	private function config(): array {
		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ) );
		$this->assertSame( 1, preg_match( '/var ecCalendarAnalytics = (\{.*\});/', (string) wp_scripts()->get_data( self::HANDLE, 'data' ), $match ) );
		return json_decode( $match[1], true );
	}

	public function test_calendar_reports_to_analytics_with_the_page_route(): void {
		$this->go_to( home_url( '/?s=punk' ) );
		$html = extrachill_events_attach_calendar_analytics( self::BUTTON );

		$this->assertStringContainsString( 'data-ec-track="calendar-filter-open"', $html );
		$this->assertSame(
			array(
				'endpoint' => rest_url( 'wp-abilities/v1/abilities/extrachill/track-calendar-query/run' ),
				'route'    => 'search',
			),
			$this->config()
		);
	}

	public function test_an_unusable_request_path_reports_the_other_route(): void {
		$_SERVER['REQUEST_URI'] = '';
		extrachill_events_attach_calendar_analytics( self::BUTTON );

		$this->assertSame( 'other', $this->config()['route'] );
	}

	public function test_admin_pages_are_left_alone(): void {
		set_current_screen( 'edit-post' );
		$html = extrachill_events_attach_calendar_analytics( self::BUTTON );
		set_current_screen( 'front' );

		$this->assertSame( self::BUTTON, $html );
		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
	}
}
