<?php
/**
 * Public share modal.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="extrch-share-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-share-modal-title" hidden>
	<div class="ec-modal__backdrop" aria-hidden="true"></div>
	<div class="ec-modal__content">
		<div class="ec-modal__header">
			<div class="ec-action-row">
				<img data-share-image width="48" alt="" hidden />
				<h2 id="extrch-share-modal-title"></h2>
			</div>
			<button type="button" data-modal-close aria-label="<?php esc_attr_e( 'Close share modal', 'extrachill-artist-platform' ); ?>">&times;</button>
		</div>
		<div class="ec-modal__body">
			<p data-share-url></p>
			<div class="ec-action-row">
				<span data-share-native hidden><button type="button" class="ec-tabs__tab"><?php esc_html_e( 'Share', 'extrachill-artist-platform' ); ?></button></span>
				<div data-share-fallback>
					<div class="ec-action-row">
						<a class="ec-tabs__tab" data-share-option="facebook" href="#" target="_blank" rel="ugc noopener">Facebook</a>
						<a class="ec-tabs__tab" data-share-option="twitter" href="#" target="_blank" rel="ugc noopener">X</a>
						<a class="ec-tabs__tab" data-share-option="linkedin" href="#" target="_blank" rel="ugc noopener">LinkedIn</a>
						<a class="ec-tabs__tab" data-share-option="email" href="#"><?php esc_html_e( 'Email', 'extrachill-artist-platform' ); ?></a>
					</div>
				</div>
				<button type="button" class="ec-tabs__tab" data-share-copy><?php esc_html_e( 'Copy Link', 'extrachill-artist-platform' ); ?></button>
			</div>
		</div>
	</div>
</div>
