<?php
/**
 * Booking schema installation, repair and health checks on real MySQL tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- These tests damage and inspect disposable tables directly.

use ExtraChillEvents\Core\BookingSchema;

/**
 * Installs under a table prefix of its own, so damaged tables never reach other tests.
 *
 * MySQL commits on every schema change, so set-up and tear-down own their
 * cleanup instead of relying on the test transaction.
 */
final class BookingSchemaInstallTest extends WP_UnitTestCase {
	/** @var string[] Queries sent since the last reset. */
	private array $queries = array();
	private string $site_prefix = '';
	/** @var array<string,mixed> The site's own schema options. */
	private array $options = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// SHOW TABLES cannot see the temporary tables core's test case would create.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		foreach ( array( BookingSchema::VERSION_OPTION, BookingSchema::FAILURE_OPTION ) as $option ) {
			$this->options[ $option ] = get_option( $option );
			delete_option( $option );
		}
		$this->site_prefix = $wpdb->prefix;
		$wpdb->prefix      = $this->site_prefix . 'schema_';
		$this->drop_tables();
		add_filter( 'query', array( $this, 'record_query' ) );
	}

	public function tear_down(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, 'record_query' ) );
		$this->drop_tables();
		$wpdb->prefix = $this->site_prefix;
		foreach ( $this->options as $option => $value ) {
			false === $value ? delete_option( $option ) : update_option( $option, $value, false );
		}
		self::commit_transaction();
		parent::tear_down();
	}

	public function record_query( $query ) {
		$this->queries[] = (string) $query;
		return $query;
	}

	public function test_schema_health_validates_attributes_and_site_scope(): void {
		global $wpdb;
		$this->assertTrue( BookingSchema::install() );
		$this->assertSame( BookingSchema::SCHEMA_VERSION, get_option( BookingSchema::VERSION_OPTION ) );
		$this->assertTrue( BookingSchema::health() );
		$deliveries = BookingSchema::attachment_deliveries_table();
		$this->assertSame( $wpdb->prefix . 'ec_booking_attachment_deliveries', $deliveries );
		$this->assertSame( 'InnoDB', $this->engine( $deliveries ) );
		$this->assertSame( array( true, array( 'correlation_id' ) ), $this->index( $deliveries, 'correlation_id' ) );
		$this->assertSame( array( 'state', 'terminal_at' ), $this->index( $deliveries, 'terminal_retention' )[1] );

		$bookings = BookingSchema::bookings_table();
		foreach (
			array(
				array( 'status', "VARCHAR(20) NOT NULL DEFAULT 'submitted'", 'type' ),
				array( 'status', "VARCHAR(32) NULL DEFAULT 'submitted'", 'nullable' ),
				array( 'status', "VARCHAR(32) NOT NULL DEFAULT 'pending'", 'default' ),
				array( 'version', "BIGINT UNSIGNED NOT NULL DEFAULT '2'", 'default' ),
				array( 'id', 'BIGINT UNSIGNED NOT NULL', 'extra' ),
			) as list( $column, $damaged, $attribute )
		) {
			$this->alter( $bookings, "MODIFY {$column} {$damaged}" );
			$error = BookingSchema::health();
			$this->assertWPError( $error, $damaged );
			$this->assertSame( 'booking_schema_column_invalid', $error->get_error_code() );
			$this->assertSame( array( $column, $attribute ), array( $error->get_error_data()['column'], $error->get_error_data()['attribute'] ) );
			$this->alter(
				$bookings,
				'MODIFY ' . array(
					'status'  => "status VARCHAR(32) NOT NULL DEFAULT 'submitted'",
					'version' => "version BIGINT UNSIGNED NOT NULL DEFAULT '1'",
					'id'      => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				)[ $column ]
			);
			$this->assertTrue( BookingSchema::health(), $damaged );
		}

		$installed = $wpdb->prefix;
		try {
			$wpdb->prefix = $installed . 'other_';
			$this->assertSame( $installed . 'other_ec_bookings', BookingSchema::bookings_table() );
			$this->assertSame( 'booking_schema_table_missing', BookingSchema::health()->get_error_code() );
		} finally {
			$wpdb->prefix = $installed;
		}
	}

	public function test_fresh_install_creates_every_table_and_passes_health(): void {
		$this->assertSame( array(), $this->tables() );
		$this->assertTrue( BookingSchema::install() );
		$this->assertEqualsCanonicalizing(
			array(
				BookingSchema::bookings_table(),
				BookingSchema::activity_table(),
				BookingSchema::communication_state_table(),
				BookingSchema::attachments_table(),
				BookingSchema::attachment_deliveries_table(),
				BookingSchema::holds_table(),
				BookingSchema::ticket_sources_table(),
				BookingSchema::sales_reports_table(),
				BookingSchema::sales_resolutions_table(),
				BookingSchema::settlements_table(),
				BookingSchema::show_settlements_table(),
				BookingSchema::show_settlement_actions_table(),
			),
			$this->tables()
		);
		$this->assertTrue( BookingSchema::health() );
		$this->assertSame( '16', get_option( BookingSchema::VERSION_OPTION ) );
	}

	public function test_retired_assignment_storage_fails_health(): void {
		$this->assertTrue( BookingSchema::install() );
		$bookings = BookingSchema::bookings_table();
		$this->alter( $bookings, 'ADD COLUMN assignee_user_id BIGINT UNSIGNED NULL' );
		$this->assertSame( 'booking_schema_obsolete_column_present', BookingSchema::health()->get_error_code() );
		$this->alter( $bookings, 'DROP COLUMN assignee_user_id, ADD KEY assignee_status (status)' );
		$this->assertSame( 'booking_schema_obsolete_index_present', BookingSchema::health()->get_error_code() );
		$this->alter( $bookings, 'DROP INDEX assignee_status' );
		$this->assertTrue( BookingSchema::health() );
	}

	public function test_unrepairable_column_attributes_are_not_stamped(): void {
		$this->assertTrue( BookingSchema::install() );
		$this->alter( BookingSchema::bookings_table(), "MODIFY status VARCHAR(32) NULL DEFAULT 'submitted'" );
		delete_option( BookingSchema::VERSION_OPTION );
		$result = BookingSchema::maybe_install();
		$this->assertWPError( $result );
		$this->assertSame( 'booking_schema_column_invalid', $result->get_error_code() );
		$this->assertSame( 'nullable', $result->get_error_data()['attribute'] );
		$this->assertFalse( get_option( BookingSchema::VERSION_OPTION ) );
	}

	/** MySQL 8 no longer reports display widths, so ask it to describe the table as MariaDB does. */
	public function test_mariadb_integer_display_widths_are_ignored(): void {
		global $wpdb;
		$this->assertTrue( BookingSchema::install() );
		$reports = BookingSchema::sales_reports_table();
		add_filter(
			'query',
			static fn( string $query ): string => "SHOW COLUMNS FROM `{$reports}`" === $query
				? "SELECT COLUMN_NAME AS `Field`, REPLACE(COLUMN_TYPE, 'bigint', 'bigint(20)') AS `Type`, IS_NULLABLE AS `Null`, COLUMN_KEY AS `Key`, COLUMN_DEFAULT AS `Default`, EXTRA AS `Extra` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$reports}'"
				: $query
		);
		$types = array_column( $wpdb->get_results( "SHOW COLUMNS FROM `{$reports}`", ARRAY_A ), 'Type', 'Field' );
		$this->assertSame( 'bigint(20) unsigned', $types['id'] );
		$this->assertStringStartsWith( 'bigint(20)', $types['tickets_sold'] );

		$this->assertTrue( BookingSchema::health() );
	}

	public function test_partial_schema_is_not_stamped_and_repeat_install_repairs_it(): void {
		$omit = $this->omit_from_schema( BookingSchema::bookings_table(), 'event_id' );
		$this->assertSame( 'booking_schema_columns_missing', BookingSchema::install()->get_error_code() );
		$this->assertFalse( get_option( BookingSchema::VERSION_OPTION ) );
		$this->assertSame( 'booking_schema_columns_missing', get_option( BookingSchema::FAILURE_OPTION )['code'] );

		remove_filter( 'dbdelta_create_queries', $omit );
		$this->assertTrue( BookingSchema::maybe_install() );
		$this->assertTrue( BookingSchema::health() );
		$this->assertSame( BookingSchema::SCHEMA_VERSION, get_option( BookingSchema::VERSION_OPTION ) );
		$this->assertFalse( get_option( BookingSchema::FAILURE_OPTION ) );
	}

	public function test_malformed_required_indexes_are_dropped_and_repaired(): void {
		$this->assertTrue( BookingSchema::install() );
		$bookings = BookingSchema::bookings_table();
		$activity = BookingSchema::activity_table();
		$this->alter( $bookings, 'DROP PRIMARY KEY, ADD PRIMARY KEY (id, public_id), DROP INDEX public_id, ADD KEY public_id (public_id)' );
		$this->alter( $activity, 'DROP INDEX booking_idempotency, ADD UNIQUE KEY booking_idempotency (idempotency_key), ADD KEY operator_extra (created_at)' );
		delete_option( BookingSchema::VERSION_OPTION );
		$this->queries = array();

		$this->assertTrue( BookingSchema::maybe_install() );
		$dropped = array_values( preg_grep( '/^ALTER TABLE .* DROP /', $this->queries ) );
		$this->assertTrue( BookingSchema::health() );
		$this->assertSame( array( true, array( 'id' ) ), $this->index( $bookings, 'PRIMARY' ) );
		$this->assertSame( array( true, array( 'public_id' ) ), $this->index( $bookings, 'public_id' ) );
		$this->assertSame( array( true, array( 'booking_id', 'idempotency_key' ) ), $this->index( $activity, 'booking_idempotency' ) );
		$this->assertSame( array( false, array( 'created_at' ) ), $this->index( $activity, 'operator_extra' ) );
		$this->assertSame(
			array(
				"ALTER TABLE `{$bookings}` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`)",
				"ALTER TABLE `{$bookings}` DROP INDEX `public_id`",
				"ALTER TABLE `{$activity}` DROP INDEX `booking_idempotency`",
			),
			$dropped
		);
	}

	public function test_current_version_maybe_install_performs_no_schema_queries(): void {
		update_option( BookingSchema::VERSION_OPTION, BookingSchema::SCHEMA_VERSION, false );
		$this->queries = array();
		$this->assertTrue( BookingSchema::maybe_install() );
		$this->assertSame( array(), preg_grep( '/^\s*(SHOW|DESCRIBE|CREATE|ALTER|DROP)\b|ec_booking|GET_LOCK/i', $this->queries ) );
		$this->assertSame( array(), $this->tables() );
	}

	public function test_stamped_v14_install_adds_show_settlement_tables_without_disturbing_existing_contracts(): void {
		global $wpdb;
		$this->assertTrue( BookingSchema::install() );
		$show_settlements = BookingSchema::show_settlements_table();
		$show_actions     = BookingSchema::show_settlement_actions_table();
		$wpdb->query( "DROP TABLE `{$show_actions}`, `{$show_settlements}`" );
		$booking_id = $this->insert_booking();
		$booking    = $this->row( BookingSchema::bookings_table(), $booking_id );
		$existing   = $this->definitions();
		$this->assertCount( 10, $existing );
		update_option( BookingSchema::VERSION_OPTION, '14', false );

		$this->assertTrue( BookingSchema::maybe_install() );
		$this->assertSame( '16', get_option( BookingSchema::VERSION_OPTION ) );
		$this->assertSame( 'InnoDB', $this->engine( $show_settlements ) );
		$this->assertSame( 'InnoDB', $this->engine( $show_actions ) );
		$this->assertSame( $existing, array_intersect_key( $this->definitions(), $existing ) );
		$this->assertSame( $booking, $this->row( BookingSchema::bookings_table(), $booking_id ) );
		$this->assertTrue( BookingSchema::health() );
	}

	public function test_aggregate_table_engines_are_repaired_and_failures_are_not_stamped(): void {
		$this->assertTrue( BookingSchema::install() );
		$bookings = BookingSchema::bookings_table();
		$activity = BookingSchema::activity_table();
		$this->alter( $bookings, 'ENGINE=MyISAM' );
		$this->alter( $activity, 'ENGINE=MyISAM' );
		$this->assertSame( 'MyISAM', $this->engine( $bookings ) );
		delete_option( BookingSchema::VERSION_OPTION );
		$this->assertTrue( BookingSchema::maybe_install() );
		$this->assertSame( 'InnoDB', $this->engine( $bookings ) );
		$this->assertSame( 'InnoDB', $this->engine( $activity ) );

		$this->alter( $bookings, 'ENGINE=MyISAM' );
		delete_option( BookingSchema::VERSION_OPTION );
		$this->reject_queries( '/ ENGINE=INNODB$/' );
		$this->assertSame( 'booking_schema_engine_repair_failed', BookingSchema::maybe_install()->get_error_code() );
		$this->assertFalse( get_option( BookingSchema::VERSION_OPTION ) );
	}

	public function test_missing_unique_index_and_schema_read_errors_remain_retryable(): void {
		$this->omit_from_schema( BookingSchema::activity_table(), 'booking_idempotency' );
		$this->assertSame( 'booking_schema_index_missing', BookingSchema::install()->get_error_code() );
		$this->assertFalse( get_option( BookingSchema::VERSION_OPTION ) );
		$this->reject_queries( '/^SHOW /' );
		$this->assertSame( 'booking_schema_db_error', BookingSchema::install()->get_error_code() );
		$this->assertFalse( get_option( BookingSchema::VERSION_OPTION ) );
	}

	/** Drop every table under this test's prefix. */
	private function drop_tables(): void {
		global $wpdb;
		foreach ( $this->tables() as $table ) {
			$wpdb->query( "DROP TABLE `{$table}`" );
		}
	}

	private function tables(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
	}

	/** Exact definition of every installed table. */
	private function definitions(): array {
		global $wpdb;
		$definitions = array();
		foreach ( $this->tables() as $table ) {
			$definitions[ $table ] = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N )[1];
		}
		return $definitions;
	}

	private function engine( string $table ): string {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A )['Engine'];
	}

	/** One index as uniqueness and ordered columns, or null when absent. */
	private function index( string $table, string $name ): ?array {
		global $wpdb;
		$parts = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $name ), ARRAY_A );
		return $parts ? array( '0' === (string) $parts[0]['Non_unique'], array_column( $parts, 'Column_name' ) ) : null;
	}

	private function alter( string $table, string $change ): void {
		global $wpdb;
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE `{$table}` {$change}" ), $wpdb->last_error );
	}

	private function insert_booking(): int {
		global $wpdb;
		$row = array(
			'public_id'      => wp_generate_uuid4(),
			'venue_term_id'  => 55,
			'artist_name'    => 'Preserved Artist',
			'intake_payload' => '{"version":1,"data":{}}',
			'created_at'     => '2026-08-04 00:00:00',
			'updated_at'     => '2026-08-04 00:00:00',
		);
		$this->assertSame( 1, $wpdb->insert( BookingSchema::bookings_table(), $row ), $wpdb->last_error );
		return (int) $wpdb->insert_id;
	}

	private function row( string $table, int $id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id ), ARRAY_A );
	}

	/** Leave one column or index, and any index on that column, out of what dbDelta creates. */
	private function omit_from_schema( string $table, string $name ): Closure {
		$omit = static function ( array $queries ) use ( $table, $name ): array {
			foreach ( $queries as $key => $query ) {
				if ( str_contains( $query, "CREATE TABLE {$table} (" ) ) {
					$queries[ $key ] = preg_replace( '/^\s*(?:(?:UNIQUE )?KEY )?' . $name . ' .*\n/m', '', $query );
				}
			}
			return $queries;
		};
		add_filter( 'dbdelta_create_queries', $omit );
		return $omit;
	}

	/** Make MySQL reject matching queries for the rest of the test. */
	private function reject_queries( string $pattern ): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		add_filter( 'query', static fn( string $query ): string => preg_match( $pattern, $query ) ? 'SELECT * FROM ec_table_that_does_not_exist' : $query );
	}
}
