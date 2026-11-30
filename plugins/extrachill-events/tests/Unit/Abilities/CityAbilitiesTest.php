<?php
/**
 * Behavioral tests for extrachill/add-city: upsert_event config fields,
 * pipeline rollback on flow failure, and metro alias resolution.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,Generic.CodeAnalysis.UnusedFunctionParameter -- Isolated pure-unit fixtures declare WordPress doubles.

use ExtraChillEvents\Abilities\CityAbilities;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( $taxonomy ) {
		return false;
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/Core/FlowLocationGuard.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/CityAbilities.php';

/** In-memory Data Machine pipelines/flows tables. */
final class CityAbilitiesTestWpdb {
	/** @var string */
	public $prefix = 'wp_';
	/** @var array<int,array> */
	public $pipelines = array();
	/** @var array<int,array> */
	public $flows = array();

	public function prepare( $query, ...$args ) {
		return array(
			'query' => $query,
			'args'  => $args,
		);
	}

	public function get_var( $prepared ) {
		if ( false !== strpos( $prepared['query'], 'pipeline_name = %s' ) ) {
			foreach ( $this->pipelines as $id => $row ) {
				if ( $row['pipeline_name'] === $prepared['args'][0] ) {
					return (string) $id;
				}
			}
		}
		return null;
	}

	public function get_row( $prepared, $output = null ) {
		$id = (int) $prepared['args'][0];
		if ( false !== strpos( $prepared['query'], 'datamachine_flows' ) ) {
			return isset( $this->flows[ $id ] ) ? array( 'flow_config' => $this->flows[ $id ]['flow_config'] ) : null;
		}
		return isset( $this->pipelines[ $id ] ) ? array( 'pipeline_config' => $this->pipelines[ $id ]['pipeline_config'] ) : null;
	}

	public function get_results( $prepared ) {
		$rows = array();
		foreach ( $this->flows as $row ) {
			if ( (int) $row['pipeline_id'] === (int) $prepared['args'][0] ) {
				$rows[] = (object) $row;
			}
		}
		return $rows;
	}

	public function update( $table, $data, $where ) {
		if ( isset( $where['flow_id'] ) ) {
			$this->flows[ $where['flow_id'] ] = array_merge( $this->flows[ $where['flow_id'] ], $data );
		} elseif ( isset( $where['pipeline_id'] ) ) {
			$this->pipelines[ $where['pipeline_id'] ] = array_merge( $this->pipelines[ $where['pipeline_id'] ], $data );
		}
		return 1;
	}
}

/**
 * Data Machine abilities double. create-flow rejects upsert_event keys the
 * handler does not declare, exactly like FlowStepHelpers::validateHandlerConfig.
 */
final class CityAbilitiesTestDataMachine {
	/** Fields the live upsert_event handler declares (from the #2043 error). */
	public const UPSERT_EVENT_FIELDS = array( 'post_status', 'include_images', 'post_author', 'taxonomy_location_selection', 'taxonomy_festival_selection', 'taxonomy_artist_selection', 'taxonomy_genre_selection', 'taxonomy_promoter_selection' );

	/** @var array<string,array> */
	public $calls = array();
	/** @var bool */
	public $expose_fields = true;
	/** @var bool */
	public $fail_flows = false;

	public function resolver(): callable {
		return function ( $name ) {
			if ( 'datamachine/get-handler-config-fields' === $name && ! $this->expose_fields ) {
				return null;
			}
			$fake = $this;
			return new class( $fake, $name ) {
				private $fake;
				private $name;

				public function __construct( $fake, $name ) {
					$this->fake = $fake;
					$this->name = $name;
				}

				public function execute( $input ) {
					return $this->fake->execute( $this->name, $input );
				}
			};
		};
	}

	public function execute( string $name, array $input ) {
		$this->calls[ $name ][] = $input;
		$wpdb                   = $GLOBALS['wpdb'];

		switch ( $name ) {
			case 'datamachine/get-handler-config-fields':
				return array(
					'success'      => true,
					'handler_slug' => $input['handler_slug'],
					'fields'       => array_fill_keys( self::UPSERT_EVENT_FIELDS, array( 'type' => 'text' ) ),
				);

			case 'datamachine/create-pipeline':
				$id                     = 231 + count( $this->calls[ $name ] ) - 1;
				$wpdb->pipelines[ $id ] = array(
					'pipeline_name'   => $input['pipeline_name'],
					'pipeline_config' => wp_json_encode( array( 'ai_1' => array( 'step_type' => 'ai' ) ) ),
				);
				return array(
					'success'     => true,
					'pipeline_id' => $id,
				);

			case 'datamachine/delete-pipeline':
				unset( $wpdb->pipelines[ (int) $input['pipeline_id'] ] );
				return array(
					'success'     => true,
					'pipeline_id' => (int) $input['pipeline_id'],
				);

			case 'datamachine/create-flow':
				$upsert = $input['step_configs']['upsert']['handler_config'] ?? array();
				$bad    = array_diff( array_keys( $upsert ), self::UPSERT_EVENT_FIELDS );
				if ( $this->fail_flows || $bad ) {
					return new WP_Error( 'invalid_handler_config', 'Unknown handler_config fields for upsert_event: ' . implode( ', ', $bad ) );
				}
				$flow_id                 = 900 + count( $this->calls[ $name ] );
				$wpdb->flows[ $flow_id ] = array(
					'flow_id'     => $flow_id,
					'pipeline_id' => (int) $input['pipeline_id'],
					'flow_config' => wp_json_encode(
						array(
							'import' => array( 'step_type' => 'event_import' ),
							'ai'     => array( 'step_type' => 'ai' ),
							'upsert' => array( 'step_type' => 'upsert' ),
						)
					),
				);
				return array(
					'success' => true,
					'flow_id' => $flow_id,
				);
		}

		return null;
	}
}

