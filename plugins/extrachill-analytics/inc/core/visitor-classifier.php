<?php
/**
 * Canonical Visitor / Request Classifier
 *
 * THE single source of truth for "is this request a human or a bot?" across
 * every analytics instrument (404 tracking, pageview, search demand, retention,
 * event-write stamping). Before this file existed, five instruments each
 * re-litigated the question with their own ad-hoc rule and the rules disagreed
 * (issue #57) — the weakest one (the old `search` rule) silently corrupted the
 * search-gaps demand report (issue #51).
 *
 * Design (per the #57 decision): ONE classifier, ONE default verdict consumed
 * everywhere, but the verdict ships ALONGSIDE inspectable evidence signals so
 * the single boolean is not a one-way door. If a specific instrument later
 * proves it needs a different threshold, it reads the evidence rather than
 * re-collecting the signals a sixth way.
 *
 * "Human" is fundamentally probabilistic; there is no perfect answer. The
 * default policy leans on the strongest available signals in this order:
 *
 *   1. Request origin — programmatic/server-side context (WP-CLI, cron, an
 *      internal REST request) is NON-human regardless of UA. This is the fix
 *      for #51: a server-side band-name search carries a normal UA but no
 *      browser ever ran, so it must not count as human demand.
 *   2. User-Agent class — a declared crawler UA, an implausible browser major,
 *      or an empty UA is NON-human.
 *   3. Datacenter IP — public cloud ranges override anonymous browser signals.
 *   4. Visitor cookie presence — a real JS browser that executed and minted an
 *      `ec_vid` cookie is the strongest positive human signal. A cookieless
 *      request that is otherwise an interactive web request is treated as
 *      NON-human (suspect) by the default verdict, because a human who reached
 *      a search box or deep page has loaded a page and minted the cookie.
 *      The `allow_cookieless` exception lets a validated interactive browser
 *      that opted out via GPC or DNT count as human without a visitor cookie.
 *
 * AUTHENTICATED-USER OVERRIDE (issue #103): the signals above were
 * designed for ANONYMOUS front-end traffic, where rest/cli/cron == "no browser
 * ran" == not-a-human is correct. They are WRONG for an authenticated logged-in
 * user whose action is captured server-side: a Roadie team member's real tool
 * call fires inside a REST request (request_origin === 'rest') with no `ec_vid`
 * cookie in that server-side context, so the anonymous-traffic policy
 * false-flagged 100% of real logged-in team activity as bot. A logged-in WP
 * user (`is_user_logged_in()`) is therefore a positive human signal that
 * short-circuits the anonymous-traffic verdict: an authenticated request is
 * human regardless of origin/cookie. The anonymous-traffic policy is left fully
 * intact for the unauthenticated instruments (404s, pageviews, search-gaps)
 * it was built for.
 *
 * @package ExtraChill\Analytics
 * @since 0.12.0
 */

defined( 'ABSPATH' ) || exit;

// Chrome 159 was stable in December 2026. Allow three extra majors for preview
// channels and upcoming releases; revisit this as the stable channel advances.
const EXTRACHILL_ANALYTICS_CHROMIUM_MAJOR_CEILING = 162;

/**
 * Whether the current request is a same-origin fetch issued by a browser page.
 *
 * Browsers attach Sec-Fetch-Site to every request and page scripts cannot set
 * it (it is a forbidden header name), so `same-origin` / `same-site` means a
 * page on this site issued the request. Clients outside a browser send no
 * Sec-Fetch-* headers. Like the UA and cookie signals this can be spoofed by a
 * determined client, so it only ever widens the verdict alongside them.
 *
 * @return bool
 */
function extrachill_analytics_is_browser_fetch() {
	$site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] )
		? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) )
		: '';

	return in_array( $site, array( 'same-origin', 'same-site' ), true );
}

/**
 * Check the browser and origin signals shared by pageviews and browser events.
 *
 * Same-origin browser REST fetches count as interactive because front-end
 * signup, newsletter, and registration forms submit through REST (#275, #302).
 * Server-to-server REST requests send no Sec-Fetch-Site header, so they stay
 * non-human under the anonymous-traffic policy.
 *
 * @param string $ua_class         Classified user agent.
 * @param string $request_origin   Detected origin, or 'web' for an admitted browser beacon.
 * @param bool   $is_browser_fetch Whether a REST request is an interactive fetch.
 * @return bool
 */
function extrachill_analytics_is_interactive_browser( $ua_class, $request_origin, $is_browser_fetch = false ) {
	return 'browser' === $ua_class && (
		'web' === $request_origin || ( 'rest' === $request_origin && $is_browser_fetch )
	);
}

