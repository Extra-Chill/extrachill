<?php
/**
 * Venue qualification retries unsupported_source and bot_blocked sources
 * through one headless render (extrachill#2272).
 *
 * The plain walk only sees server HTML. A JS-built venue site ships an empty
 * shell, so its calendar link never reaches findEventLinks() and the source
 * resolves to unsupported_source. The headless retry renders the page once,
 * walks the event links that only exist in the rendered DOM, and qualifies
 * the source when one of them yields events. It is bounded by the per-venue
 * deadline (#2294) and fails closed when no renderer is available.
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
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdictResolver.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueQualificationAbilities.php';

class VenueQualificationHeadlessRetryTest extends TestCase {

	private const HOME = 'https://spa-venue.test';

	/** Server HTML of a client-rendered venue site: no links, no events. */
	private const JS_SHELL = '<!doctype html><html><head><title>Spa Venue</title><script src="/static/app.js"></script></head><body><div id="root"></div></body></html>';

	/** The same page after its scripts ran. */
	private const RENDERED = '<html><body><div id="root"><nav><a href="/">Home</a><a href="/live-calendar">Calendar</a><a href="/about">About</a></nav></div></body></html>';

	public function test_js_rendered_calendar_rejected_by_plain_fetch_qualifies_through_headless_render(): void {
		// Plain pass alone: unsupported_source.
		$plain           = new HeadlessRetryTestQualifier();
		$plain->homepage = self::JS_SHELL;
		$plain->events   = array( self::HOME . '/live-calendar' => 6 );
		$plain->render   = null;

		$before = $plain->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $before['verdict'] );
		$this->assertNotContains( self::HOME . '/live-calendar', $plain->attempted_urls );
		$this->assertArrayNotHasKey( 'headless_render', $before['fingerprint'] );

		// Same site with the headless tier available: qualified.
		$qualifier           = new HeadlessRetryTestQualifier();
		$qualifier->homepage = self::JS_SHELL;
		$qualifier->events   = array( self::HOME . '/live-calendar' => 6 );
		$qualifier->render   = array(
			'success' => true,
			'data'    => self::RENDERED,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertTrue( $result['qualified'] );
		$this->assertSame( self::HOME . '/live-calendar', $result['events_url'] );
		$this->assertSame( 'headless_nav_link', $result['method'] );
		$this->assertCount( 1, $qualifier->render_calls );
		$this->assertSame( self::HOME, $qualifier->render_calls[0]['url'] );
		$this->assertTrue( $qualifier->render_calls[0]['options']['render_js'] );
		$this->assertSame( 'spa-venue.test', $qualifier->render_calls[0]['options']['profile_key'] );
		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['fingerprint']['headless_render']['trigger'] );
		$this->assertSame( array( self::HOME . '/live-calendar' ), $result['fingerprint']['headless_render']['candidates'] );
		$this->assertContains( self::HOME . '/live-calendar', $result['urls_tested'] );
	}

	public function test_bot_blocked_homepage_qualifies_through_rendered_links(): void {
		$qualifier              = new HeadlessRetryTestQualifier();
		$qualifier->home_status = 403;
		$qualifier->homepage    = 'Forbidden';
		$qualifier->events      = array( self::HOME . '/live-calendar' => 4 );
		$qualifier->render      = array(
			'success' => true,
			'data'    => self::RENDERED,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( self::HOME . '/live-calendar', $result['events_url'] );
		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['fingerprint']['headless_render']['trigger'] );
		// The tiered-fetch bypass ran first, then exactly one rendered link.
		$this->assertSame( array( self::HOME, self::HOME . '/live-calendar' ), $qualifier->attempted_urls );
	}

	public function test_no_renderer_fails_closed(): void {
		$qualifier              = new HeadlessRetryTestQualifier();
		$qualifier->home_status = 403;
		$qualifier->homepage    = 'Forbidden';
		$qualifier->render      = null;

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertCount( 1, $qualifier->render_calls );
		$this->assertSame( array( self::HOME ), $qualifier->attempted_urls );
		$this->assertArrayNotHasKey( 'headless_render', $result['fingerprint'] );
	}

	public function test_default_seam_returns_null_without_data_machine_events(): void {
		$qualifier = new HeadlessSeamProbe();

		$this->assertNull( $qualifier->probe( self::HOME ) );
	}

	public function test_render_failure_keeps_the_original_verdict_and_records_the_error(): void {
		$qualifier           = new HeadlessRetryTestQualifier();
		$qualifier->homepage = self::JS_SHELL;
		$qualifier->render   = array(
			'success' => false,
			'error'   => 'Sweatpants web-render failed (browser: HTTP 403)',
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertFalse( $result['fingerprint']['headless_render']['success'] );
		$this->assertStringContainsString( 'HTTP 403', $result['fingerprint']['headless_render']['error'] );
		$this->assertSame( array(), $result['fingerprint']['headless_render']['candidates'] );
	}

	public function test_plain_qualification_never_renders(): void {
		$qualifier           = new HeadlessRetryTestQualifier();
		$qualifier->homepage = self::JS_SHELL;
		$qualifier->events   = array( self::HOME => 8 );
		$qualifier->render   = array(
			'success' => true,
			'data'    => self::RENDERED,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( array(), $qualifier->render_calls );
	}

	public function test_unreachable_short_circuit_never_renders(): void {
		$qualifier              = new HeadlessRetryTestQualifier();
		$qualifier->home_status = 0;
		$qualifier->homepage    = '';
		$qualifier->render      = array(
			'success' => true,
			'data'    => self::RENDERED,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::UNREACHABLE, $result['verdict'] );
		$this->assertSame( array(), $qualifier->render_calls );
	}

	public function test_rendered_links_walk_is_capped(): void {
		$links = '';
		for ( $i = 1; $i <= 9; $i++ ) {
			$links .= '<a href="/tour-' . $i . '">Shows ' . $i . '</a>';
		}

		$qualifier           = new HeadlessRetryTestQualifier();
		$qualifier->homepage = self::JS_SHELL;
		$qualifier->render   = array(
			'success' => true,
			'data'    => '<html><body>' . $links . '</body></html>',
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
			)
		);

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertCount( 4, $result['fingerprint']['headless_render']['candidates'] );
		$this->assertCount( 1, $qualifier->render_calls );
	}

	public function test_render_timeout_is_clamped_to_the_venue_deadline_and_a_late_render_times_out(): void {
		$clock                          = new HeadlessRetryTestClock( 1000.0 );
		$qualifier                      = new HeadlessRetryTestQualifier( $clock );
		$qualifier->homepage            = self::JS_SHELL;
		$qualifier->events              = array( self::HOME . '/live-calendar' => 6 );
		$qualifier->seconds_per_scan    = 1.0;
		$qualifier->seconds_per_render  = 30.0;
		$qualifier->render              = array(
			'success' => true,
			'data'    => self::RENDERED,
		);

		$result = $qualifier->qualifyWithPage(
			array(
				'url'             => self::HOME,
				'persist_verdict' => false,
				'deadline'        => 1040.0,
			)
		);

		/* The plain walk spent 1 s per candidate; the render got what was left of the 40 s budget minus the rendered-walk reserve. */
		$plain_walk = count( $qualifier->attempted_urls );
		$expected   = (int) floor( 40 - $plain_walk - VenueQualificationAbilities::HEADLESS_WALK_RESERVE_SECONDS );
		$this->assertCount( 1, $qualifier->render_calls );
		$this->assertSame( $expected, $qualifier->render_calls[0]['options']['timeout'] );
		$this->assertSame( $expected, $result['fingerprint']['headless_render']['timeout_seconds'] );
		$this->assertLessThan( 45, $qualifier->render_calls[0]['options']['timeout'] );
		// The render overran the deadline: timeout verdict, nothing walked.
		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertSame( 'headless_render', $result['fingerprint']['deadline_stage'] );
		$this->assertNotContains( self::HOME . '/live-calendar', $qualifier->attempted_urls );
	}
}

