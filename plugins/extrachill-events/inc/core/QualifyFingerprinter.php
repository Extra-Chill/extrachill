<?php
/**
 * Qualify Fingerprinter
 *
 * Assembles the fingerprint that QualifyVerdictResolver consumes. This is the
 * I/O layer of qualify v2:
 *  - fetches the homepage HTML once (for platform detection / structured_data)
 *  - records HTTP status, final URL after redirects, redirect chain
 *  - runs PlatformDetector against the HTML
 *  - probes the Tribe REST endpoint when the homepage looks like WP
 *  - walks every candidate URL through data-machine-events/test-event-scraper
 *    and records the result as an extractor_attempts entry
 *  - records ticketmaster_precheck output
 *
 * The fingerprint is then passed to the resolver. Persistence (writing to the
 * verdicts table) happens in VenueQualificationAbilities after resolution so
 * the agent_guidance + verdict can be stored alongside the fingerprint.
 *
 * @package ExtraChillEvents\Core
 * @since   0.20.0
 */

namespace ExtraChillEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QualifyFingerprinter {
	private const MAX_LIFECYCLE_IDENTIFIERS = 500;

	/**
	 * Extractor classes that ship with data-machine-events. Used to mark
	 * `extractor_attempts[].exists` for fingerprint consumers (resolver,
	 * agents reading the verdict log). Kept here so qualify v2 has a
	 * single source of truth without reflecting into the DM-events plugin.
	 *
	 * When data-machine-events ships a new extractor, add it here. The
	 * detector's platform list and this list should stay in sync.
	 *
	 * @var array<int,string>
	 */
	private const KNOWN_EXTRACTORS = array(
		'AegAxsExtractor',
		'BandzoogleExtractor',
		'CraftpeakExtractor',
		'DoStuffExtractor',
		'DuskFmExtractor',
		'ElfsightEventsExtractor',
		'EmbeddedCalendarExtractor',
		'EventbriteExtractor',
		'FirebaseExtractor',
		'FreshtixExtractor',
		'GenericHtmlEventsExtractor',
		'GigwellExtractor',
		'GoDaddyExtractor',
		'IcsExtractor',
		'JsonLdExtractor',
		'MicrodataExtractor',
		'MusicItemExtractor',
		'NocodeflowExtractor',
		'OpenDateExtractor',
		'PatronManagerExtractor',
		'PrekindleExtractor',
		'RedRocksExtractor',
		'RhpEventsExtractor',
		'ShowareExtractor',
		'ShowtimeExtractor',
		'SofarSoundsExtractor',
		'SpotHopperExtractor',
		'SquareOnlineExtractor',
		'SquarespaceExtractor',
		'TicketWebPluginExtractor',
		'TimelyExtractor',
		'VenuePilotExtractor',
		'VisionExtractor',
		'WebflowExtractor',
		'WeeblyExtractor',
		'WixEventsExtractor',
		'WordPressExtractor',
		// Extraction method of the universal scraper, not an extractor class.
		'dice_widget',
	);

	/**
	 * Map a platform slug (from PlatformDetector) to the extractor class
	 * (or universal scraper extraction method) we expect to handle it. Used to populate extractor_attempts with the
	 * `exists` flag the resolver checks.
	 *
	 * @var array<string,string>
	 */
	private const PLATFORM_TO_EXTRACTOR = array(
		'bandzoogle'          => 'BandzoogleExtractor',
		'squarespace'         => 'SquarespaceExtractor',
		'webflow'             => 'WebflowExtractor',
		'wix'                 => 'WixEventsExtractor',
		'eventbrite'          => 'EventbriteExtractor',
		'wordpress_tribe'     => 'WordPressExtractor',
		'wordpress_generic'   => 'GenericHtmlEventsExtractor',
		'patronmanager'       => 'PatronManagerExtractor',
		'ticketweb_plugin'    => 'TicketWebPluginExtractor',
		'dice_widget'         => 'dice_widget',
		// reservation-only platforms have no extractor by design
		'opentable'           => '',
		'resy'                => '',
		'tock'                => '',
		// plain dice.fm links; widget pages also carry dice_widget above
		'dice_fm'             => '',
		'ticketmaster_widget' => '',
	);

	/**
	 * Fetch a page, follow redirects, and capture metadata used by the rest
	 * of the fingerprint pipeline.
	 *
	 * This is the single HTTP fetch used by qualification: the homepage
	 * fingerprint, the Ticketmaster ownership precheck, and event-source
	 * page metadata all read the same response shape.
	 *
	 * When the honest bot user agent is refused (403/429/Cloudflare) the
	 * fetch is retried once with a realistic browser profile; `fetch_profile`
	 * reports which profile produced the returned response.
	 *
	 * @param string $url  Page URL.
	 * @param array  $args Optional request-argument overrides (timeout,
	 *                     redirection, user-agent, reject_unsafe_urls).
	 * @return array{
	 *     http_status:int,
	 *     final_url:string,
	 *     redirects:array,
	 *     timeout:bool,
	 *     cloudflare_challenge:bool,
	 *     html:string,
	 *     fetch_profile:string
	 * }
	 */
	public static function fetch_homepage( string $url, array $args = array() ): array {
		$result = self::fetch_with_profile( $url, $args );

		// The honest bot UA is frequently refused (403/429/Cloudflare) by
		// origins that serve a normal browser fine. Retry once with a
		// realistic browser profile before letting the resolver call it
		// bot_blocked. Callers that pin their own user-agent opt out.
		if ( ! array_key_exists( 'user-agent', $args )
			&& self::should_retry_with_browser_profile( $result['http_status'], $result['cloudflare_challenge'] ) ) {
			$browser = self::fetch_with_profile( $url, array_merge( $args, self::browser_profile_args() ) );
			if ( self::is_better_response( $browser, $result ) ) {
				$browser['fetch_profile']      = self::FETCH_PROFILE_BROWSER;
				$browser['bot_profile_status'] = $result['http_status'];
				return $browser;
			}
			$result['browser_profile_status'] = $browser['http_status'];
		}

		return $result;
	}

