<?php
/**
 * Dated feed items for one Link Page section.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Template variables provided by ec_render_link_page_feed().
 *
 * @var array[] $items        Merged feed items.
 * @var bool    $show_sources Whether the visible items span multiple sources.
 */
?>
<section class="extrch-link-page-feed">
	<?php if ( ! empty( $section['section_title'] ) ) : ?>
		<h2 class="extrch-link-page-section-title"><?php echo esc_html( $section['section_title'] ); ?></h2>
	<?php endif; ?>
	<ol class="extrch-link-page-feed-list" role="list">
		<?php foreach ( $items as $item ) : ?>
			<li>
				<a class="extrch-link-button-wrapper extrch-link-page-feed-card" href="<?php echo esc_url( $item['url'] ); ?>">
					<?php if ( $item['image'] ) : ?>
						<img class="extrch-link-page-feed-image" src="<?php echo esc_url( $item['image'] ); ?>" alt="" width="60" height="60" loading="lazy" decoding="async">
					<?php endif; ?>
					<span class="extrch-link-page-feed-copy">
						<span class="extrch-link-page-link-text"><?php echo esc_html( $item['title'] ); ?></span>
						<?php if ( $item['image'] || $show_sources ) : ?>
							<small class="extrch-link-page-feed-meta">
								<?php if ( $show_sources ) : ?>
									<span class="extrch-link-page-feed-source"><?php echo esc_html( $item['source'] ); ?></span><span aria-hidden="true"> · </span>
								<?php endif; ?>
								<time datetime="<?php echo esc_attr( gmdate( DATE_ATOM, $item['date'] ) ); ?>"><?php echo esc_html( gmdate( 'M j, Y', $item['date'] ) ); ?></time>
							</small>
						<?php endif; ?>
					</span>
				</a>
			</li>
		<?php endforeach; ?>
	</ol>
</section>
