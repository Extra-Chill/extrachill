<?php
/**
 * Main-site artist editorial router.
 *
 * Artist Platform owns profiles. This archive only connects editorial coverage
 * to the published destinations already resolved by the Network layer.
 *
 * @package ExtraChillBlog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Check whether the current request is a main-site artist archive.
 *
 * @return bool
 */
function extrachill_blog_is_artist_pillar() {
	return extrachill_blog_is_main_taxonomy_archive( 'artist' );
}

/**
 * Prepare the artist editorial router without changing the native archive loop.
 *
 * @return void
 */
function extrachill_blog_prepare_artist_pillar() {
	if ( ! extrachill_blog_is_artist_pillar() ) {
		return;
	}

	remove_action( 'extrachill_archive_below_description', 'extrachill_render_cross_site_taxonomy_links' );
	wp_enqueue_style( 'extrachill-blog-entity-pillar' );
}
add_action( 'wp', 'extrachill_blog_prepare_artist_pillar' );

/**
 * Render only the artist's live cross-site destinations.
 *
 * @return void
 */
function extrachill_blog_render_artist_network_routes() {
	if ( ! extrachill_blog_is_artist_pillar() || ! function_exists( 'extrachill_get_cross_site_term_links' ) ) {
		return;
	}

	$term = get_queried_object();
	if ( ! ( $term instanceof WP_Term ) ) {
		return;
	}

	$links = array();
	foreach ( extrachill_get_cross_site_term_links( $term, 'artist' ) as $link ) {
		if ( ! empty( $link['site_key'] ) ) {
			$links[ $link['site_key'] ] = $link;
		}
	}

	$destinations = array(
		'artist'    => array(
			'label'       => __( 'Artist Platform', 'extrachill-blog' ),
			'description' => __( 'Official artist profile', 'extrachill-blog' ),
		),
		'events'    => array(
			'label'       => __( 'Events', 'extrachill-blog' ),
			'description' => __( 'Upcoming shows', 'extrachill-blog' ),
		),
		'community' => array(
			'label'       => __( 'Community', 'extrachill-blog' ),
			'description' => __( 'Artist discussions', 'extrachill-blog' ),
		),
		'shop'      => array(
			'label'       => __( 'Shop', 'extrachill-blog' ),
			'description' => __( 'Artist merchandise', 'extrachill-blog' ),
		),
	);
	$links        = array_intersect_key( $links, $destinations );
	if ( empty( $links ) ) {
		return;
	}
	?>
	<?php /* translators: %s: artist name. */ ?>
	<nav class="entity-pillar-routes" aria-label="<?php echo esc_attr( sprintf( __( '%s across Extra Chill', 'extrachill-blog' ), $term->name ) ); ?>">
		<?php foreach ( $destinations as $site_key => $destination ) : ?>
			<?php if ( empty( $links[ $site_key ] ) ) : ?>
				<?php continue; ?>
			<?php endif; ?>
			<a class="entity-pillar-route entity-pillar-route-<?php echo esc_attr( $site_key ); ?>" href="<?php echo esc_url( $links[ $site_key ]['url'] ); ?>">
				<span class="entity-pillar-route-kicker"><?php echo esc_html( $destination['label'] ); ?></span>
				<strong><?php echo esc_html( $destination['description'] ); ?></strong>
			</a>
		<?php endforeach; ?>
	</nav>
	<?php
}
add_action( 'extrachill_archive_below_description', 'extrachill_blog_render_artist_network_routes' );

/**
 * Build the artist archive's small, source-owned activity timeline.
 *
 * This is deliberately local to the editorial artist router. Events and
 * Community supply owner-published projections, read in-process from their
 * blog caches. The Artist Platform contributes only its public profile update
 * timestamp, never profile content. Rendering never makes a cross-site HTTP
 * request; a cold owner cache leaves that source out of the timeline.
 *
 * @param mixed $term Artist term.
 * @return array[] Renderable activity items.
 */
