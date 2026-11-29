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
 * @var array[]   $items   Merged feed items.
 * @var bool|null $pending Whether external feeds are pending ingestion.
 */
$items   = isset( $items ) && is_array( $items ) ? $items : array();
$pending = $pending ?? false;
?>
<section class="extrch-link-page-feed">
	<?php if ( ! empty( $section['section_title'] ) ) : ?>
		<h2 class="extrch-link-page-section-title"><?php echo esc_html( $section['section_title'] ); ?></h2>
	<?php endif; ?>
	<?php if ( $items ) : ?>
		<ol>
		<?php foreach ( $items as $item ) : ?>
			<li>
				<a href="<?php echo esc_url( $item['url'] ); ?>">
					<?php if ( $item['image'] ) : ?>
						<img src="<?php echo esc_url( $item['image'] ); ?>" alt="" loading="lazy">
					<?php endif; ?>
					<?php echo esc_html( $item['title'] ); ?>
				</a>
				<small><?php echo esc_html( $item['source'] ); ?> · <time datetime="<?php echo esc_attr( gmdate( DATE_ATOM, $item['date'] ) ); ?>"><?php echo esc_html( gmdate( 'M j, Y', $item['date'] ) ); ?></time></small>
				<?php if ( $item['excerpt'] ) : ?>
					<p><?php echo esc_html( $item['excerpt'] ); ?></p>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
		</ol>
	<?php endif; ?>
	<?php if ( $pending ) : ?>
		<p><?php esc_html_e( 'External feeds are pending ingestion.', 'extrachill-link-pages' ); ?></p>
	<?php elseif ( ! $items ) : ?>
		<p><?php esc_html_e( 'No feed items yet.', 'extrachill-link-pages' ); ?></p>
	<?php endif; ?>
</section>