/**
 * Classify the current request (or an explicit context) as human or bot, and
 * return the evidence signals the verdict was derived from.
 *
 * Verdict policy (the single canonical answer every instrument consumes):
 *   is_human = TRUE when EITHER —
 *     - is_authenticated === true           (a logged-in WP user; see #103), OR
 *     - ALL of these hold (the anonymous-traffic policy):
 *         - request_origin === 'web', OR request_origin === 'rest' AND
 *           the request is a same-origin browser fetch (#275, #302)
 *         - ua_class === 'browser'          (not 'bot' and not 'empty')
 *         - the client IP is not in a known datacenter range
 *         - has_visitor_cookie === true     (a real browser minted ec_vid),
 *           or the caller sets `allow_cookieless` for a validated browser
 *           that opted out via GPC or DNT and has no visitor cookie.
 *   Otherwise is_human = FALSE (is_bot = TRUE). Turnstile rejection overrides
 *   either path.
 *
 * @param array $context {
 *     Optional. Override the request-derived signals (useful for tests and for
 *     callers that already resolved a value to avoid re-reading globals).
 *
 *     @type string    $user_agent         User-agent string. Defaults to the
 *                                          current request UA.
 *     @type bool|null $has_visitor_cookie  Whether a valid ec_vid cookie is
 *                                          present. Defaults to reading the
 *                                          cookie via the read-only resolver.
 *     @type bool      $allow_cookieless     Skip the cookie requirement for
 *                                          an admitted privacy-opted-out beacon.
 *                                          Default false.
 *     @type string    $request_origin      One of 'web'|'rest'|'cron'|'cli'.
 *                                          Defaults to auto-detection.
 *     @type bool|null $is_authenticated    Whether the request is from a
 *                                          logged-in WP user. Defaults to
 *                                          reading is_user_logged_in().
 *     @type string    $client_ip           Defaults to the server's REMOTE_ADDR.
 *                                          Pass an empty string if not applicable.
 *     @type bool|null $is_browser_fetch    Whether the request is a
 *                                          same-origin fetch issued by a
 *                                          browser page. Defaults to reading
 *                                          the Sec-Fetch-Site header.
 * }
 * @return array{
 *     is_human: bool,
 *     is_bot: bool,
 *     bot_reason: string,
 *     signals: array{
 *         has_visitor_cookie: bool,
 *         ua_class: string,
 *         request_origin: string,
 *         is_authenticated: bool,
 *         is_browser_fetch: bool
 *     }
 * }
 */