	/** Fetch profile label for the honest ExtraChillBot user agent. */
	public const FETCH_PROFILE_BOT = 'bot';

	/** Listing pages a qualification probe may fetch per candidate. */
	public const PROBE_MAX_PAGES = 1;

	/** Detail-page follows a qualification probe may make per candidate. */
	public const PROBE_MAX_DETAIL_FOLLOWS = 0;

	/**
	 * Detail-page follows per listing in the follow-up pass: enough to reach
	 * two linked events past a few non-event links (extrachill#2992).
	 */
	public const FOLLOW_UP_MAX_DETAIL_FOLLOWS = 8;

	/** Longest scraper error message kept on an attempt record. */
	public const MAX_ERROR_MESSAGE_LENGTH = 300;

	/** Fetch profile label for the realistic desktop-browser profile. */
	public const FETCH_PROFILE_BROWSER = 'browser';

	/** Desktop Chrome UA used for the browser fetch profile. */
	public const BROWSER_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/**
	 * Whether a homepage response looks like a bot block worth retrying
	 * with the browser profile.
	 */
	public static function should_retry_with_browser_profile( int $http_status, bool $cloudflare_challenge ): bool {
		return $cloudflare_challenge || 403 === $http_status || 429 === $http_status || 401 === $http_status || 406 === $http_status;
	}

	/**
	 * Request args for a realistic desktop-browser fetch.
	 *
	 * @return array<string,mixed>
	 */
	public static function browser_profile_args(): array {
		return array(
			'user-agent' => self::BROWSER_USER_AGENT,
			'headers'    => array(
				'Accept'                    => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
				'Accept-Language'           => 'en-US,en;q=0.9',
				'Cache-Control'             => 'no-cache',
				'Pragma'                    => 'no-cache',
				'Upgrade-Insecure-Requests' => '1',
				'Sec-Fetch-Dest'            => 'document',
				'Sec-Fetch-Mode'            => 'navigate',
				'Sec-Fetch-Site'            => 'none',
				'Sec-Fetch-User'            => '?1',
			),
		);
	}

	/**
	 * Whether the browser-profile response beats the bot-profile one: it
	 * must be a non-blocked 2xx/3xx without a challenge page.
	 *
	 * @param array $candidate Browser-profile response.
	 * @param array $baseline  Bot-profile response.
	 */
	public static function is_better_response( array $candidate, array $baseline ): bool {
		unset( $baseline );
		$status = (int) ( $candidate['http_status'] ?? 0 );
		return $status >= 200 && $status < 400 && empty( $candidate['cloudflare_challenge'] );
	}

	/**
	 * Single HTTP fetch with the given request args.
	 *
	 * @param string $url  Page URL.
	 * @param array  $args Request-argument overrides.
	 * @return array{http_status:int, final_url:string, redirects:array, timeout:bool, cloudflare_challenge:bool, html:string, fetch_profile:string}
	 */
	private static function fetch_with_profile( string $url, array $args ): array {
		$result = array(
			'http_status'          => 0,
			'final_url'            => $url,
			'redirects'            => array(),
			'timeout'              => false,
			'cloudflare_challenge' => false,
			'html'                 => '',
			'fetch_profile'        => self::FETCH_PROFILE_BOT,
		);

		$response = wp_remote_get(
			$url,
			array_merge(
				array(
					'timeout'     => 12,
					'redirection' => 5,
					'user-agent'  => 'Mozilla/5.0 (compatible; ExtraChillBot/1.0; +https://extrachill.com)',
					'headers'     => array( 'Accept' => 'text/html' ),
				),
				$args
			)
		);

		if ( is_wp_error( $response ) ) {
			$code = $response->get_error_code();
			if ( false !== stripos( (string) $code, 'timeout' )
				|| false !== stripos( (string) $response->get_error_message(), 'timed out' ) ) {
				$result['timeout'] = true;
			}
			return $result;
		}

		$result['http_status'] = (int) wp_remote_retrieve_response_code( $response );

		// Final URL after redirect chain (when WP exposes it).
		$final_url = self::final_url( $response );
		if ( '' !== $final_url ) {
			$result['final_url'] = $final_url;
			if ( $result['final_url'] !== $url ) {
				$result['redirects'][] = $url . ' → ' . $result['final_url'];
			}
		}

		$body           = (string) wp_remote_retrieve_body( $response );
		$result['html'] = $body;
		$cf_ray         = implode( ', ', (array) wp_remote_retrieve_header( $response, 'cf-ray' ) );

		$result['cloudflare_challenge'] = self::is_cloudflare_challenge( $result['http_status'], $body, $cf_ray );

		return $result;
	}

	/**
	 * Cloudflare challenge detection. Multiple signals — any one is enough
	 * to mark bot_blocked downstream.
	 */
	public static function is_cloudflare_challenge( int $http_status, string $body, string $cf_ray ): bool {
		$lc_body = strtolower( $body );
		return ( $http_status >= 400 && $http_status < 500
				&& ( false !== strpos( $lc_body, 'cf-browser-verification' )
					|| false !== strpos( $lc_body, 'attention required! | cloudflare' ) ) )
			|| false !== strpos( $lc_body, 'cf_chl_opt' )
			|| ( '' !== $cf_ray && 403 === $http_status );
	}

