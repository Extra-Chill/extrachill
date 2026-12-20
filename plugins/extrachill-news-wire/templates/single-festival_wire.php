<?php
/**
 * The template for displaying all single Festival Wire posts.
 *
 * @link https://developer.wordpress.org/themes/basics/template-hierarchy/#single-post
 *
 * @package ExtraChillNewsWire
 * @since 0.1.0
 */

get_header(); ?>

<?php do_action( 'extrachill_before_body_content' ); ?>

	<div class="content-column">

		<?php
		// Display breadcrumbs using theme function
		if ( function_exists( 'extrachill_breadcrumbs' ) ) {
			extrachill_breadcrumbs();
		}

		while ( have_posts() ) :
			the_post();
			?>
	
<article id="post-<?php the_ID(); ?>" <?php post_class( array( 'single-post-card', 'ec-mobile-full-width-panel', 'festival-wire-single-post', 'single-post' ) ); ?>>
			<?php do_action('extrachill_before_post_content'); ?>
				<header class="ec-edge-gutter">
					<?php do_action( 'extrachill_above_post_title' ); ?>
					<?php the_title( '<h1>', '</h1>' ); ?>
				</header>
				<?php
				if ( function_exists( 'extrachill_entry_meta' ) ) {
					extrachill_entry_meta();
				}
				?>

				<?php
				// Display featured image
				if ( has_post_thumbnail() ) {
					?>
					<figure class="wp-block-image size-large festival-wire-featured-image">
						<?php the_post_thumbnail( 'large' ); ?>
						<?php
						// Display image caption if available
						$thumbnail_id      = (int) get_post_thumbnail_id();
						$thumbnail_caption = wp_get_attachment_caption( $thumbnail_id );
						if ( ! empty($thumbnail_caption) ) {
							echo '<figcaption class="wp-element-caption">' . wp_kses_post($thumbnail_caption) . '</figcaption>';
						}
						?>
					</figure>
				<?php } ?>

				<div class="entry-content ec-edge-gutter">
					<?php
					the_content();

					wp_link_pages( array(
						'before' => '<div class="page-links">' . esc_html__( 'Pages:', 'extrachill' ),
						'after'  => '</div>',
					) );
					?>
				</div><!-- .entry-content -->

				<?php ec_news_wire_render_credit( (int) get_the_ID() ); ?>

			<?php do_action('extrachill_after_post_content'); ?>
			</article><!-- #post-<?php the_ID(); ?> -->

	<?php endwhile; // End of the loop. ?>

<aside>
	<?php
	// Related festival wire posts (Cached)
			$current_post_id   = (int) get_the_ID();
			$current_festivals = get_the_terms($current_post_id, 'festival');

	if ( ! empty($current_festivals) && ! is_wp_error($current_festivals) ) {
		$festival_term_id = $current_festivals[0]->term_id;
		$festival_name    = $current_festivals[0]->name;

		// Get related posts directly
		$related_posts = get_posts(array(
			'post_type'    => ec_news_wire_post_types(),
			'numberposts'  => 6,
			'post__not_in' => array( $current_post_id ),
			'tax_query'    => array(
				array(
					'taxonomy' => 'festival',
					'field'    => 'term_id',
					'terms'    => $festival_term_id,
				),
			),
		));

		if ( ! empty($related_posts) ) {
			echo '<div class="related-tax-section related-festival-wire">';
			/* translators: %s: festival name. */
			echo '<h3 class="related-tax-header">' . sprintf(esc_html__('Related %s News', 'extrachill'), esc_html($festival_name)) . '</h3>';
			echo '<div class="related-tax-grid festival-wire-grid">';

			// Set up global post data for template parts
			global $post;
			foreach ( $related_posts as $related_post ) {
				$post = $related_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional loop swap so the shared content card reads the related post via template tags; restored by wp_reset_postdata().
				setup_postdata($post);

				$related_post_id = get_the_ID();
				// Collect related post IDs for sidebar exclusion
				if ( ! isset($GLOBALS['displayed_posts']) || ! is_array($GLOBALS['displayed_posts']) ) {
					$GLOBALS['displayed_posts'] = array();
				}
				if ( ! in_array($related_post_id, $GLOBALS['displayed_posts'], true) ) {
					$GLOBALS['displayed_posts'][] = $related_post_id;
				}

				// Use plugin's content card
				require __DIR__ . '/content-card.php';
			}

			echo '</div>'; // .festival-wire-grid
			echo '</div>'; // .related-festival-wire

			wp_reset_postdata();
		}
	}
	?>
</aside>


		<!-- Back to Archive Button -->
		<div class="festival-wire-back-button-container">
			<a href="<?php echo esc_url( ec_news_wire_archive_url() ); ?>" class="button-tertiary button-medium">Back to Festival Wire</a>
		</div>

	</div><!-- .content-column -->

<?php get_sidebar(); ?>

<?php do_action( 'extrachill_after_body_content' ); ?>

<?php get_footer(); ?>