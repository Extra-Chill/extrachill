<?php
/**
 * Homepage router: what people come for first, then the rest of the network.
 *
 * @package ExtraChillBlog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$home_events_url    = ec_get_site_url( 'events' );
$home_community_url = ec_get_site_url( 'community' );
$home_wire_url      = ec_get_site_url( 'wire' );
$home_shows         = extrachill_blog_get_shows_tonight();
$home_activity      = extrachill_get_community_activity_items( 3 );
$home_stories       = extrachill_blog_get_home_stories();
$home_news          = array_slice( extrachill_blog_get_wire_latest( 4 ), 0, 3 );
$home_more_links    = array(
	array( __( 'Browse artists', 'extrachill-blog' ), ec_get_site_url( 'artist' ) . '/artists', 'artist', 'home-more-artists' ),
	array( __( 'Shop', 'extrachill-blog' ), ec_get_site_url( 'shop' ), 'shop', 'home-more-shop' ),
	array( __( 'Newsletter', 'extrachill-blog' ), ec_get_site_url( 'newsletter' ), 'newsletter', 'home-more-newsletter' ),
	array( __( 'Docs', 'extrachill-blog' ), ec_get_site_url( 'docs' ), 'docs', 'home-more-docs' ),
	array( __( 'About', 'extrachill-blog' ), home_url( '/about/' ), 'main', 'home-more-about' ),
);
?>
<p class="home-intro"><?php esc_html_e( 'Live music calendar, community and free tools for independent music', 'extrachill-blog' ); ?></p>

<div class="home-router">
	<section class="home-card home-shows" aria-labelledby="home-shows">
		<?php
		extrachill_blog_home_card_header(
			array(
				'id'       => 'home-shows',
				'title'    => __( 'Shows tonight', 'extrachill-blog' ),
				'url'      => $home_events_url,
				'more'     => __( 'Find shows near you', 'extrachill-blog' ),
				'more_url' => $home_events_url . '/near-me',
				'site_key' => 'events',
			)
		);
		?>
		<?php foreach ( $home_shows as $home_show ) : ?>
			<?php $home_palette = function_exists( 'extrachill_taxonomy_badge_palette_class' ) ? ' ' . extrachill_taxonomy_badge_palette_class( 'location', $home_show['city_slug'] ) : ''; ?>
			<a <?php extrachill_blog_home_link_attributes( $home_show['url'], 'events', 'home-show', 'home-row home-show' ); ?>>
				<span class="home-row-text">
					<span class="home-row-title"><?php echo esc_html( $home_show['title'] ); ?></span>
					<span class="home-row-meta"><?php echo esc_html( $home_show['time'] . ' · ' . $home_show['venue'] ); ?></span>
				</span>
				<span class="<?php echo esc_attr( 'taxonomy-badge location-badge location-' . $home_show['city_slug'] . $home_palette ); ?>"><?php echo esc_html( $home_show['city'] ); ?></span>
			</a>
		<?php endforeach; ?>
		<?php if ( ! $home_shows ) : ?>
			<p class="home-row home-row-meta"><?php esc_html_e( 'See what’s coming up on the calendar.', 'extrachill-blog' ); ?></p>
		<?php endif; ?>
	</section>

	<section class="home-card home-community" aria-labelledby="home-community">
		<?php
		extrachill_blog_home_card_header(
			array(
				'id'       => 'home-community',
				'title'    => __( 'Community', 'extrachill-blog' ),
				'url'      => $home_community_url,
				'more'     => __( 'Join the conversation', 'extrachill-blog' ),
				'more_url' => $home_community_url . '/recent',
				'site_key' => 'community',
			)
		);
		?>
		<?php foreach ( $home_activity as $home_item ) : ?>
			<a <?php extrachill_blog_home_link_attributes( $home_item['topic_url'], $home_item['site_key'], 'home-community-post', 'home-row' ); ?>>
				<span class="home-row-title"><?php echo esc_html( $home_item['topic_title'] ); ?></span>
				<span class="home-row-meta"><?php echo esc_html( $home_item['username'] . ' · ' . $home_item['type'] ); ?></span>
			</a>
		<?php endforeach; ?>
		<?php if ( ! $home_activity ) : ?>
			<p class="home-row home-row-meta"><?php esc_html_e( 'Talk music with fans and artists.', 'extrachill-blog' ); ?></p>
		<?php endif; ?>
	</section>

	<?php if ( $home_stories ) : ?>
		<section class="home-card home-stories" aria-labelledby="home-stories">
			<?php
			extrachill_blog_home_card_header(
				array(
					'id'       => 'home-stories',
					'title'    => __( 'Stories', 'extrachill-blog' ),
					'url'      => home_url( '/blog/' ),
					'more'     => __( 'All stories', 'extrachill-blog' ),
					'more_url' => home_url( '/blog/' ),
					'site_key' => 'main',
				)
			);
			?>
			<div class="home-stories-grid">
				<?php foreach ( $home_stories as $home_index => $home_story ) : ?>
					<a <?php extrachill_blog_home_link_attributes( get_permalink( $home_story ), 'main', 'home-story', 'home-story' ); ?>>
						<?php
						echo get_the_post_thumbnail(
							$home_story,
							'medium_large',
							array(
								'alt'   => '',
								'sizes' => $home_index ? '(max-width: 767px) 96px, 400px' : '(max-width: 767px) 100vw, 400px',
							)
						);
						?>
						<span class="home-row-text">
							<span class="home-row-title"><?php echo esc_html( html_entity_decode( get_the_title( $home_story ), ENT_QUOTES, 'UTF-8' ) ); ?></span>
							<span class="home-row-meta"><?php echo esc_html( (string) get_the_date( '', $home_story ) ); ?></span>
						</span>
					</a>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endif; ?>

	<section class="home-card home-tools" aria-labelledby="home-tools">
		<header class="home-card-header"><h2 id="home-tools"><?php esc_html_e( 'Free tools', 'extrachill-blog' ); ?></h2></header>
		<?php foreach ( extrachill_blog_get_home_tools() as $home_tool ) : ?>
			<a <?php extrachill_blog_home_link_attributes( $home_tool['url'], $home_tool['site_key'], $home_tool['track'], 'home-row' ); ?>>
				<span class="home-row-title"><?php echo esc_html( $home_tool['title'] ); ?> <span aria-hidden="true">→</span></span>
				<span class="home-row-meta"><?php echo esc_html( $home_tool['text'] ); ?></span>
			</a>
		<?php endforeach; ?>
	</section>

	<section class="home-card home-news" aria-labelledby="home-news">
		<?php
		extrachill_blog_home_card_header(
			array(
				'id'       => 'home-news',
				'title'    => __( 'News', 'extrachill-blog' ),
				'url'      => $home_wire_url,
				'more'     => __( 'All news', 'extrachill-blog' ),
				'more_url' => $home_wire_url,
				'site_key' => 'wire',
			)
		);
		?>
		<?php foreach ( $home_news as $home_item ) : ?>
			<a <?php extrachill_blog_home_link_attributes( $home_item['url'], 'wire', 'home-news-story', 'home-row' ); ?>>
				<span class="home-row-title"><?php echo esc_html( $home_item['title'] ); ?></span>
				<?php /* translators: %s: human-readable time difference, e.g. "3 hours". */ ?>
				<span class="home-row-meta"><?php echo esc_html( sprintf( __( '%s ago', 'extrachill-blog' ), $home_item['time_diff'] ) ); ?></span>
			</a>
		<?php endforeach; ?>
		<?php if ( ! $home_news ) : ?>
			<p class="home-row home-row-meta"><?php esc_html_e( 'Festival and music news, updated daily.', 'extrachill-blog' ); ?></p>
		<?php endif; ?>
	</section>
</div>

<nav class="home-more" aria-label="<?php esc_attr_e( 'More from Extra Chill', 'extrachill-blog' ); ?>">
	<?php foreach ( $home_more_links as list( $home_label, $home_url, $home_site_key, $home_track ) ) : ?>
		<a <?php extrachill_blog_home_link_attributes( $home_url, $home_site_key, $home_track ); ?>><?php echo esc_html( $home_label ); ?></a>
	<?php endforeach; ?>
</nav>