	/**
	 * Assemble the platforms_detected list. Combines the HTML detector with
	 * a Tribe REST probe (since `wordpress_tribe` cannot be detected from
	 * HTML alone).
	 *
	 * @param string $html   Homepage HTML.
	 * @param string $origin Scheme + host (no trailing slash).
	 * @return array<int,string>
	 */
	public static function build_platforms_list( string $html, string $origin ): array {
		$platforms = PlatformDetector::detect_platforms( $html );

		// Promote wordpress_generic → wordpress_tribe when the API responds.
		// Only probe if the HTML at least looks like WP.
		$looks_like_wp = in_array( 'wordpress_generic', $platforms, true )
			|| false !== stripos( $html, '/wp-json/' )
			|| false !== stripos( $html, 'wp-content/' );

		if ( $looks_like_wp && PlatformDetector::probe_tribe_api( $origin ) ) {
			$platforms   = array_values(
				array_filter(
					$platforms,
					static function ( $p ) {
						return 'wordpress_generic' !== $p;
					}
				)
			);
			$platforms[] = 'wordpress_tribe';
		}

		return array_values( array_unique( $platforms ) );
	}

	/**
	 * Build the PatronManager routing hint for a fingerprint.
	 *
	 * When the page is (or links to) a PatronManager ticket site, the
	 * canonical events source is the org's `https://<org>.my.salesforce-sites.com/ticket/`
	 * page — the PatronManagerExtractor reads it directly. Multi-venue orgs
	 * (e.g. Iron Horse + Parlor Room share one ticket site) need a
	 * `?patronmanager_venue=<venueId>` filter on the flow source URL; the
	 * venue id is only knowable from the ticket API, so it is flagged as
	 * required-if-multi-venue rather than guessed.
	 *
	 * @param array<int,string> $platforms Detected platforms.
	 * @param string            $html      Page HTML.
	 * @param string            $page_url  Final page URL.
	 * @return array|null Hint, or null when PatronManager is not detected
	 *                    or no single ticket-site URL can be resolved.
	 */
	public static function build_patronmanager_hint( array $platforms, string $html, string $page_url ): ?array {
		if ( ! in_array( 'patronmanager', $platforms, true ) ) {
			return null;
		}

		$ticket_url = PlatformDetector::patronmanager_ticket_url_from_url( $page_url );
		if ( '' === $ticket_url ) {
			$ticket_url = PlatformDetector::detect_patronmanager_ticket_url( $html );
		}
		if ( '' === $ticket_url ) {
			return null;
		}

		return array(
			'ticket_url'         => $ticket_url,
			'venue_filter_param' => 'patronmanager_venue',
			'venue_id'           => null,
			'note'               => sprintf(
				'PatronManager ticket site detected (%s). If this org sells tickets for more than one venue, a PatronManager venueId is needed: use %s?patronmanager_venue=<venueId> as the flow source URL. The venue id was not guessed.',
				$ticket_url,
				$ticket_url
			),
		);
	}

	/**
	 * Build an extractor_attempts entry by running a single URL through the
	 * data-machine-events/test-event-scraper ability and inspecting the
	 * result.
	 *
	 * The scraper runs in raw output mode so the same single handler
	 * execution also yields the complete decoded events. They are kept on
	 * the internal `_scrape` key (raw_events + first packet metadata) for
	 * in-process callers that need full event records; callers must strip
	 * it before persisting or returning the attempt, like
	 * `_diagnostic_identifiers`.
	 *
	 * When the scraper ability advertises bounded-probe inputs in its
	 * input_schema (data-machine#4345), the attempt runs as a probe: one
	 * listing page, the caller's detail-page follow count (none by default),
	 * and the caller's deadline. Each input is feature-detected
	 * independently; without them the scraper runs its full fetch cycle as
	 * before. The follow cap actually sent is kept on the attempt as
	 * `max_detail_follows` (null when the scraper does not accept one).
	 *
	 * @param string     $url                URL to test.
	 * @param array|null $handler_config     Persisted handler configuration, when available.
	 * @param float|null $deadline           Absolute Unix deadline for this attempt, or null.
	 * @param int        $max_detail_follows Detail-page follows the attempt may make.
	 * @return array Attempt record.
	 */
	public static function run_extractor_attempt( string $url, ?array $handler_config = null, ?float $deadline = null, int $max_detail_follows = self::PROBE_MAX_DETAIL_FOLLOWS ): array {
		$attempt = array(
			'url'                     => $url,
			'events_url'              => $url,
			'events'                  => 0,
			'raw_extracted'           => 0,
			'unique_source_events'    => 0,
			'production_max_items'    => null,
			'production_context'      => null,
			'_diagnostic_identifiers' => array(),
			'ran'                     => false,
			'name'                    => '',
			'exists'                  => true,
			'matched'                 => false,
			'source_type'             => '',
			'max_detail_follows'      => null,
		);

		$ability = function_exists( 'wp_get_ability' )
			? wp_get_ability( 'data-machine-events/test-event-scraper' )
			: null;

		if ( ! $ability ) {
			$attempt['name']   = 'TestEventScraper';
			$attempt['exists'] = false;
			return $attempt;
		}

		$ability_input = array(
			'target_url'  => $url,
			'output_mode' => 'raw',
		);
		$input_schema  = (array) $ability->get_input_schema();
		$properties    = is_array( $input_schema['properties'] ?? null ) ? $input_schema['properties'] : array();
		if ( $properties && ! isset( $properties['output_mode'] ) ) {
			// Scrapers that list their inputs reject unknown ones; without raw output there is only no preview.
			unset( $ability_input['output_mode'] );
		}
		if ( null !== $handler_config ) {
			$config_properties               = (array) ( $properties['handler_config']['properties'] ?? array() );
			$ability_input['handler_config'] = array_intersect_key( $handler_config, $config_properties );
		}
		$ability_input = array_merge( $ability_input, self::probe_inputs( $properties, $deadline, $max_detail_follows ) );

		$attempt['max_detail_follows'] = $ability_input['max_detail_follows'] ?? null;

		$result = self::execute_trusted_ability( $ability, $ability_input );

		if ( is_wp_error( $result ) ) {
			$message                  = (string) $result->get_error_message();
			$attempt['ran']           = true;
			$attempt['name']          = 'TestEventScraper';
			$attempt['error']         = $result->get_error_code();
			$attempt['error_message'] = substr( $message, 0, self::MAX_ERROR_MESSAGE_LENGTH );
			$block                    = self::fetch_block_signal( $message );
			if ( '' !== $block ) {
				$attempt['fetch_block'] = $block;
			}
			return $attempt;
		}

		$extraction        = is_array( $result['extraction_info'] ?? null ) ? $result['extraction_info'] : array();
		$extraction_method = (string) ( $extraction['extraction_method'] ?? '' );
		$source_type       = (string) ( $extraction['source_type'] ?? '' );
		$payload_type      = (string) ( $extraction['payload_type'] ?? '' );

		$attempt['ran']                  = true;
		$attempt['matched']              = ! empty( $result['success'] );
		$attempt['source_type']          = $source_type ? $source_type : $payload_type;
		$attempt['payload_type']         = $payload_type;
		$attempt['name']                 = self::extractor_class_from_method( $extraction_method, $payload_type, $source_type );
		$attempt['raw_extracted']        = (int) ( $extraction['extracted_packet_count'] ?? 0 );
		$attempt['unique_source_events'] = (int) ( $extraction['unique_source_event_count'] ?? 0 );
		$attempt['production_max_items'] = isset( $extraction['production_max_items'] )
			? (int) $extraction['production_max_items']
			: null;

		// Count events for the extractor_attempts entry.
		if ( ! empty( $result['success'] ) ) {
			$event_data        = is_array( $result['event_data'] ?? null ) ? $result['event_data'] : array();
			$attempt['events'] = self::count_events( $event_data, $payload_type );
			if ( null !== $handler_config ) {
				$attempt['_diagnostic_identifiers'] = self::diagnostic_identifiers(
					$event_data,
					$handler_config,
					$attempt['unique_source_events']
				);
			}
		}

		if ( 'raw' === ( $result['output_mode'] ?? '' ) ) {
			$attempt['_scrape'] = self::scrape_from_raw_result( $result );
		}

		return $attempt;
	}

