<?php
/**
 * Homepage Queries
 *
 * Reads the shows, stories, news and links the homepage router displays. Every
 * cross-site read comes from a stored projection, never an HTTP request.
 *
 * @package ExtraChillBlog
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read the authenticated user's canonical local scene.
 *
 * The preference is supplied by extrachill-users#179 through the existing
 * self-only settings Ability. Its resolved object is canonicalized by the
 * Events-owned extrachill/events-locations Ability; this consumer does not
 * repeat taxonomy validation. Unavailable or malformed data intentionally
 * fails open to the default order.
 *
 * @return string Canonical location slug, or an empty string.
 */
function extrachill_blog_get_local_scene_slug() {
	if (
		! is_user_logged_in() ||
		! function_exists( 'wp_has_ability' ) ||
		! function_exists( 'wp_get_ability' ) ||
		! wp_has_ability( 'extrachill/get-user-settings' )
	) {
		return '';
	}

	$ability = wp_get_ability( 'extrachill/get-user-settings' );
	if ( ! $ability ) {
		return '';
	}

	$settings = $ability->execute( array() );
	if ( is_wp_error( $settings ) || ! is_array( $settings ) ) {
		return '';
	}

	$location = $settings['local_scene'] ?? null;
	if ( ! is_array( $location ) || empty( $location['slug'] ) ) {
		return '';
	}

	return (string) $location['slug'];
}

/**
 * Get tonight's shows, each from a different city.
 *
 * Reads the projection the Events site rebuilds hourly. A signed-in member's
 * local scene leads when it has a show tonight. Shows that have started since
 * the last rebuild are dropped.
 *
 * @param int $limit Number of shows to return.
 * @return array[] Array of items: title, url, time, venue, city, city_slug.
 */
function extrachill_blog_get_shows_tonight( $limit = 3 ) {
	$result = ec_get_owner_projection( 'events-tonight', array() );
	if ( ! extrachill_blog_is_activity_projection( $result ) ) {
		return array();
	}

	$local = extrachill_blog_get_local_scene_slug();
	$first = array();
	$shows = array();
	foreach ( $result['items'] as $show ) {
		$start = new DateTimeImmutable( $show['timestamp'] );
		if ( $start->getTimestamp() <= time() ) {
			continue;
		}

		$item = array(
			'title'     => $show['title'],
			'url'       => $show['canonical_url'],
			// The stored offset is the venue's, so this is the time on the door.
			'time'      => $start->format( '00' === $start->format( 'i' ) ? 'g A' : 'g:i A' ),
			'venue'     => $show['venue'],
			'city'      => $show['city'],
			'city_slug' => $show['city_slug'],
		);
		if ( '' !== $local && $local === $show['city_slug'] ) {
			$first[] = $item;
		} else {
			$shows[] = $item;
		}
	}

	return array_slice( array_merge( $first, $shows ), 0, $limit );
}

/**
 * Get the latest interviews and live reviews that have a photo.
 *
 * @param int $limit Number of stories to return.
 * @return WP_Post[]
 */
function extrachill_blog_get_home_stories( $limit = 3 ) {
	return get_posts(
		array(
			'numberposts'   => $limit,
			'category_name' => 'interviews,live-music-reviews',
			'meta_key'      => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Three rows, limited by category.
		)
	);
}

/**
 * Get the free tools: one each for fans, artists, and venues and bands.
 *
 * Members who already have an artist page go straight to managing it.
 *
 * @return array[] Array of items: title, text, url, site_key, track.
 */
function extrachill_blog_get_home_tools() {
	$events_url = ec_get_site_url( 'events' );
	$artist_url = ec_get_site_url( 'artist' );
	$user_id    = get_current_user_id();
	$artist     = array(
		'title'    => __( 'Make an artist page', 'extrachill-blog' ),
		'text'     => __( 'Artists: your music, shows and links in one place', 'extrachill-blog' ),
		'url'      => 'https://extrachill.link/join',
		'site_key' => 'artist',
		'track'    => 'home-tool-artist-page',
	);
	if ( $user_id && ec_get_artists_for_user( $user_id ) ) {
		$artist['title'] = __( 'Manage your artist page', 'extrachill-blog' );
		$artist['url']   = $artist_url . '/manage-artist';
	} elseif ( $user_id && ec_can_create_artist_profiles( $user_id ) ) {
		$artist['url'] = $artist_url . '/create-artist';
	}

	return array(
		array(
			'title'    => __( 'Track your shows', 'extrachill-blog' ),
			'text'     => __( 'Fans: keep a list of every show you see', 'extrachill-blog' ),
			'url'      => $events_url . '/my-shows',
			'site_key' => 'events',
			'track'    => 'home-tool-my-shows',
		),
		$artist,
		array(
			'title'    => __( 'Submit a show', 'extrachill-blog' ),
			'text'     => __( 'Venues and bands: get on the calendar', 'extrachill-blog' ),
			'url'      => $events_url . '/submit',
			'site_key' => 'events',
			'track'    => 'home-tool-submit-show',
		),
	);
}