function extrachill_blog_get_artist_activity( $term ) {
	if ( ! ( $term instanceof WP_Term ) ) {
		return array();
	}

	$items = array_merge(
		extrachill_blog_get_artist_coverage_activity( $term ),
		extrachill_blog_get_artist_events_activity( $term ),
		extrachill_blog_get_artist_community_activity( $term ),
		extrachill_blog_get_artist_platform_activity( $term )
	);

	$items = extrachill_blog_sort_artist_activity( $items );

	return array_slice( $items, 0, 12 );
}

/**
 * Gather recent main-site coverage without changing the native archive loop.
 *
 * @param WP_Term $term Artist term.
 * @return array[] Activity items.
 */
function extrachill_blog_get_artist_coverage_activity( $term ) {
	$items = array();
	$posts = get_posts(
		array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => 4,
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => 'artist',
					'field'    => 'term_id',
					'terms'    => (int) $term->term_id,
				),
			),
		)
	);

	foreach ( $posts as $post ) {
		$items[] = extrachill_blog_build_artist_activity_item(
			get_the_title( $post ),
			get_permalink( $post ),
			(string) get_post_time( 'c', true, $post ),
			__( 'Editorial coverage', 'extrachill-blog' )
		);
	}

	return array_filter( $items );
}

/**
 * Read an owner-published activity projection in-process.
 *
 * Owners build these projections in their own runtime and store them in their
 * own blog cache. A cold miss returns null (the panel renders nothing) and
 * schedules an owner-side refresh; nothing here makes an HTTP request.
 *
 * @param string $projection Projection name.
 * @param array  $input      Projection input.
 * @return array|null Version-one envelope, or null on a miss.
 */
function extrachill_blog_read_owner_projection( $projection, $input ) {
	if ( ! function_exists( 'ec_get_owner_projection' ) ) {
		return null;
	}

	$result = ec_get_owner_projection( (string) $projection, (array) $input );
	return extrachill_blog_is_activity_projection( $result ) ? $result : null;
}

/**
 * Gather Events-owned rows from the Events artist projection.
 *
 * @param WP_Term $term Artist term.
 * @return array[] Activity items.
 */
function extrachill_blog_get_artist_events_activity( $term ) {
	$result = extrachill_blog_read_owner_projection(
		'events-artist-activity',
		array(
			'taxonomy'  => 'artist',
			'term_slug' => (string) $term->slug,
			'scope'     => 'all',
			'limit'     => 4,
		)
	);
	if ( null === $result ) {
		return array();
	}

	$items = array();
	foreach ( $result['items'] as $event ) {
		if ( ! is_array( $event ) ) {
			continue;
		}

		$event_context = array_filter(
			array(
				isset( $event['venue_name'] ) ? $event['venue_name'] : '',
				isset( $event['time_display'] ) ? $event['time_display'] : '',
			)
		);
		$items[]       = extrachill_blog_build_artist_activity_item(
			isset( $event['title'] ) ? $event['title'] : '',
			isset( $event['permalink'] ) ? $event['permalink'] : '',
			isset( $event['date_iso'] ) ? $event['date_iso'] : '',
			__( 'Events', 'extrachill-blog' ),
			isset( $event['date_display'] ) ? $event['date_display'] : '',
			implode( ', ', $event_context ),
			isset( $event['timing'] ) ? $event['timing'] : '',
			isset( $event['relationships'] ) ? $event['relationships'] : array()
		);
	}

	return array_filter( $items );
}

/**
 * Gather Community-owned recent artist activity.
 *
 * Reads the Community projection of the activity feed scoped to the artist,
 * every item type: discussions tagged with the artist, and comments on
 * articles and events tagged with the artist.
 *
 * @param WP_Term $term Artist term.
 * @return array[] Activity items.
 */