	/**
	 * Classify a scraper failure message as a host-level fetch block.
	 *
	 * The Data Machine Events TieredFetcher reports a host it has put in
	 * backoff ("Host x is in fetch backoff until ...") and appends a tier
	 * summary such as "[plain=error(403); browser=challenge(429)]" to
	 * exhausted fetches. Either means the origin is refusing us, so further
	 * candidates on the same host will only be refused too (extrachill#2357).
	 *
	 * @param string $message Scraper error message.
	 * @return string `backoff`, `http_429`, `http_403`, or '' when not a block.
	 */
	public static function fetch_block_signal( string $message ): string {
		if ( '' === $message ) {
			return '';
		}
		if ( false !== stripos( $message, 'fetch backoff' ) ) {
			return 'backoff';
		}
		if ( preg_match( '/=\s*[a-z_]+\(\s*429\s*\)/i', $message ) ) {
			return 'http_429';
		}
		if ( preg_match( '/=\s*[a-z_]+\(\s*403\s*\)/i', $message ) ) {
			return 'http_403';
		}
		return '';
	}

	/**
	 * Whether a URL looks like a single-event detail page
	 * (`/<event-prefix>/<slug-with-dash>`, e.g. `/event/2026-12-emo-nite/`).
	 *
	 * Detail pages yield at most one event, so qualification walks them
	 * after listing-like candidates and caps how many it tries.
	 *
	 * @param string $url Absolute URL.
	 */
	public static function is_event_detail_url( string $url ): bool {
		return self::path_matches_detail_pattern( self::url_path( $url ) );
	}

	/**
	 * Whether a URL path ends in a known event-listing segment (`/events`,
	 * `/calendar`, ...), including legacy file URLs such as `/events.php`.
	 * A bare host is not event-like.
	 *
	 * @param string $url Absolute URL.
	 */
	public static function is_event_listing_url( string $url ): bool {
		$path = self::url_path( $url );
		$slug = preg_replace( '/\.(?:php|html?)$/', '', basename( $path ) );
		return in_array( $slug, self::LISTING_PATH_SEGMENTS, true );
	}

	/**
	 * Bounded-probe inputs the scraper ability advertises (data-machine#4345).
	 *
	 * @param array      $properties         Scraper ability input_schema properties.
	 * @param float|null $deadline           Absolute Unix deadline, or null.
	 * @param int        $max_detail_follows Detail-page follows the probe may make.
	 * @return array<string, int|float> Probe inputs to merge into the ability input.
	 */
	public static function probe_inputs( array $properties, ?float $deadline, int $max_detail_follows = self::PROBE_MAX_DETAIL_FOLLOWS ): array {
		$inputs = array();
		if ( isset( $properties['max_pages'] ) ) {
			$inputs['max_pages'] = self::PROBE_MAX_PAGES;
		}
		if ( isset( $properties['max_detail_follows'] ) ) {
			$inputs['max_detail_follows'] = $max_detail_follows;
		}
		if ( null !== $deadline && isset( $properties['deadline'] ) ) {
			$inputs['deadline'] = $deadline;
		}
		return $inputs;
	}

