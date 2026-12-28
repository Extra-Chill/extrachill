<?php
/**
 * Plugin Name: Extra Chill Network Harness Late Data Machine
 * Description: Test-only must-use plugin. Reads commerce credentials before WP Codebox loads Data Machine, for CommerceCredentialTest.
 *
 * The suite loads Data Machine for every test and a loaded class cannot be
 * removed, so the reads that need it missing happen here, where must-use
 * plugins load first. The plugin's own require_once then skips the file this
 * one loaded. Only credential names are recorded, never stored values.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

// WP_UnitTestCase removes Core's priority-10 category callback. Keep Core's
// categories available when the suite loads real abilities from sibling plugins.
if ( function_exists( 'wp_register_core_ability_categories' ) ) {
	add_action( 'wp_abilities_api_categories_init', 'wp_register_core_ability_categories', 11 );
}

( static function (): void {
	$bootstrap = WP_PLUGIN_DIR . '/extrachill-network/inc/commerce/auth/bootstrap.php';
	if ( ! is_file( $bootstrap ) ) {
		return;
	}
	require_once $bootstrap;

	$state = static fn (): array => array(
		'data_machine'     => class_exists( '\\DataMachine\\Core\\OAuth\\BaseAuthProvider' ),
		'provider_classes' => class_exists( '\\ExtraChillNetwork\\Commerce\\Auth\\StripeAuthProvider', false ),
	);

	// phpcs:disable WordPress.PHP.IniSet, WordPress.WP.AlternativeFunctions -- Captures error_log() output in a temporary file.
	$log_file = tempnam( sys_get_temp_dir(), 'ec-commerce-credential-' );
	$previous = array(
		'log_errors' => ini_set( 'log_errors', '1' ),
		'error_log'  => ini_set( 'error_log', $log_file ),
	);
	try {
		$missing = array(
			'first_read'  => ec_commerce_credential( 'stripe', 'secret_key' ),
			'second_read' => ec_commerce_credential( 'stripe', 'secret_key' ),
			'after'       => $state(),
			'log'         => (string) file_get_contents( $log_file ),
		);
	} finally {
		foreach ( $previous as $option => $value ) {
			ini_set( $option, (string) $value );
		}
		unlink( $log_file );
	}
	// phpcs:enable

	$GLOBALS['ec_test_late_data_machine'] = array( 'missing' => $missing );

	// Data Machine is loaded by now, and the plugin's own loader runs at priority 30.
	add_action(
		'plugins_loaded',
		static function () use ( $state ): void {
			$before = $state();
			ec_commerce_credential( 'stripe', 'secret_key' );
			$GLOBALS['ec_test_late_data_machine']['lazy'] = array(
				'before' => $before,
				'after'  => $state(),
			);
		},
		29
	);
} )();
