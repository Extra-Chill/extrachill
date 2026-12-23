<?php
/**
 * Real rows in the network analytics events table, for tests of the reporting commands.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Support;

/** Records events through the tracker the network uses. */
trait AnalyticsEvents {

	/** @var array<string,array> Installed callback and output schema of the abilities given extra fields. */
	private array $extended_abilities = array();

	/**
	 * Record one event, or several alike.
	 *
	 * @param string $type       Event type.
	 * @param array  $data       Event data. Counted as a human's unless `is_bot` says otherwise.
	 * @param string $source_url Page the event happened on.
	 * @param array  $row        Stored columns that differ: `visitor_id`, `user_id`, `blog_id`, `created_at` (UTC).
	 * @param int    $times      How many to record.
	 * @return int Row ID of the last one.
	 */
	private function record_event( string $type, array $data = array(), string $source_url = '', array $row = array(), int $times = 1 ): int {
		global $wpdb;

		$reader = get_current_user_id();
		$id     = 0;
		wp_set_current_user( (int) ( $row['user_id'] ?? 0 ) );
		for ( $recorded = 0; $recorded < $times; $recorded++ ) {
			$id = extrachill_track_analytics_event( $type, $data + array( 'is_bot' => false ), $source_url, $row['visitor_id'] ?? '' );
			$this->assertIsInt( $id, 'The event was not stored.' );
			$placed = array_intersect_key( $row, array_flip( array( 'blog_id', 'created_at' ) ) );
			if ( $placed ) {
				$wpdb->update( extrachill_analytics_events_table(), $placed, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The tracker always writes the current site and time.
			}
		}
		wp_set_current_user( $reader );
		return $id;
	}

	/** Act as a network administrator, who may read every report. */
	private function become_administrator(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Make an installed ability return a field no command knows about.
	 *
	 * @param string $name  Ability name.
	 * @param array  $extra Fields added to what it really returns, nested where they belong.
	 */
	private function extend_ability_result( string $name, array $extra ): void {
		$original = $this->swap_ability( $name, array( 'output_schema' => array() ) )['execute_callback'];
		$this->swap_ability( $name, array( 'execute_callback' => static fn( ...$input ) => array_replace_recursive( $original( ...$input ), $extra ) ) );
	}

	/** Replace properties of an installed ability until the test ends, and return the installed ones. */
	private function swap_ability( string $name, array $properties ): array {
		$ability   = wp_get_ability( $name );
		$installed = array();
		foreach ( array( 'execute_callback', 'output_schema' ) as $property ) {
			$reflection             = new \ReflectionProperty( \WP_Ability::class, $property );
			$installed[ $property ] = $reflection->getValue( $ability );
			$reflection->setValue( $ability, $properties[ $property ] ?? $installed[ $property ] );
		}
		$this->extended_abilities[ $name ] ??= $installed;
		return $installed;
	}

	/** @after */
	public function restore_extended_abilities(): void {
		foreach ( $this->extended_abilities as $name => $installed ) {
			$this->swap_ability( $name, $installed );
		}
		$this->extended_abilities = array();
	}

	/** Assert that the command printed everything one ability returned as JSON, types included, and return it. */
	private function printed_result( string $ability ): array {
		$results = $this->ability_results( $ability );
		$this->assertCount( 1, $results );
		$printed = $this->cli->json();
		$this->assertSame( $this->through_json( $results[0] ), $printed );
		return $printed;
	}

	/** Assert that the command printed everything one ability returned as one CSV row, and return the row. */
	private function printed_csv_row( string $ability ): array {
		$results = $this->ability_results( $ability );
		$this->assertCount( 1, $results );
		$csv = $this->cli->csv();
		$this->assertCount( 1, $csv );
		$this->assertSame( array_keys( $results[0] ), array_keys( $csv[0] ) );
		foreach ( $results[0] as $field => $value ) {
			$this->assert_csv_cell( $value, $csv[0][ $field ], $field );
		}
		return $csv[0];
	}

	/** Assert that a CSV cell holds a value: arrays as JSON, anything else as text. */
	private function assert_csv_cell( mixed $value, string $cell, string $field ): void {
		if ( is_array( $value ) ) {
			$this->assertSame( $this->through_json( $value ), json_decode( $cell, true ), "CSV field {$field}" );
			return;
		}
		$this->assertSame( (string) $value, $cell, "CSV field {$field}" );
	}

	/** A value as JSON carries it: `1.0` becomes `1`, and everything else keeps its type. */
	private function through_json( mixed $value ): mixed {
		return json_decode( wp_json_encode( $value ), true );
	}
}
