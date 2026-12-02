<?php
/**
 * Private Link Page analytics shell.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

$ec_link_page_id    = ec_link_page_tool_id();
$ec_link_page_login = ! is_user_logged_in() ? ec_link_page_tool_login_url() : '';
$ec_link_page_mount = $ec_link_page_login ? '' : apply_filters( 'ec_link_page_analytics_mount', '', $ec_link_page_id );
get_header();
?>
<main class="ec-link-page-analytics-shell">
	<?php if ( $ec_link_page_login ) : ?>
		<p><a href="<?php echo esc_url( $ec_link_page_login ); ?>">Sign in to view analytics</a></p>
	<?php else : ?>
		<a href="<?php echo esc_url( ec_get_link_page_tool_url( $ec_link_page_id, 'edit' ) ); ?>">Edit Link Page</a>
		<?php if ( $ec_link_page_mount ) : ?>
			<div id="<?php echo esc_attr( $ec_link_page_mount ); ?>"></div>
		<?php else : ?>
			<p>Link Page analytics are unavailable right now.</p>
		<?php endif; ?>
	<?php endif; ?>
</main>
<?php
get_footer();
