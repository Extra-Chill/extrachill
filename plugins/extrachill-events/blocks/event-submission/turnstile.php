<?php
/**
 * Shared guest security challenge for event submissions and corrections.
 *
 * @var bool $is_member          Members submit with their REST nonce instead.
 * @var bool $has_email_fallback Whether this form offers the email link.
 */

defined( 'ABSPATH' ) || exit;

if ( $is_member ) {
	return;
}
?>
<div class="ec-event-submission__turnstile">
	<?php
	// The block renders this widget itself to bind callbacks to this form.
	$turnstile_widget = ec_render_turnstile_widget(
		array(
			'class'                   => '',
			'data-ec-event-turnstile' => '1',
			'data-appearance'         => 'always',
		)
	);
	if ( '' !== $turnstile_widget ) {
		echo wp_kses_post( $turnstile_widget );
	} else {
		esc_html_e( 'Security challenge unavailable. Please contact support.', 'extrachill-events' );
		if ( $has_email_fallback ) {
			echo ' ';
			esc_html_e( 'You can also press Send Submission to get an email link to finish.', 'extrachill-events' );
		}
	}
	?>
</div>
