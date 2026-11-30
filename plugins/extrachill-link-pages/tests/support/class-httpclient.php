<?php
/**
 * Test double for Data Machine's HttpClient.
 *
 * @package ExtraChillLinkPages
 */

namespace DataMachine\Core;

/** Return queued responses per URL and record each request. */
class HttpClient {
	/**
	 * Queued responses keyed by URL; each list is consumed in order, the last one repeats.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	public static $responses = array();

	/**
	 * Recorded requests as [url, options].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	public static $calls = array();

	/** Reset queued responses and recorded calls. */
	public static function reset(): void {
		self::$responses = array();
		self::$calls     = array();
	}

	/** Answer a GET from the queue; unknown URLs return a 404. */
	public static function get( string $url, array $options = array() ): array {
		self::$calls[] = array( $url, $options );
		$queue         = self::$responses[ $url ] ?? array();
		if ( ! $queue ) {
			return array(
				'success'     => false,
				'error'       => 'Not found',
				'status_code' => 404,
			);
		}
		return count( $queue ) > 1 ? array_shift( self::$responses[ $url ] ) : $queue[0];
	}
}
