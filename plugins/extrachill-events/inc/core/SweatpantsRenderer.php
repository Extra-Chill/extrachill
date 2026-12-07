<?php
/**
 * Sweatpants headless renderer for the Data Machine Events tiered fetcher.
 *
 * Headless Chromium is disabled on the extrachill.com host, so the fetcher's
 * headless tier is delegated to the Sweatpants `web-render` module on
 * chubes-net (Extra-Chill/sweatpants#36). The module fetches from a different
 * IP, first as plain HTTP (`mode=fetch`) and, when that is blocked or returns
 * a bot challenge, as a real Chromium render (`mode=browser`) with a
 * persistent per-host profile.
 *
 * Authentication is a short-lived HMAC-signed bearer token minted server-side
 * per request with scope `run:web-render` only. The token never leaves PHP
 * and is never logged. Sweatpants rejects signed tokens whose `sub` is not a
 * positive user ID, so the subject is the acting user or, for cron and CLI
 * runs with no user, the network's primary admin (filterable).
 *
 * User agent: this is an escalation tier. Callers reach it only after the
 * honest ExtraChillBot fetch was blocked or returned a page with no readable
 * events, matching the tiered fetcher's browser-profile tiers; web-render
 * presents a current Chrome profile.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

use DataMachineEvents\Core\Fetch\ChallengeDetector;
use DataMachineEvents\Core\Fetch\HeadlessRenderer;

defined( 'ABSPATH' ) || exit;

/** Renders URLs through the Sweatpants web-render module. */
final class SweatpantsRenderer implements HeadlessRenderer {

	public const DEFAULT_BASE_URL = 'https://sweatpants.chubes.net';
	public const MODULE_ID        = 'web-render';
	public const TOKEN_SCOPE      = 'run:web-render';
	public const TOKEN_ISSUER     = 'extrachill-events';
	public const TOKEN_TTL        = 300;
	public const DEFAULT_SUBJECT  = 1;
	public const SECRET_OPTION    = 'sweatpants_signed_token_secret';
	public const HEALTH_TRANSIENT = 'extrachill_events_sweatpants_render_health';
	public const HEALTH_OK_TTL    = 60;
	public const HEALTH_FAIL_TTL  = 15;
	public const HEALTH_TIMEOUT   = 5;
	public const DEFAULT_TIMEOUT  = 30;
	public const MAX_TIMEOUT      = 90;
	public const HTTP_MARGIN      = 15;
	public const MAX_HTTP_TIMEOUT = 120;

	/**
	 * Sweatpants base URL: constant, then filter, then the production default.
	 */
	public static function base_url(): string {
		$base = defined( 'EXTRACHILL_EVENTS_SWEATPANTS_URL' ) ? (string) constant( 'EXTRACHILL_EVENTS_SWEATPANTS_URL' ) : self::DEFAULT_BASE_URL;

		/**
		 * Filter the Sweatpants base URL used by the headless render tier.
		 *
		 * @param string $base Base URL without trailing slash.
		 */
		$base = (string) apply_filters( 'extrachill_events_sweatpants_base_url', $base );

		return rtrim( '' !== $base ? $base : self::DEFAULT_BASE_URL, '/' );
	}

	/**
	 * Whether the signer and secret exist and the module answers its health
	 * check. The health result is cached in a site transient because the
	 * fetcher calls this every time it builds its tier list.
	 */
	public function isAvailable(): bool {
		if ( '' === $this->secret() || ! function_exists( 'wp_native_auth_sign_external_token' ) ) {
			return false;
		}

		$cached = get_site_transient( self::HEALTH_TRANSIENT );
		if ( 'ok' === $cached ) {
			return true;
		}
		if ( 'fail' === $cached ) {
			return false;
		}

		$healthy = $this->check_health();
		set_site_transient( self::HEALTH_TRANSIENT, $healthy ? 'ok' : 'fail', $healthy ? self::HEALTH_OK_TTL : self::HEALTH_FAIL_TTL );

		return $healthy;
	}

