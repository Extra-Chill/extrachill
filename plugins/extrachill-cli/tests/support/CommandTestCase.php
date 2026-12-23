<?php
/**
 * Base class for running extrachill-cli commands on a real multisite network.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Support;

use DataMachine\Core\Bootstrap\ActivationServiceProvider;
use ExtraChill\CLI\Autoloader;

require_once __DIR__ . '/CliRecorder.php';

// The plugin registers its autoloader only when the WP_CLI constant is set.
if ( ! class_exists( Autoloader::class, false ) ) {
	require_once EXTRACHILL_CLI_PATH . 'inc/Autoloader.php';
	Autoloader::register( EXTRACHILL_CLI_PATH );
}

/** Provisions the sites a command needs and records its output and ability calls. */
abstract class CommandTestCase extends \WP_UnitTestCase {

	/** @var int[] Blog IDs created for the class. */
	private static array $provisioned_blog_ids = array();

	/** Output of the last command run. */
	protected CliRecorder $cli;

	/** @var array<string,array[]> Inputs each ability ran with, by ability name. */
	private array $ability_inputs = array();

	/** @var array<string,array[]> Results each ability returned, by ability name. */
	private array $ability_results = array();

	/** Site keys the class needs, besides main. */
	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	public static function set_up_before_class() {
		parent::set_up_before_class();
		foreach ( static::network_site_keys() as $site_key ) {
			self::provision_network_site( $site_key );
		}
	}

	public static function tear_down_after_class() {
		foreach ( self::$provisioned_blog_ids as $blog_id ) {
			wp_uninitialize_site( $blog_id );
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		self::$provisioned_blog_ids = array();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		$this->cli             = new CliRecorder();
		$this->ability_inputs  = array();
		$this->ability_results = array();
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ): void {
				$this->ability_inputs[ $name ][] = $input;
			},
			10,
			2
		);
		add_action(
			'wp_after_execute_ability',
			function ( $name, $input, $result ): void {
				$this->ability_results[ $name ][] = $result;
			},
			10,
			3
		);
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/** Create one site at its production blog ID. */
	private static function provision_network_site( string $site_key ): void {
		global $wpdb;

		$blog_id  = (int) ec_get_blog_id( $site_key );
		$site_url = (string) ec_get_site_url( $site_key );
		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => $blog_id,
				'site_id'      => 1,
				'domain'       => (string) wp_parse_url( $site_url, PHP_URL_HOST ),
				'path'         => '/',
				'registered'   => current_time( 'mysql', true ),
				'last_updated' => current_time( 'mysql', true ),
			)
		);
		clean_blog_cache( $blog_id );
		// A site made by the blog factory leaves its tables behind when its row is rolled back.
		if ( wp_is_site_initialized( $blog_id ) ) {
			wp_uninitialize_site( $blog_id );
		}
		$initialized = wp_initialize_site(
			$blog_id,
			array(
				'title'   => $site_key,
				'user_id' => 1,
				'options' => array(
					'home'    => $site_url,
					'siteurl' => $site_url,
				),
			)
		);
		if ( is_wp_error( $initialized ) ) {
			throw new \RuntimeException( "Cannot create the {$site_key} site: " . $initialized->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception.
		}
		self::$provisioned_blog_ids[] = $blog_id;

		// Data Machine installs its tables on a new site only when it is network-activated.
		switch_to_blog( $blog_id );
		ActivationServiceProvider::ensure_action_scheduler_tables();
		$installed = ActivationServiceProvider::ensure_all_tables();
		restore_current_blog();
		if ( ! $installed ) {
			throw new \RuntimeException( "Cannot install the Data Machine tables on the {$site_key} site." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception.
		}
	}

	/** Inputs an ability ran with, oldest first. Calls refused before running are absent. */
	protected function ability_inputs( string $name ): array {
		return $this->ability_inputs[ $name ] ?? array();
	}

	/** Results an ability returned, oldest first. */
	protected function ability_results( string $name ): array {
		return $this->ability_results[ $name ] ?? array();
	}

	/** Run a command that must finish. */
	protected function run_cli( callable $command ): void {
		$status = $this->cli->run( $command );
		$this->assertSame( array(), $this->cli->errors );
		$this->assertSame( 0, $status );
	}

	/** Run a command that must stop with one error, and return the message. */
	protected function command_error( callable $command ): string {
		$this->assertSame( 1, $this->cli->run( $command ), 'The command finished without an error.' );
		$this->assertCount( 1, $this->cli->errors );
		return $this->cli->errors[0];
	}

	/** Assert that a command refuses to run on the main site and names the owner site's URL. */
	protected function assert_requires_site( string $site_key, callable $command ): void {
		$ran = $this->ability_inputs;
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		try {
			$message = $this->command_error( $command );
		} finally {
			restore_current_blog();
		}
		$this->assertStringContainsString( '--url=' . ec_get_site_url( $site_key ), $message );
		$this->assertSame( $ran, $this->ability_inputs, 'No ability may run on the wrong site.' );
	}
}
