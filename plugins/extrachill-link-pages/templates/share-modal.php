<?php
/**
 * Public share modal.
 *
 * The dialog is a theme `extrachill/ui` modal; the share links, copy and
 * native share come from the `extrachill-link-pages` store, which reads the
 * opening trigger's payload (`url`, `title`).
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

ec_link_page_enqueue_public_store();

ob_start();
?>
<div class="ec-action-row" data-wp-interactive="extrachill-link-pages">
	<img data-share-image width="48" alt="" hidden data-wp-bind--src="state.shareImage" data-wp-bind--hidden="state.shareImageHidden" />
	<h2 id="extrch-share-modal-title" data-wp-text="state.shareTitle"></h2>
</div>
<?php
$ec_share_header = (string) ob_get_clean();
ob_start();
?>
<div data-wp-interactive="extrachill-link-pages" data-wp-watch="callbacks.resetShare">
	<p data-share-url data-wp-text="state.shareDisplayUrl"></p>
	<div class="ec-action-row">
		<span data-share-native hidden data-wp-bind--hidden="state.nativeShareHidden"><button type="button" class="ec-tabs__tab" data-wp-on--click="actions.nativeShare"><?php esc_html_e( 'Share', 'extrachill-link-pages' ); ?></button></span>
		<div data-share-fallback data-wp-bind--hidden="state.fallbackShareHidden">
			<div class="ec-action-row">
				<a class="ec-tabs__tab" data-share-option="facebook" href="#" target="_blank" rel="ugc noopener" data-wp-bind--href="state.facebookUrl" data-wp-on--click="actions.trackShareOption">Facebook</a>
				<a class="ec-tabs__tab" data-share-option="twitter" href="#" target="_blank" rel="ugc noopener" data-wp-bind--href="state.twitterUrl" data-wp-on--click="actions.trackShareOption">X</a>
				<a class="ec-tabs__tab" data-share-option="linkedin" href="#" target="_blank" rel="ugc noopener" data-wp-bind--href="state.linkedinUrl" data-wp-on--click="actions.trackShareOption">LinkedIn</a>
				<a class="ec-tabs__tab" data-share-option="email" href="#" data-wp-bind--href="state.emailUrl" data-wp-on--click="actions.trackShareOption"><?php esc_html_e( 'Email', 'extrachill-link-pages' ); ?></a>
			</div>
		</div>
		<button type="button" class="ec-tabs__tab" data-share-copy data-wp-on--click="actions.copyLink" data-wp-text="state.copyText"><?php esc_html_e( 'Copy Link', 'extrachill-link-pages' ); ?></button>
	</div>
</div>
<?php
$ec_share_body = (string) ob_get_clean();

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The renderer escapes its attributes; header and body are escaped above.
echo ec_link_page_modal(
	array(
		'id'          => 'extrch-share-modal',
		'labelledby'  => 'extrch-share-modal-title',
		'header'      => $ec_share_header,
		'content'     => $ec_share_body,
		'close_label' => __( 'Close share modal', 'extrachill-link-pages' ),
	)
);
unset( $ec_share_header, $ec_share_body );
