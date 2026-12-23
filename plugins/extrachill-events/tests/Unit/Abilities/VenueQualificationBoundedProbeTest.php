<?php
/**
 * Venue qualification stays inside the per-venue deadline on slow sites
 * (extrachill#2353).
 *
 * Production profile: first-avenue.com returned `timeout` 11 s after a 60 s
 * cap and crescentphx.com needed 107 s. Each scraper attempt now runs as a
 * bounded probe with its own share of the remaining budget, the total number
 * of attempts is capped, the headless render budget is carved from the time
 * left, and a qualifying attempt collected before the deadline wins over the
 * timeout verdict.
 *
 * The slow fixture below behaves like a scraper that honors the deadline it
 * is handed (data-machine#4345): it takes `seconds_per_scan`, or less when
 * its attempt deadline arrives first.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

namespace ExtraChillEvents\Tests\Unit\Abilities;

use ExtraChillEvents\Abilities\VenueQualificationAbilities;
use ExtraChillEvents\Core\QualifyFingerprinter;
use ExtraChillEvents\Core\QualifyVerdict;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdict.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/PlatformDetector.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyFingerprinter.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdictResolver.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueQualificationAbilities.php';

class VenueQualificationBoundedProbeTest extends TestCase {

	private const HOME = 'https://slow-venue.test';

	private const EPSILON = 0.001;

	/** Every guessed common path (and the Tribe API) answering 404. */
	private static function dead_guessed_paths(): array {
		$status = array();
		foreach ( array( '/events', '/calendar', '/shows', '/schedule', '/upcoming', '/live-music', '/whats-on', '/listings', '/concerts', '/music', '/lineup', '/happenings', '/event', '/gigs', '/wp-json/tribe/events/v1/events' ) as $path ) {
			$status[ self::HOME . $path ] = 404;
		}
		return $status;
	}

	/** Homepage with many same-origin calendar links (each a candidate). */
	private static function many_links_homepage( int $count ): string {
		$links = '';
		for ( $i = 1; $i <= $count; $i++ ) {
			$links .= '<a href="/shows-' . $i . '">Shows ' . $i . '</a>';
		}
		return '<html><body><nav>' . $links . '</nav></body></html>';
	}

	public function test_slow_site_returns_before_the_deadline_within_the_attempt_cap(): void {
		$clock                           = new BoundedProbeTestClock( 1000.0 );
		$qualifier                       = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage             = self::many_links_homepage( 30 );
		$qualifier->seconds_per_homepage = 5.0;
		$qualifier->seconds_per_scan     = 25.0;
		$qualifier->seconds_per_render   = 40.0;
		$qualifier->render               = array(
			'success' => true,
			'data'    => self::many_links_homepage( 30 ),
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		$this->assertLessThanOrEqual( 1060.0 + self::EPSILON, $clock->now );
		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertLessThanOrEqual( VenueQualificationAbilities::MAX_SCRAPER_ATTEMPTS, count( $qualifier->attempts ) );
		$this->assertGreaterThan( 1, count( $qualifier->attempts ), 'One slow candidate must not consume the whole budget.' );

		foreach ( $qualifier->attempts as $attempt ) {
			$this->assertNotNull( $attempt['deadline'] );
			$this->assertLessThanOrEqual( 1060.0 + self::EPSILON, $attempt['deadline'] );
		}

		// The first attempt got a share of the 55 s left, not all of it.
		$first = $qualifier->attempts[0];
		$this->assertEqualsWithDelta( 55.0 / VenueQualificationAbilities::ATTEMPT_SHARE_SLOTS, $first['deadline'] - $first['started'], self::EPSILON );
	}

	public function test_attempts_are_capped_across_walk_and_rendered_candidates(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = self::many_links_homepage( 40 );
		$qualifier->seconds_per_scan = 0.1;
		$rendered_links              = '';
		for ( $i = 1; $i <= 10; $i++ ) {
			$rendered_links .= '<a href="/tour-' . $i . '">Shows ' . $i . '</a>';
		}
		$qualifier->render = array(
			'success' => true,
			'data'    => '<html><body>' . $rendered_links . '</body></html>',
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1600.0,
			)
		);

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertTrue( $result['fingerprint']['attempt_cap_reached'] );
		$this->assertCount( VenueQualificationAbilities::MAX_SCRAPER_ATTEMPTS, $qualifier->attempts );
		$this->assertCount( 1, $qualifier->render_calls );
		$this->assertLessThanOrEqual( 1600.0, $clock->now );
	}

	public function test_qualifying_attempt_before_the_deadline_beats_timeout(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body><a href="/event">Events</a></body></html>';
		$qualifier->seconds_per_scan = 25.0;
		// The scraper is cut off by its deadline on /event but still returns
		// the events it accumulated (bounded probe, data-machine#4345).
		$qualifier->events = array( self::HOME . '/event' => 20 );

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1030.0,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertTrue( $result['qualified'] );
		$this->assertArrayNotHasKey( 'timed_out', $result );
		$this->assertSame( self::HOME . '/event', $result['events_url'] );
		$this->assertSame( 20, $result['event_count'] );
		$this->assertLessThanOrEqual( 1030.0 + self::EPSILON, $clock->now );
	}

	public function test_qualifying_rendered_candidate_at_the_deadline_beats_timeout(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body></body></html>';
		$qualifier->seconds_per_scan = 0.5;
		$qualifier->render           = array(
			'success' => true,
			'data'    => '<html><body><a href="/live-calendar">Calendar</a><a href="/tour">Tour</a></body></html>',
		);
		// The rendered link's probe is cut off by its deadline but returns
		// the structured events it already had.
		$qualifier->events         = array( self::HOME . '/live-calendar' => 3 );
		$qualifier->advance_on_url = array( self::HOME . '/live-calendar' => 100.0 );

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1040.0,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( self::HOME . '/live-calendar', $result['events_url'] );
		$this->assertSame( 'headless_nav_link', $result['method'] );
		$this->assertLessThanOrEqual( 1040.0 + self::EPSILON, $clock->now );
	}

	public function test_deadline_stage_resolves_collected_qualifying_evidence(): void {
		$qualifier = new BoundedProbeTestQualifier( new BoundedProbeTestClock( 1000.0 ) );
		$method    = new \ReflectionMethod( VenueQualificationAbilities::class, 'deadline_result' );

		$fingerprint = array(
			'http_status'          => 200,
			'final_url'            => self::HOME,
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'platforms_detected'   => array(),
			'structured_data'      => array(),
			'urls_tested'          => array( self::HOME, self::HOME . '/shows' ),
			'production_context'   => array(),
			'extractor_attempts'   => array(
				array(
					'url'         => self::HOME,
					'events_url'  => self::HOME,
					'events'      => 1,
					'ran'         => true,
					'matched'     => true,
					'exists'      => true,
					'name'        => 'VisionFlyer',
					'source_type' => 'vision_flyer',
					'method'      => 'direct',
				),
				array(
					'url'         => self::HOME . '/shows',
					'events_url'  => self::HOME . '/shows',
					'events'      => 7,
					'ran'         => true,
					'matched'     => true,
					'exists'      => true,
					'name'        => 'WordPressGenericExtractor',
					'source_type' => 'wordpress',
					'method'      => 'nav_link',
				),
			),
		);

		$result = $method->invoke( $qualifier, self::HOME, 'Slow Venue', $fingerprint, microtime( true ), 'candidate_walk', null, array(), false );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertArrayNotHasKey( 'timed_out', $result );
		$this->assertSame( self::HOME . '/shows', $result['events_url'] );
		$this->assertSame( 'nav_link', $result['method'] );
		$this->assertSame( 'partial_evidence', $result['fingerprint']['deadline_resolved'] );
		$this->assertSame( 'candidate_walk', $result['fingerprint']['deadline_stage'] );

		// Vision-only partial evidence is inconclusive: non-persisted timeout.
		$fingerprint['extractor_attempts'] = array( $fingerprint['extractor_attempts'][0] );
		$timeout                           = $method->invoke( $qualifier, self::HOME, 'Slow Venue', $fingerprint, microtime( true ), 'candidate_walk', null, array(), false );
		$this->assertSame( QualifyVerdict::TIMEOUT, $timeout['verdict'] );
		$this->assertTrue( $timeout['timed_out'] );
	}

	public function test_inconclusive_partial_evidence_still_times_out(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = self::many_links_homepage( 5 );
		$qualifier->seconds_per_scan = 30.0;
		// One event only (a single vision flyer, as on first-avenue.com).
		$qualifier->events = array( self::HOME => 1 );
		$qualifier->vision = array( self::HOME => true );

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1020.0,
			)
		);

		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertTrue( $result['timed_out'] );
		$this->assertLessThanOrEqual( 1020.0 + self::EPSILON, $clock->now );
	}

	public function test_headless_render_is_skipped_when_the_budget_is_too_small(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body></body></html>';
		$qualifier->seconds_per_scan = 1.0;
		$qualifier->render           = array(
			'success' => true,
			'data'    => '<html><body><a href="/live-calendar">Calendar</a></body></html>',
		);

		// 16 plain candidates at 1 s each leave 14 s: below reserve + minimum.
		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1030.0,
			)
		);

		$this->assertSame( array(), $qualifier->render_calls );
		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertTrue( $result['fingerprint']['headless_render']['skipped'] );
		$this->assertSame( 'insufficient_budget', $result['fingerprint']['headless_render']['skip_reason'] );
		$this->assertEqualsWithDelta( 14.0, $result['fingerprint']['headless_render']['remaining_seconds'], self::EPSILON );
	}

	public function test_headless_render_timeout_is_clamped_from_the_remaining_budget(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body></body></html>';
		$qualifier->seconds_per_scan = 1.0;
		$qualifier->render           = array(
			'success' => true,
			'data'    => '<html><body></body></html>',
		);

		$qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1050.0,
			)
		);

		// 16 plain candidates leave 34 s; the render keeps the walk reserve.
		$this->assertCount( 1, $qualifier->render_calls );
		$this->assertSame(
			(int) floor( 34.0 - VenueQualificationAbilities::HEADLESS_WALK_RESERVE_SECONDS ),
			$qualifier->render_calls[0]['options']['timeout']
		);
	}

	public function test_dead_common_path_ends_after_one_fetch_without_a_scraper_run(): void {
		$clock                            = new BoundedProbeTestClock( 1000.0 );
		$qualifier                        = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage              = '<html><body></body></html>';
		$qualifier->seconds_per_scan      = 4.0;
		$qualifier->seconds_per_preflight = 0.3;
		$qualifier->events                = array( self::HOME . '/shows' => 12 );
		$qualifier->candidate_status      = array(
			self::HOME . '/events'   => 404,
			self::HOME . '/calendar' => 410,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( self::HOME . '/shows', $result['events_url'] );

		$fetch_counts = array_count_values( $qualifier->fetches );
		$this->assertSame( 1, $fetch_counts[ self::HOME . '/events' ], 'A 404 path is fetched once.' );
		$this->assertSame( 1, $fetch_counts[ self::HOME . '/calendar' ], 'A 410 path is fetched once.' );
		$attempted = array_column( $qualifier->attempts, 'url' );
		$this->assertNotContains( self::HOME . '/events', $attempted, 'The scraper must not re-fetch a 404 path.' );
		$this->assertNotContains( self::HOME . '/calendar', $attempted );
		$this->assertSame( array( self::HOME, self::HOME . '/shows' ), $attempted );

		$preflight = array_column( $result['fingerprint']['candidate_preflight'], 'outcome', 'url' );
		$this->assertSame( 'dead', $preflight[ self::HOME . '/events' ] );
		$this->assertSame( 'live', $preflight[ self::HOME . '/shows' ] );
		$this->assertContains( self::HOME . '/events', $result['fingerprint']['urls_tested'] );
	}

	public function test_all_dead_common_paths_cost_one_fetch_each(): void {
		$clock                            = new BoundedProbeTestClock( 1000.0 );
		$qualifier                        = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage              = '<html><body></body></html>';
		$qualifier->seconds_per_scan      = 4.0;
		$qualifier->seconds_per_preflight = 0.3;
		$qualifier->candidate_status      = self::dead_guessed_paths();

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		// Only the direct URL reached the scraper; 15 dead guesses at 0.3 s.
		$this->assertSame( array( self::HOME ), array_column( $qualifier->attempts, 'url' ) );
		$this->assertCount( 16, $qualifier->fetches );
		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertLessThan( 1010.0, $clock->now );
	}

	public function test_detail_links_rank_behind_listing_links_and_are_capped(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body><nav>'
			. '<a href="/event/2026-12-john-lennon-tribute/">John Lennon Tribute</a>'
			. '<a href="/event/2026-12-emo-nite/">Emo Nite</a>'
			. '<a href="/event/2026-12-holiday-show/">Holiday Show</a>'
			. '<a href="/event/2026-12-new-years-eve/">NYE</a>'
			. '<a href="/upcoming-shows">Upcoming shows</a>'
			. '</nav></body></html>';
		$qualifier->seconds_per_scan = 1.0;
		$qualifier->candidate_status = self::dead_guessed_paths();

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1600.0,
			)
		);

		$attempted = array_column( $qualifier->attempts, 'url' );
		$this->assertSame( self::HOME, $attempted[0] );
		$this->assertSame( self::HOME . '/upcoming-shows', $attempted[1], 'Listing links are walked before detail links.' );

		$detail = array_values(
			array_filter(
				$attempted,
				static function ( string $url ): bool {
					return str_contains( $url, '/event/2026-' );
				}
			)
		);
		$this->assertCount( VenueQualificationAbilities::MAX_DETAIL_LINK_CANDIDATES, $detail );
		$this->assertSame( self::HOME . '/event/2026-12-john-lennon-tribute/', $detail[0] );

		// Detail links trail every listing-like candidate, guessed paths included.
		$this->assertSame( array( self::HOME, self::HOME . '/upcoming-shows' ), array_slice( $attempted, 0, 2 ) );
		$this->assertSame( $detail, array_slice( $attempted, 2 ) );
		$fetches = $qualifier->fetches;
		$this->assertSame( self::HOME . '/wp-json/tribe/events/v1/events', $fetches[ array_search( $detail[0], $fetches, true ) - 1 ] );
		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
	}

	public function test_scraper_backoff_short_circuits_to_bot_blocked(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = self::many_links_homepage( 10 );
		$qualifier->seconds_per_scan = 2.0;
		$qualifier->render           = array(
			'success' => true,
			'data'    => self::many_links_homepage( 4 ),
		);
		$qualifier->errors           = array(
			self::HOME . '/shows-1' => 'Host slow-venue.test is in fetch backoff until 2026-05-01T00:00:00+00:00 after repeated bot-blocked fetches',
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertFalse( $result['qualified'] );
		$this->assertSame( 'fetch_blocked', $result['method'] );
		$this->assertSame( array( self::HOME, self::HOME . '/shows-1' ), array_column( $qualifier->attempts, 'url' ), 'The walk stops at the first refusal.' );
		$this->assertSame( array(), $qualifier->render_calls, 'A blocked host is not rendered.' );
		$this->assertSame( 'backoff', $result['fingerprint']['fetch_blocked']['signal'] );
		$this->assertSame( self::HOME . '/shows-1', $result['fingerprint']['fetch_blocked']['url'] );
	}

	public function test_scraper_429_short_circuits_to_bot_blocked(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body></body></html>';
		$qualifier->seconds_per_scan = 2.0;
		$qualifier->errors           = array(
			self::HOME => 'Too many requests [plain=error(429); browser=error(429)]',
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertCount( 1, $qualifier->attempts );
		$this->assertSame( array( self::HOME ), $qualifier->fetches, 'No guessed path is fetched once the host refuses us.' );
		$this->assertSame( 'http_429', $result['fingerprint']['fetch_blocked']['signal'] );
	}

	public function test_preflight_429_short_circuits_to_bot_blocked(): void {
		$clock                       = new BoundedProbeTestClock( 1000.0 );
		$qualifier                   = new BoundedProbeTestQualifier( $clock );
		$qualifier->homepage         = '<html><body></body></html>';
		$qualifier->candidate_status = array( self::HOME . '/events' => 429 );

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1060.0,
			)
		);

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertSame( array( self::HOME ), array_column( $qualifier->attempts, 'url' ) );
		$this->assertSame( 'preflight', $result['fingerprint']['fetch_blocked']['source'] );
		$this->assertSame( array(), $qualifier->render_calls );
	}

	public function test_probe_inputs_are_feature_detected_from_the_scraper_schema(): void {
		$this->assertSame( array(), QualifyFingerprinter::probe_inputs( array( 'target_url' => array() ), 1234.5 ) );

		$advertised = array(
			'max_pages'          => array( 'type' => 'integer' ),
			'max_detail_follows' => array( 'type' => 'integer' ),
			'deadline'           => array( 'type' => 'number' ),
		);
		$this->assertSame(
			array(
				'max_pages'          => 1,
				'max_detail_follows' => 0,
				'deadline'           => 1234.5,
			),
			QualifyFingerprinter::probe_inputs( $advertised, 1234.5 )
		);
		$this->assertSame(
			array(
				'max_pages'          => 1,
				'max_detail_follows' => 0,
			),
			QualifyFingerprinter::probe_inputs( $advertised, null )
		);
		$this->assertSame(
			array(
				'max_pages'          => 1,
				'max_detail_follows' => 8,
			),
			QualifyFingerprinter::probe_inputs( $advertised, null, 8 )
		);
	}
}