function extrachill_blog_get_artist_community_activity( $term ) {
	$result = extrachill_blog_read_owner_projection(
		'community-recent-activity',
		array(
			'artist_slug' => (string) $term->slug,
			'limit'       => 4,
		)
	);
	if ( null === $result ) {
		return array();
	}

	$items = array();
	foreach ( $result['items'] as $activity ) {
		if ( ! extrachill_blog_is_community_activity_item( $activity ) ) {
			continue;
		}

		$items[] = extrachill_blog_build_artist_activity_item(
			$activity['title'],
			$activity['canonical_url'],
			$activity['timestamp'],
			extrachill_blog_get_community_activity_source_label( $activity )
		);
	}

	return array_filter( $items );
}

/**
 * Label a validated Community activity item for the artist timeline.
 *
 * @param array $activity Validated owner-projected item.
 * @return string Source label.
 */
function extrachill_blog_get_community_activity_source_label( $activity ) {
	if ( 'comment' !== $activity['activity_type'] ) {
		return __( 'Community discussion', 'extrachill-blog' );
	}

	return 'event' === $activity['relationships']['post']['kind']
		? __( 'Event comment', 'extrachill-blog' )
		: __( 'Article comment', 'extrachill-blog' );
}

/**
 * Validate one version-one Community activity item.
 *
 * Accepts exactly the two item shapes the owner ability emits: forum items
 * (discussion or reply, with forum and artist relationships) and comment
 * items (comment, with the article or event it was left on).
 *
 * @param mixed $item Owner-projected item.
 * @return bool
 */
function extrachill_blog_is_community_activity_item( $item ) {
	if ( ! is_array( $item ) || array( 'canonical_url', 'title', 'timestamp', 'activity_type', 'actor', 'relationships' ) !== array_keys( $item ) ) {
		return false;
	}

	$common = is_string( $item['canonical_url'] )
		&& false !== filter_var( $item['canonical_url'], FILTER_VALIDATE_URL )
		&& is_string( $item['title'] )
		&& '' !== $item['title']
		&& is_string( $item['timestamp'] )
		&& false !== strtotime( $item['timestamp'] )
		&& is_array( $item['actor'] )
		&& array( 'user_id', 'display_name', 'profile_url' ) === array_keys( $item['actor'] )
		&& is_int( $item['actor']['user_id'] )
		&& is_string( $item['actor']['display_name'] )
		&& ( null === $item['actor']['profile_url'] || ( is_string( $item['actor']['profile_url'] ) && false !== filter_var( $item['actor']['profile_url'], FILTER_VALIDATE_URL ) ) )
		&& is_array( $item['relationships'] );

	if ( ! $common ) {
		return false;
	}

	if ( 'comment' === $item['activity_type'] ) {
		return array( 'post' ) === array_keys( $item['relationships'] )
			&& extrachill_blog_is_community_comment_post_projection( $item['relationships']['post'] );
	}

	return in_array( $item['activity_type'], array( 'discussion', 'reply' ), true )
		&& array( 'forum', 'artists' ) === array_keys( $item['relationships'] )
		&& extrachill_blog_is_community_term_projection( $item['relationships']['forum'] )
		&& is_array( $item['relationships']['artists'] )
		&& 10 >= count( $item['relationships']['artists'] )
		&& array() === array_filter(
			$item['relationships']['artists'],
			static function ( $artist ) {
				return ! extrachill_blog_is_community_term_projection( $artist );
			}
		);
}

/**
 * Validate the article or event a Community comment item was left on.
 *
 * @param mixed $post Owner-projected post relationship.
 * @return bool
 */
function extrachill_blog_is_community_comment_post_projection( $post ) {
	return is_array( $post )
		&& array( 'name', 'kind', 'canonical_url' ) === array_keys( $post )
		&& is_string( $post['name'] )
		&& in_array( $post['kind'], array( 'article', 'event' ), true )
		&& is_string( $post['canonical_url'] )
		&& false !== filter_var( $post['canonical_url'], FILTER_VALIDATE_URL );
}

