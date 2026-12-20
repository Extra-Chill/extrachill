<?php
/**
 * Wire-posts metric provider.
 *
 * Counts published `festival_wire` and `news_wire` posts on the news-wire site
 * (blog 11) while both post types are live during the News Wire migration. Read
 * directly from the shared DB via switch_to_blog(), so it works from any origin
 * site even though extrachill-news-wire is a per-site plugin.
 *
 * Returns null only when the wire site is unavailable.
 *
 * @package ExtraChillNetwork\NetworkStats\Providers
 * @since   1.19.0
 */

namespace ExtraChillNetwork\NetworkStats\Providers;

use ExtraChillNetwork\NetworkStats\AbstractMetricProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Count of published News Wire posts (festival_wire + news_wire).
 */
class WirePostsProvider extends AbstractMetricProvider {

	/**
	 * Construct the wire-posts provider.
	 */
	public function __construct() {
		parent::__construct( 'wire_posts', __( 'Wire Posts', 'extrachill-network' ), HOUR_IN_SECONDS );
	}

	/**
	 * {@inheritDoc}
	 */
	public function value() {
		$total = 0;
		foreach ( array( 'festival_wire', 'news_wire' ) as $post_type ) {
			$count = $this->count_published_posts( 'wire', $post_type );
			if ( null === $count ) {
				return null;
			}
			$total += $count;
		}

		return $total;
	}
}
