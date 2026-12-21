<?php
/**
 * My Account Page Template
 *
 * The [woocommerce_my_account] shortcode renders login, the account dashboard,
 * and account endpoints such as Tickets.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

get_header();
if ( function_exists( 'extrachill_breadcrumbs' ) ) {
	extrachill_breadcrumbs();
}
?>

<div class="woocommerce">
	<?php
	while ( have_posts() ) :
		the_post();
		the_content();
	endwhile;
	?>
</div>

<?php
get_footer();
