<?php
/**
 * Community-stats metric providers.
 *
 * Reads the totals in-process from the Community site contract
 * (`extrachill_community_stats()`), which also answers the
 * `extrachill/community-get-stats` ability. This class never queries bbPress
 * tables itself.
 *
 * Honesty: when the read fails, value() returns null — the engine marks the
 * metric "not available" rather than fabricating a zero.
 *
 * The payload is cached for ten minutes and shared between the community
 * providers within a request, so requesting both `community_members` and
 * `community_topics` reads it once.
 *
 * @package ExtraChillNetwork\NetworkStats\Providers
 * @since   1.19.0
 */

namespace ExtraChillNetwork\NetworkStats\Providers;

use ExtraChillNetwork\NetworkStats\AbstractMetricProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Base for providers that read a field from the community-get-stats payload.
 */
abstract class CommunityStatsProvider extends AbstractMetricProvider {

	/**
	 * Per-request memo of the community stats payload.
	 *
	 * Null means not yet fetched, false means fetched-but-unavailable
	 * (the read failed), and an array is the resolved stats payload.
	 *
	 * @var array|false|null
	 */
	private static $payload = null;

	/**
	 * Field within the community-get-stats payload this provider exposes.
	 *
	 * @return string
	 */
	abstract protected function field(): string;

	/**
	 * {@inheritDoc}
	 */
	public function value() {
		$stats = self::community_stats();
		if ( ! is_array( $stats ) ) {
			return null;
		}

		$field = $this->field();

		return isset( $stats[ $field ] ) ? (int) $stats[ $field ] : null;
	}

	/**
	 * Resolve the community stats payload (memoized per request).
	 *
	 * @return array|false Stats payload, or false when unavailable.
	 */
	protected static function community_stats() {
		if ( null !== self::$payload ) {
			return self::$payload;
		}

		$cache_key = 'ec_community_stats_' . (int) ec_get_blog_id( 'community' );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			self::$payload = $cached;
			return self::$payload;
		}

		$stats = extrachill_community_stats();
		if ( ! is_array( $stats ) ) {
			self::$payload = false;
			return self::$payload;
		}

		set_transient( $cache_key, $stats, 10 * MINUTE_IN_SECONDS );
		self::$payload = $stats;
		return self::$payload;
	}

	/**
	 * Reset the per-request memo (tests).
	 */
	public static function reset_payload(): void {
		self::$payload = null;
	}
}
