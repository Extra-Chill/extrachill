<?php
/**
 * Link Page subscribe modal.
 *
 * Expects $heading, $description, $url, $link_page_id. The dialog is a theme
 * `extrachill/ui` modal; the form posts through the `extrachill-link-pages`
 * store and resets when the dialog closes.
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

ec_link_page_enqueue_public_store();

ob_start();
?>
<p id="extrch-subscribe-modal-description"><?php echo esc_html( $description ); ?></p>
<form id="extrch-subscribe-form-modal" data-subscribe-form data-subscribe-api-url="<?php echo esc_url( $url ); ?>" aria-describedby="extrch-subscribe-modal-description" data-wp-interactive="extrachill-link-pages" data-wp-on--submit="actions.submitSubscribe" data-wp-watch="callbacks.resetSubscribeOnClose">
	<div class="ec-field-group">
		<div class="ec-field-group__control">
			<input type="email" name="subscriber_email" id="subscriber_email_modal" placeholder="<?php esc_attr_e( 'Your email address', 'extrachill-link-pages' ); ?>" required aria-label="<?php esc_attr_e( 'Email Address', 'extrachill-link-pages' ); ?>" autocomplete="email">
		</div>
	</div>
	<button type="submit" class="ec-tabs__tab"><?php esc_html_e( 'Subscribe', 'extrachill-link-pages' ); ?></button>
	<div class="ec-inline-status" data-subscribe-message role="status"></div>
</form>
<?php
$ec_subscribe_body = (string) ob_get_clean();

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The renderer escapes its attributes; the header and body are escaped here.
echo ec_link_page_modal(
	array(
		'id'                 => 'extrch-subscribe-modal',
		'labelledby'         => 'extrch-subscribe-modal-title',
		'header'             => '<h2 id="extrch-subscribe-modal-title">' . esc_html( $heading ) . '</h2>',
		'content'            => $ec_subscribe_body,
		'close_label'        => __( 'Close subscribe dialog', 'extrachill-link-pages' ),
		'initial_focus'      => 'input[type="email"]',
		'content_attributes' => array( 'data-bg-type' => 'color' ),
	)
);
unset( $ec_subscribe_body );