	/**
	 * Reduce a raw-mode scraper result to the event records in-process
	 * callers reuse instead of scraping the same URL again.
	 *
	 * @param array $result Raw-mode test-event-scraper result.
	 * @return array{raw_events: array<int, array>, source_metadata: array}
	 */
	private static function scrape_from_raw_result( array $result ): array {
		$raw_events = array();
		foreach ( (array) ( $result['raw_events'] ?? array() ) as $event ) {
			if ( is_array( $event ) ) {
				$raw_events[] = $event;
			}
		}

		$packets    = is_array( $result['packets'] ?? null ) ? array_values( $result['packets'] ) : array();
		$first_meta = $packets[0]['metadata'] ?? array();

		return array(
			'raw_events'      => $raw_events,
			'source_metadata' => is_array( $first_meta ) ? $first_meta : array(),
		);
	}

	/**
	 * Run an admin-gated ability as a trusted internal caller.
	 *
	 * The test-event-scraper ability is an admin diagnostic (manage_options),
	 * but qualification runs it server-side on behalf of already-authorized
	 * entry points (e.g. logged-in event-source preview). Without elevation,
	 * every non-admin submitter received a permission error that was counted
	 * as zero events, so every source resolved to unsupported_source (#927).
	 * Scheduled rechecks run without a user and need the same for qualify-venue.
	 * Elevation is scoped to this ability and this single call.
	 *
	 * @param \WP_Ability $ability Ability to run.
	 * @param array       $input   Ability input.
	 * @return mixed Ability result or WP_Error.
	 */
	public static function execute_trusted_ability( $ability, array $input ) {
		$ability_name = $ability->get_name();
		$grant        = static function ( $permission, $name ) use ( $ability_name ) {
			return $name === $ability_name ? true : $permission;
		};

		add_filter( 'wp_ability_permission_result', $grant, 10, 2 );
		try {
			return $ability->execute( $input );
		} finally {
			remove_filter( 'wp_ability_permission_result', $grant, 10 );
		}
	}

	/**
	 * Classify source identifiers against a persisted flow without claiming or
	 * marking any item. Raw handler output and the lifecycle query are bounded.
	 *
	 * @param array $attempt      Scraper attempt to enrich.
	 * @param array $flow_context Persisted flow, step, config, and job scope.
	 * @return array Enriched attempt.
	 */
	public static function add_production_eligibility( array $attempt, array $flow_context ): array {
		$diagnostics = array(
			'context_supplied'      => true,
			'flow_id'               => (int) ( $flow_context['flow_id'] ?? 0 ),
			'flow_step_id'          => (string) ( $flow_context['flow_step_id'] ?? '' ),
			'job_id'                => (string) ( $flow_context['job_id'] ?? '' ),
			'raw_extracted'         => (int) ( $attempt['raw_extracted'] ?? 0 ),
			'unique_source'         => (int) ( $attempt['unique_source_events'] ?? 0 ),
			'processed'             => null,
			'active_claim'          => null,
			'reprocess_eligible'    => null,
			'selected_by_max_items' => null,
			'production_eligible'   => null,
			'complete'              => false,
			'bounded'               => true,
			'identifier_limit'      => self::MAX_LIFECYCLE_IDENTIFIERS,
			'identifier_source'     => '',
			'error'                 => '',
		);

		$test_handler = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/test-handler' ) : null;
		if ( ! $test_handler || ! class_exists( '\\DataMachine\\Core\\ExecutionContext' ) ) {
			$diagnostics['error']          = 'Production lifecycle diagnostics are unavailable.';
			$attempt['production_context'] = $diagnostics;
			return $attempt;
		}

		$raw_result = $test_handler->execute(
			array(
				'flow_id'     => (int) $flow_context['flow_id'],
				'config'      => array(
					'source_url' => (string) $attempt['url'],
					'max_items'  => 100,
				),
				'limit'       => 100,
				'output_mode' => 'raw',
				'byte_limit'  => 5242880,
			)
		);

		if ( is_wp_error( $raw_result ) || empty( $raw_result['success'] ) ) {
			$diagnostics['error']          = is_wp_error( $raw_result )
				? $raw_result->get_error_message()
				: (string) ( $raw_result['error'] ?? 'Handler diagnostics failed.' );
			$attempt['production_context'] = $diagnostics;
			return $attempt;
		}

		$raw_identifiers = array();
		foreach ( (array) ( $raw_result['packets'] ?? array() ) as $packet ) {
			$payload = json_decode( (string) ( $packet['data']['body'] ?? '' ), true );
			if ( ! is_array( $payload ) || ! is_array( $payload['event'] ?? null ) ) {
				continue;
			}
			$identifier = (string) ( $packet['metadata']['item_identifier'] ?? '' );
			if ( '' !== $identifier ) {
				$raw_identifiers[] = $identifier;
			}
		}

		$expected_identifiers   = (int) $diagnostics['unique_source'];
		$derived_identifiers    = (array) ( $attempt['_diagnostic_identifiers'] ?? array() );
		$identifiers            = $raw_identifiers;
		$identifier_source      = 'bounded_raw';
		$derived_inventory_used = $expected_identifiers > count( array_unique( $raw_identifiers ) )
			&& $expected_identifiers <= self::MAX_LIFECYCLE_IDENTIFIERS
			&& count( array_unique( $derived_identifiers ) ) === $expected_identifiers
			&& empty( array_diff( $raw_identifiers, $derived_identifiers ) );
		if ( $derived_inventory_used ) {
			$identifiers       = $derived_identifiers;
			$identifier_source = 'verified_event_inventory';
		}

		$unique_identifiers                  = array_values( array_unique( $identifiers ) );
		$complete                            = count( $unique_identifiers ) === $expected_identifiers
			&& $expected_identifiers <= self::MAX_LIFECYCLE_IDENTIFIERS;
		$diagnostics['complete']             = $complete;
		$diagnostics['identifier_source']    = $identifier_source;
		$diagnostics['returned_identifiers'] = count( $unique_identifiers );
		$diagnostics['truncation']           = (array) ( $raw_result['truncation'] ?? array() );

		if ( ! $complete ) {
			$diagnostics['error']          = sprintf(
				'Lifecycle coverage is incomplete: observed %d of %d unique identifiers within the %d-item safety ceiling.',
				count( $unique_identifiers ),
				$expected_identifiers,
				self::MAX_LIFECYCLE_IDENTIFIERS
			);
			$attempt['production_context'] = $diagnostics;
			return $attempt;
		}

		if ( 0 === $expected_identifiers ) {
			$diagnostics['processed']             = 0;
			$diagnostics['active_claim']          = 0;
			$diagnostics['reprocess_eligible']    = 0;
			$diagnostics['selected_by_max_items'] = 0;
			$diagnostics['production_eligible']   = 0;
			$attempt['production_context']        = $diagnostics;
			return $attempt;
		}

		$context = \DataMachine\Core\ExecutionContext::fromFlow(
			(int) ( $flow_context['pipeline_id'] ?? 0 ),
			(int) $flow_context['flow_id'],
			(string) $flow_context['flow_step_id'],
			(string) ( $flow_context['job_id'] ?? '' ),
			'universal_web_scraper'
		);
		/** @var array<string,mixed> $classification Optional dependency: tolerate Data Machine versions that omit keys. */
		$classification = $context->classifySourceItems(
			$unique_identifiers,
			max( 0, (int) ( $flow_context['handler_config']['max_items'] ?? 0 ) )
		);
		$counts         = (array) ( $classification['diagnostics'] ?? array() );
		$processed      = 0;
		foreach ( (array) ( $classification['classifications'] ?? array() ) as $item ) {
			if ( ! empty( $item['processed'] ) ) {
				++$processed;
			}
		}

		$diagnostics['processed']             = $processed;
		$diagnostics['active_claim']          = (int) ( $counts['actively_claimed'] ?? 0 );
		$diagnostics['reprocess_eligible']    = (int) ( $counts['processed_reprocess_eligible'] ?? 0 );
		$diagnostics['selected_by_max_items'] = (int) ( $counts['selected'] ?? 0 );
		$diagnostics['production_eligible']   = (int) ( $counts['selected'] ?? 0 );

		$attempt['production_context'] = $diagnostics;
		return $attempt;
	}

