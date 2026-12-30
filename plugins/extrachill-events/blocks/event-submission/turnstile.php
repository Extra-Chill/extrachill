<?php
/** Shared security challenge for event submissions and corrections. */

defined( 'ABSPATH' ) || exit;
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
	}
	?>
</div>