	/**
	 * Render a URL: plain fetch from the Sweatpants IP first, then a real
	 * browser render when the fetch is blocked or challenged.
	 *
	 * Callers that need the page's JavaScript to run (not just a different
	 * egress IP) pass `render_js => true`, which skips the plain fetch mode:
	 * a fetch would return the same unrendered shell the host already saw.
	 *
	 * @param string $url     Absolute URL.
	 * @param array<string, mixed> $options proxy_url (ignored), profile_key, timeout, budget_ms, render_js.
	 * @return array{success: bool, data?: string, error?: string}
	 */
	public function render( string $url, array $options = array() ): array {
		$timeout = isset( $options['timeout'] ) ? (int) $options['timeout'] : self::DEFAULT_TIMEOUT;
		$timeout = max( 1, min( self::MAX_TIMEOUT, $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT ) );

		$profile_key = isset( $options['profile_key'] ) ? (string) $options['profile_key'] : '';
		if ( '' === $profile_key ) {
			$profile_key = (string) wp_parse_url( $url, PHP_URL_HOST );
		}
		$profile_key = strtolower( $profile_key );

		$modes  = empty( $options['render_js'] ) ? array( 'fetch', 'browser' ) : array( 'browser' );
		$errors = array();
		foreach ( $modes as $mode ) {
			$attempt = $this->run_mode( $url, $mode, $timeout, $profile_key );
			if ( $attempt['success'] ) {
				return array(
					'success' => true,
					'data'    => $attempt['data'],
				);
			}
			$errors[] = $mode . ': ' . $attempt['error'];
		}

		return array(
			'success' => false,
			'error'   => 'Sweatpants web-render failed (' . implode( '; ', $errors ) . ')',
		);
	}

