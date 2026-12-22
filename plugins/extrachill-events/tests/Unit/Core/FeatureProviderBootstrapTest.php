<?php
/**
 * Feature-provider bootstrap coverage on the booted plugin.
 *
 * The request that runs these tests has already loaded the plugin, so the
 * tests read the hooks it registered. boot_again() composes the providers a
 * second time to observe failures and idempotence.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Providers\AbilitiesProvider;
use ExtraChillEvents\Providers\IngestionProvider;

/** Verifies site, operator, idempotence, and failure boundaries. */
final class FeatureProviderBootstrapTest extends \WP_UnitTestCase {

	private const PROVIDERS = array( 'Ingestion', 'Administration', 'Lifecycle', 'CoreRuntime', 'EventSourceIntake', 'PromoterAuthority', 'Venue', 'LinkPages', 'PublicExperience', 'Abilities', 'DataMachineEvents' );

	/** @var array<string,bool> Provider guards to put back. */
	private array $guards = array();

	public function tear_down(): void {
		foreach ( $this->guards as $provider => $registered ) {
			( new \ReflectionProperty( $provider, 'registered' ) )->setValue( null, $registered );
		}
		$this->guards = array();
		parent::tear_down();
	}

	/** Every site registers the public, ingestion and ability hooks; only the Events site owns them. */
	public function test_every_site_registers_features_and_only_the_events_site_owns_them(): void {
		foreach ( array( 'events', 'main', 'artist' ) as $site ) {
			switch_to_blog( (int) ec_get_blog_id( $site ) );
			$owner = ec_is_events_site();
			restore_current_blog();
			$this->assertSame( 'events' === $site, $owner, $site );
		}
		$this->assertTrue( function_exists( 'ec_events_render_homepage' ) );
		$this->assertTrue( class_exists( \ExtraChillEvents\Core\ArtistUrlSubmissionsTable::class, false ) );
		$this->assertTrue( function_exists( 'extrachill_events_init_data_machine_integration' ) );
		$this->assertNotFalse( has_filter( 'datamachine_tasks', array( IngestionProvider::class, 'register_tasks' ) ) );
		$this->assertSame( 25, has_action( 'plugins_loaded', array( AbilitiesProvider::class, 'initialize' ) ) );
	}

