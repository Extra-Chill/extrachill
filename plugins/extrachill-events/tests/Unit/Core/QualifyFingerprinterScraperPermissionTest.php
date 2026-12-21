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
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdict.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyFingerprinter.php';

/**
 * Minimal WP_Ability double: denies by default and consults the core
 * `wp_ability_permission_result` filter exactly like WP_Ability::check_permissions().
 */
final class PermissionGatedScraperAbility {
	public int $executions = 0;

	/** @var array<int, mixed> */
	public array $inputs = array();

	public function get_name(): string {
		return 'data-machine-events/test-event-scraper';
	}
	public function get_input_schema(): array {
		return array();
	}

	public function check_permissions( $input = null ) {
		return apply_filters( 'wp_ability_permission_result', false, $this->get_name(), $input, $this );
	}

	public function execute( $input = null ) {
		if ( true !== $this->check_permissions( $input ) ) {
			return new \WP_Error( 'ability_invalid_permissions', 'Denied.' );
		}
		++$this->executions;
		$this->inputs[] = $input;
		$result         = array(
			'success'         => true,
			'extraction_info' => array(
				'extraction_method' => 'seated',
				'payload_type'      => 'event',
			),
			'event_data'      => array(
				'items' => array(
					array( 'title' => 'One' ),
					array( 'title' => 'Two' ),
					array( 'title' => 'Three' ),
				),
			),
		);
		if ( is_array( $input ) && 'raw' === ( $input['output_mode'] ?? '' ) ) {
			$result['output_mode'] = 'raw';
			$result['raw_events']  = array(
				array( 'title' => 'One', 'venue' => 'The Room' ),
				array( 'title' => 'Two', 'venue' => 'The Room' ),
				array( 'title' => 'Three', 'venue' => 'The Room' ),
				'not-an-event',
			);
			$result['packets']     = array(
				array(
					'type'     => 'event_import',
					'data'     => array( 'body' => '{"event":{"title":"One"}}' ),
					'metadata' => array( 'source_type' => 'universal_web_scraper', 'extraction_method' => 'seated' ),
				),
			);
		}
		return $result;
	}
}

class QualifyFingerprinterScraperPermissionTest extends TestCase {
	private PermissionGatedScraperAbility $ability;

	protected function setUp(): void {
		parent::setUp();
		$this->ability                       = new PermissionGatedScraperAbility();
		$ability                             = $this->ability;
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $ability ) {
			return 'data-machine-events/test-event-scraper' === $name ? $ability : null;
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ec_test_ability_resolver'] );
		parent::tearDown();
	}

	public function test_extractor_attempt_runs_admin_only_scraper_for_non_admin_caller(): void {
		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertTrue( $attempt['ran'] );
		$this->assertTrue( $attempt['matched'] );
		$this->assertSame( 3, $attempt['events'] );
		$this->assertSame( 1, $this->ability->executions );
		$this->assertArrayNotHasKey( 'error', $attempt );
	}

	public function test_extractor_attempt_requests_raw_output_and_keeps_internal_scrape(): void {
		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertSame( 'raw', $this->ability->inputs[0]['output_mode'] );
		$this->assertSame( 'https://artist.test/tour', $this->ability->inputs[0]['target_url'] );
		$this->assertSame( 'event', $attempt['payload_type'] );
		$this->assertSame( 3, $attempt['events'] );
		$this->assertSame(
			array(
				'raw_events'      => array(
					array( 'title' => 'One', 'venue' => 'The Room' ),
					array( 'title' => 'Two', 'venue' => 'The Room' ),
					array( 'title' => 'Three', 'venue' => 'The Room' ),
				),
				'source_metadata' => array( 'source_type' => 'universal_web_scraper', 'extraction_method' => 'seated' ),
			),
			$attempt['_scrape']
		);
	}

	public function test_extractor_attempt_without_advertised_probe_inputs_runs_unbounded(): void {
		QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour', null, 1234.5 );

		$this->assertArrayNotHasKey( 'max_pages', $this->ability->inputs[0] );
		$this->assertArrayNotHasKey( 'max_detail_follows', $this->ability->inputs[0] );
		$this->assertArrayNotHasKey( 'deadline', $this->ability->inputs[0] );
	}

