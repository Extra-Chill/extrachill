<?php
/**
 * Check ticket name admission with plain PHP, before checkout side effects.
 *
 * @package ExtraChillShop
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once __DIR__ . '/fixtures/class-wp-error.php';
require_once __DIR__ . '/fixtures/ticket-test-functions.php';
require_once dirname( __DIR__ ) . '/inc/stripe/tickets.php';

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/** Stub sanitization for names that contain no markup or whitespace. */
	function sanitize_text_field( $value ) {
		return trim( $value );
	}
}

$overlong_names = array(
	'150 ASCII characters' => str_repeat( 'A', 150 ),
	'34 CJK characters'    => str_repeat( '山', 34 ),
);
foreach ( $overlong_names as $label => $name ) {
	$result = extrachill_shop_start_ticket_checkout(
		array(
			'event'          => 123,
			'quantity'       => 1,
			'name'           => $name,
			'email'          => 'buyer@example.com',
			'terms_accepted' => true,
		)
	);
	if ( ! $result instanceof WP_Error || 'invalid_ticket_name' !== $result->get_error_code() || 400 !== $result->get_error_data()['status'] ) {
		throw new RuntimeException( "Expected a 400 invalid_ticket_name response for {$label}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI diagnostic with a fixed label.
	}
}