/** Mutable fake clock. */
class HeadlessRetryTestClock {
	public float $now;

	public function __construct( float $now ) {
		$this->now = $now;
	}

	public function __invoke(): float {
		return $this->now;
	}
}

/** Exposes the production renderer seam. */
class HeadlessSeamProbe extends VenueQualificationAbilities {
	public function probe( string $url ): ?array {
		return $this->renderHeadless( $url, array() );
	}
}

/** Qualifier with network and renderer seams replaced by doubles. */
class HeadlessRetryTestQualifier extends VenueQualificationAbilities {
	public int $home_status = 200;

	public string $homepage = '';

	/** @var array<string, int> Events returned per URL; others return 0. */
	public array $events = array();

	/** @var array|null Render result, or null when no renderer is available. */
	public ?array $render = null;

	public array $render_calls = array();

	public array $attempted_urls = array();

	public float $seconds_per_scan = 0.0;

	public float $seconds_per_render = 0.0;

	private ?HeadlessRetryTestClock $test_clock;

	public function __construct( ?HeadlessRetryTestClock $clock = null ) {
		$this->test_clock = $clock;
		parent::__construct( $clock );
	}

	protected function fetchHomepage( string $url, array $args ): array {
		unset( $args );
		return array(
			'http_status'          => $this->home_status,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => $this->homepage,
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
		$this->attempted_urls[] = $url;
		if ( null !== $this->test_clock ) {
			$this->test_clock->now += $this->seconds_per_scan;
		}
		$events = $this->events[ $url ] ?? 0;
		return array(
			'url'         => $url,
			'events_url'  => $url,
			'events'      => $events,
			'ran'         => true,
			'matched'     => $events > 0,
			'exists'      => true,
			'name'        => $events > 0 ? 'JsonLdExtractor' : 'TestEventScraper',
			'source_type' => $events > 0 ? 'json_ld' : '',
		);
	}

	protected function renderHeadless( string $url, array $options ): ?array {
		$this->render_calls[] = array(
			'url'     => $url,
			'options' => $options,
		);
		if ( null !== $this->test_clock ) {
			$this->test_clock->now += $this->seconds_per_render;
		}
		return $this->render;
	}
}
