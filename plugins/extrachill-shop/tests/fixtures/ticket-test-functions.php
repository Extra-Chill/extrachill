<?php
/**
 * Global function stand-ins for ticket tests.
 *
 * @package ExtraChillShop
 */

function is_email( $email ) {
	return filter_var( $email, FILTER_VALIDATE_EMAIL );
}

function extrachill_shop_stripe_init() {
	return true;
}

function do_action( ...$args ) {
	$GLOBALS['ticket_actions'][] = $args;
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text ) {
		return htmlspecialchars( (string) $text );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}
