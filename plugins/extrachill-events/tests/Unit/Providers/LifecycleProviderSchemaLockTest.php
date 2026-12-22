<?php
/**
 * Schema install serialization: LifecycleProvider::maybe_install_schema().
 *
 * Regression for extrachill#1160. Two concurrent first requests after a
 * deploy both ran RsvpPassesTable::create_table(), and the second logged
 * "Duplicate column name" errors from dbDelta. The provider now installs
 * behind a non-blocking MySQL advisory lock and re-checks stored versions
 * (with fresh option caches) after taking it.
 *
 * The competing request is a second database connection, and the installers
 * change real tables, so each test owns its schema and drops it afterwards.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\ArtistUrlSubmissionsTable;
use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\QualifyVerdictsTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Providers\LifecycleProvider;

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.RestrictedClasses -- Disposable integration schema and a second connection.

final class LifecycleProviderSchemaLockTest extends WP_UnitTestCase {

	/** @var string[] Lock and schema statements sent by this request, in order. */
	private array $statements = array();

	/** @var callable|null Runs just before this request asks for the lock. */
	private $before_lock = null;

	private bool $fail_schema_changes = false;

	/** @var array<string,mixed> Version markers to put back. */
	private array $versions = array();

	private ?wpdb $other_request = null;

	public function set_up(): void {
		parent::set_up();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );

		// The installers inspect tables with SHOW TABLES, which skips temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// Only the pass schema is stale here; other plugins' schemas stay out of it.
		remove_all_filters( 'extrachill_events_schema_versions' );
		remove_all_actions( 'extrachill_events_after_venue_schema_install' );
		$this->versions = array(
			'verdicts'    => get_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION ),
			'submissions' => get_site_option( ArtistUrlSubmissionsTable::VERSION_OPTION ),
		);
		update_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION, QualifyVerdictsTable::SCHEMA_VERSION );
		update_site_option( ArtistUrlSubmissionsTable::VERSION_OPTION, ArtistUrlSubmissionsTable::SCHEMA_VERSION );
		$this->drop_schema();
		add_filter( 'query', array( $this, 'watch_query' ) );
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'watch_query' ) );
		if ( $this->other_request ) {
			$this->other_request->close();
		}
		if ( false === $this->versions['verdicts'] ) {
			delete_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION );
		} else {
			update_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION, $this->versions['verdicts'] );
		}
		if ( false === $this->versions['submissions'] ) {
			delete_site_option( ArtistUrlSubmissionsTable::VERSION_OPTION );
		} else {
			update_site_option( ArtistUrlSubmissionsTable::VERSION_OPTION, $this->versions['submissions'] );
		}
		// Schema changes commit, so the markers above must be settled first.
		$this->drop_schema();
		restore_current_blog();
		parent::tear_down();
	}

	/** Remove every table and marker the pass installer owns. */
	private function drop_schema(): void {
		global $wpdb;
		delete_option( RsvpPassesTable::VERSION_OPTION );
		foreach ( array( RsvpPassesTable::table_name(), RsvpPassesTable::checkins_table_name(), GuestListPartiesTable::table_name(), $wpdb->prefix . 'ec_owner_guest_list', $wpdb->prefix . 'ec_owner_guest_list_checkins' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/** Leave the pass schema as an older release had it. */
	private function install_old_schema(): void {
		global $wpdb;
		RsvpPassesTable::create_table();
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP KEY event_vendor_barcode, DROP COLUMN vendor_barcode', RsvpPassesTable::table_name() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', RsvpPassesTable::checkins_table_name() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', GuestListPartiesTable::table_name() ) );
		update_option( RsvpPassesTable::VERSION_OPTION, '5', false );
		$this->statements = array();
	}

	/** Record lock and schema statements, and let a test act around them. */
	public function watch_query( string $query ): string {
		if ( ! preg_match( '/^\s*(SELECT (GET|RELEASE)_LOCK|CREATE TABLE|ALTER TABLE|DROP TABLE)/i', $query ) ) {
			return $query;
		}
		$this->statements[] = trim( $query );
		if ( str_contains( $query, 'GET_LOCK' ) && $this->before_lock ) {
			( $this->before_lock )();
		}
		if ( $this->fail_schema_changes && ! str_contains( $query, '_LOCK' ) ) {
			throw new \RuntimeException( 'dbDelta exploded' );
		}
		return $query;
	}

	private function lock_name(): string {
		global $wpdb;
		return 'ec_events_schema_' . substr( hash( 'sha256', DB_NAME . "\0" . $wpdb->base_prefix ), 0, 40 );
	}

	private function take_lock(): string {
		return "SELECT GET_LOCK('{$this->lock_name()}', 0)";
	}

	private function release_lock(): string {
		return "SELECT RELEASE_LOCK('{$this->lock_name()}')";
	}

	/** Schema statements only. */
	private function schema_changes(): array {
		return array_values( preg_grep( '/_LOCK/', $this->statements, PREG_GREP_INVERT ) );
	}

	/** The connection of a request running at the same time. */
	private function other_request(): wpdb {
		$this->other_request ??= new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		return $this->other_request;
	}

	private function lock_is_free(): bool {
		return '1' === $this->other_request()->get_var( $this->other_request()->prepare( 'SELECT IS_FREE_LOCK(%s)', $this->lock_name() ) );
	}

	/** Column names of a table, or none when it does not exist. */
	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table
			? $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) )
			: array();
	}

	private function assert_schema_is_old( string $message ): void {
		$this->assertNotContains( 'vendor_barcode', $this->columns( RsvpPassesTable::table_name() ), $message );
		$this->assertSame( array(), $this->columns( RsvpPassesTable::checkins_table_name() ), $message );
		$this->assertSame( array(), $this->columns( GuestListPartiesTable::table_name() ), $message );
	}

	private function assert_schema_is_current(): void {
		$this->assertContains( 'vendor_barcode', $this->columns( RsvpPassesTable::table_name() ) );
		$this->assertContains( 'pass_id', $this->columns( RsvpPassesTable::checkins_table_name() ) );
		$this->assertContains( 'member_count', $this->columns( GuestListPartiesTable::table_name() ) );
		$this->assertSame( RsvpPassesTable::SCHEMA_VERSION, get_option( RsvpPassesTable::VERSION_OPTION ) );
	}

	public function test_current_schema_skips_the_lock_entirely(): void {
		update_option( RsvpPassesTable::VERSION_OPTION, RsvpPassesTable::SCHEMA_VERSION );
		$this->statements = array();

		LifecycleProvider::maybe_install_schema();

		$this->assertSame( array(), $this->statements, 'Steady-state requests must not touch the advisory lock or the schema.' );
		$this->assertSame( RsvpPassesTable::SCHEMA_VERSION, get_option( RsvpPassesTable::VERSION_OPTION ) );
	}

	public function test_acquired_lock_installs_once_and_releases(): void {
		$this->install_old_schema();

		LifecycleProvider::maybe_install_schema();

		$this->assertSame( $this->take_lock(), $this->statements[0], 'Lock is taken without waiting.' );
		$this->assertSame( $this->release_lock(), end( $this->statements ), 'Lock is released after the install.' );
		$this->assertNotEmpty( $this->schema_changes() );
		$this->assertTrue( $this->lock_is_free() );
		$this->assert_schema_is_current();

		// The same request (or the next) is now a lock-free no-op.
		$this->statements = array();
		LifecycleProvider::maybe_install_schema();
		$this->assertSame( array(), $this->statements );
	}

	public function test_lock_held_by_another_request_skips_install_until_a_later_request(): void {
		$this->install_old_schema();
		$other = $this->other_request();
		$this->assertSame( '1', $other->get_var( $this->take_lock() ) );
		$this->statements = array();

		LifecycleProvider::maybe_install_schema();

		$this->assertSame( array( $this->take_lock() ), $this->statements, 'A losing request must not change the schema or release a lock it never held.' );
		$this->assert_schema_is_old( 'A losing request must not install.' );
		$this->assertSame( '5', get_option( RsvpPassesTable::VERSION_OPTION ), 'A losing request must not bump the version.' );
		$this->assertFalse( $this->lock_is_free() );

		$other->get_var( $this->release_lock() );
		LifecycleProvider::maybe_install_schema();
		$this->assert_schema_is_current();
	}

	public function test_version_current_after_acquiring_lock_skips_install(): void {
		$this->install_old_schema();
		// A concurrent request finishes the install between this request's
		// lock-free version read (now cached as stale) and its GET_LOCK.
		$this->before_lock = function (): void {
			global $wpdb;
			$this->assertSame( '5', get_option( RsvpPassesTable::VERSION_OPTION ) );
			$wpdb->update( $wpdb->options, array( 'option_value' => RsvpPassesTable::SCHEMA_VERSION ), array( 'option_name' => RsvpPassesTable::VERSION_OPTION ) );
		};

		LifecycleProvider::maybe_install_schema();

		$this->assertSame( array( $this->take_lock(), $this->release_lock() ), $this->statements, 'The re-check must read the fresh version, not the cached stale one.' );
		$this->assert_schema_is_old( 'The installer must not run again.' );
	}

	public function test_exception_during_install_releases_lock(): void {
		$this->install_old_schema();
		$this->fail_schema_changes = true;

		try {
			LifecycleProvider::maybe_install_schema();
			$this->fail( 'The install failure must propagate.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'dbDelta exploded', $e->getMessage() );
		} finally {
			$this->fail_schema_changes = false;
		}

		$this->assertSame( $this->release_lock(), end( $this->statements ) );
		$this->assertTrue( $this->lock_is_free(), 'The lock must be released after a failed install.' );
		$this->assertSame( '5', get_option( RsvpPassesTable::VERSION_OPTION ), 'A failed install must not bump the version.' );
	}

	public function test_lock_name_is_network_scoped_and_fits_mysql_limit(): void {
		$this->assertLessThanOrEqual( 64, strlen( $this->lock_name() ) );
		$this->install_old_schema();
		$this->other_request()->get_var( $this->take_lock() );
		$this->statements = array();

		LifecycleProvider::maybe_install_schema();
		$this->assertSame( array( $this->take_lock() ), $this->statements );

		// Another site in the network contends for the same lock.
		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		$this->statements = array();
		LifecycleProvider::maybe_install_schema();
		restore_current_blog();
		$this->assertSame( array( $this->take_lock() ), $this->statements );
	}

	public function test_install_creates_owner_pass_columns_and_check_ins(): void {
		global $wpdb;
		RsvpPassesTable::create_table();

		$this->assertSame( '13', get_option( RsvpPassesTable::VERSION_OPTION ) );
		$columns = array_column( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', RsvpPassesTable::table_name() ), ARRAY_A ), null, 'Field' );
		foreach (
			array(
				'user_id'        => 'bigint',
				'revoke_reason'  => 'varchar(32)',
				'email'          => 'varchar(200)',
				'owner_type'     => 'varchar(16)',
				'owner_term_id'  => 'bigint',
				'ticket_type'    => 'varchar(40)',
				'door_list'      => 'varchar(60)',
				'vendor_barcode' => 'varchar(191)',
			) as $column => $type
		) {
			$this->assertStringStartsWith( $type, $columns[ $column ]['Type'], $column );
			$this->assertSame( 'YES', $columns[ $column ]['Null'], $column );
		}
		$this->assertSame( array( 'owner_type', 'owner_term_id', 'status' ), $this->index_columns( RsvpPassesTable::table_name(), 'owner_status' ) );
		$this->assertSame( array( 'event_id', 'vendor_barcode' ), $this->index_columns( RsvpPassesTable::table_name(), 'event_vendor_barcode' ) );
		$this->assertSame( array( 'pass_id', 'event_id' ), $this->index_columns( RsvpPassesTable::checkins_table_name(), 'pass_event', true ) );
		$parties = $this->columns( GuestListPartiesTable::table_name() );
		$this->assertContains( 'member_count', $parties );
		$this->assertContains( 'spots_per_member', $parties );
		$this->assertSame( array(), $this->columns( $wpdb->prefix . 'ec_owner_guest_list' ), 'The standalone owner tables are no longer created.' );
		$this->assertSame( array(), preg_grep( '/^DROP TABLE/', $this->schema_changes() ), 'Missing legacy tables are a no-op.' );
	}

	public function test_empty_legacy_owner_tables_are_dropped(): void {
		global $wpdb;
		$this->create_legacy_owner_tables();

		RsvpPassesTable::create_table();

		$this->assertSame( array(), $this->columns( $wpdb->prefix . 'ec_owner_guest_list' ) );
		$this->assertSame( array(), $this->columns( $wpdb->prefix . 'ec_owner_guest_list_checkins' ) );
	}

	public function test_legacy_owner_tables_with_rows_are_left_and_logged(): void {
		global $wpdb;
		$this->create_legacy_owner_tables();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id) VALUES (1), (2)', $wpdb->prefix . 'ec_owner_guest_list' ) );
		$logs = array();
		add_action(
			'datamachine_log',
			static function ( ...$log ) use ( &$logs ): void {
				$logs[] = $log;
			},
			10,
			3
		);

		RsvpPassesTable::create_table();

		$this->assertSame( array( 'id' ), $this->columns( $wpdb->prefix . 'ec_owner_guest_list' ), 'Neither table is dropped while either holds rows.' );
		$this->assertSame( array( 'id' ), $this->columns( $wpdb->prefix . 'ec_owner_guest_list_checkins' ) );
		$this->assertSame( '2', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'ec_owner_guest_list' ) ) );
		$this->assertCount( 1, $logs );
		$this->assertSame( 'warning', $logs[0][0] );
		$this->assertSame( 2, $logs[0][2]['rows'] );
		$this->assertSame( RsvpPassesTable::SCHEMA_VERSION, get_option( RsvpPassesTable::VERSION_OPTION ), 'The upgrade still completes.' );
	}

	public function test_stale_integration_schema_opens_the_guarded_install_path(): void {
		update_option( RsvpPassesTable::VERSION_OPTION, RsvpPassesTable::SCHEMA_VERSION );
		add_filter(
			'extrachill_events_schema_versions',
			static function ( $versions ) {
				$versions['integration_schema_version'] = array(
					'version' => '3',
					'network' => false,
				);
				return $versions;
			}
		);
		$installs = did_action( 'extrachill_events_after_venue_schema_install' );
		$this->statements = array();

		LifecycleProvider::maybe_install_schema();

		$this->assertSame( array( $this->take_lock(), $this->release_lock() ), $this->statements, 'A stale filtered schema takes the lock; current Events schemas still skip their own installers.' );
		$this->assertSame( $installs + 1, did_action( 'extrachill_events_after_venue_schema_install' ), 'The integration gets its chance to install.' );
	}

	private function create_legacy_owner_tables(): void {
		global $wpdb;
		foreach ( array( 'ec_owner_guest_list', 'ec_owner_guest_list_checkins' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id bigint(20) unsigned NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB', $wpdb->prefix . $suffix ) );
		}
	}

	/** Ordered columns of one index. */
	private function index_columns( string $table, string $index, bool $unique = false ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ), ARRAY_A );
		$this->assertSame( $unique ? '0' : '1', (string) ( $rows[0]['Non_unique'] ?? '' ), $index );
		return array_column( $rows, 'Column_name' );
	}
}