/** Mutable fake clock. */
class BoundedProbeTestClock {
	public float $now;

	public function __construct( float $now ) {
		$this->now = $now;
	}

	public function __invoke(): float {
		return $this->now;
	}
}

/** Slow-site qualifier double whose scraper honors the deadline it is handed. */
class BoundedProbeTestQualifier extends VenueQualificationAbilities {
	public string $homepage = '';

	/** @var array<string, int> Events per URL; others return 0. */
	public array $events = array();

	/** @var array<string, bool> URLs whose attempt is a vision flyer. */
	public array $vision = array();

	/** @var array<string, float> Per-URL scan duration overrides. */
	public array $advance_on_url = array();

	/** @var array<string, int> Preflight status per guessed URL; others return 200. */
	public array $candidate_status = array();

	/** @var array<string, string> Scraper error messages per URL. */
	public array $errors = array();

	/** @var array<int, string> Every page fetch, preflight or scraper, by URL. */
	public array $fetches = array();

	public float $seconds_per_preflight = 0.0;

	public ?array $render = null;

	public array $render_calls = array();

	/** @var array<int, array{url: string, deadline: ?float, started: float}> */
	public array $attempts = array();

	public float $seconds_per_homepage = 0.0;

	public float $seconds_per_scan = 0.0;

