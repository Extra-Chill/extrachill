<?php
/**
 * Venue Qualification Abilities
 *
 * Qualifies a venue website by finding its events/calendar page and testing
 * whether the universal web scraper can extract events from it. Uses the
 * data-machine-events/test-event-scraper ability for real scraper validation.
 *
 * Strategy:
 * 1. Try the given URL directly with the scraper
 * 2. Crawl the homepage for event page links and test each
 * 3. Probe common URL patterns (/events, /calendar, /shows) and test each
 * 4. Check for WordPress Tribe Events API
 * 5. When none of those qualified, let the best raw-HTML listings follow a
 *    few of their links to per-show pages (extrachill#2992)
 *
 * Guessed paths (3, 4) get one status fetch first; a 404/410/403 ends the
 * candidate without a scraper run. Single-event detail links walk last and
 * are capped. A host that refuses the scraper (403/429 or DME fetch
 * backoff) stops the walk with a bot_blocked verdict (extrachill#2357).
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\PlatformDetector;
use ExtraChillEvents\Core\QualifyFingerprinter;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\QualifyVerdictResolver;
use ExtraChillEvents\Core\QualifyVerdictsTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VenueQualificationAbilities {

	/**
	 * Common URL paths where venues list their events.
	 */
	private const EVENT_PATHS = array(
		'/events',
		'/calendar',
		'/shows',
		'/schedule',
		'/upcoming',
		'/live-music',
		'/whats-on',
		'/listings',
		'/concerts',
		'/music',
		'/lineup',
		'/happenings',
		'/event',
		'/gigs',
	);

	/**
	 * Hostnames that indicate a Ticketmaster / Live Nation OWNED page.
	 *
	 * A page is "TM/LN-owned" when its (final, post-redirect) URL host is
	 * one of these or a subdomain thereof. Substring-matching the page body
	 * for these hostnames is NOT sufficient — promoter aggregator sites
	 * (Bowery Presents, AEG Presents, etc.) legitimately link out to TM as
	 * a ticket vendor on a per-show basis without being TM properties.
	 *
	 * Compare host with `str_contains(strtolower($host), $pattern)` so
	 * subdomains (`concerts.livenation.com`, `m.livenation.com`,
	 * `www1.ticketmaster.com`, country variants like `livenation.de`) all
	 * match the base brand string.
	 *
	 * NOTE: AEG/AXS venues are NOT disqualified — we have a dedicated
	 * AegAxsExtractor that scrapes their structured JSON feeds.
	 *
	 * @var array<int,string>
	 */
	public const TICKETMASTER_HOSTS = array(
		'ticketmaster.com',
		'ticketmaster.ca',
		'ticketmaster.co.uk',
		'ticketmaster.de',
		'ticketmaster.fr',
		'ticketmaster.es',
		'ticketmaster.it',
		'ticketmaster.com.au',
		'ticketmaster.com.mx',
		'livenation.com',
		'livenation.ca',
		'livenation.co.uk',
		'livenation.de',
		'livenation.fr',
		'livenation.com.au',
		'livenation.it',
		'livenation.es',
	);

	/**
	 * Keywords that indicate an events page link in navigation.
	 */
	private const LINK_KEYWORDS = array(
		'events',
		'calendar',
		'shows',
		'schedule',
		'upcoming',
		'live music',
		'what\'s on',
		'whats on',
		'concerts',
		'lineup',
		'happenings',
		'tonight',
		'this week',
		'tickets',
	);

	/**
	 * Default per-request HTTP timeout for the homepage fetch, in seconds.
	 */
	private const HOMEPAGE_TIMEOUT_SECONDS = 12;

	/**
	 * Floor for a clamped per-request HTTP timeout, in seconds.
	 */
	private const MIN_REQUEST_TIMEOUT_SECONDS = 1.0;

	/**
	 * Wall-clock cap for the one headless render a qualification may make,
	 * in seconds. Clamped further to the per-venue deadline.
	 */
	private const HEADLESS_RENDER_TIMEOUT_SECONDS = 45;

	/**
	 * Most rendered-DOM event links walked after a headless render.
	 */
	private const MAX_RENDERED_CANDIDATES = 4;

	/**
	 * Most scraper attempts one qualification may make, across the candidate
	 * walk (including the tiered-fetch bypass), the detail-follow pass and
	 * the rendered-candidate walk. MAX_RENDERED_CANDIDATES of these are
	 * reserved for the latter two, so the plain walk stops at the difference
	 * (extrachill#2353).
	 */
	public const MAX_SCRAPER_ATTEMPTS = 20;

	/**
	 * Each scraper attempt may use at most 1/N of the remaining per-venue
	 * budget, so one slow candidate cannot consume the whole deadline.
	 */
	public const ATTEMPT_SHARE_SLOTS = 3;

	/**
	 * Floor for one scraper attempt's time share, in seconds (never more than
	 * the time actually left).
	 */
	public const MIN_ATTEMPT_SECONDS = 3.0;

	/**
	 * Seconds of the per-venue budget kept back from the headless render so
	 * the rendered candidates can still be walked.
	 */
	public const HEADLESS_WALK_RESERVE_SECONDS = 8.0;

	/**
	 * Smallest render budget worth spending, in seconds. Below this the
	 * render is skipped and the skip is recorded in the fingerprint.
	 */
	public const MIN_HEADLESS_RENDER_SECONDS = 10.0;

	/**
	 * Most single-event detail links (e.g. `/event/<slug>/`) one
	 * qualification walks. Each yields at most one event, so it can never
	 * reach MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION on its own; they are
	 * also ranked behind every listing-like candidate (extrachill#2357).
	 */
	public const MAX_DETAIL_LINK_CANDIDATES = 2;

	/**
	 * Most listing candidates the detail-follow pass probes again.
	 */
	public const MAX_DETAIL_FOLLOW_CANDIDATES = 2;

	/**
	 * Candidate methods that are blind guesses at a URL and therefore get a
	 * single status fetch before the scraper is spent on them.
	 */
	private const PREFLIGHT_METHODS = array( 'path_probe', 'tribe_api' );

	/**
	 * Preflight statuses that end a guessed candidate without a scraper run.
	 */
	public const DEAD_CANDIDATE_STATUSES = array( 403, 404, 410 );

	/**
	 * Per-request timeout for a candidate preflight fetch, in seconds.
	 */
	private const PREFLIGHT_TIMEOUT_SECONDS = 8;

	private static bool $registered = false;

	/**
	 * Wall-clock source (seconds, float). Injectable for deterministic tests.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Register abilities once and capture the wall-clock source.
	 *
	 * @param callable|null $clock Optional clock returning the current Unix time as a float.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? static function (): float {
			return microtime( true );
		};
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'extrachill/qualify-venue',
				array(
					'label'               => __( 'Qualify Venue', 'extrachill-events' ),
					'description'         => __( 'Test if a venue website has scrapable events by running the actual universal web scraper against it.', 'extrachill-events' ),
					'category'            => 'extrachill-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'url'             => array(
								'type'        => 'string',
								'description' => 'Venue website URL (homepage). The ability will find the events page and test the scraper.',
							),
							'name'            => array(
								'type'        => 'string',
								'description' => 'Venue name (optional, for display).',
							),
							'flow_id'         => array(
								'type'        => 'integer',
								'description' => 'Existing flow whose persisted scraper config and lifecycle scope must be diagnosed.',
							),
							'persist_verdict' => array(
								'type'        => 'boolean',
								'description' => 'Whether to persist the qualification verdict. Defaults to true; dry-run callers pass false.',
								'default'     => true,
							),
							'deadline'        => array(
								'type'        => 'number',
								'description' => 'Absolute Unix timestamp (seconds) after which qualification stops and returns a non-persisted timeout verdict.',
							),
							'timeout_seconds' => array(
								'type'        => 'number',
								'description' => 'Remaining wall-clock seconds for qualification. Ignored when deadline is supplied.',
								'minimum'     => 0,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'qualified'          => array( 'type' => 'boolean' ),
							'verdict'            => array( 'type' => 'string' ),
							'events_url'         => array( 'type' => 'string' ),
							'method'             => array( 'type' => 'string' ),
							'event_count'        => array( 'type' => 'integer' ),
							'fingerprint'        => array( 'type' => 'object' ),
							'improvement_hint'   => array( 'type' => 'string' ),
							'agent_guidance'     => array( 'type' => 'string' ),
							'warnings'           => array( 'type' => 'array' ),
							'production_context' => array( 'type' => 'object' ),
							'repair_proposal'    => array( 'type' => array( 'object', 'null' ) ),
						),
					),
					'execute_callback'    => array( $this, 'executeQualifyVenue' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute venue qualification — qualify v2.
	 *
	 * Returns a structured verdict bundle (verdict + fingerprint +
	 * agent_guidance + improvement_hint + event_count) and persists every
	 * verdict to the <prefix>_dme_qualify_verdicts table. Callers that need
	 * only the legacy boolean can read `$result['qualified']`.
	 *
	 * @param array $input Qualification parameters.
	 * @return array Results.
	 */
	public function executeQualifyVenue( array $input ): array|\WP_Error {
		$result = $this->qualifyWithPage( $input );
		if ( is_array( $result ) ) {
			unset( $result['page'], $result['scrape'] );
		}
		return $result;
	}

	/**
	 * Qualify a source and also return the page fetched along the way.
	 *
	 * The `page` key carries the single homepage response qualification
	 * already fetched (url, final_url, http_status, html) so in-process
	 * callers such as event-source classification can reuse it instead of
	 * fetching the same page again. It is empty when no fetch happened.
	 *
	 * The `scrape` key carries the raw scraper output (url, raw_events,
	 * source_metadata) for the resolved events URL — or the submitted URL
	 * when no events URL was resolved — from the single scraper execution
	 * qualification already ran for that candidate, so callers can build
	 * event previews without scraping again. It is empty when the scraper
	 * did not run (or failed) for that URL, e.g. short-circuited verdicts.
	 *
	 * The public ability strips both keys; see {@see self::executeQualifyVenue()}.
	 *
	 * An optional `deadline` (absolute Unix timestamp) or `timeout_seconds`
	 * caps the wall-clock time qualification may spend. The deadline is
	 * checked cooperatively before the homepage fetch and before each
	 * candidate URL, and every outbound HTTP request made meanwhile has its
	 * timeout clamped to the time left (and is refused once it has passed).
	 * Each scraper attempt runs as a bounded probe with its own share of the
	 * remaining budget, and at most MAX_SCRAPER_ATTEMPTS attempts are made.
	 * A run that hits the deadline resolves from the attempts collected so
	 * far: a qualifying attempt yields (and persists) the qualified verdict;
	 * otherwise it returns a `timeout` verdict that is never persisted, so
	 * reruns qualify the source again.
	 *
	 * @param array $input Qualification parameters.
	 * @return array|\WP_Error Ability payload plus `page` and `scrape`, or an error.
	 */
	public function qualifyWithPage( array $input ): array|\WP_Error {
		$deadline = $this->resolveDeadline( $input );
		if ( null === $deadline ) {
			return $this->qualifyWithinDeadline( $input, null );
		}

		$guards = $this->installHttpDeadlineGuards( $deadline );
		try {
			return $this->qualifyWithinDeadline( $input, $deadline );
		} finally {
			remove_filter( 'pre_http_request', $guards['pre_http_request'], 10 );
			remove_filter( 'http_request_args', $guards['http_request_args'], PHP_INT_MAX );
		}
	}

	/**
	 * Run qualification, honoring an optional absolute deadline.
	 *
	 * @param array      $input    Qualification parameters.
	 * @param float|null $deadline Absolute Unix timestamp, or null for no cap.
	 * @return array|\WP_Error Ability payload plus `page` and `scrape`, or an error.
	 */
	private function qualifyWithinDeadline( array $input, ?float $deadline ): array|\WP_Error {
		$url             = esc_url_raw( $input['url'] ?? '' );
		$name            = sanitize_text_field( $input['name'] ?? '' );
		$flow_context    = null;
		$persist_verdict = ! array_key_exists( 'persist_verdict', $input ) || ! empty( $input['persist_verdict'] );

		if ( ! empty( $input['flow_id'] ) ) {
			$flow_context = $this->loadPersistedFlowContext( (int) $input['flow_id'] );
			if ( is_wp_error( $flow_context ) ) {
				return $flow_context;
			}
			$url = esc_url_raw( $flow_context['handler_config']['source_url'] ?? '' );
		}

		if ( empty( $url ) ) {
			return new \WP_Error( 'missing_url', 'URL is required.', array( 'status' => 400 ) );
		}

		if ( ! preg_match( '#^https?://#', $url ) ) {
			$url = 'https://' . $url;
		}

		$started_at = microtime( true );

		$parsed = wp_parse_url( $url );
		$origin = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );

		// Build the fingerprint skeleton up front so a TM/short-circuit
		// verdict still persists with full diagnostics.
		$fingerprint = array(
			'http_status'           => 0,
			'final_url'             => $url,
			'redirects'             => array(),
			'timeout'               => false,
			'cloudflare_challenge'  => false,
			'platforms_detected'    => array(),
			'structured_data'       => array(),
			'extractor_attempts'    => array(),
			'ticketmaster_precheck' => array(
				'disqualified' => false,
				'matched'      => '',
			),
			'urls_tested'           => array(),
			'elapsed_ms'            => 0,
			'production_context'    => null === $flow_context
				? array(
					'context_supplied' => false,
					'reason'           => 'Ad-hoc URL mode has no persisted production flow context.',
				)
				: array(
					'context_supplied' => true,
					'flow_id'          => (int) $flow_context['flow_id'],
					'flow_step_id'     => (string) $flow_context['flow_step_id'],
					'job_id'           => (string) $flow_context['job_id'],
				),
		);

		// ---- Ticketmaster precheck (short-circuits everything else). ----
		// The input-host check needs no fetch; the ownership check reads the
		// same homepage response the fingerprint uses below.
		$home     = null;
		$tm_check = self::analyzeForTicketmasterMarkers( $url, '' );
		if ( ! $tm_check['disqualified'] ) {
			if ( $this->deadlinePassed( $deadline ) ) {
				return $this->timeout_result( $url, $name, $fingerprint, $started_at, 'before_homepage', null, array() );
			}
			// Ownership is judged on the FINAL (post-redirect) URL and
			// structural markers only; see analyzeForTicketmasterMarkers().
			$home_args = array();
			if ( null !== $deadline ) {
				$home_args['timeout'] = $this->clampTimeout( self::HOMEPAGE_TIMEOUT_SECONDS, $deadline );
			}
			$home = $this->fetchHomepage( $url, $home_args );
			if ( $this->deadlinePassed( $deadline ) ) {
				// A fetch cut short by the deadline is not evidence of an
				// unreachable source; report the timeout instead.
				return $this->timeout_result( $url, $name, $fingerprint, $started_at, 'homepage', $home, array() );
			}
			$tm_check = self::analyzeForTicketmasterMarkers( $home['final_url'], $home['html'] );
		}
		if ( $tm_check['disqualified'] ) {
			$fingerprint['ticketmaster_precheck'] = array(
				'disqualified' => true,
				'matched'      => (string) $tm_check['matched'],
			);
			$fingerprint['elapsed_ms']            = (int) round( ( microtime( true ) - $started_at ) * 1000 );
			return $this->with_page( $this->finalize_and_persist( $url, $name, 'ticketmaster_precheck', $fingerprint, $persist_verdict ), $url, $home, array() );
		}

		// ---- Capture homepage status/redirects/HTML (fetched once above). ----
		$fingerprint['http_status']          = $home['http_status'];
		$fingerprint['final_url']            = $home['final_url'];
		$fingerprint['redirects']            = $home['redirects'];
		$fingerprint['timeout']              = $home['timeout'];
		$fingerprint['cloudflare_challenge'] = $home['cloudflare_challenge'];
		$fingerprint['fetch_profile']        = (string) ( $home['fetch_profile'] ?? QualifyFingerprinter::FETCH_PROFILE_BOT );

		// ---- Platform + structured data detection (off the homepage HTML). ----
		$html = $home['html'];
		if ( '' !== $html ) {
			$fingerprint['structured_data']    = PlatformDetector::detect_structured_data( $html );
			$fingerprint['platforms_detected'] = QualifyFingerprinter::build_platforms_list( $html, $origin );
		}

		$patronmanager = QualifyFingerprinter::build_patronmanager_hint(
			$fingerprint['platforms_detected'],
			$html,
			(string) $fingerprint['final_url']
		);
		if ( null !== $patronmanager ) {
			$fingerprint['patronmanager'] = $patronmanager;
		}

		// Event-page shape classification — drives per-shape thresholds in
		// QualifyVerdictResolver. Always populated (even on fetch failure)
		// so downstream code can rely on the key. See QualifyFingerprinter
		// for the decision logic.
		$fingerprint['structured_data']['event_page_shape'] = QualifyFingerprinter::detect_event_page_shape(
			$fingerprint['final_url'],
			$fingerprint['structured_data'],
			$html
		);

		// ---- Stop early if we already have enough signal for a verdict. ----
		//
		// For unreachable / bot-blocked / 5xx, the test-event-scraper round
		// trip is pointless — we already know what the verdict will be and
		// further requests would only burn time and tickle rate-limits.
		$short_circuit_method = '';
		$scrapes              = array();
		if ( 0 === $fingerprint['http_status'] || $fingerprint['timeout']
			|| $fingerprint['http_status'] >= 500 ) {
			$short_circuit_method = 'fingerprint_short_circuit';
		}

		// Still blocked after the browser-profile retry: give the scraper's
		// own tiered fetcher (browser headers → proxy → headless Chromium,
		// whichever this install has enabled) one shot at the submitted URL
		// before the resolver calls it bot_blocked. Path probes are skipped
		// so a blocked origin is not hammered.
		if ( '' === $short_circuit_method && self::homepage_is_blocked( $fingerprint ) ) {
			$attempt = $this->runExtractorAttempt(
				$url,
				null !== $flow_context ? $flow_context['handler_config'] : null,
				$this->attemptDeadline( $deadline, 1 )
			);
			if ( isset( $attempt['_scrape'] ) ) {
				$scrapes[ $url ] = $attempt['_scrape'];
			}
			unset( $attempt['_diagnostic_identifiers'], $attempt['_scrape'] );
			$attempt['method']                   = 'tiered_fetch_bypass';
			$attempt['link_text']                = '';
			$fingerprint['extractor_attempts'][] = $attempt;
			$fingerprint['urls_tested']          = array( $url );
			$short_circuit_method                = 'tiered_fetch_bypass';
			self::record_fetch_block( $fingerprint, $attempt, $url, 'scraper' );
		}

		if ( '' === $short_circuit_method ) {
			// ---- Walk candidate URLs through the scraper. ----
			$urls_tested = array();
			$ran_any     = false;

			$urls_to_try = $this->buildCandidateUrls( $url, $origin, $html );

			// PatronManager: try the org's ticket site first so a qualifying
			// verdict recommends it as the events URL. Skipped when the
			// qualified URL already is the ticket site.
			if ( null !== $patronmanager
				&& '' === PlatformDetector::patronmanager_ticket_url_from_url( $url ) ) {
				array_unshift(
					$urls_to_try,
					array(
						'url'    => $patronmanager['ticket_url'],
						'method' => 'patronmanager_ticket_site',
					)
				);
			}

			$timed_out = false;
			$walk_cap  = self::MAX_SCRAPER_ATTEMPTS - self::MAX_RENDERED_CANDIDATES;
			foreach ( $urls_to_try as $candidate ) {
				if ( in_array( $candidate['url'], $urls_tested, true ) ) {
					continue;
				}
				if ( $this->deadlinePassed( $deadline ) ) {
					$timed_out = true;
					break;
				}
				$attempts_made = count( $fingerprint['extractor_attempts'] );
				if ( $attempts_made >= $walk_cap ) {
					$fingerprint['attempt_cap_reached'] = true;
					break;
				}
				$urls_tested[] = $candidate['url'];

				// Guessed paths get one status fetch first: a 404 ends the
				// candidate there instead of costing a scraper run that
				// fetches the same dead page again (extrachill#2357).
				if ( in_array( $candidate['method'], self::PREFLIGHT_METHODS, true ) ) {
					$preflight                            = $this->preflightCandidate( $candidate['url'], $deadline );
					$fingerprint['candidate_preflight'][] = $preflight;
					if ( 'blocked' === $preflight['outcome'] ) {
						$fingerprint['fetch_blocked'] = array(
							'signal' => 'http_' . $preflight['http_status'],
							'url'    => $candidate['url'],
							'source' => 'preflight',
						);
						break;
					}
					if ( $this->deadlinePassed( $deadline ) ) {
						$timed_out = true;
						break;
					}
					if ( 'dead' === $preflight['outcome'] ) {
						continue;
					}
				}

				$attempt = $this->runExtractorAttempt(
					$candidate['url'],
					null !== $flow_context ? $flow_context['handler_config'] : null,
					$this->attemptDeadline( $deadline, $walk_cap - $attempts_made )
				);
				if ( null !== $flow_context && $candidate['url'] === $url ) {
					$attempt                           = QualifyFingerprinter::add_production_eligibility( $attempt, $flow_context );
					$fingerprint['production_context'] = $attempt['production_context'];
				}
				if ( isset( $attempt['_scrape'] ) ) {
					$scrapes[ $candidate['url'] ] = $attempt['_scrape'];
				}
				unset( $attempt['_diagnostic_identifiers'], $attempt['_scrape'] );
				if ( ! empty( $attempt['ran'] ) ) {
					$ran_any = true;
				}
				$attempt['method']    = $candidate['method'];
				$attempt['link_text'] = $candidate['link_text'] ?? '';

				$fingerprint['extractor_attempts'][] = $attempt;

				// The host refused the scraper (403/429 or DME fetch backoff):
				// every further candidate would be refused too.
				if ( self::record_fetch_block( $fingerprint, $attempt, $candidate['url'], 'scraper' ) ) {
					break;
				}

				// As soon as one extractor returns enough events, stop hammering.
				if ( ( $attempt['events'] ?? 0 ) >= QualifyVerdict::MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION
					&& ! $this->looks_like_vision_attempt( $attempt ) ) {
					break;
				}
			}

			$fingerprint['urls_tested'] = $urls_tested;
			unset( $ran_any );

			if ( $timed_out ) {
				return $this->deadline_result( $url, $name, $fingerprint, $started_at, 'candidate_walk', $home, $scrapes, $persist_verdict );
			}

			if ( ! empty( $fingerprint['fetch_blocked'] ) ) {
				$short_circuit_method = 'fetch_blocked';
			}
		}

		// ---- Detail-follow pass over reachable listings with no structured events. ----
		if ( '' === $short_circuit_method ) {
			$followed = $this->followListingDetailPages( $url, $fingerprint, $scrapes, $deadline, $flow_context );
			if ( 'timeout' === $followed ) {
				return $this->deadline_result( $url, $name, $fingerprint, $started_at, 'detail_follow', $home, $scrapes, $persist_verdict );
			}
			if ( 'blocked' === $followed ) {
				$short_circuit_method = 'fetch_blocked';
			}
		}

		/*
		 * ---- Headless render retry for unsupported_source / bot_blocked. ----
		 * The plain walk read the server HTML. JS-built sites ship an empty
		 * shell, and blocked sites shipped nothing, so their calendar links
		 * never reached findEventLinks(). One rendered DOM, walked for links
		 * the plain pass could not see, gives those sources a second shot.
		 */
		// A host already refusing us (or in DME fetch backoff) is not
		// rendered either; the verdict is bot_blocked.
		if ( 'fingerprint_short_circuit' !== $short_circuit_method && empty( $fingerprint['fetch_blocked'] ) ) {
			$rendered = $this->retryThroughHeadlessRender( $url, $origin, $fingerprint, $scrapes, $deadline, $flow_context );
			if ( 'timeout' === $rendered ) {
				return $this->deadline_result( $url, $name, $fingerprint, $started_at, 'headless_render', $home, $scrapes, $persist_verdict );
			}
		}

		// ---- Synthesize platform-existence attempts so the resolver can flag
		// missing-extractor verdicts via the same code path that handles
		// real extractor attempts.
		$fingerprint['extractor_attempts'] = QualifyFingerprinter::add_platform_existence_attempts(
			$fingerprint['platforms_detected'],
			$fingerprint['extractor_attempts']
		);

		$fingerprint['elapsed_ms'] = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		$method = ( '' !== $short_circuit_method && 'tiered_fetch_bypass' !== $short_circuit_method )
			? $short_circuit_method
			: $this->resolve_method_from_attempts( $fingerprint['extractor_attempts'] );
		return $this->with_page( $this->finalize_and_persist( $url, $name, $method, $fingerprint, $persist_verdict ), $url, $home, $scrapes );
	}

	/**
	 * Probe the best unstructured listings again, following a few of their
	 * links to per-show pages (extrachill#2992).
	 *
	 * Without detail-page follows a listing may yield raw HTML, a flyer, or
	 * no results even though the linked pages contain structured events. This
	 * pass runs once if the walk did not qualify a structured source, over at
	 * most MAX_DETAIL_FOLLOW_CANDIDATES listings (within MAX_SCRAPER_ATTEMPTS)
	 * and FOLLOW_UP_MAX_DETAIL_FOLLOWS follows each.
	 *
	 * Only a qualifying attempt joins `extractor_attempts`. Anything less is
	 * kept in fingerprint['detail_follow_pass'], so a stray linked event
	 * cannot displace the verdict the walk already supports (e.g. a flyer).
	 *
	 * @param string     $url          Submitted URL.
	 * @param array      $fingerprint  Fingerprint, updated in place.
	 * @param array      $scrapes      Raw scrapes keyed by URL, updated in place.
	 * @param float|null $deadline     Absolute deadline, or null.
	 * @param array|null $flow_context Persisted flow context, when supplied.
	 * @return string skipped|qualified|unqualified|blocked|timeout
	 */
	private function followListingDetailPages( string $url, array &$fingerprint, array &$scrapes, ?float $deadline, ?array $flow_context ): string {
		$candidates = $this->detailFollowCandidates( $fingerprint['extractor_attempts'] );
		$candidates = array_slice( $candidates, 0, max( 0, self::MAX_SCRAPER_ATTEMPTS - self::scraper_attempts_made( $fingerprint ) ) );
		if ( empty( $candidates ) ) {
			return 'skipped';
		}

		$trigger = $this->provisionalVerdict( $fingerprint );
		if ( QualifyVerdict::QUALIFIED_STRUCTURED === $trigger ) {
			return 'skipped';
		}

		$record  = array(
			'trigger'            => $trigger,
			'max_detail_follows' => QualifyFingerprinter::FOLLOW_UP_MAX_DETAIL_FOLLOWS,
			'events_found'       => 0,
			'attempts'           => array(),
		);
		$outcome = 'unqualified';
		$total   = count( $candidates );
		foreach ( $candidates as $index => $candidate ) {
			if ( $this->deadlinePassed( $deadline ) ) {
				break;
			}

			// One extra slot keeps a share of the budget for the headless retry.
			$listing_url = $candidate['url'];
			$attempt     = $this->runExtractorAttempt(
				$listing_url,
				null !== $flow_context ? $flow_context['handler_config'] : null,
				$this->attemptDeadline( $deadline, $total - $index + 1 ),
				QualifyFingerprinter::FOLLOW_UP_MAX_DETAIL_FOLLOWS
			);
			$events      = QualifyVerdictResolver::structured_event_count( $attempt );

			$record['events_found'] = max( $record['events_found'], $events );
			$record['attempts'][]   = array_merge(
				array(
					'url'    => $listing_url,
					'method' => $candidate['method'],
					'name'   => (string) ( $attempt['name'] ?? '' ),
					'events' => $events,
				),
				array_intersect_key( $attempt, array_flip( array( 'error', 'error_message', 'fetch_block' ) ) )
			);

			if ( self::record_fetch_block( $fingerprint, $attempt, $listing_url, 'scraper' ) ) {
				$outcome = 'blocked';
				break;
			}

			if ( $events >= QualifyVerdict::MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION ) {
				if ( null !== $flow_context && $listing_url === $url ) {
					$attempt                           = QualifyFingerprinter::add_production_eligibility( $attempt, $flow_context );
					$fingerprint['production_context'] = $attempt['production_context'];
				}
				if ( isset( $attempt['_scrape'] ) ) {
					$scrapes[ $listing_url ] = $attempt['_scrape'];
				}
				unset( $attempt['_diagnostic_identifiers'], $attempt['_scrape'] );
				$attempt['method']                   = 'detail_follow';
				$attempt['link_text']                = $candidate['link_text'];
				$fingerprint['extractor_attempts'][] = $attempt;

				$outcome = 'qualified';
				break;
			}
		}

		// A pass the deadline cut short is inconclusive, not a negative.
		if ( 'unqualified' === $outcome && $this->deadlinePassed( $deadline ) ) {
			$outcome = 'timeout';
		}

		$record['outcome']                 = $outcome;
		$fingerprint['detail_follow_pass'] = $record;

		return $outcome;
	}

	/**
	 * Listings worth a detail-follow probe, best first.
	 *
	 * Takes reachable candidates with no structured events and follows capped
	 * at zero; when the scraper accepts no follow cap, the walk already ran
	 * its full fetch cycle. Known listing paths come first regardless of the
	 * fallback outcome, then the homepage and other navigation links, then
	 * generic guesses. URL variants of the same page count once.
	 *
	 * @param array $attempts Extractor attempts from the candidate walk.
	 * @return array<int, array{url: string, method: string, link_text: string}>
	 */
	private function detailFollowCandidates( array $attempts ): array {
		$ranked = array( array(), array(), array() );
		foreach ( $attempts as $attempt ) {
			$listing_url = (string) ( $attempt['url'] ?? '' );
			$method      = (string) ( $attempt['method'] ?? '' );
			if ( QualifyFingerprinter::PROBE_MAX_DETAIL_FOLLOWS !== ( $attempt['max_detail_follows'] ?? null )
				|| 'tribe_api' === $method
				|| QualifyFingerprinter::is_event_detail_url( $listing_url )
				|| ! empty( $attempt['fetch_block'] )
				|| 0 !== QualifyVerdictResolver::structured_event_count( $attempt ) ) {
				continue;
			}

			// The ability shares an error code for empty results and fetch failures,
			// and appends a space before any failure details. Ignore only whitespace.
			$error = $attempt['error'] ?? '';
			if ( '' !== $error ) {
				if ( 'scraper_failed' !== $error || 'Scraper returned no results.' !== trim( $attempt['error_message'] ?? '' ) ) {
					continue;
				}
			} elseif ( ! in_array( $attempt['payload_type'] ?? '', array( 'raw_html', 'vision_flyer' ), true ) ) {
				continue;
			}

			$rank = 2;
			if ( QualifyFingerprinter::is_event_listing_url( $listing_url ) ) {
				$rank = 0;
			} elseif ( in_array( $method, array( 'nav_link', 'direct' ), true ) ) {
				$rank = 1;
			}
			$ranked[ $rank ][] = array(
				'url'       => $listing_url,
				'method'    => $method,
				'link_text' => (string) ( $attempt['link_text'] ?? '' ),
			);
		}

		$unique = array();
		foreach ( array_merge( ...$ranked ) as $candidate ) {
			$parts = (array) wp_parse_url( $candidate['url'] );
			$key   = strtolower( (string) ( $parts['host'] ?? '' ) )
				. rtrim( (string) ( $parts['path'] ?? '' ), '/' )
				. '?' . (string) ( $parts['query'] ?? '' );
			if ( ! isset( $unique[ $key ] ) ) {
				$unique[ $key ] = $candidate;
			}
		}

		return array_slice( array_values( $unique ), 0, self::MAX_DETAIL_FOLLOW_CANDIDATES );
	}

	/**
	 * Verdict the evidence collected so far would resolve to.
	 *
	 * @param array $fingerprint Fingerprint gathered so far.
	 */
	private function provisionalVerdict( array $fingerprint ): string {
		$fingerprint['extractor_attempts'] = QualifyFingerprinter::add_platform_existence_attempts(
			$fingerprint['platforms_detected'],
			$fingerprint['extractor_attempts']
		);
		return QualifyVerdictResolver::resolve( $fingerprint )['verdict'];
	}

	/**
	 * Scraper attempts spent so far, unqualified detail-follow probes included.
	 *
	 * @param array $fingerprint Fingerprint gathered so far.
	 */
	private static function scraper_attempts_made( array $fingerprint ): int {
		return count( (array) $fingerprint['extractor_attempts'] ) + count( (array) ( $fingerprint['detail_follow_pass']['attempts'] ?? array() ) );
	}

	/**
	 * Retry a would-be unsupported_source or bot_blocked verdict through
	 * one headless render of the submitted URL.
	 *
	 * Runs only when the operator has enabled the Data Machine Events
	 * headless tier and its renderer reports itself available, so it fails
	 * closed everywhere else. Bounded: one render and at most
	 * MAX_RENDERED_CANDIDATES scraper attempts (within MAX_SCRAPER_ATTEMPTS)
	 * on same-origin event links found only in the rendered DOM. Nothing is
	 * retried. Under a deadline the render budget is carved from the time
	 * left: min(HEADLESS_RENDER_TIMEOUT_SECONDS, remaining minus
	 * HEADLESS_WALK_RESERVE_SECONDS); when that is below
	 * MIN_HEADLESS_RENDER_SECONDS the render is skipped and the skip is
	 * recorded in fingerprint['headless_render'].
	 *
	 * @param string     $url          Submitted URL.
	 * @param string     $origin       Scheme + host.
	 * @param array      $fingerprint  Fingerprint, updated in place.
	 * @param array      $scrapes      Raw scrapes keyed by URL, updated in place.
	 * @param float|null $deadline     Absolute deadline, or null.
	 * @param array|null $flow_context Persisted flow context, when supplied.
	 * @return string skipped|budget_skipped|unavailable|failed|walked|timeout
	 */
	private function retryThroughHeadlessRender( string $url, string $origin, array &$fingerprint, array &$scrapes, ?float $deadline, ?array $flow_context ): string {
		$trigger = $this->provisionalVerdict( $fingerprint );
		if ( QualifyVerdict::UNSUPPORTED_SOURCE !== $trigger && QualifyVerdict::BOT_BLOCKED !== $trigger ) {
			return 'skipped';
		}

		if ( $this->deadlinePassed( $deadline ) ) {
			return 'timeout';
		}

		$attempt_slots = min( self::MAX_RENDERED_CANDIDATES, self::MAX_SCRAPER_ATTEMPTS - self::scraper_attempts_made( $fingerprint ) );
		$skip_reason   = '';
		$timeout       = (float) self::HEADLESS_RENDER_TIMEOUT_SECONDS;
		$remaining     = null;
		if ( $attempt_slots <= 0 ) {
			$skip_reason = 'attempt_cap_reached';
		} elseif ( null !== $deadline ) {
			$remaining = $deadline - $this->now();
			$timeout   = min( $timeout, $remaining - self::HEADLESS_WALK_RESERVE_SECONDS );
			if ( $timeout < self::MIN_HEADLESS_RENDER_SECONDS ) {
				$skip_reason = 'insufficient_budget';
			}
		}
		if ( '' !== $skip_reason ) {
			$fingerprint['headless_render'] = array(
				'trigger'     => $trigger,
				'success'     => false,
				'skipped'     => true,
				'skip_reason' => $skip_reason,
				'candidates'  => array(),
			);
			if ( null !== $remaining ) {
				$fingerprint['headless_render']['remaining_seconds'] = round( max( 0.0, $remaining ), 3 );
			}
			return 'budget_skipped';
		}

		$rendered = $this->renderHeadless(
			$url,
			array(
				'profile_key' => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
				'timeout'     => max( 1, (int) floor( $timeout ) ),
				'render_js'   => true,
			)
		);
		if ( null === $rendered ) {
			return 'unavailable';
		}

		$record = array(
			'trigger'         => $trigger,
			'success'         => ! empty( $rendered['success'] ),
			'timeout_seconds' => max( 1, (int) floor( $timeout ) ),
			'candidates'      => array(),
		);
		if ( empty( $rendered['success'] ) ) {
			$record['error']                = (string) ( $rendered['error'] ?? 'render failed' );
			$fingerprint['headless_render'] = $record;
			return $this->deadlinePassed( $deadline ) ? 'timeout' : 'failed';
		}

		$html = (string) ( $rendered['data'] ?? '' );

		// Platforms that only appear once scripts run; HTML detection only.
		$platforms = array_values( array_diff( PlatformDetector::detect_platforms( $html ), (array) $fingerprint['platforms_detected'] ) );
		if ( ! empty( $platforms ) ) {
			$fingerprint['platforms_detected'] = array_values( array_merge( (array) $fingerprint['platforms_detected'], $platforms ) );
			$record['platforms']               = $platforms;
		}

		$tested = (array) ( $fingerprint['urls_tested'] ?? array() );
		$walk   = array();
		foreach ( $this->findEventLinks( $html, $origin ) as $link ) {
			if ( ! in_array( $link['url'], $tested, true ) && count( $walk ) < $attempt_slots ) {
				$walk[] = $link;
			}
		}

		$outcome = 'walked';
		$total   = count( $walk );
		foreach ( $walk as $index => $link ) {
			if ( $this->deadlinePassed( $deadline ) ) {
				$outcome = 'timeout';
				break;
			}
			$tested[]               = $link['url'];
			$record['candidates'][] = $link['url'];

			$attempt = $this->runExtractorAttempt(
				$link['url'],
				null !== $flow_context ? $flow_context['handler_config'] : null,
				$this->attemptDeadline( $deadline, $total - $index )
			);
			if ( isset( $attempt['_scrape'] ) ) {
				$scrapes[ $link['url'] ] = $attempt['_scrape'];
			}
			unset( $attempt['_diagnostic_identifiers'], $attempt['_scrape'] );
			$attempt['method']                   = 'headless_nav_link';
			$attempt['link_text']                = (string) ( $link['text'] ?? '' );
			$fingerprint['extractor_attempts'][] = $attempt;

			if ( self::record_fetch_block( $fingerprint, $attempt, $link['url'], 'scraper' ) ) {
				break;
			}

			if ( ( $attempt['events'] ?? 0 ) >= QualifyVerdict::MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION
				&& ! $this->looks_like_vision_attempt( $attempt ) ) {
				break;
			}
		}

		$fingerprint['urls_tested']     = $tested;
		$fingerprint['headless_render'] = $record;

		return $outcome;
	}

	/**
	 * Render a URL through the Data Machine Events headless renderer.
	 *
	 * Seam for tests. Returns null (fail closed) unless the operator enabled
	 * the headless tier, the URL's host may escalate, and the renderer
	 * resolved through `data_machine_events_headless_renderer` (the same
	 * resolution the tiered fetcher uses) reports itself available.
	 *
	 * @param string $url     Absolute URL.
	 * @param array  $options Renderer options.
	 * @return array{success: bool, data?: string, error?: string}|null
	 */
	protected function renderHeadless( string $url, array $options ): ?array {
		if ( ! class_exists( '\\DataMachineEvents\\Core\\Fetch\\FetchTierSettings' )
			|| ! interface_exists( '\\DataMachineEvents\\Core\\Fetch\\HeadlessRenderer' ) ) {
			return null;
		}

		$settings = \DataMachineEvents\Core\Fetch\FetchTierSettings::get();
		if ( empty( $settings['headless_enabled'] ) ) {
			return null;
		}
		if ( function_exists( 'DataMachineEvents\\Core\\is_bot_blocked_host' ) && \DataMachineEvents\Core\is_bot_blocked_host( $url ) ) {
			return null;
		}

		$renderer = apply_filters( 'data_machine_events_headless_renderer', null, $settings );
		if ( ! $renderer instanceof \DataMachineEvents\Core\Fetch\HeadlessRenderer || ! $renderer->isAvailable() ) {
			return null;
		}

		return $renderer->render( $url, $options );
	}

	/**
	 * Whether the homepage fetch (after the browser-profile retry) was
	 * refused by bot protection.
	 *
	 * @param array $fingerprint Fingerprint with http_status / cloudflare_challenge.
	 */
	public static function homepage_is_blocked( array $fingerprint ): bool {
		$status = (int) ( $fingerprint['http_status'] ?? 0 );
		return 403 === $status || 429 === $status || ! empty( $fingerprint['cloudflare_challenge'] );
	}

	/**
	 * Record a scraper-reported host block on the fingerprint.
	 *
	 * @param array  $fingerprint Fingerprint, updated in place.
	 * @param array  $attempt     Extractor attempt record.
	 * @param string $url         Candidate URL the attempt ran against.
	 * @param string $source      Where the block was observed.
	 * @return bool Whether the attempt reported a block.
	 */
	private static function record_fetch_block( array &$fingerprint, array $attempt, string $url, string $source ): bool {
		$signal = (string) ( $attempt['fetch_block'] ?? '' );
		if ( '' === $signal ) {
			return false;
		}
		$fingerprint['fetch_blocked'] = array(
			'signal' => $signal,
			'url'    => $url,
			'source' => $source,
		);
		return true;
	}

	/**
	 * Fetch a guessed candidate URL once and classify the response.
	 *
	 * @param string     $url      Candidate URL.
	 * @param float|null $deadline Per-venue absolute deadline, or null.
	 * @return array{url: string, http_status: int, outcome: string} Outcome is
	 *               `dead` (skip the scraper), `blocked` (host refusing us),
	 *               or `live`.
	 */
	private function preflightCandidate( string $url, ?float $deadline ): array {
		$args = array( 'timeout' => (float) self::PREFLIGHT_TIMEOUT_SECONDS );
		if ( null !== $deadline ) {
			$args['timeout'] = $this->clampTimeout( self::PREFLIGHT_TIMEOUT_SECONDS, $deadline );
		}
		$page   = $this->fetchCandidatePage( $url, $args );
		$status = (int) ( $page['http_status'] ?? 0 );

		$outcome = 'live';
		if ( 429 === $status || ! empty( $page['cloudflare_challenge'] ) ) {
			$outcome = 'blocked';
		} elseif ( in_array( $status, self::DEAD_CANDIDATE_STATUSES, true ) ) {
			$outcome = 'dead';
		}

		return array(
			'url'         => $url,
			'http_status' => $status,
			'outcome'     => $outcome,
		);
	}

	/**
	 * Fetch a guessed candidate page for its status. Seam for tests.
	 *
	 * @param string $url  Candidate URL.
	 * @param array  $args Request-argument overrides.
	 * @return array Response shape from QualifyFingerprinter::fetch_homepage().
	 */
	protected function fetchCandidatePage( string $url, array $args ): array {
		return QualifyFingerprinter::fetch_homepage( $url, $args );
	}

	/**
	 * Fetch the homepage. Seam for tests; production uses the fingerprinter.
	 *
	 * @param string $url  Page URL.
	 * @param array  $args Request-argument overrides.
	 * @return array Homepage response shape from QualifyFingerprinter::fetch_homepage().
	 */
	protected function fetchHomepage( string $url, array $args ): array {
		return QualifyFingerprinter::fetch_homepage( $url, $args );
	}

	/**
	 * Run one candidate URL through the scraper. Seam for tests.
	 *
	 * @param string     $url                Candidate URL.
	 * @param array|null $handler_config     Persisted handler configuration, when available.
	 * @param float|null $deadline           Absolute deadline for this attempt (its share of
	 *                                       the per-venue budget), or null when uncapped.
	 * @param int        $max_detail_follows Detail-page follows the attempt may make.
	 * @return array Attempt record.
	 */
	protected function runExtractorAttempt( string $url, ?array $handler_config, ?float $deadline = null, int $max_detail_follows = QualifyFingerprinter::PROBE_MAX_DETAIL_FOLLOWS ): array {
		return QualifyFingerprinter::run_extractor_attempt( $url, $handler_config, $deadline, $max_detail_follows );
	}

	/**
	 * Absolute deadline for the next scraper attempt.
	 *
	 * Each attempt gets 1/min(slots_left, ATTEMPT_SHARE_SLOTS) of the time
	 * left (never less than MIN_ATTEMPT_SECONDS, never past the per-venue
	 * deadline), so a slow candidate leaves room for the ones after it.
	 *
	 * @param float|null $deadline   Per-venue absolute deadline, or null.
	 * @param int        $slots_left Attempts still allowed in this stage.
	 * @return float|null Attempt deadline, or null when uncapped.
	 */
	private function attemptDeadline( ?float $deadline, int $slots_left ): ?float {
		if ( null === $deadline ) {
			return null;
		}
		$now       = $this->now();
		$remaining = $deadline - $now;
		if ( $remaining <= 0 ) {
			return $deadline;
		}
		$share = $remaining / max( 1, min( $slots_left, self::ATTEMPT_SHARE_SLOTS ) );
		$share = max( min( self::MIN_ATTEMPT_SECONDS, $remaining ), $share );
		return min( $deadline, $now + $share );
	}

	/**
	 * Whether any collected attempt alone is enough for a structured verdict.
	 *
	 * @param array $attempts Extractor attempts.
	 */
	private function has_qualifying_attempt( array $attempts ): bool {
		foreach ( $attempts as $attempt ) {
			if ( is_array( $attempt )
				&& ( $attempt['events'] ?? 0 ) >= QualifyVerdict::MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION
				&& ! $this->looks_like_vision_attempt( $attempt ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a run that hit its deadline from the evidence collected so far.
	 *
	 * A qualifying attempt is conclusive: its verdict is returned (and
	 * persisted when allowed). Inconclusive partial evidence falls back to
	 * the non-persisted timeout verdict so the source is qualified again.
	 *
	 * @param string     $url             Requested URL.
	 * @param string     $name            Venue name.
	 * @param array      $fingerprint     Partial fingerprint gathered so far.
	 * @param float      $started_at      Start time (microtime).
	 * @param string     $stage           Where the deadline was hit.
	 * @param array|null $home            Homepage response, when fetched.
	 * @param array      $scrapes         Raw scrapes keyed by candidate URL.
	 * @param bool       $persist_verdict Whether a qualified verdict may be persisted.
	 * @return array Payload with `page` and `scrape` keys.
	 */
	private function deadline_result( string $url, string $name, array $fingerprint, float $started_at, string $stage, ?array $home, array $scrapes, bool $persist_verdict ): array {
		if ( $this->has_qualifying_attempt( (array) ( $fingerprint['extractor_attempts'] ?? array() ) ) ) {
			$resolved_fingerprint                       = $fingerprint;
			$resolved_fingerprint['extractor_attempts'] = QualifyFingerprinter::add_platform_existence_attempts(
				(array) ( $fingerprint['platforms_detected'] ?? array() ),
				(array) $fingerprint['extractor_attempts']
			);
			$resolved_fingerprint['deadline_exceeded']  = true;
			$resolved_fingerprint['deadline_stage']     = $stage;
			$resolved_fingerprint['deadline_resolved']  = 'partial_evidence';
			$resolved_fingerprint['elapsed_ms']         = (int) round( ( microtime( true ) - $started_at ) * 1000 );

			if ( QualifyVerdict::is_qualified( QualifyVerdictResolver::resolve( $resolved_fingerprint )['verdict'] ) ) {
				$method = $this->resolve_method_from_attempts( $resolved_fingerprint['extractor_attempts'] );
				return $this->with_page( $this->finalize_and_persist( $url, $name, $method, $resolved_fingerprint, $persist_verdict ), $url, $home, $scrapes );
			}
		}

		return $this->timeout_result( $url, $name, $fingerprint, $started_at, $stage, $home, $scrapes );
	}

	/**
	 * Current wall-clock time in seconds.
	 *
	 * @phpstan-impure
	 * @return float
	 */
	private function now(): float {
		return (float) ( $this->clock )();
	}

	/**
	 * Resolve an absolute deadline from `deadline` or `timeout_seconds` input.
	 *
	 * @param array $input Qualification parameters.
	 * @return float|null Absolute Unix timestamp, or null when uncapped.
	 */
	private function resolveDeadline( array $input ): ?float {
		if ( isset( $input['deadline'] ) && is_numeric( $input['deadline'] ) && (float) $input['deadline'] > 0 ) {
			return (float) $input['deadline'];
		}
		if ( isset( $input['timeout_seconds'] ) && is_numeric( $input['timeout_seconds'] ) && (float) $input['timeout_seconds'] > 0 ) {
			return $this->now() + (float) $input['timeout_seconds'];
		}
		return null;
	}

	/**
	 * Whether the (optional) deadline has passed.
	 *
	 * @phpstan-impure
	 * @param float|null $deadline Absolute Unix timestamp, or null when uncapped.
	 * @return bool
	 */
	private function deadlinePassed( ?float $deadline ): bool {
		return null !== $deadline && $this->now() >= $deadline;
	}

	/**
	 * Clamp a per-request timeout to the time left before the deadline.
	 *
	 * @param float $timeout  Requested timeout in seconds.
	 * @param float $deadline Absolute Unix timestamp.
	 * @return float Clamped timeout, never below the request floor.
	 */
	private function clampTimeout( float $timeout, float $deadline ): float {
		return max( self::MIN_REQUEST_TIMEOUT_SECONDS, min( $timeout, $deadline - $this->now() ) );
	}

	/**
	 * Bound every HTTP request made during qualification by the deadline.
	 *
	 * Covers the scraper's own requests (detail-page enrichment, retries),
	 * which qualification cannot reach directly: timeouts are clamped to the
	 * time left, and requests attempted after the deadline fail immediately.
	 * Signals are deliberately not used; the worker owns SIGALRM.
	 *
	 * @param float $deadline Absolute Unix timestamp.
	 * @return array{pre_http_request:callable,http_request_args:callable} Installed callbacks.
	 */
	private function installHttpDeadlineGuards( float $deadline ): array {
		$guards = array(
			'pre_http_request'  => function ( $pre ) use ( $deadline ) {
				if ( false !== $pre || ! $this->deadlinePassed( $deadline ) ) {
					return $pre;
				}
				return new \WP_Error( 'qualification_deadline_exceeded', 'Venue qualification deadline exceeded.' );
			},
			'http_request_args' => function ( $args ) use ( $deadline ) {
				if ( ! is_array( $args ) ) {
					return $args;
				}
				$timeout         = isset( $args['timeout'] ) && is_numeric( $args['timeout'] ) ? (float) $args['timeout'] : 5.0;
				$args['timeout'] = $this->clampTimeout( $timeout, $deadline );
				return $args;
			},
		);
		add_filter( 'pre_http_request', $guards['pre_http_request'], 10, 1 );
		add_filter( 'http_request_args', $guards['http_request_args'], PHP_INT_MAX, 1 );
		return $guards;
	}

	/**
	 * Build the non-persisted payload for a run that hit its deadline.
	 *
	 * @param string     $url         Requested URL.
	 * @param string     $name        Venue name.
	 * @param array      $fingerprint Partial fingerprint gathered so far.
	 * @param float      $started_at  Start time (microtime).
	 * @param string     $stage       Where the deadline was hit.
	 * @param array|null $home        Homepage response, when fetched.
	 * @param array      $scrapes     Raw scrapes keyed by candidate URL.
	 * @return array Payload with `page` and `scrape` keys.
	 */
	private function timeout_result( string $url, string $name, array $fingerprint, float $started_at, string $stage, ?array $home, array $scrapes ): array {
		$fingerprint['deadline_exceeded'] = true;
		$fingerprint['deadline_stage']    = $stage;
		$fingerprint['elapsed_ms']        = (int) round( ( microtime( true ) - $started_at ) * 1000 );
		$hint                             = 'Qualification hit its time limit before a verdict was resolved; re-qualify later.';

		return $this->with_page(
			array(
				'qualified'          => false,
				'verdict'            => QualifyVerdict::TIMEOUT,
				'timed_out'          => true,
				'events_url'         => '',
				'method'             => 'deadline_exceeded',
				'name'               => $name,
				'event_count'        => 0,
				'fingerprint'        => $fingerprint,
				'improvement_hint'   => $hint,
				'agent_guidance'     => $hint,
				'warnings'           => array( $hint ),
				'urls_tested'        => $fingerprint['urls_tested'] ?? array(),
				'production_context' => $fingerprint['production_context'] ?? array(),
				'repair_proposal'    => null,
			),
			$url,
			$home,
			$scrapes
		);
	}

	/**
	 * Attach the fetched homepage response and the events URL scrape to a
	 * qualification payload.
	 *
	 * @param array      $result  Qualification payload.
	 * @param string     $url     Requested URL.
	 * @param array|null $home    Homepage response, or null when not fetched.
	 * @param array      $scrapes Raw scrapes keyed by candidate URL.
	 * @return array Payload with `page` and `scrape` keys.
	 */
	private function with_page( array $result, string $url, ?array $home, array $scrapes ): array {
		$result['page'] = null === $home ? array() : array(
			'url'         => $url,
			'final_url'   => (string) $home['final_url'],
			'http_status' => (int) $home['http_status'],
			'html'        => (string) $home['html'],
		);

		$scrape_url = (string) ( $result['events_url'] ?? '' );
		if ( '' === $scrape_url ) {
			$scrape_url = $url;
		}
		$result['scrape'] = isset( $scrapes[ $scrape_url ] )
			? array_merge( array( 'url' => $scrape_url ), $scrapes[ $scrape_url ] )
			: array();

		return $result;
	}

	/**
	 * Load the persisted universal web scraper step and its lifecycle scope.
	 *
	 * @param int $flow_id Flow ID.
	 * @return array|\WP_Error Flow context or an error.
	 */
	protected function loadPersistedFlowContext( int $flow_id ): array|\WP_Error {
		if ( ! class_exists( '\\DataMachine\\Core\\Database\\Flows\\Flows' ) ) {
			return new \WP_Error( 'flow_context_unavailable', 'Data Machine flow storage is unavailable.' );
		}

		$flow = ( new \DataMachine\Core\Database\Flows\Flows() )->get_flow( $flow_id );
		if ( ! is_array( $flow ) ) {
			return new \WP_Error( 'flow_not_found', sprintf( 'Flow %d was not found.', $flow_id ) );
		}

		foreach ( (array) ( $flow['flow_config'] ?? array() ) as $step ) {
			if ( ! is_array( $step ) || 'event_import' !== ( $step['step_type'] ?? '' ) ) {
				continue;
			}

			$handler_config = null;
			if ( 'universal_web_scraper' === ( $step['handler_slug'] ?? '' ) ) {
				$handler_config = $step['handler_config'] ?? null;
			} elseif ( isset( $step['handler_configs']['universal_web_scraper'] ) ) {
				$handler_config = $step['handler_configs']['universal_web_scraper'];
			}
			if ( ! is_array( $handler_config ) || empty( $handler_config['source_url'] ) ) {
				continue;
			}

			global $wpdb;
			$jobs_table = $wpdb->prefix . 'datamachine_jobs';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$job_id = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted internal table name.
					"SELECT job_id FROM {$jobs_table} WHERE flow_id = %s ORDER BY created_at DESC LIMIT 1",
					(string) $flow_id
				)
			);

			return array(
				'flow_id'        => $flow_id,
				'pipeline_id'    => (int) ( $step['pipeline_id'] ?? 0 ),
				'flow_step_id'   => (string) ( $step['flow_step_id'] ?? '' ),
				'job_id'         => (string) $job_id,
				'handler_config' => $handler_config,
			);
		}

		return new \WP_Error( 'flow_context_missing', sprintf( 'Flow %d has no configured universal web scraper step.', $flow_id ) );
	}

	/**
	 * Build the ordered list of candidate URLs to test against the scraper.
	 *
	 * Order: direct URL → listing nav links → path probes → Tribe REST API
	 * → single-event detail nav links (at most MAX_DETAIL_LINK_CANDIDATES).
	 * Each entry carries a method label that ends up on its extractor_attempt
	 * row so consumers can tell HOW the URL was discovered.
	 *
	 * @param string $url    Original homepage URL.
	 * @param string $origin Scheme + host (no trailing slash).
	 * @param string $html   Homepage HTML for nav-link discovery (may be empty).
	 * @return array<int,array{url:string,method:string,link_text?:string}>
	 */
	private function buildCandidateUrls( string $url, string $origin, string $html ): array {
		$candidates = array(
			array(
				'url'    => $url,
				'method' => 'direct',
			),
		);

		$detail_links = array();
		if ( '' !== $html ) {
			$links = $this->findEventLinks( $html, $origin );
			foreach ( $links as $link ) {
				$entry = array(
					'url'       => $link['url'],
					'method'    => 'nav_link',
					'link_text' => $link['text'] ?? '',
				);
				if ( QualifyFingerprinter::is_event_detail_url( $link['url'] ) ) {
					$detail_links[] = $entry;
					continue;
				}
				$candidates[] = $entry;
			}
		}

		foreach ( self::EVENT_PATHS as $path ) {
			$candidates[] = array(
				'url'    => $origin . $path,
				'method' => 'path_probe',
			);
		}

		$candidates[] = array(
			'url'    => $origin . '/wp-json/tribe/events/v1/events',
			'method' => 'tribe_api',
		);

		return array_merge( $candidates, $detail_links );
	}

	/**
	 * Whether an attempt record represents the vision_flyer pathway.
	 */
	private function looks_like_vision_attempt( array $attempt ): bool {
		$name        = strtolower( (string) ( $attempt['name'] ?? '' ) );
		$source_type = strtolower( (string) ( $attempt['source_type'] ?? '' ) );
		return false !== strpos( $name, 'vision' ) || 'vision_flyer' === $source_type;
	}

	/**
	 * Pick the most informative `method` label across the attempts list,
	 * so consumers (CLI, callers) get a sensible "how did we discover the
	 * events URL" string.
	 */
	private function resolve_method_from_attempts( array $attempts ): string {
		foreach ( $attempts as $a ) {
			if ( ( $a['events'] ?? 0 ) >= QualifyVerdict::MIN_EVENTS_FOR_STRUCTURED_QUALIFICATION
				&& ! $this->looks_like_vision_attempt( $a ) ) {
				return (string) ( $a['method'] ?? 'direct' );
			}
		}
		foreach ( $attempts as $a ) {
			if ( $this->looks_like_vision_attempt( $a ) && ( $a['events'] ?? 0 ) > 0 ) {
				return (string) ( $a['method'] ?? 'vision_flyer' );
			}
		}
		return 'none';
	}

	/**
	 * Resolve the verdict, persist the row, and return the ability payload.
	 */
	private function finalize_and_persist( string $url, string $name, string $method, array $fingerprint, bool $persist_verdict = true ): array {
		$resolved = QualifyVerdictResolver::resolve( $fingerprint );

		$qualifier_version = defined( 'EXTRACHILL_EVENTS_VERSION' ) ? (string) EXTRACHILL_EVENTS_VERSION : '';

		// Persist — fire-and-forget. The verdict log is best-effort; a missing
		// table should not break qualify for callers.
		if ( $persist_verdict && class_exists( '\\ExtraChillEvents\\Core\\QualifyVerdictsTable' ) && QualifyVerdictsTable::table_exists() ) {
			QualifyVerdictsTable::insert(
				array(
					'url'               => $url,
					'verdict'           => $resolved['verdict'],
					'events_url'        => $resolved['events_url'],
					'fingerprint'       => $fingerprint,
					'improvement_hint'  => $resolved['improvement_hint'],
					'agent_guidance'    => $resolved['agent_guidance'],
					'event_count'       => $resolved['event_count'],
					'qualifier_version' => $qualifier_version,
				)
			);
		}

		$warnings = array();
		if ( ! empty( $fingerprint['ticketmaster_precheck']['disqualified'] ) ) {
			$warnings[] = 'Venue uses Ticketmaster/Live Nation — already covered by TM pipeline flow';
		}
		if ( '' !== $resolved['improvement_hint']
			&& ! QualifyVerdict::is_qualified( $resolved['verdict'] ) ) {
			$warnings[] = $resolved['improvement_hint'];
		}

		if ( ! empty( $fingerprint['patronmanager']['note'] ) ) {
			$warnings[] = (string) $fingerprint['patronmanager']['note'];
		}

		$repair_proposal = null;
		$events_url      = $resolved['events_url'];
		if ( ! empty( $fingerprint['production_context']['context_supplied'] )
			&& '' !== $events_url
			&& untrailingslashit( $events_url ) !== untrailingslashit( $url ) ) {
			$repair_proposal = array(
				'type'         => 'source_url',
				'current'      => $url,
				'proposed'     => $events_url,
				'same_host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $events_url, PHP_URL_HOST ) ),
				'applied'      => false,
				'confirmation' => 'A separate explicit apply with confirmation is required.',
			);
		}

		return array(
			'qualified'          => QualifyVerdict::is_qualified( $resolved['verdict'] ),
			'verdict'            => $resolved['verdict'],
			'events_url'         => $resolved['events_url'],
			'method'             => $method,
			'name'               => $name,
			'event_count'        => $resolved['event_count'],
			'fingerprint'        => $fingerprint,
			'improvement_hint'   => $resolved['improvement_hint'],
			'agent_guidance'     => $resolved['agent_guidance'],
			'warnings'           => $warnings,
			'urls_tested'        => isset( $fingerprint['urls_tested'] ) ? $fingerprint['urls_tested'] : array(),
			'production_context' => $fingerprint['production_context'] ?? array(),
			'repair_proposal'    => $repair_proposal,
		);
	}

	/**
	 * Pure classifier: does this (final URL, HTML body) pair indicate a
	 * Ticketmaster/Live Nation-OWNED page?
	 *
	 * Distinguishes LN-owned venue pages (which the dedicated TM pipeline
	 * flow already covers) from promoter aggregator pages that merely LINK
	 * to TM as a ticket vendor (which should continue through extraction).
	 *
	 * Signals checked, in order of decisiveness:
	 *   1. Final URL host is on {@see self::TICKETMASTER_HOSTS}.
	 *   2. `<link rel="canonical" href="…">` points to a TM/LN host.
	 *   3. `<meta property="og:site_name" content="Ticketmaster">` (or
	 *       "Live Nation"), or `<meta name="application-name" …>` with the
	 *       same brand value. Must be the SITE_NAME, not arbitrary content.
	 *   4. JSON-LD `Organization` block whose `@id`/`url`/`sameAs` field
	 *       targets a TM/LN host.
	 *   5. Live Nation SDK / tag-manager bootstrap in `<head>` —
	 *       `window.TMP = …` or `window.LN = …` initialisers. These only
	 *       ship on LN-controlled pages.
	 *
	 * Outbound `<a href="https://www.ticketmaster.com/event/…">` buy links
	 * are deliberately NOT a disqualifier — they are normal commerce data.
	 *
	 * @param string $final_url Final URL after redirects (or the input URL
	 *                          when called pre-fetch with an empty body).
	 * @param string $html      Page HTML. May be empty for host-only checks.
	 * @return array{disqualified:bool,matched:string}
	 */
	public static function analyzeForTicketmasterMarkers( string $final_url, string $html ): array {
		$not_tm = array(
			'disqualified' => false,
			'matched'      => '',
		);

		// ---- 1. Final URL host check. ----
		$host = strtolower( (string) ( wp_parse_url( $final_url, PHP_URL_HOST ) ?? '' ) );
		if ( '' !== $host ) {
			$matched_host = self::hostMatchesTicketmaster( $host );
			if ( '' !== $matched_host ) {
				return array(
					'disqualified' => true,
					'matched'      => 'final URL host: ' . $matched_host,
				);
			}
		}

		if ( '' === $html ) {
			return $not_tm;
		}

		// ---- 2. <link rel="canonical" href="…"> pointing to TM/LN. ----
		// Accept either attribute order (rel-first or href-first) by running
		// both patterns through a single matcher.
		$canonical_patterns = array(
			'#<link\s[^>]*rel=["\']canonical["\'][^>]*href=["\']([^"\']+)["\']#i',
			'#<link\s[^>]*href=["\']([^"\']+)["\'][^>]*rel=["\']canonical["\']#i',
		);
		foreach ( $canonical_patterns as $pattern ) {
			if ( ! preg_match( $pattern, $html, $m ) ) {
				continue;
			}
			$canonical_host  = strtolower( (string) ( wp_parse_url( $m[1], PHP_URL_HOST ) ?? '' ) );
			$matched_pattern = self::hostMatchesTicketmaster( $canonical_host );
			if ( '' !== $matched_pattern ) {
				return array(
					'disqualified' => true,
					'matched'      => 'canonical link to ' . $matched_pattern,
				);
			}
		}

		// ---- 3. <meta property="og:site_name" / name="application-name"> ----
		// with a literal TM/LN brand value. The CONTENT must be the brand,
		// not just a page title mentioning the brand. Accept either attribute
		// order (rel/name-first or content-first).
		$brand_re      = '(?:Ticketmaster|Live\s*Nation)';
		$brand_attr    = '(?:property|name)=["\'](?:og:site_name|application-name)["\']';
		$meta_patterns = array(
			'#<meta\s[^>]*' . $brand_attr . '[^>]*content=["\']\s*' . $brand_re . '\s*["\']#i',
			'#<meta\s[^>]*content=["\']\s*' . $brand_re . '\s*["\'][^>]*' . $brand_attr . '#i',
		);
		foreach ( $meta_patterns as $pattern ) {
			if ( preg_match( $pattern, $html ) ) {
				return array(
					'disqualified' => true,
					'matched'      => 'meta site_name brand tag',
				);
			}
		}

		// ---- 4. JSON-LD Organization with @id/url/sameAs on TM/LN host. ----
		if ( preg_match_all(
			'#<script\s[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is',
			$html,
			$blocks
		) ) {
			foreach ( $blocks[1] as $block ) {
				$decoded = json_decode( trim( $block ), true );
				if ( null === $decoded ) {
					continue;
				}
				$marker = self::scanJsonLdForLnOrganization( $decoded );
				if ( '' !== $marker ) {
					return array(
						'disqualified' => true,
						'matched'      => 'JSON-LD Organization on ' . $marker,
					);
				}
			}
		}

		// ---- 5. Inline LN SDK bootstrap in <head>. ----
		// Scope to head to avoid false positives from third-party content
		// (analytics scripts referenced via src=, comments, etc.).
		$head = '';
		if ( preg_match( '#<head\b[^>]*>(.*?)</head>#is', $html, $m ) ) {
			$head = $m[1];
		}
		if ( '' !== $head ) {
			if ( preg_match( '#window\.TMP\s*=#', $head )
				|| preg_match( '#window\.LN\s*=#', $head )
				|| preg_match( '#window\.LiveNation\s*=#i', $head ) ) {
				return array(
					'disqualified' => true,
					'matched'      => 'LN SDK bootstrap in <head>',
				);
			}
		}

		return $not_tm;
	}

	/**
	 * Return the matching TM/LN host pattern for a hostname, or '' if none.
	 *
	 * Matches when the host equals the pattern or ends with `.$pattern` so
	 * subdomains (`concerts.livenation.com`, `www.ticketmaster.com`) all
	 * resolve to their brand base.
	 *
	 * @param string $host Lowercase hostname.
	 * @return string Matching pattern or empty string.
	 */
	private static function hostMatchesTicketmaster( string $host ): string {
		if ( '' === $host ) {
			return '';
		}
		foreach ( self::TICKETMASTER_HOSTS as $pattern ) {
			if ( $host === $pattern || str_ends_with( $host, '.' . $pattern ) ) {
				return $pattern;
			}
		}
		return '';
	}

	/**
	 * Walk a decoded JSON-LD structure looking for an Organization node
	 * whose `@id`/`url`/`sameAs` field points to a TM/LN host. Returns the
	 * matching host pattern, or '' if none.
	 *
	 * Handles top-level objects, `@graph` arrays, and arrays of nodes.
	 *
	 * @param mixed $node Decoded JSON-LD fragment.
	 * @return string
	 */
	private static function scanJsonLdForLnOrganization( $node ): string {
		if ( is_array( $node ) ) {
			// Sequential array of nodes — recurse into each.
			if ( array_keys( $node ) === range( 0, count( $node ) - 1 ) ) {
				foreach ( $node as $child ) {
					$hit = self::scanJsonLdForLnOrganization( $child );
					if ( '' !== $hit ) {
						return $hit;
					}
				}
				return '';
			}

			// Associative — could be a node OR a wrapper with @graph.
			if ( isset( $node['@graph'] ) ) {
				$hit = self::scanJsonLdForLnOrganization( $node['@graph'] );
				if ( '' !== $hit ) {
					return $hit;
				}
			}

			$type   = $node['@type'] ?? '';
			$types  = is_array( $type ) ? $type : array( $type );
			$is_org = false;
			foreach ( $types as $t ) {
				if ( is_string( $t ) && 'organization' === strtolower( $t ) ) {
					$is_org = true;
					break;
				}
			}

			if ( $is_org ) {
				$candidates = array();
				foreach ( array( '@id', 'url' ) as $key ) {
					if ( isset( $node[ $key ] ) && is_string( $node[ $key ] ) ) {
						$candidates[] = $node[ $key ];
					}
				}
				if ( isset( $node['sameAs'] ) ) {
					$same_as = is_array( $node['sameAs'] ) ? $node['sameAs'] : array( $node['sameAs'] );
					foreach ( $same_as as $s ) {
						if ( is_string( $s ) ) {
							$candidates[] = $s;
						}
					}
				}

				foreach ( $candidates as $candidate ) {
					$cand_host = strtolower( (string) ( wp_parse_url( $candidate, PHP_URL_HOST ) ?? '' ) );
					$matched   = self::hostMatchesTicketmaster( $cand_host );
					if ( '' !== $matched ) {
						return $matched;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Find links in HTML that likely lead to an events page.
	 *
	 * @param string $html   Page HTML.
	 * @param string $origin Site origin (scheme + host).
	 * @return array Array of ['url' => ..., 'text' => ...].
	 */
	private function findEventLinks( string $html, string $origin ): array {
		if ( empty( $html ) ) {
			return array();
		}

		$links        = array();
		$detail_links = array();
		$seen         = array();

		if ( ! preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/si', $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		foreach ( $matches as $match ) {
			$href = $match[1];
			$text = strtolower( wp_strip_all_tags( trim( $match[2] ) ) );

			$is_event_link = false;
			foreach ( self::LINK_KEYWORDS as $keyword ) {
				if ( str_contains( $text, $keyword ) ) {
					$is_event_link = true;
					break;
				}
			}

			if ( ! $is_event_link ) {
				$href_lower = strtolower( $href );
				foreach ( self::EVENT_PATHS as $path ) {
					if ( str_contains( $href_lower, $path ) ) {
						$is_event_link = true;
						break;
					}
				}
			}

			if ( ! $is_event_link ) {
				continue;
			}

			if ( strpos( $href, '/' ) === 0 ) {
				$href = $origin . $href;
			} elseif ( ! preg_match( '#^https?://#', $href ) ) {
				$href = $origin . '/' . $href;
			}

			$href_host   = wp_parse_url( $href, PHP_URL_HOST );
			$origin_host = wp_parse_url( $origin, PHP_URL_HOST );
			if ( $href_host && $origin_host && $href_host !== $origin_host ) {
				continue;
			}

			$key = strtolower( $href );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$link = array(
				'url'  => $href,
				'text' => wp_strip_all_tags( trim( $match[2] ) ),
			);
			if ( QualifyFingerprinter::is_event_detail_url( $href ) ) {
				$detail_links[] = $link;
				continue;
			}
			$links[] = $link;
		}

		// Listing-like links first; single-event detail links (one event
		// each at most) trail them and are capped (extrachill#2357).
		return array_merge( $links, array_slice( $detail_links, 0, self::MAX_DETAIL_LINK_CANDIDATES ) );
	}
}