	public function test_extractor_attempt_passes_advertised_probe_inputs_and_deadline(): void {
		$inputs                              = array();
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( &$inputs ) {
			return 'data-machine-events/test-event-scraper' === $name ? new class( $inputs ) {
				/** @var array */
				private $inputs;
				public function __construct( array &$inputs ) {
					$this->inputs = &$inputs;
				}
				public function get_name(): string {
					return 'data-machine-events/test-event-scraper';
				}
				public function get_input_schema(): array {
					return array(
						'properties' => array(
							'target_url'         => array( 'type' => 'string' ),
							'max_pages'          => array( 'type' => 'integer' ),
							'max_detail_follows' => array( 'type' => 'integer' ),
							'deadline'           => array( 'type' => 'number' ),
						),
					);
				}
				public function execute( $input = null ) {
					$this->inputs[] = $input;
					return array( 'success' => false );
				}
			} : null;
		};

		QualifyFingerprinter::run_extractor_attempt( 'https://venue.test/shows', null, 1234.5 );

		$this->assertSame( 1, $inputs[0]['max_pages'] );
		$this->assertSame( 0, $inputs[0]['max_detail_follows'] );
		$this->assertSame( 1234.5, $inputs[0]['deadline'] );
		$this->assertSame( 'https://venue.test/shows', $inputs[0]['target_url'] );
	}

	public function test_extractor_attempt_has_no_scrape_without_raw_output(): void {
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) {
			return 'data-machine-events/test-event-scraper' === $name ? new class() {
				public function get_name(): string {
					return 'data-machine-events/test-event-scraper';
				}
				public function get_input_schema(): array {
					return array();
				}
				public function execute( $input = null ) {
					return array(
						'success'         => true,
						'extraction_info' => array( 'payload_type' => 'event' ),
						'event_data'      => array( 'items' => array( array( 'title' => 'One' ) ) ),
					);
				}
			} : null;
		};

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertSame( 1, $attempt['events'] );
		$this->assertArrayNotHasKey( '_scrape', $attempt );
	}

	public function test_extractor_attempt_flags_dme_fetch_backoff_as_host_block(): void {
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) {
			return 'data-machine-events/test-event-scraper' === $name ? new class() {
				public function get_name(): string {
					return 'data-machine-events/test-event-scraper';
				}
				public function get_input_schema(): array {
					return array();
				}
				public function execute( $input = null ) {
					unset( $input );
					return new \WP_Error( 'scraper_failed', 'Host crescentphx.com is in fetch backoff until 2026-05-01T00:00:00+00:00 after repeated bot-blocked fetches' );
				}
			} : null;
		};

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
		QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );

		$this->assertFalse( $this->ability->check_permissions() );
		$this->assertInstanceOf( \WP_Error::class, $this->ability->execute() );
	}

	public function test_permission_grant_is_scoped_to_the_scraper_ability(): void {
		$other_result = null;
		$probe        = static function ( $permission, $name ) use ( &$other_result ) {
			if ( 'some/other-ability' === $name ) {
				$other_result = $permission;
			}
			return $permission;
		};
		add_filter( 'wp_ability_permission_result', $probe, 20, 2 );

		// Evaluate another ability's permission while the scraper call is in flight.
		$GLOBALS['ec_test_ability_resolver'] = function ( $name ) {
			return 'data-machine-events/test-event-scraper' === $name ? new class() {
				public function get_name(): string {
					return 'data-machine-events/test-event-scraper';
				}
				public function get_input_schema(): array {
					return array();
				}
				public function execute( $input = null ) {
					apply_filters( 'wp_ability_permission_result', false, 'some/other-ability', $input, $this );
					return new \WP_Error( 'stop', 'stop' );
				}
			} : null;
		};

		$attempt = QualifyFingerprinter::run_extractor_attempt( 'https://artist.test/tour' );
		remove_filter( 'wp_ability_permission_result', $probe, 20 );

		$this->assertFalse( $other_result );
		$this->assertSame( 'stop', $attempt['error'] );
		$this->assertSame( 0, $attempt['events'] );
	}
}