final class CityAbilitiesTest extends TestCase {
	/** @var mixed */
	private $previous_wpdb;
	/** @var CityAbilitiesTestWpdb */
	private $wpdb;
	/** @var CityAbilitiesTestDataMachine */
	private $dm;
	/** @var CityAbilities */
	private $abilities;

	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new CityAbilitiesTestWpdb();
		$GLOBALS['wpdb']     = $this->wpdb;

		// Existing metro pipeline (production: NYC is pipeline 25).
		$this->wpdb->pipelines[25] = array(
			'pipeline_name'   => 'New York City Events',
			'pipeline_config' => '{}',
		);

		$this->dm                            = new CityAbilitiesTestDataMachine();
		$GLOBALS['ec_test_ability_resolver'] = $this->dm->resolver();

		$this->abilities = ( new ReflectionClass( CityAbilities::class ) )->newInstanceWithoutConstructor();
		$geocoder        = new ReflectionProperty( CityAbilities::class, 'geocoder' );
		$geocoder->setAccessible( true );
		$geocoder->setValue(
			$this->abilities,
			static function ( $city ) {
				return array(
					'lat'          => '40.78',
					'lon'          => '-73.97',
					'display_name' => $city,
					'state'        => 'New York',
					'country'      => 'United States',
				);
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $GLOBALS['ec_test_ability_resolver'] );
	}

	private function stored_upsert_config( int $flow_id ): array {
		foreach ( json_decode( $this->wpdb->flows[ $flow_id ]['flow_config'], true ) as $step ) {
			if ( 'upsert' === $step['step_type'] ) {
				return $step['handler_configs']['upsert_event'];
			}
		}
		return array();
	}

	public function test_new_city_flows_send_only_declared_upsert_event_fields(): void {
		$result = $this->abilities->executeAddCity( array( 'city' => 'Queens, NY' ) );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 231, $result['pipeline_id'] );
		$this->assertSame( 'created', $result['flows'][0]['status'] );

		$sent = $this->dm->calls['datamachine/create-flow'][0]['step_configs']['upsert']['handler_config'];
		$this->assertArrayNotHasKey( 'taxonomy_category_selection', $sent );
		$this->assertArrayNotHasKey( 'taxonomy_post_tag_selection', $sent );
		$this->assertSame( array(), array_diff( array_keys( $sent ), CityAbilitiesTestDataMachine::UPSERT_EVENT_FIELDS ) );
		$this->assertSame( 'Queens', $sent['taxonomy_location_selection'] );

		// The direct flow_config patch writes the same declared-only config.
		foreach ( $result['flows'] as $flow ) {
			$stored = $this->stored_upsert_config( (int) $flow['flow_id'] );
			$this->assertSame( array(), array_diff( array_keys( $stored ), CityAbilitiesTestDataMachine::UPSERT_EVENT_FIELDS ) );
			$this->assertSame( 'Queens', $stored['taxonomy_location_selection'] );
		}
	}

	public function test_upsert_event_config_follows_handler_declared_fields(): void {
		// Narrow the declared field set: config must drop anything undeclared.
		$dm = new class() {
			public function execute( $input ) {
				return array(
					'success' => true,
					'fields'  => array(
						'post_status'                 => array(),
						'taxonomy_location_selection' => array(),
					),
				);
			}
		};
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $dm ) {
			return 'datamachine/get-handler-config-fields' === $name ? $dm : null;
		};

		$build  = new ReflectionMethod( CityAbilities::class, 'buildUpsertEventConfig' );
		$build->setAccessible( true );
		$config = $build->invoke( $this->abilities, '42' );

		$this->assertSame(
			array(
				'post_status'                 => 'publish',
				'taxonomy_location_selection' => '42',
			),
			$config
		);
	}

	public function test_upsert_event_config_falls_back_to_accepted_fields_without_field_ability(): void {
		$this->dm->expose_fields = false;

		$result = $this->abilities->executeAddCity( array( 'city' => 'Bronx, NY' ) );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$sent = $this->dm->calls['datamachine/create-flow'][0]['step_configs']['upsert']['handler_config'];
		$this->assertSame( array(), array_diff( array_keys( $sent ), CityAbilitiesTestDataMachine::UPSERT_EVENT_FIELDS ) );
	}

	public function test_failed_flow_creation_rolls_back_created_pipeline(): void {
		$this->dm->fail_flows = true;

		$result = $this->abilities->executeAddCity( array( 'city' => 'Queens, NY' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'flow_creation_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['rolled_back'] );
		$this->assertSame( array( array( 'pipeline_id' => 231 ) ), $this->dm->calls['datamachine/delete-pipeline'] );
		$this->assertArrayNotHasKey( 231, $this->wpdb->pipelines );
	}

	public function test_manhattan_resolves_to_existing_nyc_pipeline(): void {
		$result = $this->abilities->executeAddCity( array( 'city' => 'Manhattan, NY' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'city_exists', $result->get_error_code() );
		$this->assertSame( 25, $result->get_error_data()['pipeline_id'] );
		$this->assertArrayNotHasKey( 'datamachine/create-pipeline', $this->dm->calls );
	}

	public function test_manhattan_dry_run_previews_nyc_pipeline(): void {
		$result = $this->abilities->executeAddCity(
			array(
				'city'    => 'Manhattan, NY',
				'dry_run' => true,
			)
		);

		$this->assertSame( 'New York City Events', $result['pipeline'] );
		$this->assertStringContainsString( 'ID: 25', $result['warning'] );
	}
}