	/**
	 * Run one web-render mode and judge whether its result is usable.
	 *
	 * @param string $url         Absolute URL.
	 * @param string $mode        fetch|browser.
	 * @param int    $timeout     Render timeout in seconds.
	 * @param string $profile_key Browser profile key (host).
	 * @return array{success: true, data: string}|array{success: false, error: string}
	 */
	private function run_mode( string $url, string $mode, int $timeout, string $profile_key ): array {
		$token = $this->mint_token();
		if ( '' === $token ) {
			return array(
				'success' => false,
				'error'   => 'token unavailable',
			);
		}

		$inputs = array(
			'url'     => $url,
			'mode'    => $mode,
			'timeout' => $timeout,
		);
		if ( '' !== $profile_key ) {
			$inputs['profile_key'] = $profile_key;
		}

		$max_duration = min( self::MAX_HTTP_TIMEOUT, $timeout + 10 );
		$response     = wp_remote_post(
			self::base_url() . '/modules/' . self::MODULE_ID . '/run',
			array(
				'timeout' => min( self::MAX_HTTP_TIMEOUT, $timeout + self::HTTP_MARGIN ),
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => (string) wp_json_encode(
					array(
						'inputs'       => $inputs,
						'max_duration' => $max_duration,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'error'   => 'transport error: ' . $response->get_error_message(),
			);
		}

		$http_status = (int) wp_remote_retrieve_response_code( $response );
		$payload     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$payload     = is_array( $payload ) ? $payload : array();

		if ( $http_status < 200 || $http_status >= 300 ) {
			$detail = isset( $payload['error'] ) && is_string( $payload['error'] ) ? ' ' . $payload['error'] : '';
			return array(
				'success' => false,
				'error'   => 'Sweatpants HTTP ' . $http_status . $detail,
			);
		}

		$job_status = isset( $payload['status'] ) ? (string) $payload['status'] : '';
		if ( 'completed' !== $job_status ) {
			$detail = isset( $payload['error'] ) && is_string( $payload['error'] ) ? ' ' . $payload['error'] : '';
			return array(
				'success' => false,
				'error'   => 'job ' . ( '' !== $job_status ? $job_status : 'unknown' ) . $detail,
			);
		}

		$result = isset( $payload['results'][0] ) && is_array( $payload['results'][0] ) ? $payload['results'][0] : array();
		return self::judge_result( $url, $result );
	}

	/**
	 * Accept a 2xx result (or a 3xx that resolved to a different final URL)
	 * whose HTML is present and not a bot challenge.
	 *
	 * @param string $url    Requested URL.
	 * @param array<string, mixed> $result web-render result row.
	 * @return array{success: true, data: string}|array{success: false, error: string}
	 */
	public static function judge_result( string $url, array $result ): array {
		$status    = isset( $result['status_code'] ) ? (int) $result['status_code'] : 0;
		$html      = isset( $result['html'] ) ? (string) $result['html'] : '';
		$final_url = isset( $result['final_url'] ) ? (string) $result['final_url'] : '';

		$ok_status = ( $status >= 200 && $status < 300 )
			|| ( $status >= 300 && $status < 400 && '' !== $final_url && $final_url !== $url );

		if ( ! $ok_status ) {
			return array(
				'success' => false,
				'error'   => 'HTTP ' . $status,
			);
		}
		if ( '' === trim( $html ) ) {
			return array(
				'success' => false,
				'error'   => 'empty body (HTTP ' . $status . ')',
			);
		}
		if ( self::is_challenge( $html ) ) {
			return array(
				'success' => false,
				'error'   => 'challenge page (HTTP ' . $status . ')',
			);
		}

		return array(
			'success' => true,
			'data'    => $html,
		);
	}

	/**
	 * Challenge detection: data-machine-events' detector when loaded, else a
	 * minimal local marker check.
	 *
	 * @param string $html Response body.
	 */
	private static function is_challenge( string $html ): bool {
		if ( class_exists( ChallengeDetector::class ) ) {
			return ChallengeDetector::isChallenge( $html );
		}

		foreach ( array( 'sgcaptcha', 'window._cf_chl_opt', '<title>Just a moment...</title>', 'cf-browser-verification', 'Checking your browser', 'geo.captcha-delivery.com', '_Incapsula_Resource' ) as $marker ) {
			if ( false !== stripos( $html, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	/** GET /modules/web-render: 200 means the module is installed. */
	private function check_health(): bool {
		$token = $this->mint_token();
		if ( '' === $token ) {
			return false;
		}

		$response = wp_remote_get(
			self::base_url() . '/modules/' . self::MODULE_ID,
			array(
				'timeout' => self::HEALTH_TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Mint a short-lived token scoped to running web-render only.
	 *
	 * @return string Token, or '' when the signer or secret is missing.
	 */
	private function mint_token(): string {
		$secret = $this->secret();
		if ( '' === $secret || ! function_exists( 'wp_native_auth_sign_external_token' ) ) {
			return '';
		}

		$payload = array(
			'iss'   => self::TOKEN_ISSUER,
			'sub'   => self::token_subject(),
			'scope' => self::TOKEN_SCOPE,
			'exp'   => time() + self::TOKEN_TTL,
			'jti'   => bin2hex( random_bytes( 16 ) ),
		);

		try {
			$token = wp_native_auth_sign_external_token( $payload, $secret );
		} catch ( \Throwable $e ) {
			return '';
		}

		return is_string( $token ) ? $token : '';
	}

	/**
	 * Positive user ID for the token `sub` claim (Sweatpants rejects 0).
	 */
	private static function token_subject(): int {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		/**
		 * Filter the user ID the Sweatpants render token represents.
		 *
		 * @param int $subject Acting user, or the primary admin for system runs.
		 */
		$subject = (int) apply_filters( 'extrachill_events_sweatpants_token_subject', $user_id > 0 ? $user_id : self::DEFAULT_SUBJECT );

		return $subject > 0 ? $subject : self::DEFAULT_SUBJECT;
	}

	/** Network signing secret shared with Sweatpants. */
	private function secret(): string {
		$secret = get_site_option( self::SECRET_OPTION, '' );
		return is_string( $secret ) ? $secret : '';
	}
}