/**
 * Validate a Community forum or artist relationship.
 *
 * @param mixed $term Owner-projected relationship.
 * @return bool
 */
function extrachill_blog_is_community_term_projection( $term ) {
	return is_array( $term )
		&& array( 'name', 'slug', 'canonical_url' ) === array_keys( $term )
		&& is_string( $term['name'] )
		&& is_string( $term['slug'] )
		&& is_string( $term['canonical_url'] )
		&& false !== filter_var( $term['canonical_url'], FILTER_VALIDATE_URL );
}

/**
 * Gather the canonical Artist Platform profile's public update timestamp.
 *
 * Read in-process from the network artist identity; never profile content
 * and never an HTTP request.
 *
 * @param WP_Term $term Artist term.
 * @return array[] Activity items.
 */
function extrachill_blog_get_artist_platform_activity( $term ) {
	if ( ! function_exists( 'ec_get_artist_profile_activity' ) ) {
		return array();
	}

	$profile = ec_get_artist_profile_activity( (string) $term->slug );
	if ( ! is_array( $profile ) ) {
		return array();
	}

	return array_filter(
		array(
			extrachill_blog_build_artist_activity_item(
				__( 'Artist profile updated', 'extrachill-blog' ),
				isset( $profile['link'] ) ? (string) $profile['link'] : '',
				isset( $profile['modified_gmt'] ) ? (string) $profile['modified_gmt'] : '',
				__( 'Artist Platform', 'extrachill-blog' )
			),
		)
	);
}

/**
 * Create a timeline item only when its native link and date are available.
 *
 * @param string $title        Item title.
 * @param string $url          Canonical source URL.
 * @param string $date         ISO-compatible date.
 * @param string $source       Source label.
 * @param string $date_display Source-formatted date, when available.
 * @param string $context      Source-owned venue and time context, when available.
 * @param string $timing       Source-owned upcoming or past timing, when available.
 * @param mixed  $relationships Events-owned venue, location, and festival relationships.
 * @return array|null Activity item.
 */
function extrachill_blog_build_artist_activity_item( $title, $url, $date, $source, $date_display = '', $context = '', $timing = '', $relationships = array() ) {
	$timestamp = strtotime( $date );
	if ( '' === $title || '' === $url || ! $timestamp ) {
		return null;
	}

	return array(
		'title'         => (string) $title,
		'url'           => (string) $url,
		'date'          => gmdate( 'c', $timestamp ),
		'date_display'  => '' !== $date_display ? (string) $date_display : wp_date( get_option( 'date_format' ), $timestamp ),
		'source'        => (string) $source,
		'context'       => (string) $context,
		'timing'        => (string) $timing,
		'relationships' => is_array( $relationships ) ? $relationships : array(),
		'timestamp'     => $timestamp,
	);
}

/**
 * Return renderable taxonomy badges from Events-owned relationship objects.
 *
 * @param mixed $relationships Event relationship data.
 * @return array[] Badge data.
 */
function extrachill_blog_get_artist_activity_badges( $relationships ) {
	if ( ! is_array( $relationships ) ) {
		return array();
	}

	$badges = array();
	foreach (
		array(
			'venue'    => 'venue-badge',
			'location' => 'location-badge',
			'festival' => 'festival-badge',
		) as $relationship_type => $badge_class
	) {
		$relationship = $relationships[ $relationship_type ] ?? null;
		if ( ! is_array( $relationship ) || empty( $relationship['name'] ) || empty( $relationship['url'] ) ) {
			continue;
		}

		$label   = 'location' === $relationship_type && ! empty( $relationship['display'] )
			? $relationship['display']
			: $relationship['name'];
		$classes = array( 'taxonomy-badge', $badge_class );
		if ( ! empty( $relationship['slug'] ) ) {
			$classes[] = $relationship_type . '-' . sanitize_html_class( $relationship['slug'] );
			if ( function_exists( 'extrachill_taxonomy_badge_palette_class' ) ) {
				$classes[] = extrachill_taxonomy_badge_palette_class( $relationship_type, $relationship['slug'] );
			}
		}

		$badges[] = array(
			'label' => (string) $label,
			'url'   => (string) $relationship['url'],
			'class' => implode( ' ', $classes ),
		);
	}

	return $badges;
}

