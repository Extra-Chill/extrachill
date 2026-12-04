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
$page_tabs        = ec_read_link_page_tabs( $link_page_id );
// Tabs with only empty managed sections stay out of the bar; the first tab
// still collects unassigned sections, so section projection uses all tabs.
$visible_tabs   = ec_link_page_visible_tabs( $link_page_id, $page_tabs, $data['link_sections'] );
$active_tab     = $active_route_tab ?? ec_link_page_default_tab( $link_page_id, $visible_tabs );
$share_page_url = $active_tab ? ec_get_link_page_tab_url( $link_page_id, $active_tab, $visible_tabs ) : ec_get_link_page_public_url( $link_page_id );
// The page URL changes with the tab, so it is store state (re-read from each
// tab document the router loads), not part of the trigger payload. `tabView`
// names the tab this document's URL routes to (null at the page URL); the
// store records one tab view per document that has one.
if ( function_exists( 'wp_interactivity_state' ) ) {
	wp_interactivity_state(
		'extrachill-link-pages',
		array(
			'pageShareUrl' => esc_url_raw( untrailingslashit( $share_page_url ) ),
			'tabView'      => $active_route_tab ? array(
				'id'   => (string) $active_route_tab['id'],
				'slug' => (string) $active_route_tab['slug'],
			) : null,
		)
	);
}
// Opens the shared share dialog for this page.
$ec_page_share_trigger = ec_link_page_modal_trigger_attributes(
	'extrch-share-modal',
	array( 'title' => (string) $projection['display_title'] )
);
?>
<div class="extrch-link-page-container" data-button-fill="<?php echo esc_attr( $data['css_vars']['--link-page-button-fill'] ?? 'solid' ); ?>" data-button-shadow="<?php echo esc_attr( $data['css_vars']['--link-page-button-shadow'] ?? 'none' ); ?>" data-bg-type="<?php echo esc_attr( $data['css_vars']['--link-page-background-type'] ?? 'color' ); ?>" style="<?php echo esc_attr( $image_style ); ?>">
	<div class="<?php echo esc_attr( $wrapper_class ); ?>" style="flex-grow:1;">
		<?php echo $projection['_rendered_components']['before_header']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
		<div class="extrch-link-page-header-content">
			<?php echo $projection['_rendered_components']['header_actions']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated provider output. ?>
			<button type="button" class="extrch-share-trigger extrch-share-page-trigger" aria-label="Share this page" data-share-type="page" <?php echo $ec_page_share_trigger; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped attribute string. ?>><i class="fas fa-ellipsis-h"></i></button>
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
		$active_id = $active_tab['id'] ?? null;
		if ( $page_tabs ) {
			// Router region: tab navigation swaps it through the Interactivity
			// router, which hydrates the new markup (share triggers included).
			echo '<div class="extrch-link-page-tabs-region" data-wp-interactive="extrachill-link-pages" data-wp-router-region="extrch-link-page-tabs">';
		}
		ec_render_link_page_tabs( $link_page_id, $visible_tabs, $active_id );
		$featured_seen   = false;
		$active_sections = ec_link_page_tab_sections( $data['link_sections'], $page_tabs, $active_id );
		if ( $page_tabs ) {
			// Keyed per tab so a swap mounts fresh elements and contexts
			// instead of patching the previous tab's triggers.
			echo '<div class="extrch-link-page-tab-content" data-wp-key="' . esc_attr( 'tab-' . $active_id ) . '" data-wp-bind--aria-busy="state.tabBusy">';
		}
		foreach ( $active_sections as $section ) {
			if ( $active_tab && 1 === count( $active_sections ) && 0 === strcasecmp( $section['section_title'] ?? '', $active_tab['label'] ) ) {
				unset( $section['section_title'] );
			}
			echo ec_render_link_page_section_with_featured( $section, $link_page_id, ! empty( $data['settings']['youtube_embed_enabled'] ), $featured_seen ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by renderer.
		}
		if ( $page_tabs ) {
			echo '</div></div>';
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