	public float $seconds_per_render = 0.0;

	private BoundedProbeTestClock $test_clock;

	public function __construct( BoundedProbeTestClock $clock ) {
		$this->test_clock = $clock;
		parent::__construct( $clock );
	}

	private function advance( float $seconds, ?float $limit ): void {
		$this->test_clock->now += null === $limit ? $seconds : max( 0.0, min( $seconds, $limit ) );
	}

	protected function fetchHomepage( string $url, array $args ): array {
		$this->advance( $this->seconds_per_homepage, isset( $args['timeout'] ) ? (float) $args['timeout'] : null );
		return array(
			'http_status'          => 200,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => $this->homepage,
		);
	}

	protected function fetchCandidatePage( string $url, array $args ): array {
		$this->fetches[] = $url;
		$this->advance( $this->seconds_per_preflight, isset( $args['timeout'] ) ? (float) $args['timeout'] : null );
		return array(
			'http_status'          => $this->candidate_status[ $url ] ?? 200,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => '',
		);
	}

	protected function runExtractorAttempt( string $url, ?array $handler_config, ?float $deadline = null, int $max_detail_follows = 0 ): array {
		unset( $handler_config, $max_detail_follows );
		$this->fetches[]  = $url;
		$started          = $this->test_clock->now;
		$this->attempts[] = array(
			'url'      => $url,
			'deadline' => $deadline,
			'started'  => $started,
		);
		$this->advance( $this->advance_on_url[ $url ] ?? $this->seconds_per_scan, null === $deadline ? null : $deadline - $started );

		if ( isset( $this->errors[ $url ] ) ) {
			$attempt = array(
				'url'           => $url,
				'events_url'    => $url,
				'events'        => 0,
				'ran'           => true,
				'matched'       => false,
				'exists'        => true,
				'name'          => 'TestEventScraper',
				'source_type'   => '',
				'error'         => 'scraper_failed',
				'error_message' => $this->errors[ $url ],
			);
			$block   = QualifyFingerprinter::fetch_block_signal( $this->errors[ $url ] );
			if ( '' !== $block ) {
				$attempt['fetch_block'] = $block;
			}
			return $attempt;
		}

		$events = $this->events[ $url ] ?? 0;
		$vision = ! empty( $this->vision[ $url ] );
		return array(
			'url'         => $url,
			'events_url'  => $url,
			'events'      => $events,
			'ran'         => true,
			'matched'     => $events > 0,
			'exists'      => true,
			'name'        => $vision ? 'VisionFlyer' : ( $events > 0 ? 'JsonLdExtractor' : 'TestEventScraper' ),
			'source_type' => $vision ? 'vision_flyer' : ( $events > 0 ? 'json_ld' : '' ),
		);
	}

	protected function renderHeadless( string $url, array $options ): ?array {
		$this->render_calls[] = array(
			'url'     => $url,
			'options' => $options,
		);
		$this->advance( $this->seconds_per_render, isset( $options['timeout'] ) ? (float) $options['timeout'] : null );
		return $this->render;
	}
}
