<?php
/**
 * Link Page subscribe modal.
 *
 * Expects $heading, $description, $url, $link_page_id.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Variables provided by ec_render_link_page_subscribe_component().
 *
 * @var string $heading      Form heading.
 * @var string $description  Form description.
 * @var string $url          Subscribe API URL.
 * @var int    $link_page_id Link Page ID.
 */
?>
<div id="extrch-subscribe-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-subscribe-modal-title" hidden>
	<div class="ec-modal__backdrop" aria-hidden="true"></div>
	<div class="ec-modal__content" data-bg-type="color">
		<div class="ec-modal__header">
			<h2 id="extrch-subscribe-modal-title"><?php echo esc_html( $heading ); ?></h2>
			<button type="button" data-modal-close aria-label="<?php esc_attr_e( 'Close subscribe dialog', 'extrachill-link-pages' ); ?>">&times;</button>
		</div>
		<div class="ec-modal__body">
			<p id="extrch-subscribe-modal-description"><?php echo esc_html( $description ); ?></p>
			<form id="extrch-subscribe-form-modal" data-subscribe-form data-subscribe-api-url="<?php echo esc_url( $url ); ?>" aria-describedby="extrch-subscribe-modal-description">
				<div class="ec-field-group">
					<div class="ec-field-group__control">
						<input type="email" name="subscriber_email" id="subscriber_email_modal" placeholder="<?php esc_attr_e( 'Your email address', 'extrachill-link-pages' ); ?>" required aria-label="<?php esc_attr_e( 'Email Address', 'extrachill-link-pages' ); ?>" autocomplete="email">
					</div>
				</div>
				<button type="submit" class="ec-tabs__tab"><?php esc_html_e( 'Subscribe', 'extrachill-link-pages' ); ?></button>
				<div class="ec-inline-status" data-subscribe-message role="status"></div>
			</form>
		</div>
	</div>
</div>
