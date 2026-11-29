<?php
/**
 * Generic Link Page body.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Variables provided by templates/single-link-page.php.
 *
 * @var array<string, mixed> $data         Link Page persistence payload.
 * @var array<string, mixed> $projection   Prepared public projection.
 * @var int                  $link_page_id Link Page ID.
 */

$active_route_tab = ec_link_page_active_route_tab( $link_page_id );
$shape            = in_array( $data['settings']['profile_image_shape'], array( 'circle', 'rectangle', 'square' ), true ) ? $data['settings']['profile_image_shape'] : 'square';
$wrapper_class    = 'extrch-link-page-content-wrapper' . ( empty( $data['settings']['overlay_enabled'] ) ? ' no-overlay' : '' );
$image_style      = ! empty( $data['background_image_url'] ) ? '--link-page-background-image-url:url("' . esc_url( $data['background_image_url'] ) . '");' : '';
?>
<div class="extrch-link-page-container" data-button-fill="<?php echo esc_attr( $data['css_vars']['--link-page-button-fill'] ?? 'solid' ); ?>" data-button-shadow="<?php echo esc_attr( $data['css_vars']['--link-page-button-shadow'] ?? 'none' ); ?>" data-bg-type="<?php echo esc_attr( $data['css_vars']['--link-page-background-type'] ?? 'color' ); ?>" style="<?php echo esc_attr( $image_style ); ?>">
	<div class="<?php echo esc_attr( $wrapper_class ); ?>" style="flex-grow:1;">
		<?php echo $projection['_rendered_components']['before_header']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
		<div class="extrch-link-page-header-content">
			<?php echo $projection['_rendered_components']['header_actions']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
			<button class="extrch-share-trigger extrch-share-page-trigger" aria-label="Share this page" data-share-type="page" data-share-url="<?php echo esc_url( untrailingslashit( $active_route_tab ? ec_get_link_page_tab_url( $link_page_id, $active_route_tab ) : ec_get_link_page_public_url( $link_page_id ) ) ); ?>" data-share-title="<?php echo esc_attr( $projection['display_title'] ); ?>"><i class="fas fa-ellipsis-h"></i></button>
			<?php
			if ( $projection['profile_img_url'] ) :
				?>
				<div class="extrch-link-page-profile-img shape-<?php echo esc_attr( $shape ); ?>"><img src="<?php echo esc_url( $projection['profile_img_url'] ); ?>" alt="<?php echo esc_attr( $projection['display_title'] ); ?>"></div><?php endif; ?>
			<h1 class="extrch-link-page-title"><?php echo esc_html( $projection['display_title'] ); ?></h1>
			<?php
			if ( '' !== $data['bio'] ) :
				?>
				<div class="extrch-link-page-bio"><?php echo esc_html( $data['bio'] ); ?></div><?php endif; ?>
		</div>
		<?php echo $projection['_rendered_components']['after_header']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
		<?php
		echo $projection['_rendered_social_above']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output.
		$page_tabs  = ec_read_link_page_tabs( $link_page_id );
		$active_tab = $active_route_tab ?? ( $page_tabs[0] ?? null );
		$active_id  = $active_tab['id'] ?? null;
		ec_render_link_page_tabs( $link_page_id, $page_tabs, $active_id );
		$featured_seen   = false;
		$active_sections = ec_link_page_tab_sections( $data['link_sections'], $page_tabs, $active_id );
		if ( $page_tabs ) {
			echo '<div class="extrch-link-page-tab-content">';
		}
		foreach ( $active_sections as $section ) {
			if ( $active_tab && 1 === count( $active_sections ) && 0 === strcasecmp( $section['section_title'] ?? '', $active_tab['label'] ) ) {
				unset( $section['section_title'] );
			}
			echo ec_render_link_page_section_with_featured( $section, $link_page_id, ! empty( $data['settings']['youtube_embed_enabled'] ), $featured_seen ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by renderer.
		}
		if ( $page_tabs ) {
			echo '</div>';
		}
		echo $projection['_rendered_components']['after_links']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output.
		echo $projection['_rendered_social_below']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output.
		?>
		<?php
		/**
		 * Footer credit HTML for the host site. Default empty.
		 *
		 * @param string $html         Footer HTML (passed through wp_kses_post()).
		 * @param int    $link_page_id Link Page ID.
		 */
		$ec_link_page_footer = (string) apply_filters( 'ec_link_page_footer_html', '', $link_page_id );
		if ( '' !== $ec_link_page_footer ) :
			?>
		<div class="extrch-link-page-powered" style="margin-top:auto; padding-top:1em; padding-bottom:1em;"><?php echo wp_kses_post( $ec_link_page_footer ); ?></div>
			<?php
		endif;
		unset( $ec_link_page_footer );
		?>
		<?php echo $projection['_rendered_components']['footer']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
	</div>
	<?php require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/share-modal.php'; ?>
</div>
