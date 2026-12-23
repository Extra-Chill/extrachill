<?php
/**
 * The few WordPress functions the plugin calls while its files load.
 *
 * Only for smokes that need a PHP process where Link Pages is missing or loads
 * late. Everything else runs in the managed WordPress suite.
 *
 * @package ExtraChillArtistPlatform
 */

// phpcs:ignoreFile -- standalone CLI stand-ins with WordPress names; no WordPress runtime.

define( 'ABSPATH', __DIR__ . '/' );

/** Hooks and options of the current process. */
final class EC_Standalone_WordPress {
	/** @var array<string, array<int, callable[]>> Actions and filters by hook and priority. */
	public static array $hooks = array();

	/** @var array<string, callable> Activation callbacks by plugin directory. */
	public static array $activation = array();

	/** @var array<string, int> Registrations by post type. */
	public static array $post_types = array();

	public static array $site_options = array();
	public static int $blog_id        = 4;
	public static int $flushes        = 0;

	/** Whether a callback is attached to a hook. */
	public static function hooked( string $hook, $callback ): bool {
		return in_array( $callback, array_merge( ...( self::$hooks[ $hook ] ?? array() ) ), true );
	}

	/** Run a hook through its callbacks in priority order. */
	public static function run( string $hook, array $args ) {
		$callbacks = self::$hooks[ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( array_merge( ...$callbacks ) as $callback ) {
			$args[0] = $callback( ...$args );
		}
		return $args[0] ?? null;
	}

	/** Stop the smoke with a failing exit code. */
	public static function expect( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
			exit( 1 );
		}
	}
}

class WP_Error {
	public function __construct( private string $code, private string $message, private $data = null ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_die( $message ) { throw new RuntimeException( $message ); }
function esc_html( $value ) { return $value; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url() { return 'https://example.test/'; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function add_action( $hook, $callback, $priority = 10 ) { EC_Standalone_WordPress::$hooks[ $hook ][ $priority ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10 ) { EC_Standalone_WordPress::$hooks[ $hook ][ $priority ][] = $callback; }
function register_activation_hook( $file, $callback ) { EC_Standalone_WordPress::$activation[ basename( dirname( $file ) ) ] = $callback; }
function register_deactivation_hook() {}
