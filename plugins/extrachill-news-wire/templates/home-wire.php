<?php
/**
 * Wire hub homepage content.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( function_exists( 'extrachill_breadcrumbs' ) ) {
	extrachill_breadcrumbs();
}

$news_wire_archive_url = get_post_type_archive_link( EC_NEWS_WIRE_POST_TYPE );

$latest_posts = get_posts(
	array(
		'post_type'      => ec_news_wire_post_types(),
		'posts_per_page' => 10,
		'post_status'    => 'publish',
		'orderby'        => 'date',
		'order'          => 'DESC',
	)
);
?>

<div class="news-wire-page">
	<div class="ec-edge-gutter">
		<header class="page-header">
			<h1 class="page-title">Extra Chill News Wire</h1>
			<div class="archive-description">Automated news feeds across the Extra Chill network.</div>
		</header>
	</div>

	<section class="ec-wire-hub-card">
		<h2>News Wire</h2>
		<p>Music news covering festivals, releases, tours, the industry, and local scenes.</p>

		<?php if ( $news_wire_archive_url ) : ?>
			<p><a class="button-primary button-medium" href="<?php echo esc_url( $news_wire_archive_url ); ?>">View all News Wire</a></p>
		<?php endif; ?>

		<div class="news-wire-grid-container">
			<div class="news-wire-grid">
				<?php
				global $post;
				foreach ( $latest_posts as $post ) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional loop swap so the shared content card reads each post via template tags; restored by wp_reset_postdata().
					setup_postdata( $post );
					require __DIR__ . '/content-card.php';
				}
				wp_reset_postdata();
				?>
			</div>
		</div>
	</section>
</div>
