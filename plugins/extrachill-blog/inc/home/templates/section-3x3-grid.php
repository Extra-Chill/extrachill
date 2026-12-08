<?php
/**
 * Homepage Live Network Grid
 *
 * Three columns ordered by freshness: Festival Wire dispatches (published
 * daily, timestamped), latest blog stories (any category), and the
 * newsletter subscribe form alongside live upcoming-event city counts.
 *
 * @package ExtraChillBlog
 * @since 0.1.0
 */

global $latest_blog_posts;

$wire_items      = extrachill_blog_get_wire_latest( 4 );
$wire_url        = ec_get_site_url( 'wire' );
$location_counts = extrachill_blog_get_location_event_counts();
$events_url      = ec_get_site_url( 'events' );

// Device class is owned by extrachill-cache, which keys cached pages by the
// same check, so mobile/desktop variants of this markup never cross-serve.
// Without it, fall back to desktop markup.
$story_device = function_exists( 'extrachill_cache_device_class' ) ? extrachill_cache_device_class() : 'desktop';
?>
<div class="full-width-breakout ec-edge-shell">
	<div class="home-3x3-grid">
	<!-- Festival Wire Column: freshest surface on the network -->
	<div class="home-3x3-col">
		<div class="home-3x3-header">
		<span class="home-3x3-label"><?php esc_html_e( 'Festival Wire', 'extrachill-blog' ); ?></span>
		<a class="home-3x3-archive-link button-tertiary button-small" href="<?php echo esc_url( $wire_url ); ?>"><?php esc_html_e( 'View All', 'extrachill-blog' ); ?></a>
		</div>
		<div class="home-3x3-list">
		<?php
		if ( ! empty( $wire_items ) ) :
			foreach ( $wire_items as $wire_item ) :
				?>
			<a href="<?php echo esc_url( $wire_item['url'] ); ?>" class="home-3x3-card home-3x3-card-link" aria-label="<?php echo esc_attr( $wire_item['title'] ); ?>">
				<span class="home-3x3-title"><?php echo esc_html( $wire_item['title'] ); ?></span>
				<span class="home-3x3-meta">
					<?php
					printf(
						/* translators: %s: human-readable time difference, e.g. "3 hours" */
						esc_html__( '%s ago', 'extrachill-blog' ),
						esc_html( $wire_item['time_diff'] )
					);
					?>
				</span>
			</a>
				<?php
			endforeach;
		else :
			?>
			<div class="home-3x3-card home-3x3-empty"><?php esc_html_e( 'No dispatches yet.', 'extrachill-blog' ); ?></div>
		<?php endif; ?>
		</div>
	</div>

	<!-- Latest Stories Column -->
	<div class="home-3x3-col">
		<div class="home-3x3-header">
		<span class="home-3x3-label"><?php esc_html_e( 'Latest Stories', 'extrachill-blog' ); ?></span>
		<a class="home-3x3-archive-link button-tertiary button-small" href="<?php echo esc_url( home_url( '/blog/' ) ); ?>"><?php esc_html_e( 'View All', 'extrachill-blog' ); ?></a>
		</div>
		<div class="home-3x3-list">
		<?php
		if ( ! empty( $latest_blog_posts ) ) :
			$story_index = 0;
			foreach ( $latest_blog_posts as $story_post ) :
				$story_permalink = get_permalink( $story_post->ID );
				if ( false === $story_permalink ) {
					$story_permalink = '';
				}
				$story_title = (string) get_the_title( $story_post->ID );
				$story_date  = (string) get_the_date( '', $story_post->ID );
				++$story_index;
				// Desktop: lead thumbnail on story 1 only (keeps columns equal height).
				// Mobile: stories 2+ also get a compact thumbnail.
				$story_has_thumb  = has_post_thumbnail( $story_post->ID );
				$story_compact    = $story_has_thumb && 1 !== $story_index && 'mobile' === $story_device;
				$story_card_class = 'home-3x3-card home-3x3-card-link' . ( $story_compact ? ' home-3x3-card-compact' : '' );
				?>
			<a href="<?php echo esc_url( $story_permalink ); ?>" class="<?php echo esc_attr( $story_card_class ); ?>" aria-label="<?php echo esc_attr( $story_title ); ?>">
				<?php if ( 1 === $story_index && $story_has_thumb ) : ?>
				<span class="home-3x3-thumb"><?php echo get_the_post_thumbnail( $story_post->ID, 'medium' ); ?></span>
				<?php elseif ( $story_compact ) : ?>
				<span class="home-3x3-thumb home-3x3-thumb-compact"><?php echo get_the_post_thumbnail( $story_post->ID, 'thumbnail' ); ?></span>
				<?php endif; ?>
				<span class="home-3x3-title"><?php echo esc_html( $story_title ); ?></span>
				<span class="home-3x3-meta"><?php echo esc_html( $story_date ); ?></span>
			</a>
				<?php
			endforeach;
		else :
			?>
			<div class="home-3x3-card home-3x3-empty"><?php esc_html_e( 'No stories yet.', 'extrachill-blog' ); ?></div>
		<?php endif; ?>
		</div>
	</div>

	<!-- Right Column: Newsletter Subscribe + Live Events by City -->
	<div class="home-3x3-col home-3x3-col-newsletter">
		<div class="home-3x3-stacked-section home-3x3-newsletter-form-section">
			<?php do_action( 'extrachill_render_newsletter_form', 'homepage' ); ?>
		</div>
		<div class="home-3x3-stacked-section">
			<div class="home-3x3-header">
				<span class="home-3x3-label"><?php esc_html_e( 'Top Event Markets', 'extrachill-blog' ); ?></span>
				<a class="home-3x3-archive-link button-tertiary button-small" href="<?php echo esc_url( $events_url ); ?>"><?php esc_html_e( 'View All', 'extrachill-blog' ); ?></a>
			</div>
			<?php if ( ! empty( $location_counts ) ) : ?>
				<div class="taxonomy-badges home-city-badges">
					<?php foreach ( $location_counts as $location ) : ?>
						<?php $palette_class = function_exists( 'extrachill_taxonomy_badge_palette_class' ) ? ' ' . extrachill_taxonomy_badge_palette_class( 'location', $location['slug'] ) : ''; ?>
						<a href="<?php echo esc_url( $location['url'] ); ?>" class="taxonomy-badge location-badge location-<?php echo esc_attr( $location['slug'] . $palette_class ); ?>">
							<?php echo esc_html( $location['name'] ); ?> (<?php echo esc_html( $location['count'] ); ?>)
						</a>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<div class="home-3x3-card home-3x3-empty"><?php esc_html_e( 'Calendar loading — browse all events.', 'extrachill-blog' ); ?></div>
			<?php endif; ?>
		</div>
	</div>
	</div>
</div>