function extrachill_analytics_classify_request( $context = array() ) {
	// --- Resolve evidence signals (from $context overrides or the request). ---

	$user_agent = array_key_exists( 'user_agent', $context )
		? (string) $context['user_agent']
		: ( function_exists( 'extrachill_analytics_get_user_agent' ) ? extrachill_analytics_get_user_agent() : '' );

	if ( array_key_exists( 'has_visitor_cookie', $context ) && null !== $context['has_visitor_cookie'] ) {
		$has_visitor_cookie = (bool) $context['has_visitor_cookie'];
	} else {
		$has_visitor_cookie = function_exists( 'extrachill_analytics_read_visitor_id' )
			&& '' !== extrachill_analytics_read_visitor_id();
	}

	$request_origin = array_key_exists( 'request_origin', $context ) && '' !== $context['request_origin']
		? (string) $context['request_origin']
		: extrachill_analytics_detect_request_origin();

	if ( array_key_exists( 'is_authenticated', $context ) && null !== $context['is_authenticated'] ) {
		$is_authenticated = (bool) $context['is_authenticated'];
	} else {
		$is_authenticated = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	if ( array_key_exists( 'is_browser_fetch', $context ) && null !== $context['is_browser_fetch'] ) {
		$is_browser_fetch = (bool) $context['is_browser_fetch'];
	} else {
		$is_browser_fetch = extrachill_analytics_is_browser_fetch();
	}

	$ua_class = extrachill_analytics_classify_user_agent( $user_agent );

	$signals = array(
		'has_visitor_cookie' => $has_visitor_cookie,
		'ua_class'           => $ua_class,
		'request_origin'     => $request_origin,
		'is_authenticated'   => $is_authenticated,
		'is_browser_fetch'   => $is_browser_fetch,
	);

	// --- Apply the single canonical verdict policy. ---
	// An authenticated logged-in user is human regardless of origin/UA/cookie
	// (issue #103): their server-side-captured actions (e.g. a Roadie tool call
	// inside a REST request, cookieless) must not inherit the anonymous-traffic
	// bot verdict. Anonymous traffic needs an interactive browser and a cookie
	// unless the caller explicitly allowed a cookieless beacon. Same-site REST
	// fetches can be interactive (#275, #302); server-to-server calls are not.
	$is_human = $is_authenticated || (
		extrachill_analytics_is_interactive_browser( $ua_class, $request_origin, $is_browser_fetch )
		&& ( $has_visitor_cookie || ! empty( $context['allow_cookieless'] ) )
	);

	$bot_reason = '';
	if ( function_exists( 'extrachill_analytics_request_turnstile_rejected' )
		&& extrachill_analytics_request_turnstile_rejected()
	) {
		$is_human                      = false;
		$bot_reason                    = 'turnstile_rejected';
		$signals['turnstile_rejected'] = true;
	} elseif ( ! $is_authenticated && 'cli' !== $request_origin && 'cron' !== $request_origin ) {
		// Trust the web server's resolved address, not caller-controlled forwarding headers.
		$client_ip = $context['client_ip'] ?? ( isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		if ( extrachill_analytics_is_datacenter_ip( $client_ip ) ) {
			$is_human   = false;
			$bot_reason = 'datacenter';
		}
	}

	return array(
		'is_human'   => $is_human,
		'is_bot'     => ! $is_human,
		'bot_reason' => $bot_reason,
		'signals'    => $signals,
	);
}

/**
 * Classify a User-Agent string into one of three buckets.
 *
 * This owns the ONE bot user-agent pattern list for the whole plugin (moved
 * here from the former extrachill_analytics_is_bot). The list is filterable so
 * the patterns are not behaviour-changing magic literals buried in code.
 *
 * @param string $user_agent The user agent string.
 * @return string 'empty' (no UA), 'bot' (crawler or implausible version), or 'browser'.
 */
function extrachill_analytics_classify_user_agent( $user_agent ) {
	$user_agent = (string) $user_agent;

	if ( '' === trim( $user_agent ) ) {
		return 'empty';
	}

	$default_patterns = array(
		'bot',
		'crawl',
		'spider',
		'slurp',
		'mediapartners',
		'lighthouse',
		'pagespeed',
		'pingdom',
		'uptimerobot',
		'headlesschrome',
		'meta-externalagent',
		'meta-webindexer',
		'facebookexternalhit',
		'facebookcatalog',
		'python-requests',
		'curl/',
		'wget/',
		'go-http-client',
		'apache-httpclient',
	);

	/**
	 * Filter the User-Agent substring patterns treated as bot/crawler markers.
	 *
	 * @param string[] $patterns   Lower-case substrings; a match marks the UA as a bot.
	 * @param string   $user_agent The user agent being classified.
	 */
	$patterns = apply_filters( 'extrachill_analytics_bot_ua_patterns', $default_patterns, $user_agent );

	$ua_lower = strtolower( $user_agent );

	foreach ( (array) $patterns as $pattern ) {
		if ( '' !== $pattern && false !== strpos( $ua_lower, (string) $pattern ) ) {
			return 'bot';
		}
	}

	// Check every browser token: Edge can send both Chrome/ and Edg/ versions.
	if ( preg_match_all( '/(?:^|[\s(])(?:chrome|chromium|edg|edga|edgios|edge)\/([0-9]+)(?=[.\s;)]|$)/', $ua_lower, $versions ) ) {
		/**
		 * Filter the highest plausible Chrome, Chromium, or Edge major version.
		 *
		 * @param int $ceiling Highest allowed major, inclusive.
		 */
		$ceiling = (int) apply_filters( 'extrachill_analytics_chromium_major_ceiling', EXTRACHILL_ANALYTICS_CHROMIUM_MAJOR_CEILING );
		foreach ( $versions[1] as $major ) {
			if ( (int) $major > $ceiling ) {
				return 'bot';
			}
		}
	}

	return 'browser';
}

/**
 * Detect the origin of the current request.
 *
 * Programmatic origins (cli/cron/rest) never represent an interactive human
 * browser session and are classified non-human regardless of UA.
 *
 * @return string One of 'cli'|'cron'|'rest'|'web'.
 */
function extrachill_analytics_detect_request_origin() {
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return 'cli';
	}

	if ( wp_doing_cron() ) {
		return 'cron';
	}

	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return 'rest';
	}

	return 'web';
}

/**
 * Convenience: is the current request (or explicit context) a human?
 *
 * @param array $context Optional signal overrides; see extrachill_analytics_classify_request().
 * @return bool
 */
function extrachill_analytics_request_is_human( $context = array() ) {
	$verdict = extrachill_analytics_classify_request( $context );
	return (bool) $verdict['is_human'];
}

/**
 * Convenience: is the current request (or explicit context) a bot/non-human?
 *
 * @param array $context Optional signal overrides; see extrachill_analytics_classify_request().
 * @return bool
 */
function extrachill_analytics_request_is_bot( $context = array() ) {
	$verdict = extrachill_analytics_classify_request( $context );
	return (bool) $verdict['is_bot'];
}

/**
 * Backward-compatible UA-only bot test.
 *
 * Thin shim retained so any external/legacy caller of the old helper keeps
 * working. Internally everything routes through the canonical classifier; this
 * delegates to the UA-class signal only (an empty or crawler UA is a bot),
 * matching the old function's contract (true on empty UA). New code should call
 * extrachill_analytics_classify_request() / _request_is_bot() instead so the
 * cookie + request-origin signals are also considered.
 *
 * @param string $user_agent The user agent string.
 * @return bool True if the user agent is empty or a known bot.
 */
function extrachill_analytics_is_bot( $user_agent ) {
	return 'browser' !== extrachill_analytics_classify_user_agent( $user_agent );
}