	/**
	 * Derive canonical identifiers from the bounded structured inventory.
	 *
	 * Raw output validates the generated identities before callers may use the
	 * generated tail beyond the generic raw ability's 100-packet ceiling.
	 *
	 * @param array $event_data     Scraper diagnostic event summaries.
	 * @param array $handler_config Persisted scraper configuration.
	 * @param int   $expected_count Reported unique structured event count.
	 * @return string[] Canonical identifiers, or an empty array when unprovable.
	 */
	private static function diagnostic_identifiers( array $event_data, array $handler_config, int $expected_count ): array {
		if ( $expected_count <= 0 || $expected_count > self::MAX_LIFECYCLE_IDENTIFIERS ) {
			return array();
		}
		$items = is_array( $event_data['items'] ?? null ) ? $event_data['items'] : array();
		if ( count( $items ) !== $expected_count
			|| ! class_exists( '\\DataMachineEvents\\Utilities\\EventIdentifierGenerator' ) ) {
			return array();
		}

		$venue_name = (string) ( $handler_config['venue_name'] ?? '' );
		if ( ! empty( $handler_config['venue'] ) && is_numeric( $handler_config['venue'] ) && function_exists( 'get_term' ) ) {
			$term = get_term( (int) $handler_config['venue'], 'venue' );
			if ( is_object( $term ) && isset( $term->name ) ) {
				$venue_name = (string) $term->name;
			}
		}
		if ( '' === trim( $venue_name ) ) {
			return array();
		}

		$identifiers = array();
		foreach ( $items as $item ) {
			$title      = (string) ( $item['title'] ?? '' );
			$start_date = (string) ( $item['startDate'] ?? '' );
			if ( '' === $title || '' === $start_date ) {
				return array();
			}
			$identifiers[] = \DataMachineEvents\Utilities\EventIdentifierGenerator::generate(
				$title,
				$start_date,
				$venue_name
			);
		}

		return count( array_unique( $identifiers ) ) === $expected_count ? $identifiers : array();
	}

	/**
	 * Whether a given extractor class ships with data-machine-events.
	 *
	 * Public so platform-derived attempts (added by build_attempts_for_platforms)
	 * can use the same source of truth as scraper-derived attempts.
	 *
	 * @param string $class_name Extractor class basename (no namespace).
	 * @return bool
	 */
	public static function extractor_exists( string $class_name ): bool {
		return in_array( $class_name, self::KNOWN_EXTRACTORS, true );
	}

	/**
	 * For each detected platform that we have not already exercised via a
	 * scraper attempt, add a synthetic attempt record marking whether the
	 * matching extractor exists. Lets the resolver flag missing-extractor
	 * platforms via the same code path that handles real attempts.
	 *
	 * @param array $platforms Platforms detected for the page.
	 * @param array $attempts  Existing attempts (from run_extractor_attempt).
	 * @return array Merged attempts list.
	 */
	public static function add_platform_existence_attempts( array $platforms, array $attempts ): array {
		$existing_classes = array();
		foreach ( $attempts as $a ) {
			if ( is_array( $a ) && ! empty( $a['name'] ) ) {
				$existing_classes[] = (string) $a['name'];
			}
		}

		foreach ( $platforms as $platform ) {
			$expected_class = self::PLATFORM_TO_EXTRACTOR[ $platform ] ?? '';
			if ( '' === $expected_class ) {
				// Reservation-only / widget-only platforms intentionally have
				// no extractor — skip synthesizing an attempt.
				continue;
			}
			if ( in_array( $expected_class, $existing_classes, true ) ) {
				continue;
			}
			$attempts[] = array(
				'name'    => $expected_class,
				'exists'  => self::extractor_exists( $expected_class ),
				'matched' => false,
				'ran'     => false,
				'events'  => 0,
			);
		}

		return $attempts;
	}

