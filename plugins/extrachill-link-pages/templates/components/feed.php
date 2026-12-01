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
			<?php
			$upcoming = 'upcoming' === ( $item['order'] ?? 'newest' );
			$tickets  = $upcoming && ! empty( $item['ticket_url'] ) ? $item['ticket_url'] : '';
			$price    = (string) ( $item['price'] ?? '' );
			$sold_out = false === ( $item['in_stock'] ?? true );
			?>
			<li<?php echo $tickets ? ' class="has-tickets"' : ''; ?>>
				<a class="extrch-link-button-wrapper extrch-link-page-feed-card" href="<?php echo esc_url( $item['url'] ); ?>">
					<?php if ( $item['image'] ) : ?>
						<img class="extrch-link-page-feed-image" src="<?php echo esc_url( $item['image'] ); ?>" alt="" width="60" height="60" loading="lazy" decoding="async">
					<?php endif; ?>
					<span class="extrch-link-page-feed-copy">
						<span class="extrch-link-page-link-text"><?php echo esc_html( $item['title'] ); ?></span>
						<?php if ( $upcoming ) : ?>
							<small class="extrch-link-page-feed-meta">
								<time datetime="<?php echo esc_attr( $item['day'] ); ?>"><?php echo esc_html( gmdate( 'D, M j, Y', (int) strtotime( $item['day'] . ' 00:00:00 UTC' ) ) ); ?></time>
								<?php if ( '' !== (string) $item['excerpt'] ) : ?>
									<span aria-hidden="true"> · </span><span class="extrch-link-page-feed-excerpt"><?php echo esc_html( $item['excerpt'] ); ?></span>
								<?php endif; ?>
							</small>
						<?php elseif ( $item['image'] || $show_sources || '' !== $price ) : ?>
							<small class="extrch-link-page-feed-meta">
								<?php if ( $show_sources ) : ?>
									<span class="extrch-link-page-feed-source"><?php echo esc_html( $item['source'] ); ?></span><span aria-hidden="true"> · </span>
								<?php endif; ?>
								<?php if ( '' !== $price ) : ?>
									<span class="extrch-link-page-feed-price">
										<?php if ( ! empty( $item['regular_price'] ) ) : ?>
											<del><?php echo esc_html( $item['regular_price'] ); ?></del>
											<ins><?php echo esc_html( $price ); ?></ins>
										<?php else : ?>
											<?php echo esc_html( $price ); ?>
										<?php endif; ?>
									</span>
									<?php if ( $sold_out ) : ?>
										<span aria-hidden="true"> · </span><span class="extrch-link-page-feed-stock">Sold out</span>
									<?php endif; ?>
								<?php else : ?>
									<time datetime="<?php echo esc_attr( gmdate( DATE_ATOM, $item['date'] ) ); ?>"><?php echo esc_html( gmdate( 'M j, Y', $item['date'] ) ); ?></time>
								<?php endif; ?>
							</small>
						<?php endif; ?>
					</span>
				</a>
				<?php if ( $tickets ) : ?>
					<a class="extrch-link-button-wrapper extrch-link-page-feed-tickets" href="<?php echo esc_url( $tickets ); ?>" rel="noopener" aria-label="<?php echo esc_attr( 'Tickets: ' . $item['title'] ); ?>">Tickets</a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
</section>
