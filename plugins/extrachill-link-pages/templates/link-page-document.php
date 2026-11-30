<?php
/**
 * Shared public and editor-preview Link Page document.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Variables provided by templates/single-link-page.php and the editor preview renderer.
 *
 * @var array<string, mixed> $data              Link Page persistence payload.
 * @var array<string, mixed> $projection        Prepared public projection.
 * @var int                  $link_page_id      Link Page ID.
 * @var bool                 $is_editor_preview Whether this render is the editor preview.
 */

$data['css_vars'] = array_merge( $data['css_vars'], $projection['css_vars'] );
foreach ( array( '--link-page-title-font-family', '--link-page-body-font-family' ) as $ec_link_page_font_var ) {
	if ( ! empty( $data['css_vars'][ $ec_link_page_font_var ] ) ) {
		$data['css_vars'][ $ec_link_page_font_var ] = ec_link_page_font_stack( $data['css_vars'][ $ec_link_page_font_var ] );
	}
}
unset( $ec_link_page_font_var );
$background_type      = $data['css_vars']['--link-page-background-type'] ?? 'color';
$background_image_url = $data['background_image_url'];
if ( 'image' === $background_type && $background_image_url ) {
	/* The container image layer owns positioning and filters, not the body. */
	$body_style = 'background-color:' . esc_attr( $data['css_vars']['--link-page-background-color'] ) . ';';
} elseif ( 'gradient' === $background_type ) {
	$body_style = 'background:linear-gradient(' . esc_attr( $data['css_vars']['--link-page-background-gradient-direction'] ) . ', ' . esc_attr( ec_link_page_gradient_colors( $data['css_vars'] ) ) . ');background-attachment:fixed;';
} else {
	$body_style = 'background-color:' . esc_attr( $data['css_vars']['--link-page-background-color'] ) . ';';
}
$body_style      = $projection['body_style'] ? $projection['body_style'] : $body_style . 'min-height:100vh;';
$body_attributes = array_merge(
	array(
		'data-extrch-link-page-id'       => (string) $link_page_id,
		'data-extrch-tracking-click-url' => $projection['tracking_url'],
	),
	$projection['body_attributes']
);
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<?php
if ( $is_editor_preview ) {
	ec_render_link_page_preview_head( $data, $projection );
} else {
	ec_render_link_page_public_head( $link_page_id, $data, $projection );
}
?>
</head>
<body class="extrch-link-page" style="<?php echo esc_attr( $body_style ); ?>"
<?php
foreach ( $body_attributes as $attribute => $value ) :
	?>
	<?php echo esc_attr( $attribute ); ?>="<?php echo esc_attr( (string) $value ); ?>"<?php endforeach; ?>>
<?php echo $projection['_rendered_components']['body_start']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
<?php
/**
 * Fires right after the Link Page body opens, for site-level integrations.
 *
 * @param int $link_page_id Link Page ID.
 */
if ( ! $is_editor_preview ) {
	do_action( 'ec_link_page_public_body_open', $link_page_id );
}
?>
<?php require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/link-page.php'; ?>
<?php
if ( ! $is_editor_preview ) {
	wp_print_footer_scripts();
	ec_print_link_page_script_modules();
}
?>
</body>
</html>
