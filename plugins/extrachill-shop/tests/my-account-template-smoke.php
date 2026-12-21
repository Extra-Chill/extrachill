<?php
/**
 * Exercise My Account routing and rendering without a WordPress install.
 *
 * @package ExtraChillShop
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- WordPress template stubs.
function get_header() {
	echo '<header></header>';
}
function extrachill_breadcrumbs() {
	echo '<nav></nav>';
}
function have_posts() {
	return empty( $GLOBALS['test_account_post_rendered'] );
}
function the_post() {
	$GLOBALS['test_account_post_rendered'] = true;
}
function the_content() {
	echo '<main>My Account content</main>';
}
function get_footer() {
	echo '<footer></footer>';
}
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__ ) . '/inc/core/woocommerce-templates.php';

$GLOBALS['test_is_account_page'] = true;
$template                        = apply_filters( 'template_include', '/theme/index.php' );
if ( EXTRACHILL_SHOP_PLUGIN_DIR . 'woocommerce/myaccount.php' !== $template ) {
	throw new RuntimeException( 'My Account did not select the shop template.' );
}

ob_start();
require $template;
$html = (string) ob_get_clean();

if ( 1 !== preg_match( '~^<header></header>\s*<nav></nav>\s*<div class="woocommerce">\s*<main>My Account content</main>\s*</div>\s*<footer></footer>\s*$~', $html ) ) {
	throw new RuntimeException( 'My Account did not render the page content in the WooCommerce wrapper between the theme header, breadcrumbs, and footer.' );
}

echo "My Account template smoke passed.\n";