	/**
	 * URL path prefixes considered event-listing roots. Used by the shape
	 * detector to flag listing-shaped URLs. Kept in sync with the
	 * VenueQualificationAbilities::EVENT_PATHS list, minus the leading slash
	 * — but reproduced here so QualifyFingerprinter has no cross-class
	 * dependency on the abilities layer.
	 *
	 * @var array<int,string>
	 */
	private const LISTING_PATH_SEGMENTS = array(
		'events',
		'calendar',
		'shows',
		'schedule',
		'upcoming',
		'live-music',
		'whats-on',
		'listings',
		'concerts',
		'music',
		'lineup',
		'happenings',
		'event',
		'gigs',
	);

	/**
	 * URL path PREFIXES that, when followed by a slug-shaped segment, signal
	 * a single-event detail page (e.g. `/schedule/<slug>`, `/events/<slug>`).
	 * Used by the shape detector's URL regex.
	 *
	 * @var array<int,string>
	 */
	private const DETAIL_PATH_PREFIXES = array(
		'event',
		'events',
		'show',
		'shows',
		'schedule',
		'gig',
		'gigs',
		'calendar',
	);

	/**
	 * Detect the shape of an event page (detail vs listing vs unknown).
	 *
	 * Decision logic — conservative on declaring "detail" because the
	 * detail-page threshold relaxation (1 event qualifies) creates risk of
	 * false positives on noisy listing pages. Resolution order matters:
	 *
	 *  1. Multiple Events in JSON-LD              → LISTING (unambiguous)
	 *  2. ItemList / CollectionPage / listing
	 *     container markers in HTML body
	 *     (.event-list, .event-listing, repeated
	 *     data-event-id, etc.)                    → LISTING
	 *  3. URL path is a known listing root
	 *     (`/`, `/events`, `/calendar`, ...)      → LISTING
	 *  4. URL matches detail pattern
	 *     (`/<prefix>/<slug-with-dash>`) AND
	 *     exactly 1 Event present                 → DETAIL
	 *  5. Exactly 1 Event present, no listing
	 *     markers (covered above), and URL path
	 *     is not a listing root                   → DETAIL
	 *  6. Otherwise                                → UNKNOWN
	 *
	 * The two DETAIL branches mirror the issue's "ANY of" heuristic spec:
	 *  (4) is the URL-driven heuristic, (5) is the JSON-LD count + body
	 *  shape heuristic. Listing-marker / multi-Event checks (1-2) and the
	 *  listing-root check (3) all short-circuit before either can fire, so
	 *  detail is never declared when any explicit listing signal is present.
	 *
	 * Resolver maps UNKNOWN to the listing threshold (≥2 events) so the
	 * default is conservative.
	 *
	 * @param string $url             Final URL (after redirects) being qualified.
	 * @param array  $structured_data Output of PlatformDetector::detect_structured_data().
	 * @param string $html            Homepage HTML body (may be empty).
	 * @return string One of QualifyVerdict::EVENT_PAGE_SHAPE_* constants.
	 *
	 * @since 0.20.1
	 */
	public static function detect_event_page_shape( string $url, array $structured_data, string $html ): string {
		$jsonld_events    = (int) ( $structured_data['jsonld_events'] ?? 0 );
		$microdata_events = (int) ( $structured_data['microdata_events'] ?? 0 );
		$total_events     = $jsonld_events + $microdata_events;

		// 1. Multiple events anywhere → unambiguous listing.
		if ( $total_events >= 2 ) {
			return QualifyVerdict::EVENT_PAGE_SHAPE_LISTING;
		}

		// 2. ItemList / CollectionPage / listing-container markers → listing.
		if ( '' !== $html && self::has_listing_markers( $html ) ) {
			return QualifyVerdict::EVENT_PAGE_SHAPE_LISTING;
		}

		// 3. URL-based listing detection: trailing path segment matches a
		// known listing root, or the URL has no path at all (bare domain).
		$path = self::url_path( $url );
		if ( self::path_is_listing_root( $path ) ) {
			return QualifyVerdict::EVENT_PAGE_SHAPE_LISTING;
		}

		// 4. URL-driven detail heuristic: /<listing-prefix>/<slug>.
		if ( self::path_matches_detail_pattern( $path ) && 1 === $total_events ) {
			return QualifyVerdict::EVENT_PAGE_SHAPE_DETAIL;
		}

		// 5. JSON-LD-count detail heuristic: exactly 1 Event, no listing
		// markers (handled above), path is not a listing root (handled
		// above). Catches detail pages whose URLs don't match the slug regex
		// (e.g. CMSes that serve `/p/event-name` or query-string-driven).
		if ( 1 === $total_events && '' !== $path ) {
			return QualifyVerdict::EVENT_PAGE_SHAPE_DETAIL;
		}

		return QualifyVerdict::EVENT_PAGE_SHAPE_UNKNOWN;
	}