/**
 * Print the shared attributes of a tracked homepage link.
 *
 * @param string $url      Destination URL.
 * @param string $site_key Destination site key; 'main' stays on this site.
 * @param string $track    Click-tracking name.
 * @param string $classes  Extra CSS classes.
 */
function extrachill_blog_home_link_attributes( $url, $site_key, $track, $classes = '' ) {
	if ( 'main' !== $site_key ) {
		$url     = extrachill_blog_bridge_url( $url, $site_key );
		$classes = trim( $classes . ' ec-cross-site-link' );
	}

	printf(
		'class="%1$s" href="%2$s" data-ec-track="%3$s" data-ec-track-placement="homepage"',
		esc_attr( $classes ),
		esc_url( $url ),
		esc_attr( $track )
	);
}

/**
 * Print a homepage card heading: its title and its "see more" link.
 *
 * @param array $card Card: id, title, url, more, more_url, site_key.
 */
function extrachill_blog_home_card_header( $card ) {
	?>
	<header class="home-card-header">
		<h2 id="<?php echo esc_attr( $card['id'] ); ?>"><a <?php extrachill_blog_home_link_attributes( $card['url'], $card['site_key'], $card['id'] ); ?>><?php echo esc_html( $card['title'] ); ?></a></h2>
		<a <?php extrachill_blog_home_link_attributes( $card['more_url'], $card['site_key'], $card['id'] . '-more' ); ?>><?php echo esc_html( $card['more'] ); ?> <span aria-hidden="true">→</span></a>
	</header>
	<?php
}

/**
 * Get the latest News Wire posts from wire.extrachill.com.
 *
 * Maps the activity projection the Wire site stores into the established
 * homepage card shape. Each item carries a humanized age ("3 hours ago") to
 * make recency visible. A cold projection returns no items and queues one
 * build on the Wire site; nothing here makes an HTTP request.
 *
 * @param int $limit Number of posts to return.
 * @return array[] Array of items: title, url, time_diff.
 */
function extrachill_blog_get_wire_latest( $limit = 4 ) {
	$limit  = max( 1, min( 20, absint( $limit ) ) );
	$result = ec_get_owner_projection( 'wire-recent-activity', array( 'limit' => $limit ) );

	if ( ! extrachill_blog_is_activity_projection( $result ) ) {
		return array();
	}

	$items = array();
	foreach ( array_slice( $result['items'], 0, $limit ) as $activity ) {
		if ( ! extrachill_blog_is_wire_activity_item( $activity ) ) {
			continue;
		}

		$items[] = array(
			'title'     => $activity['title'],
			'url'       => $activity['canonical_url'],
			'time_diff' => human_time_diff( strtotime( $activity['timestamp'] ), time() ),
		);
	}

	return $items;
}

/**
 * Validate one version-one Wire activity item.
 *
 * @param mixed $item Owner-projected item.
 * @return bool
 */
function extrachill_blog_is_wire_activity_item( $item ) {
	if ( ! is_array( $item ) || array( 'canonical_url', 'title', 'timestamp', 'image', 'summary', 'source', 'type' ) !== array_keys( $item ) ) {
		return false;
	}

	return is_string( $item['canonical_url'] )
		&& false !== filter_var( $item['canonical_url'], FILTER_VALIDATE_URL )
		&& is_string( $item['title'] )
		&& '' !== $item['title']
		&& is_string( $item['timestamp'] )
		&& false !== strtotime( $item['timestamp'] )
		&& ( null === $item['image'] || ( is_string( $item['image'] ) && false !== filter_var( $item['image'], FILTER_VALIDATE_URL ) ) )
		&& ( null === $item['summary'] || is_string( $item['summary'] ) )
		&& 'extra-chill-news-wire' === $item['source']
		&& 'festival-wire' === $item['type'];
}
