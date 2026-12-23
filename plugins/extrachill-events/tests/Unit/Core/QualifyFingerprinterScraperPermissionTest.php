<?php
/**
 * Qualification runs the admin-only scraper ability as a trusted internal
 * caller, so non-admin submitters are not silently qualified as zero events
 * (extrachill-events#927).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Core\QualifyFingerprinter;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

final class QualifyFingerprinterScraperPermissionTest extends \WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const SCRAPER = 'data-machine-events/test-event-scraper';

	/** @var array<int,array> Inputs the scraper ability received. */
	private array $inputs = array();

	/** Submit as an account that may not run the scraper itself. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user() );
	}

	/** Replace the scraper with one that only administrators may run and that answers with a fixed result. */
	private function answer_scraper( $result, array $properties = array() ): void {
		$this->replace_ability(
			self::SCRAPER,
			function ( $input ) use ( $result ) {
				$this->inputs[] = $input;
				return $result;
			},
			array(
				'input_schema'        => array( 'type' => 'object' ) + ( $properties ? array( 'properties' => $properties ) : array() ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			)
		);
	}

	/** A raw scrape of three events. */
	private function raw_scrape(): array {
		$events = array(
			array(
				'title' => 'One',
				'venue' => 'The Room',
			),
			array(
				'title' => 'Two',
				'venue' => 'The Room',
			),
			array(
				'title' => 'Three',
				'venue' => 'The Room',
			),
		);
		return array(
			'success'         => true,
			'extraction_info' => array(
				'extraction_method' => 'seated',
				'payload_type'      => 'event',
			),
			'event_data'      => array( 'items' => $events ),
			'output_mode'     => 'raw',
			'raw_events'      => array_merge( $events, array( 'not-an-event' ) ),
			'packets'         => array(
				array(
					'type'     => 'event_import',
					'data'     => array( 'body' => '{"event":{"title":"One"}}' ),
					'metadata' => array(
						'source_type'       => 'universal_web_scraper',
						'extraction_method' => 'seated',
					),
				),
			),
		);
	}

	/** Data Machine Events' own scraper, whose input list is closed, reads a page for a subscriber. */
	public function test_installed_scraper_qualifies_a_page_for_a_non_admin(): void {
		$date = gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS );
		$page = '<html><head><title>Tour</title><script type="application/ld+json">' . wp_json_encode(
			array(
				'@context'  => 'https://schema.org',
				'@type'     => 'MusicEvent',
				'name'      => 'The Band at The Room',
				'startDate' => $date . 'T20:00:00-05:00',
				'url'       => 'https://artist.test/tour/1',
				'location'  => array(
					'@type'   => 'MusicVenue',
					'name'    => 'The Room',
					'address' => array(
						'@type'           => 'PostalAddress',
						'streetAddress'   => '1 Main St',
						'addressLocality' => 'Austin',
						'addressRegion'   => 'TX',
					),
				),
			)
		) . '</script></head><body><h1>Tour</h1></body></html>';
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array( 'content-type' => 'text/html' ),
				'body'     => $page,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			)
		);
		$this->assertNotTrue( wp_get_ability( self::SCRAPER )->check_permissions( array( 'target_url' => 'https://artist.test/tour' ) ) );

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertArrayNotHasKey( 'error', $attempt, (string) ( $attempt['error_message'] ?? '' ) );
		$this->assertTrue( $attempt['matched'] );
		$this->assertSame( 1, $attempt['events'] );
	}

	public function test_extractor_attempt_requests_raw_output_and_keeps_internal_scrape(): void {
		$scrape = $this->raw_scrape();
		$this->answer_scraper( $scrape, array( 'output_mode' => array( 'type' => 'string' ) ) );

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertCount( 1, $this->inputs );
		$this->assertSame( 'raw', $this->inputs[0]['output_mode'] );
		$this->assertSame( 'https://artist.test/tour', $this->inputs[0]['target_url'] );
		$this->assertTrue( $attempt['ran'] );
		$this->assertTrue( $attempt['matched'] );
		$this->assertArrayNotHasKey( 'error', $attempt );
		$this->assertSame( 'event', $attempt['payload_type'] );
		$this->assertSame( 3, $attempt['events'] );
		$this->assertSame(
			array(
				'raw_events'      => array_slice( $scrape['raw_events'], 0, 3 ),
				'source_metadata' => array(
					'source_type'       => 'universal_web_scraper',
					'extraction_method' => 'seated',
				),
			),
			$attempt['_scrape']
		);
	}

	public function test_extractor_attempt_sends_only_inputs_the_scraper_lists(): void {
		$this->answer_scraper( array( 'success' => false ), array( 'target_url' => array( 'type' => 'string' ) ) );

		QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour', null, 1234.5 );

		$this->assertSame( array( array( 'target_url' => 'https://artist.test/tour' ) ), $this->inputs );
	}

	public function test_extractor_attempt_passes_advertised_probe_inputs_and_deadline(): void {
		$this->answer_scraper(
			array( 'success' => false ),
			array(
				'target_url'         => array( 'type' => 'string' ),
				'max_pages'          => array( 'type' => 'integer' ),
				'max_detail_follows' => array( 'type' => 'integer' ),
				'deadline'           => array( 'type' => 'number' ),
			)
		);

		QualifyFingerprinter::run_extractor_attempt( 'https://venue.test/shows', null, 1234.5 );

		$this->assertSame( 1, $this->inputs[0]['max_pages'] );
		$this->assertSame( 0, $this->inputs[0]['max_detail_follows'] );
		$this->assertSame( 1234.5, $this->inputs[0]['deadline'] );
		$this->assertSame( 'https://venue.test/shows', $this->inputs[0]['target_url'] );

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://venue.test/shows', null, 1234.5, 8 );

		$this->assertSame( 8, $this->inputs[1]['max_detail_follows'] );
		$this->assertSame( 8, $attempt['max_detail_follows'] );
	}

	public function test_extractor_attempt_has_no_scrape_without_raw_output(): void {
		$this->answer_scraper(
			array(
				'success'         => true,
				'extraction_info' => array( 'payload_type' => 'event' ),
				'event_data'      => array( 'items' => array( array( 'title' => 'One' ) ) ),
			)
		);

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertSame( 1, $attempt['events'] );
		$this->assertArrayNotHasKey( '_scrape', $attempt );
	}

	public function test_extractor_attempt_flags_dme_fetch_backoff_as_host_block(): void {
		$this->answer_scraper( new \WP_Error( 'scraper_failed', 'Host crescentphx.com is in fetch backoff until 2026-05-01T00:00:00+00:00 after repeated bot-blocked fetches' ) );

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://crescentphx.com/events' );

		$this->assertSame( 'scraper_failed', $attempt['error'] );
		$this->assertSame( 'backoff', $attempt['fetch_block'] );
		$this->assertStringContainsString( 'fetch backoff', $attempt['error_message'] );
	}

	public function test_fetch_block_signal_classifies_tier_summaries(): void {
		$this->assertSame( 'http_429', QualifyFingerprinter::fetch_block_signal( 'blocked [plain=error(403); browser=challenge(429)]' ) );
		$this->assertSame( 'http_403', QualifyFingerprinter::fetch_block_signal( 'HTTP 403 [plain=error(403); browser=error(403)]' ) );
		$this->assertSame( '', QualifyFingerprinter::fetch_block_signal( 'Not found [plain=error(404); browser=error(404)]' ) );
		$this->assertSame( '', QualifyFingerprinter::fetch_block_signal( 'Scraper returned no results.' ) );
	}

	public function test_permission_grant_does_not_outlive_the_call(): void {
		$this->answer_scraper( $this->raw_scrape() );
		QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );
		$this->assertCount( 1, $this->inputs );

		$scraper = wp_get_ability( self::SCRAPER );
		$this->assertNotTrue( $scraper->check_permissions( array() ) );
		$this->assertWPError( $scraper->execute( array() ) );
		$this->assertCount( 1, $this->inputs );
	}

	public function test_permission_grant_is_scoped_to_the_scraper_ability(): void {
		$nested = null;
		$admin  = static fn(): bool => current_user_can( 'manage_options' );
		$this->replace_ability( 'extrachill-events/test-other', '__return_true', array( 'permission_callback' => $admin ) );
		// Run another admin-only ability while the scraper call is in flight.
		$this->replace_ability(
			self::SCRAPER,
			static function () use ( &$nested ): \WP_Error {
				$nested = wp_get_ability( 'extrachill-events/test-other' )->execute( array() );
				return new \WP_Error( 'stop', 'stop' );
			},
			array( 'permission_callback' => $admin )
		);

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertWPError( $nested );
		$this->assertSame( 'ability_invalid_permissions', $nested->get_error_code() );
		$this->assertSame( 'stop', $attempt['error'] );
		$this->assertSame( 0, $attempt['events'] );
	}
}
