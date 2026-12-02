<?php
/**
 * Host panel shims for the isolated Eventbrite PHPUnit suite.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- WordPress test doubles retain their production signatures.

use ExtraChillEvents\Abilities\RsvpPassAbilities;

const EXTRACHILL_EVENTS_PLUGIN_DIR = __DIR__ . '/../../';

if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1024 * 1024 );
}

function get_current_user_id() {
	return 7;
}

function get_post( $id ) {
	return 42 === $id ? (object) array( 'post_type' => 'data_machine_events' ) : null;
}

function extrachill_events_user_can_manage_event( $user_id, $event_id ) {
	return $GLOBALS['eb_panel_authorized'] && 7 === $user_id && 42 === $event_id;
}

function wp_register_ability( $name, $definition ) {
	$GLOBALS['eb_panel_abilities'][ $name ] = $definition;
}

final class EventbritePanelAbility {
	public function __construct( private array $definition ) {}

	public function execute( array $input ) {
		$permission = ( $this->definition['permission_callback'] )( $input );
		return true === $permission ? ( $this->definition['execute_callback'] )( $input ) : $permission;
	}
}

final class EventbritePanelDie extends RuntimeException {}

function wp_die( $message, $title, $args ) {
	throw new EventbritePanelDie( $message, $args['response'] );
}

function extrachill_events_has_guest_list_page( $event_id ) {
	return extrachill_events_perk_enabled( $event_id );
}

function wp_unslash( $value ) {
	return stripslashes( $value );
}

function esc_html( $message ) {
	return htmlspecialchars( $message, ENT_QUOTES );
}

function esc_html__( $message, $domain ) {
	return esc_html( $message );
}

function esc_html_e( $message, $domain ) {
	echo esc_html( $message );
}

function esc_attr( $value ) {
	return esc_html( $value );
}

function esc_url( $value ) {
	return esc_html( $value );
}

function admin_url( $path ) {
	return '/wp-admin/' . $path;
}

function wp_nonce_field( $action, $name, $referer ) {}

require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/RsvpPassAbilities.php';
require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-management.php';
( new RsvpPassAbilities() )->register();