/**
 * Render Events-owned taxonomy badges for an activity row.
 *
 * @param array $relationships Event relationship data.
 * @return void
 */
function extrachill_blog_render_artist_activity_badges( $relationships ) {
	$badges = extrachill_blog_get_artist_activity_badges( $relationships );
	if ( empty( $badges ) ) {
		return;
	}
	?>
	<div class="taxonomy-badges entity-pillar-activity-badges">
		<?php foreach ( $badges as $badge ) : ?>
			<a href="<?php echo esc_url( $badge['url'] ); ?>" class="<?php echo esc_attr( $badge['class'] ); ?>"><?php echo esc_html( $badge['label'] ); ?></a>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * Sort activity newest-first.
 *
 * @param array[] $items Activity items.
 * @return array[] Sorted activity items.
 */
function extrachill_blog_sort_artist_activity( $items ) {
	usort(
		$items,
		static function ( $left, $right ) {
			return (int) $right['timestamp'] <=> (int) $left['timestamp'];
		}
	);

	return $items;
}

/**
 * Render an artist-specific chronological activity timeline.
 *
 * @return void
 */
function extrachill_blog_render_artist_activity() {
	if ( ! extrachill_blog_is_artist_pillar() || is_paged() ) {
		return;
	}

	$term = get_queried_object();
	if ( ! ( $term instanceof WP_Term ) ) {
		return;
	}

	$items = extrachill_blog_get_artist_activity( $term );
	if ( empty( $items ) ) {
		return;
	}
	?>
	<section class="entity-pillar-activity" aria-labelledby="artist-activity-title">
		<h2 id="artist-activity-title"><?php esc_html_e( 'Artist activity', 'extrachill-blog' ); ?></h2>
		<ol class="entity-pillar-activity-list">
			<?php foreach ( $items as $item ) : ?>
				<li class="entity-pillar-activity-item">
					<time datetime="<?php echo esc_attr( $item['date'] ); ?>"><?php echo esc_html( $item['date_display'] ); ?></time>
					<div>
						<p><?php echo esc_html( $item['source'] ); ?><?php echo ! empty( $item['timing'] ) ? esc_html( ' - ' . ucfirst( $item['timing'] ) ) : ''; ?></p>
						<a class="entity-pillar-activity-title" href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a>
						<?php if ( ! empty( $item['context'] ) ) : ?>
							<span class="entity-pillar-activity-context"><?php echo esc_html( $item['context'] ); ?></span>
						<?php endif; ?>
						<?php extrachill_blog_render_artist_activity_badges( $item['relationships'] ?? array() ); ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ol>
	</section>
	<?php
}
add_action( 'extrachill_archive_below_description', 'extrachill_blog_render_artist_activity', 15 );

/**
 * Frame the native archive loop as editorial coverage.
 *
 * @return void
 */
function extrachill_blog_render_artist_coverage_heading() {
	if ( ! extrachill_blog_is_artist_pillar() ) {
		return;
	}

	$term = get_queried_object();
	if ( ! ( $term instanceof WP_Term ) ) {
		return;
	}

	printf(
		'<header class="entity-pillar-coverage-header"><p>%s</p><h2>%s</h2></header>',
		esc_html__( 'From the publication', 'extrachill-blog' ),
		/* translators: %s: artist name. */
		esc_html( sprintf( __( 'Extra Chill coverage of %s', 'extrachill-blog' ), $term->name ) )
	);
}
add_action( 'extrachill_archive_above_posts', 'extrachill_blog_render_artist_coverage_heading', 20 );