	/**
	 * Whether the HTML body contains markers indicating a listing/calendar
	 * page (multiple event tiles, ItemList schema, etc.).
	 *
	 * Conservative: any single marker is enough to force a listing verdict
	 * and prevent the detail-page threshold from applying.
	 */
	private static function has_listing_markers( string $html ): bool {
		// ItemList / CollectionPage JSON-LD or microdata. We check both
		// schema.org-flavored URLs and bare type tokens.
		if ( preg_match(
			'#"@type"\s*:\s*"(?:ItemList|CollectionPage|EventSeries)"#i',
			$html
		) ) {
			return true;
		}
		if ( preg_match(
			'#itemtype\s*=\s*["\']https?://schema\.org/(?:ItemList|CollectionPage|EventSeries)["\']#i',
			$html
		) ) {
			return true;
		}

		// Common listing-container class / data-attribute markers.
		if ( preg_match(
			'#class\s*=\s*["\'][^"\']*\b(?:event-list|event-listing|events-list|events-listing|event-grid|events-grid|show-list|shows-list|schedule-list)\b#i',
			$html
		) ) {
			return true;
		}

		// Repeated data-event-id attributes (>= 2) → listing of events.
		if ( preg_match_all( '#data-event-id\s*=#i', $html, $m ) && count( $m[0] ) >= 2 ) {
			return true;
		}

		return false;
	}

	/**
	 * Extract the lowercase path component of a URL, with trailing slash
	 * stripped (except for bare "/"). Returns '' when the URL is unparseable.
	 */
	private static function url_path( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? strtolower( (string) $parts['path'] ) : '';
		if ( '' === $path ) {
			return '';
		}
		if ( '/' === $path ) {
			return '/';
		}
		return rtrim( $path, '/' );
	}

	/**
	 * Whether a URL path is a listing root (bare host, or trailing segment
	 * matches a known listing slug like /events, /calendar).
	 */
	private static function path_is_listing_root( string $path ): bool {
		if ( '' === $path || '/' === $path ) {
			return true;
		}
		// Last segment is one of the known listing slugs?
		$segments = array_values( array_filter( explode( '/', $path ) ) );
		if ( empty( $segments ) ) {
			return true;
		}
		$last = end( $segments );
		return in_array( $last, self::LISTING_PATH_SEGMENTS, true );
	}

	/**
	 * Whether a URL path matches the single-event detail pattern:
	 * `/<listing-prefix>/<slug>` where the slug contains at least one dash
	 * AND at least one alphabetic character. The dash + alpha guard prevents
	 * matching numeric ids (`/events/12345`) and short tokens.
	 */
	private static function path_matches_detail_pattern( string $path ): bool {
		if ( '' === $path || '/' === $path ) {
			return false;
		}
		$prefixes = implode( '|', array_map( 'preg_quote', self::DETAIL_PATH_PREFIXES ) );
		$pattern  = '#^/(?:' . $prefixes . ')/([a-z0-9][a-z0-9-]*[a-z0-9])(?:/|$)#i';
		if ( ! preg_match( $pattern, $path, $m ) ) {
			return false;
		}
		$slug = $m[1];
		// Slug must contain at least one dash AND at least one letter — keeps
		// us from matching numeric ids or short tokens.
		return ( false !== strpos( $slug, '-' ) ) && preg_match( '#[a-z]#i', $slug );
	}

	/**
	 * Heuristic: derive the extractor class name from extraction metadata
	 * the test-event-scraper ability returns. Falls back to a generic label
	 * when nothing useful is available.
	 *
	 * The mapping is intentionally generous — fingerprints are diagnostic,
	 * not authoritative.
	 */
	private static function extractor_class_from_method( string $method, string $payload_type, string $source_type ): string {
		$candidates = array( $method, $source_type, $payload_type );
		foreach ( $candidates as $candidate ) {
			$candidate = strtolower( $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			if ( false !== strpos( $candidate, 'jsonld' ) || false !== strpos( $candidate, 'json-ld' ) ) {
				return 'JsonLdExtractor';
			}
			if ( false !== strpos( $candidate, 'microdata' ) ) {
				return 'MicrodataExtractor';
			}
			if ( false !== strpos( $candidate, 'vision' ) || 'vision_flyer' === $candidate ) {
				return 'VisionExtractor';
			}
			if ( false !== strpos( $candidate, 'squarespace' ) ) {
				return 'SquarespaceExtractor';
			}
			if ( false !== strpos( $candidate, 'bandzoogle' ) ) {
				return 'BandzoogleExtractor';
			}
			if ( false !== strpos( $candidate, 'webflow' ) ) {
				return 'WebflowExtractor';
			}
			if ( false !== strpos( $candidate, 'ticketweb' ) ) {
				return 'TicketWebPluginExtractor';
			}
			if ( 'dice_widget' === $candidate ) {
				return 'dice_widget';
			}
			if ( false !== strpos( $candidate, 'wix' ) ) {
				return 'WixEventsExtractor';
			}
			if ( false !== strpos( $candidate, 'tribe' ) || false !== strpos( $candidate, 'WordPress' ) ) {
				return 'WordPressExtractor';
			}
			if ( false !== strpos( $candidate, 'ics' ) ) {
				return 'IcsExtractor';
			}
		}
		return 'TestEventScraper';
	}

	/**
	 * Count events returned by a test-event-scraper result.
	 */
	private static function count_events( array $event_data, string $payload_type ): int {
		if ( 'vision_flyer' === $payload_type ) {
			return 1; // vision contributes one candidate
		}
		if ( isset( $event_data['items'] ) && is_array( $event_data['items'] ) ) {
			return count( $event_data['items'] );
		}
		if ( ! empty( $event_data['title'] ) || ! empty( $event_data['raw_html'] ) ) {
			return 1;
		}
		return 0;
	}

	/**
	 * Final URL after the redirect chain, when WordPress exposes it.
	 *
	 * Typed loosely: a `pre_http_request` filter can return a response
	 * without the `http_response` object.
	 *
	 * @param mixed $response HTTP API response.
	 * @return string Final URL, or '' when unknown.
	 */
	private static function final_url( $response ): string {
		if ( ! is_array( $response ) || ! isset( $response['http_response'] ) || ! $response['http_response'] instanceof \WP_HTTP_Requests_Response ) {
			return '';
		}

		return (string) $response['http_response']->get_response_object()->url;
	}
}