	/** Operator commands live in extrachill-cli; Events only declares the services those adapters call. */
	public function test_boot_loads_operator_services_and_defines_no_commands(): void {
		foreach ( array( 'EventSourceRampEvaluator', 'QualifyStatsReport', 'VenueRequalifier', 'FlowLocationRepairer', 'LocationIntegrityAuditor', 'RootLocationReconciler', 'GenreProjectionBackfill', 'VenueTierClassifier', 'ArtistGenreClassifier' ) as $service ) {
			$this->assertTrue( class_exists( 'ExtraChillEvents\\Core\\' . $service, false ), $service );
		}
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$this->assertStringNotContainsString( 'WP_CLI::add_command', $this->source( $file->getPathname() ), $file->getPathname() );
			}
		}
	}

	/** Providers register once, however often they are called. */
	public function test_repeated_registration_adds_no_hooks(): void {
		$before = $this->count_hooks();
		foreach ( self::PROVIDERS as $provider ) {
			( 'ExtraChillEvents\\Providers\\' . $provider . 'Provider' )::register();
		}
		$this->assertSame( $before, $this->count_hooks() );
	}

	/** Composing providers must not evaluate translated strings before init. */
	public function test_boot_does_not_trigger_early_translations(): void {
		$translated = array();
		add_filter(
			'gettext_extrachill-events',
			static function ( $translation, $text ) use ( &$translated ) {
				$translated[] = $text;
				return $translation;
			},
			10,
			2
		);

		$this->assertSame( array(), $this->boot_again() );

		$this->assertSame( array(), $translated );
	}

	/** A provider exception is reported while later independent providers still boot. */
	public function test_provider_failure_does_not_suppress_later_features(): void {
		remove_filter( 'datamachine_recurring_schedules', array( IngestionProvider::class, 'register_recurring_schedules' ) );
		remove_action( 'plugins_loaded', array( AbilitiesProvider::class, 'initialize' ), 25 );
		remove_action( 'plugins_loaded', array( \ExtraChillEvents\Providers\LifecycleProvider::class, 'maybe_install_schema' ), 20 );
		$GLOBALS['wp_filter']['datamachine_tasks'] = new class() extends \ArrayObject { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored by the test case.
			public function add_filter(): void {
				throw new \RuntimeException( 'Injected ingestion provider failure.' );
			}
		};

		$failures = $this->boot_again();
		unset( $GLOBALS['wp_filter']['datamachine_tasks'] );

		$this->assertSame( array( 'ingestion' => 'Injected ingestion provider failure.' ), $failures );
		$this->assertFalse( has_filter( 'datamachine_recurring_schedules', array( IngestionProvider::class, 'register_recurring_schedules' ) ) );
		$this->assertSame( 20, has_action( 'plugins_loaded', array( \ExtraChillEvents\Providers\LifecycleProvider::class, 'maybe_install_schema' ) ) );
		$this->assertSame( 25, has_action( 'plugins_loaded', array( AbilitiesProvider::class, 'initialize' ) ) );
	}

	/** Public hook names remain unchanged across the structural extraction. */
	public function test_public_hook_contracts_are_unchanged(): void {
		$directory = wp_normalize_path( EXTRACHILL_EVENTS_PLUGIN_DIR );
		// The admin_post_* names are legacy aliases for venue invitation links already delivered (#1325).
		foreach ( array( 'extrachill_homepage_content', 'extrachill_template_archive', 'template_redirect', 'admin_post_ec_accept_venue_invitation', 'admin_post_nopriv_ec_accept_venue_invitation', 'ec_points_sources' ) as $hook ) {
			$this->assertTrue( has_filter( $hook ), $hook );
			$owned = false;
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function   = $callback['function'];
					$reflection = is_array( $function ) ? new \ReflectionMethod( $function[0], $function[1] ) : new \ReflectionFunction( $function );
					$owned      = $owned || str_starts_with( wp_normalize_path( (string) $reflection->getFileName() ), $directory );
				}
			}
			$this->assertTrue( $owned, "Events no longer handles $hook." );
		}
	}

	/** Provider composition keeps unconditional features ahead of the optional adapter. */
	public function test_provider_order_is_explicit(): void {
		$bootstrap = $this->source( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/Plugin.php' );
		preg_match_all( '/(\w+)Provider::register\(\)/', $bootstrap, $matches );

		$this->assertSame( self::PROVIDERS, $matches[1] );
	}

	/** The entrypoint remains a composition manifest rather than a feature owner. */
	public function test_entrypoint_cannot_regress_to_central_feature_loading(): void {
		$entrypoint = $this->source( EXTRACHILL_EVENTS_PLUGIN_FILE );

		$this->assertLessThanOrEqual( 70, substr_count( $entrypoint, "\n" ) + 1 );
		$this->assertSame( 1, substr_count( $entrypoint, "'/inc/core/" ) ); // Plugin.php kernel only.
		$this->assertStringContainsString( "'/inc/core/Plugin.php'", $entrypoint );
		$this->assertStringNotContainsString( "'/inc/Abilities/", $entrypoint );
		$this->assertStringNotContainsString( "'/inc/admin/", $entrypoint );
		$this->assertStringNotContainsString( 'add_action(', $entrypoint );
		$this->assertStringNotContainsString( 'add_filter(', $entrypoint );
	}

	private function source( string $file ): string {
		return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
	}

	private function count_hooks(): int {
		$count = 0;
		foreach ( $GLOBALS['wp_filter'] as $hook ) {
			$count += array_sum( array_map( 'count', $hook->callbacks ) );
		}
		return $count;
	}

	/**
	 * Compose every provider again as a new request would.
	 *
	 * @return array<string,string> Failure messages by provider.
	 */
	private function boot_again(): array {
		foreach ( self::PROVIDERS as $provider ) {
			$class                  = 'ExtraChillEvents\\Providers\\' . $provider . 'Provider';
			$property               = new \ReflectionProperty( $class, 'registered' );
			$this->guards[ $class ] = $property->getValue();
			$property->setValue( null, false );
		}
		$failures = array();
		add_action(
			'extrachill_events_provider_failed',
			static function ( $provider, $error ) use ( &$failures ): void {
				$failures[ $provider ] = $error->getMessage();
			},
			10,
			2
		);
		$log    = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The facade logs the injected failure.
		$plugin = ( new \ReflectionClass( \ExtraChillEvents::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionMethod( $plugin, '__construct' ) )->invoke( $plugin );
		ini_set( 'error_log', (string) $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored.
		return $failures;
	}
}
