<?php
/**
 * Cooperative per-venue deadline enforcement inside venue qualification.
 *
 * @see https://github.com/Extra-Chill/extrachill/issues/2274
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

namespace ExtraChillEvents\Tests\Unit\Abilities;

use ExtraChillEvents\Abilities\VenueQualificationAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdict.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/PlatformDetector.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyFingerprinter.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueQualificationAbilities.php';

class VenueQualificationDeadlineTest extends TestCase {

	public function test_deadline_already_passed_skips_homepage_fetch_and_is_not_persisted(): void {
		$clock     = new DeadlineTestClock( 1000.0 );
		$qualifier = new DeadlineTestQualifier( $clock );

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => 'https://slow-venue.test',
				'persist_verdict' => false,
				'deadline'        => 999.0,
			)
		);

		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertTrue( $result['timed_out'] );
		$this->assertFalse( $result['qualified'] );
		$this->assertSame( 0, $qualifier->homepage_fetches );
		$this->assertSame( array(), $qualifier->attempted_urls );
		$this->assertSame( 'before_homepage', $result['fingerprint']['deadline_stage'] );
	}

	public function test_walk_stops_once_the_injected_clock_passes_the_deadline(): void {
		$clock                       = new DeadlineTestClock( 1000.0 );
		$qualifier                   = new DeadlineTestQualifier( $clock );
		$qualifier->seconds_per_scan = 20.0;

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => 'https://slow-venue.test',
				'persist_verdict' => false,
				'deadline'        => 1045.0,
			)
		);

		// 1000 → 1020 → 1040 → 1060: the third scan starts before the
		// deadline, the fourth candidate is never walked.
		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertSame( 1, $qualifier->homepage_fetches );
		$this->assertCount( 3, $qualifier->attempted_urls );
		$this->assertSame( 'https://slow-venue.test', $qualifier->attempted_urls[0] );
		$this->assertSame( $qualifier->attempted_urls, $result['urls_tested'] );
		$this->assertSame( 'candidate_walk', $result['fingerprint']['deadline_stage'] );
	}

	public function test_timeout_seconds_is_relative_to_the_clock(): void {
		$clock                       = new DeadlineTestClock( 500.0 );
		$qualifier                   = new DeadlineTestQualifier( $clock );
		$qualifier->seconds_per_scan = 10.0;

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => 'https://slow-venue.test',
				'persist_verdict' => false,
				'timeout_seconds' => 15,
			)
		);

		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertCount( 2, $qualifier->attempted_urls );
	}

	public function test_homepage_timeout_is_clamped_to_the_time_left(): void {
		$clock     = new DeadlineTestClock( 1000.0 );
		$qualifier = new DeadlineTestQualifier( $clock );

		$qualifier->seconds_per_homepage = 5.0;

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => 'https://slow-venue.test',
				'persist_verdict' => false,
				'deadline'        => 1004.0,
			)
		);

		$this->assertEqualsWithDelta( 4.0, $qualifier->homepage_args['timeout'], 0.001 );
		// A homepage fetch cut off by the deadline reports a timeout, not
		// an unreachable verdict.
		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertSame( 'homepage', $result['fingerprint']['deadline_stage'] );
		$this->assertSame( array(), $qualifier->attempted_urls );
	}

	public function test_http_requests_are_clamped_and_refused_after_the_deadline(): void {
		$clock                       = new DeadlineTestClock( 1000.0 );
		$qualifier                   = new DeadlineTestQualifier( $clock );
		$qualifier->seconds_per_scan = 20.0;
		$qualifier->qualifyWithPage(
			array(
				'url'             => 'https://slow-venue.test',
				'persist_verdict' => false,
				'deadline'        => 1030.0,
			)
		);

		// First scan ran at t=1000 with 30 s left; second at t=1020 with 10 s left.
		$this->assertEqualsWithDelta( 25.0, $qualifier->observed_timeouts[0], 0.001 );
		$this->assertEqualsWithDelta( 10.0, $qualifier->observed_timeouts[1], 0.001 );
		$this->assertFalse( $qualifier->observed_pre[0] );
		// After the second scan advanced the clock past the deadline, any
		// further request the scraper attempts is refused immediately.
		$this->assertInstanceOf( \WP_Error::class, $qualifier->observed_late_pre );
		$this->assertSame( 'qualification_deadline_exceeded', $qualifier->observed_late_pre->get_error_code() );

		// Guards are scoped to the qualification run.
		$this->assertFalse( apply_filters( 'pre_http_request', false, array(), 'https://other.test' ) );
		$this->assertSame( array( 'timeout' => 25 ), apply_filters( 'http_request_args', array( 'timeout' => 25 ), 'https://other.test' ) );
	}
}

/** Mutable fake clock. */
class DeadlineTestClock {
	public float $now;

	public function __construct( float $now ) {
		$this->now = $now;
	}

	public function __invoke(): float {
		return $this->now;
	}
}

/** Qualifier with network seams replaced by deterministic doubles. */
class DeadlineTestQualifier extends VenueQualificationAbilities {
	public int $homepage_fetches = 0;

	public array $homepage_args = array();

	public array $attempted_urls = array();

	public array $observed_timeouts = array();

	public array $observed_pre = array();

	/** @var mixed */
	public $observed_late_pre = null;

	public float $seconds_per_scan = 0.0;

	public float $seconds_per_homepage = 0.0;

	private DeadlineTestClock $test_clock;

	public function __construct( DeadlineTestClock $clock ) {
		$this->test_clock = $clock;
		parent::__construct( $clock );
	}

	protected function fetchHomepage( string $url, array $args ): array {
		++$this->homepage_fetches;
		$this->homepage_args    = $args;
		$this->test_clock->now += $this->seconds_per_homepage;
		return array(
			'http_status'          => 200,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => '',
		);
	}

	/** Guessed candidate paths exist; this suite does not exercise the preflight. */
	protected function fetchCandidatePage( string $url, array $args ): array {
		unset( $args );
		return array(
			'http_status'          => 200,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => '',
		);
	}

	protected function runExtractorAttempt( string $url, ?array $handler_config, ?float $deadline = null, int $max_detail_follows = 0 ): array {
		unset( $handler_config, $deadline, $max_detail_follows );
		$this->attempted_urls[]    = $url;
		$args                      = apply_filters( 'http_request_args', array( 'timeout' => 25 ), $url );
		$this->observed_timeouts[] = (float) $args['timeout'];
		$this->observed_pre[]      = apply_filters( 'pre_http_request', false, $args, $url );
		$this->test_clock->now    += $this->seconds_per_scan;
		$this->observed_late_pre   = apply_filters( 'pre_http_request', false, $args, $url );
		return array(
			'url'    => $url,
			'events' => 0,
			'ran'    => true,
			'name'   => 'TestEventScraper',
		);
	}
}
