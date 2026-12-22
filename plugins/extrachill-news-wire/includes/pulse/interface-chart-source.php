<?php
/**
 * Source contract for Pulse chart feeds.
 *
 * @package ExtraChillNewsWire
 */

namespace ExtraChill\NewsWire\Pulse;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ChartSource {
	/**
	 * Fetch a chart in rank order. Throw on failure; never return a partial feed.
	 *
	 * @param array $chart Source-specific chart configuration.
	 * @return list<array{position: int, artist_name: string, track_name: ?string, external_id: ?string}>
	 * @throws \RuntimeException If the chart cannot be fetched or normalized.
	 */
	public function fetch( array $chart ): array;
}
