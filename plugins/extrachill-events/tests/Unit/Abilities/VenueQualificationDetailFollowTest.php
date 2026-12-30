<?php
/**
 * Venue qualification follows a listing's links to per-show pages before it
 * settles on a negative or flyer verdict (extrachill#2992).
 *
 * Some calendars publish Event JSON-LD only on the page of each show. The
 * candidate walk makes no detail-page follows, so such a listing comes back
 * as raw HTML, a vision flyer, or an empty scrape there. One bounded
 * follow-up pass probes the best of those listings again with a few follows.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

namespace ExtraChillEvents\Tests\Unit\Abilities;

use ExtraChillEvents\Abilities\VenueQualificationAbilities;
use ExtraChillEvents\Core\QualifyCohortDeriver;
use ExtraChillEvents\Core\QualifyFingerprinter;
use ExtraChillEvents\Core\QualifyVerdict;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdict.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/PlatformDetector.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyFingerprinter.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdictResolver.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyCohortDeriver.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueQualificationAbilities.php';

class VenueQualificationDetailFollowTest extends TestCase {

	private const HOME = 'https://linked-venue.test';

	private const LISTING = self::HOME . '/calendar';

	private const FOLLOWS = QualifyFingerprinter::FOLLOW_UP_MAX_DETAIL_FOLLOWS;

	/** A venue whose homepage and calendar are both plain HTML to the walk. */
	private function qualifier(): DetailFollowTestQualifier {
		$qualifier           = new DetailFollowTestQualifier();
		$qualifier->homepage = '<html><body><a href="/calendar">Calendar</a></body></html>';
		$qualifier->raw_html = array( self::HOME, self::LISTING );
		$qualifier->render   = array(
			'success' => true,
			'data'    => '<html><body></body></html>',
		);
		return $qualifier;
	}

	private function qualify( DetailFollowTestQualifier $qualifier, array $input = array() ): array {
		return $qualifier->qualifyWithPage(
			array_merge(
				array(
					'url'             => self::HOME,
					'persist_verdict' => false,
				),
				$input
			)
		);
	}

	public function test_listing_with_linked_event_pages_qualifies(): void {
		$qualifier                = $this->qualifier();
		$qualifier->linked_events = array( self::LISTING => 7 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( self::LISTING, $result['events_url'] );
		$this->assertSame( 7, $result['event_count'] );
		$this->assertSame( 'detail_follow', $result['method'] );
		$this->assertSame( self::LISTING, $result['scrape']['url'] );
		$this->assertCount( 7, $result['scrape']['raw_events'] );

		// The walk made no follows; the event-like nav link went first and ended the pass.
		$this->assertSame( array( self::LISTING ), $qualifier->followed() );
		$this->assertSame( array( 0, self::FOLLOWS ), array_values( array_unique( array_column( $qualifier->attempts, 'follows' ) ) ) );
		$this->assertSame( array(), $qualifier->render_calls, 'A venue the pass qualifies is not rendered.' );
		$this->assertSame( 'qualified', $result['fingerprint']['detail_follow_pass']['outcome'] );
	}

	public function test_flyer_listing_with_linked_events_outranks_generic_raw_html(): void {
		$listing                  = self::HOME . '/events.php';
		$generic                  = self::HOME . '/private-hire';
		$qualifier                = $this->qualifier();
		$qualifier->homepage      = '<a href="/private-hire">Private events</a><a href="/events.php">Events</a>';
		$qualifier->raw_html      = array( self::HOME, $generic );
		$qualifier->vision        = array( $listing );
		$qualifier->linked_events = array( $listing => 3 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( $listing, $result['events_url'] );
		$this->assertSame( array( $listing ), $qualifier->followed() );
		$this->assertSame( QualifyVerdict::QUALIFIED_FOR_FLYER, $result['fingerprint']['detail_follow_pass']['trigger'] );
	}

	public function test_empty_scrape_listing_with_linked_events_qualifies(): void {
		$qualifier                = $this->qualifier();
		$qualifier->raw_html      = array( self::HOME );
		$qualifier->errors        = array( self::LISTING => 'Scraper returned no results. ' );
		$qualifier->linked_events = array( self::LISTING => 3 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( self::LISTING, $result['events_url'] );
		$this->assertSame( array( self::LISTING ), $qualifier->followed() );
		$walk_attempt = $result['fingerprint']['extractor_attempts'][1];
		$this->assertSame( 'scraper_failed', $walk_attempt['error'] );
		$this->assertSame( 'Scraper returned no results. ', $walk_attempt['error_message'] );
		$this->assertArrayNotHasKey( 'payload_type', $walk_attempt );
	}

	public function test_true_flyer_is_retried_but_keeps_its_verdict(): void {
		$qualifier           = $this->qualifier();
		$qualifier->raw_html = array();
		$qualifier->vision   = array( self::LISTING );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_FOR_FLYER, $result['verdict'] );
		$this->assertSame( self::LISTING, $result['events_url'] );
		$this->assertSame( array( self::LISTING ), $qualifier->followed() );
		$this->assertSame( 'unqualified', $result['fingerprint']['detail_follow_pass']['outcome'] );
		$this->assertSame( 0, $result['fingerprint']['detail_follow_pass']['events_found'] );
	}

	public function test_transport_failure_is_not_followed(): void {
		$qualifier                = $this->qualifier();
		$qualifier->errors        = array( self::LISTING => 'HTTP request failed: Connection timed out.' );
		$qualifier->linked_events = array( self::LISTING => 3 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertSame( array( self::HOME ), $qualifier->followed() );
		$walk_attempt = $result['fingerprint']['extractor_attempts'][1];
		$this->assertSame( 'scraper_failed', $walk_attempt['error'] );
		$this->assertArrayNotHasKey( 'fetch_block', $walk_attempt );
	}

	public function test_empty_scrape_with_appended_failure_is_not_followed(): void {
		$message                  = 'Scraper returned no results. HTTP Request: Error response 500.';
		$qualifier                = $this->qualifier();
		$qualifier->errors        = array( self::LISTING => $message );
		$qualifier->linked_events = array( self::LISTING => 3 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertSame( array( self::HOME ), $qualifier->followed() );
		$walk_attempt = $result['fingerprint']['extractor_attempts'][1];
		$this->assertSame( 'scraper_failed', $walk_attempt['error'] );
		$this->assertSame( $message, $walk_attempt['error_message'] );
		$this->assertArrayNotHasKey( 'fetch_block', $walk_attempt );
	}

	public function test_fetch_block_during_walk_prevents_detail_follow(): void {
		$qualifier                = $this->qualifier();
		$qualifier->errors        = array( self::LISTING => 'Fetch failed [plain=error(403)]' );
		$qualifier->linked_events = array( self::LISTING => 3 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertSame( 'http_403', $result['fingerprint']['fetch_blocked']['signal'] );
		$this->assertSame( 'scraper_failed', $result['fingerprint']['extractor_attempts'][1]['error'] );
		$this->assertSame( array(), $qualifier->followed() );
		$this->assertArrayNotHasKey( 'detail_follow_pass', $result['fingerprint'] );
	}

	public function test_capped_walk_still_follows_listings_within_total_attempt_cap(): void {
		$qualifier                 = $this->qualifier();
		$qualifier->homepage       = '<a href="/calendar">Calendar</a>' . $this->event_links( 'walk' );
		$qualifier->errors         = array( self::LISTING => 'Scraper returned no results. ' );
		$qualifier->render['data'] = $this->event_links( 'rendered' );

		$result = $this->qualify( $qualifier );

		$this->assertTrue( $result['fingerprint']['attempt_cap_reached'] );
		$this->assertSame( array( self::LISTING, self::HOME ), $qualifier->followed() );
		$this->assertCount( 2, $result['fingerprint']['headless_render']['candidates'] );
		$this->assertCount( VenueQualificationAbilities::MAX_SCRAPER_ATTEMPTS, $qualifier->attempts );
		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
	}

	private function event_links( string $prefix ): string {
		$html = '';
		for ( $i = 0; $i < VenueQualificationAbilities::MAX_SCRAPER_ATTEMPTS; ++$i ) {
			$html .= '<a href="/' . $prefix . '-' . $i . '">Events</a>';
		}
		return $html;
	}

	public function test_listing_whose_links_have_no_event_data_keeps_its_verdict(): void {
		$qualifier = $this->qualifier();

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertSame( array( self::LISTING, self::HOME ), $qualifier->followed() );
		$this->assertCount( 1, $qualifier->render_calls, 'The headless retry still runs.' );
		$this->assertSame( 0, $result['fingerprint']['detail_follow_pass']['events_found'] );

		$cohort = QualifyCohortDeriver::derive( $result['fingerprint'], $result['verdict'], self::HOME );
		$this->assertSame( 'non_actionable', $cohort['category'] );
	}

	public function test_single_linked_event_stays_unqualified_and_is_code_actionable(): void {
		$qualifier                = $this->qualifier();
		$qualifier->linked_events = array( self::LISTING => 1 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::UNSUPPORTED_SOURCE, $result['verdict'] );
		$this->assertFalse( $result['qualified'] );
		$this->assertSame( 1, $result['fingerprint']['detail_follow_pass']['events_found'] );

		$cohort = QualifyCohortDeriver::derive( $result['fingerprint'], $result['verdict'], self::HOME );
		$this->assertSame( 'extractor', $cohort['category'] );
		$this->assertSame( 'linked_events_below_threshold', $cohort['reason'] );
	}

	public function test_single_linked_event_does_not_displace_a_flyer_verdict(): void {
		$qualifier                = $this->qualifier();
		$qualifier->raw_html      = array();
		$qualifier->vision        = array( self::LISTING );
		$qualifier->linked_events = array( self::LISTING => 1 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_FOR_FLYER, $result['verdict'] );
		$this->assertSame( 1, $result['fingerprint']['detail_follow_pass']['events_found'] );

		$qualifier->linked_events = array( self::LISTING => 2 );
		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $this->qualify( $qualifier )['verdict'] );
	}

	public function test_deadline_running_out_mid_pass_is_an_inconclusive_timeout(): void {
		$qualifier                     = $this->qualifier();
		$qualifier->seconds_per_follow = 50.0;
		// The homepage would qualify, but its turn never comes.
		$qualifier->linked_events = array( self::HOME => 9 );

		$result = $this->qualify( $qualifier, array( 'deadline' => 1040.0 ) );

		$this->assertSame( QualifyVerdict::TIMEOUT, $result['verdict'] );
		$this->assertTrue( $result['timed_out'] );
		$this->assertSame( 'detail_follow', $result['fingerprint']['deadline_stage'] );
		$this->assertSame( 'timeout', $result['fingerprint']['detail_follow_pass']['outcome'] );
		$this->assertSame( array( self::LISTING ), $qualifier->followed() );
		$this->assertSame( array(), $qualifier->render_calls );

		// The probe was handed a share of the budget, not all of it.
		$followed = array_values( array_filter( $qualifier->attempts, static fn( array $attempt ): bool => $attempt['follows'] > 0 ) );
		$this->assertLessThan( 1040.0, $followed[0]['deadline'] );
	}

	public function test_venue_qualified_in_the_first_walk_triggers_no_follow_up(): void {
		$qualifier                = $this->qualifier();
		$qualifier->raw_html      = array( self::HOME );
		$qualifier->events        = array( self::LISTING => 5 );
		$qualifier->linked_events = array( self::HOME => 9 );

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( 5, $result['event_count'] );
		$this->assertSame( array(), $qualifier->followed() );
		$this->assertArrayNotHasKey( 'detail_follow_pass', $result['fingerprint'] );
	}

	public function test_listing_with_one_structured_event_is_not_followed(): void {
		$qualifier         = $this->qualifier();
		$qualifier->events = array( self::LISTING => 1 );

		$this->qualify( $qualifier );

		$this->assertSame( array( self::HOME ), $qualifier->followed() );
	}

	public function test_candidates_are_ranked_deduplicated_and_capped(): void {
		$qualifier           = $this->qualifier();
		$qualifier->homepage = '<html><body>'
			. '<a href="/private-hire">Private events</a>'
			. '<a href="/calendar">Calendar</a>'
			. '<a href="/calendar/">Calendar</a>'
			. '<a href="http://linked-venue.test/calendar">Calendar</a>'
			. '<a href="/shows">Shows</a>'
			. '</body></html>';
		$qualifier->raw_html = array(
			self::HOME,
			self::HOME . '/private-hire',
			self::LISTING,
			self::LISTING . '/',
			'http://linked-venue.test/calendar',
			self::HOME . '/shows',
		);

		$this->qualify( $qualifier );

		$this->assertSame( array( self::LISTING, self::HOME . '/shows' ), $qualifier->followed() );
	}

	public function test_scraper_without_a_follow_cap_is_not_run_twice(): void {
		$qualifier                     = $this->qualifier();
		$qualifier->accepts_follow_cap = false;

		$this->qualify( $qualifier );

		$this->assertSame( array(), $qualifier->followed() );
	}

	public function test_fetch_block_during_the_pass_stops_it_as_bot_blocked(): void {
		$qualifier                 = $this->qualifier();
		$qualifier->blocked_follow = true;

		$result = $this->qualify( $qualifier );

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $result['verdict'] );
		$this->assertSame( 'fetch_blocked', $result['method'] );
		$this->assertSame( array( self::LISTING ), $qualifier->followed() );
		$this->assertSame( array(), $qualifier->render_calls );
	}

	public function test_pass_keeps_the_persisted_handler_config(): void {
		$qualifier                = $this->qualifier();
		$qualifier->linked_events = array( self::LISTING => 3 );

		$fingerprint = array(
			'http_status'        => 200,
			'final_url'          => self::HOME,
			'platforms_detected' => array(),
			'extractor_attempts' => array(
				array(
					'url'                => self::LISTING,
					'method'             => 'nav_link',
					'payload_type'       => 'raw_html',
					'max_detail_follows' => 0,
					'events'             => 1,
				),
			),
		);
		$scrapes     = array();
		$method      = new \ReflectionMethod( VenueQualificationAbilities::class, 'followListingDetailPages' );
		$outcome     = $method->invokeArgs(
			$qualifier,
			array( self::HOME, &$fingerprint, &$scrapes, null, array( 'handler_config' => array( 'venue_name' => 'Linked Venue' ) ) )
		);

		$this->assertSame( 'qualified', $outcome );
		$this->assertSame( array( 'venue_name' => 'Linked Venue' ), $qualifier->attempts[0]['handler_config'] );
	}
}

/** Qualifier double whose scraper reads linked pages only when given follows. */
class DetailFollowTestQualifier extends VenueQualificationAbilities {
	public string $homepage = '';

	/** @var array<int, string> URLs the scraper returns as raw HTML. */
	public array $raw_html = array();

	/** @var array<int, string> URLs the scraper returns as a vision flyer. */
	public array $vision = array();

	/** @var array<string, string> Scraper error messages keyed by URL. */
	public array $errors = array();

	/** @var array<string, int> Structured events on the page itself. */
	public array $events = array();

	/** @var array<string, int> Structured events on the pages a URL links to. */
	public array $linked_events = array();

	public bool $accepts_follow_cap = true;

	public bool $blocked_follow = false;

	public float $seconds_per_follow = 0.0;

	public ?array $render = null;

	public array $render_calls = array();

	/** @var array<int, array{url: string, follows: int, deadline: ?float, handler_config: ?array}> */
	public array $attempts = array();

	private float $now = 1000.0;

	public function __construct() {
		parent::__construct( fn(): float => $this->now );
	}

	/** @return array<int, string> URLs probed with detail-page follows. */
	public function followed(): array {
		return array_column( array_filter( $this->attempts, static fn( array $attempt ): bool => $attempt['follows'] > 0 ), 'url' );
	}

	protected function fetchHomepage( string $url, array $args ): array {
		return $this->page( $url, 200, $this->homepage );
	}

	protected function fetchCandidatePage( string $url, array $args ): array {
		return $this->page( $url, 404, '' );
	}

	private function page( string $url, int $status, string $html ): array {
		return array(
			'http_status'          => $status,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => $html,
		);
	}

	protected function runExtractorAttempt( string $url, ?array $handler_config, ?float $deadline = null, int $max_detail_follows = 0 ): array {
		$this->attempts[] = array(
			'url'            => $url,
			'follows'        => $max_detail_follows,
			'deadline'       => $deadline,
			'handler_config' => $handler_config,
		);

		$attempt = array(
			'url'                  => $url,
			'events_url'           => $url,
			'events'               => 0,
			'unique_source_events' => 0,
			'ran'                  => true,
			'matched'              => false,
			'exists'               => true,
			'name'                 => 'TestEventScraper',
			'source_type'          => '',
			'payload_type'         => '',
			'max_detail_follows'   => $this->accepts_follow_cap ? $max_detail_follows : null,
		);

		if ( $max_detail_follows > 0 ) {
			$this->now += $this->seconds_per_follow;
			if ( $this->blocked_follow ) {
				$attempt['error']       = 'scraper_failed';
				$attempt['fetch_block'] = 'http_429';
				return $attempt;
			}
		}

		$events = $this->events[ $url ] ?? ( $max_detail_follows > 0 ? $this->linked_events[ $url ] ?? 0 : 0 );
		if ( $events > 0 ) {
			return array_merge(
				$attempt,
				array(
					'events'               => $events,
					'unique_source_events' => $events,
					'matched'              => true,
					'name'                 => 'JsonLdExtractor',
					'payload_type'         => 'event',
					'_scrape'              => array(
						'raw_events'      => array_fill( 0, $events, array( 'title' => 'Show' ) ),
						'source_metadata' => array(),
					),
				)
			);
		}

		if ( isset( $this->errors[ $url ] ) ) {
			unset( $attempt['payload_type'] );
			$attempt['error']         = 'scraper_failed';
			$attempt['error_message'] = $this->errors[ $url ];
			$block                   = QualifyFingerprinter::fetch_block_signal( $attempt['error_message'] );
			if ( '' !== $block ) {
				$attempt['fetch_block'] = $block;
			}
			return $attempt;
		}

		$payload_type = in_array( $url, $this->raw_html, true ) ? 'raw_html' : ( in_array( $url, $this->vision, true ) ? 'vision_flyer' : '' );
		if ( '' !== $payload_type ) {
			$attempt['payload_type'] = $payload_type;
			$attempt['source_type']  = $payload_type;
			$attempt['events']       = 1;
			$attempt['matched']      = true;
		}
		return $attempt;
	}

	protected function renderHeadless( string $url, array $options ): ?array {
		$this->render_calls[] = $url;
		return $this->render;
	}
}
