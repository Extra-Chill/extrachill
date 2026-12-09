<?php
/**
 * Venue booking-contact discovery (Extra-Chill/extrachill#2420).
 *
 * Fetches a venue's own `_venue_website` home page plus at most two obvious
 * same-site booking/contact links (three requests total, 8s timeout, plain
 * wp_remote_get, no bot-block evasion), hands the HTML to the pure
 * VenueContactParser, and stores what it found as venue term meta:
 *
 * - `_venue_booking_email`      public booking email published by the venue;
 * - `_venue_booking_url`        public booking page/form URL;
 * - `_venue_booking_contact_checked_at` unix time of the last check, set on
 *   every run (found, nothing found, no website, or fetch error) so lookups
 *   never hammer a site. Venues are rechecked after RECHECK_AFTER.
 *
 * Collaborators (fetch, meta, clock, enqueue) are injectable so the rules
 * are unit tested without WordPress or the network.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/VenueContactParser.php';

/** Discovers, stores and schedules venue booking contacts. */
class VenueContactDiscovery {

	public const META_EMAIL      = '_venue_booking_email';
	public const META_URL        = '_venue_booking_url';
	public const META_CHECKED_AT = '_venue_booking_contact_checked_at';
	public const META_WEBSITE    = '_venue_website';

	/** Recheck a venue after 90 days. */
	public const RECHECK_AFTER = 90 * 86400;

	/** Home page plus at most two follow-up links. */
	public const MAX_REQUESTS = 3;

	/** Per-request timeout in seconds. */
	public const TIMEOUT = 8;

	/** Largest response body read, in bytes. */
	public const MAX_BODY_BYTES = 1048576;

	/** Action Scheduler hook and group for lazy discovery. */
	public const HOOK  = 'extrachill_events_discover_venue_booking_contact';
	public const GROUP = 'extrachill-events';

	/** Venues scheduled from one lookup, at most. */
	public const SCHEDULE_CAP = 3;

	/**
	 * Page fetcher: html string or WP_Error.
	 *
	 * @var callable(string):mixed
	 */
	private $fetch;

	/**
	 * Term meta reader.
	 *
	 * @var callable(int,string):mixed
	 */
	private $get_meta;

	/**
	 * Term meta writer; '' deletes.
	 *
	 * @var callable(int,string,string):void
	 */
	private $set_meta;

	/**
	 * Clock.
	 *
	 * @var callable():int
	 */
	private $now;

	/**
	 * Build the discovery service.
	 *
	 * @param array $deps Optional: fetch, get_meta, set_meta, now.
	 */
	public function __construct( array $deps = array() ) {
		$this->fetch    = $deps['fetch'] ?? array( self::class, 'default_fetch' );
		$this->get_meta = $deps['get_meta'] ?? array( self::class, 'default_get_meta' );
		$this->set_meta = $deps['set_meta'] ?? array( self::class, 'default_set_meta' );
		$this->now      = $deps['now'] ?? static fn(): int => time();
	}

	/**
	 * Whether a venue is due for a (re)check.
	 *
	 * @param mixed $checked_at Stored checked_at value.
	 * @param int   $now        Current unix time.
	 * @return bool
	 */
	public static function needs_check( $checked_at, int $now ): bool {
		if ( ! is_numeric( $checked_at ) || (int) $checked_at <= 0 ) {
			return true;
		}
		return $now - (int) $checked_at >= self::RECHECK_AFTER;
	}

	/**
	 * Stored contact for a venue.
	 *
	 * @param int $venue_id Venue term ID.
	 * @return array{email:string,url:string,checked_at:int}
	 */
	public function contact( int $venue_id ): array {
		return array(
			'email'      => (string) ( $this->get_meta )( $venue_id, self::META_EMAIL ),
			'url'        => (string) ( $this->get_meta )( $venue_id, self::META_URL ),
			'checked_at' => (int) ( $this->get_meta )( $venue_id, self::META_CHECKED_AT ),
		);
	}

	/**
	 * Discover and store one venue's booking contact.
	 *
	 * @param int  $venue_id Venue term ID.
	 * @param bool $force    Check even when the last check is recent.
	 * @param bool $dry_run  Fetch and parse but write nothing.
	 * @return array{venue_id:int,status:string,email:string,url:string,requests:int,message:string}
	 */
	public function run( int $venue_id, bool $force = false, bool $dry_run = false ): array {
		$now    = ( $this->now )();
		$stored = $this->contact( $venue_id );
		$result = array(
			'venue_id' => $venue_id,
			'status'   => 'none',
			'email'    => '',
			'url'      => '',
			'requests' => 0,
			'message'  => '',
		);

		if ( ! $force && ! self::needs_check( $stored['checked_at'], $now ) ) {
			$result['status'] = 'skipped';
			$result['email']  = $stored['email'];
			$result['url']    = $stored['url'];
			return $result;
		}

		$website = self::normalize_website( (string) ( $this->get_meta )( $venue_id, self::META_WEBSITE ) );
		if ( '' === $website ) {
			$result['status']  = 'no_website';
			$result['message'] = 'Venue has no website on file.';
			if ( ! $dry_run ) {
				( $this->set_meta )( $venue_id, self::META_CHECKED_AT, (string) $now );
			}
			return $result;
		}

		$found              = $this->discover( $website );
		$result['requests'] = $found['requests'];

		if ( '' !== $found['error'] ) {
			// Keep what an earlier check found; just push the next check out.
			$result['status']  = 'error';
			$result['message'] = $found['error'];
			if ( ! $dry_run ) {
				( $this->set_meta )( $venue_id, self::META_CHECKED_AT, (string) $now );
			}
			return $result;
		}

		$result['email']  = $found['email'];
		$result['url']    = $found['url'];
		$result['status'] = '' !== $found['email'] ? 'found_email' : ( '' !== $found['url'] ? 'found_url' : 'none' );

		if ( ! $dry_run ) {
			( $this->set_meta )( $venue_id, self::META_EMAIL, $found['email'] );
			( $this->set_meta )( $venue_id, self::META_URL, $found['url'] );
			( $this->set_meta )( $venue_id, self::META_CHECKED_AT, (string) $now );
		}

		return $result;
	}

