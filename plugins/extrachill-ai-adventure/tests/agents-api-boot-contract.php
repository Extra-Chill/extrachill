<?php
/** Including the plugin before Agents API boots must not declare Agents API dependents. */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['actions'] = array();
$GLOBALS['did']     = array();
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ][] = $callback; }
function did_action( $hook ) { return $GLOBALS['did'][ $hook ] ?? 0; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/'; }
function register_block_type() {}
function add_filter( $hook, $callback ) {}
function register_activation_hook() {}
function register_deactivation_hook() {}

function assert_true( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

// Agents API has not booted: its interfaces do not exist yet.
require dirname( __DIR__ ) . '/extrachill-ai-adventure.php';

assert_true( ! class_exists( 'ExtraChill_AI_Adventure_Progress_Story_Executor', false ), 'executor must not be declared before agents_api_loaded' );
assert_true( in_array( 'extrachill_ai_adventure_load_agents_api_tools', $GLOBALS['actions']['agents_api_loaded'] ?? array(), true ), 'tool loader must be hooked to agents_api_loaded' );

echo "agents-api boot contract: OK\n";