	/**
	 * Fetch the home page and up to two follow-up links; stop at the first email.
	 *
	 * @param string $website Normalized home page URL.
	 * @return array{email:string,url:string,requests:int,error:string}
	 */
	public function discover( string $website ): array {
		$out = array(
			'email'    => '',
			'url'      => '',
			'requests' => 1,
			'error'    => '',
		);

		$html = ( $this->fetch )( $website );
		if ( ! is_string( $html ) ) {
			$out['error'] = is_object( $html ) && method_exists( $html, 'get_error_message' ) ? (string) $html->get_error_message() : 'Fetch failed.';
			return $out;
		}

		$found        = VenueContactParser::parse( $html, $website );
		$out['email'] = $found['email'];
		$out['url']   = $found['url'];
		if ( '' !== $out['email'] ) {
			return $out;
		}

		$follow = VenueContactParser::follow_links( $html, $website, self::MAX_REQUESTS - 1 );
		foreach ( $follow as $link ) {
			if ( $out['requests'] >= self::MAX_REQUESTS ) {
				break;
			}
			++$out['requests'];
			$page = ( $this->fetch )( $link );
			if ( ! is_string( $page ) ) {
				continue;
			}
			$found = VenueContactParser::parse( $page, $link );
			if ( '' === $out['url'] && '' !== $found['url'] ) {
				$out['url'] = $found['url'];
			}
			if ( '' !== $found['email'] ) {
				$out['email'] = $found['email'];
				break;
			}
		}

		return $out;
	}

	/**
	 * Venue IDs from a lookup that are due for discovery, deduped and capped.
	 *
	 * @param array<int,array{checked_at?:int}> $contacts venue_id => stored contact.
	 * @param int                               $now      Current unix time.
	 * @param int                               $cap      Maximum IDs.
	 * @return int[]
	 */
	public static function due( array $contacts, int $now, int $cap = self::SCHEDULE_CAP ): array {
		$due = array();
		foreach ( $contacts as $venue_id => $contact ) {
			$venue_id = (int) $venue_id;
			if ( $venue_id > 0 && self::needs_check( $contact['checked_at'] ?? 0, $now ) ) {
				$due[ $venue_id ] = true;
			}
		}
		return array_slice( array_keys( $due ), 0, max( 0, $cap ) );
	}

	/**
	 * Queue discovery through Action Scheduler; unique per venue.
	 *
	 * @param int[] $venue_ids Venue term IDs.
	 * @return int Venues queued.
	 */
	public static function schedule( array $venue_ids ): int {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return 0;
		}
		$queued = 0;
		foreach ( array_unique( array_map( 'intval', $venue_ids ) ) as $venue_id ) {
			if ( $venue_id <= 0 ) {
				continue;
			}
			$args = array( $venue_id );
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				continue;
			}
			as_enqueue_async_action( self::HOOK, $args, self::GROUP, true );
			++$queued;
		}
		return $queued;
	}

	/**
	 * A stored website as an absolute http(s) URL, or ''.
	 *
	 * @param string $website Raw `_venue_website`.
	 * @return string
	 */
	public static function normalize_website( string $website ): string {
		$website = trim( $website );
		if ( '' === $website ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $website ) ) {
			if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $website ) ) {
				return '';
			}
			$website = 'https://' . ltrim( $website, '/' );
		}
		return '' !== VenueContactParser::host( $website ) ? $website : '';
	}

	/**
	 * Default fetcher: one plain GET with a short timeout.
	 *
	 * @param string $url Page URL.
	 * @return string|\WP_Error
	 */
	public static function default_fetch( string $url ) {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return new \WP_Error( 'booking_contact_http_unavailable', 'HTTP API unavailable.' );
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_BODY_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; ExtraChillBot/1.0; +https://extrachill.com)',
				'headers'             => array( 'Accept' => 'text/html' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return new \WP_Error( 'booking_contact_http_status', sprintf( 'HTTP %d from %s', $status, $url ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Default meta reader.
	 *
	 * @param int    $venue_id Venue term ID.
	 * @param string $key      Meta key.
	 * @return string
	 */
	public static function default_get_meta( int $venue_id, string $key ): string {
		return function_exists( 'get_term_meta' ) ? (string) get_term_meta( $venue_id, $key, true ) : '';
	}

	/**
	 * Default meta writer; '' deletes the key.
	 *
	 * @param int    $venue_id Venue term ID.
	 * @param string $key      Meta key.
	 * @param string $value    Value.
	 */
	public static function default_set_meta( int $venue_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_term_meta( $venue_id, $key );
			return;
		}
		update_term_meta( $venue_id, $key, $value );
	}
}
