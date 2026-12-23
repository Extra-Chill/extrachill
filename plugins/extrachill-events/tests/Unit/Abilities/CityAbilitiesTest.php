<?php
/**
 * Behavioral tests for extrachill/add-city: upsert_event config fields,
 * pipeline rollback on flow failure, and metro alias resolution.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use ExtraChillEvents\Abilities\CityAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Runs add-city against real pipelines, flows and location terms.
 *
 * @covers \ExtraChillEvents\Abilities\CityAbilities
 */
final class CityAbilitiesTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** Existing metro pipeline, as in production. */
	private int $nyc_pipeline_id;

	/** Run as an administrator with Nominatim answering for New York. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->bind_workflow_abilities();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->nyc_pipeline_id = $this->create_pipeline( 'New York City Events' );
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( 'nominatim.openstreetmap.org' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
					return new WP_Error( 'http_blocked', 'Unexpected request: ' . $url );
				}
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						array(
							array(
								'lat'          => '40.78',
								'lon'          => '-73.97',
								'display_name' => 'Queens, New York, United States',
								'address'      => array(
									'state'   => 'New York',
									'country' => 'United States',
								),
							),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/** Run the ability. */
	private function add_city( array $input ) {
		return wp_get_ability( 'extrachill/add-city' )->execute( $input );
	}

	/** Field names the installed upsert_event handler declares. */
	private function declared_fields(): array {
		$result = wp_get_ability( 'datamachine/get-handler-config-fields' )->execute( array( 'handler_slug' => 'upsert_event' ) );
		$this->assertNotEmpty( $result['fields'] );
		return array_keys( $result['fields'] );
	}

	/** Number of pipelines stored on the Events site. */
	private function pipeline_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'datamachine_pipelines' ) );
	}

	public function test_new_city_flows_store_only_declared_upsert_event_fields(): void {
		$result = $this->add_city( array( 'city' => 'Queens, NY' ) );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertNotSame( $this->nyc_pipeline_id, $result['pipeline_id'] );
		$this->assertSame( array( 'created', 'created' ), array_column( $result['flows'], 'status' ) );
		$this->assertSame( 'Queens Events', ( new Pipelines() )->get_pipeline( $result['pipeline_id'] )['pipeline_name'] );

		$queens = get_term_by( 'name', 'Queens', 'location' );
		$state  = get_term( $queens->parent, 'location' );
		$this->assertSame( 'New York', $state->name );
		$this->assertSame( 'United States', get_term( $state->parent, 'location' )->name );
		$this->assertSame( '40.78,-73.97', get_term_meta( $queens->term_id, '_location_coordinates', true ) );

		$handlers = array( 'ticketmaster', 'dice_fm' );
		foreach ( $result['flows'] as $index => $flow ) {
			$steps = $this->flow_steps( $flow['flow_id'] );
			$this->assertArrayHasKey( $handlers[ $index ], $steps['event_import']['handler_configs'] );
			$stored = $steps['upsert']['handler_configs']['upsert_event'];
			$this->assertArrayNotHasKey( 'taxonomy_category_selection', $stored );
			$this->assertArrayNotHasKey( 'taxonomy_post_tag_selection', $stored );
			$this->assertSame( array(), array_diff( array_keys( $stored ), $this->declared_fields() ) );
			$this->assertSame( (string) $queens->term_id, $stored['taxonomy_location_selection'] );
		}
	}

	public function test_upsert_event_config_follows_handler_declared_fields(): void {
		$fields = new ReflectionMethod( CityAbilities::class, 'upsertEventDeclaredFields' );
		$city   = ( new ReflectionClass( CityAbilities::class ) )->newInstanceWithoutConstructor();
		$this->assertSame( $this->declared_fields(), $fields->invoke( $city ) );
	}

	public function test_fallback_fields_are_accepted_by_the_installed_handler(): void {
		$fallback = ( new ReflectionClass( CityAbilities::class ) )->getConstant( 'UPSERT_EVENT_FALLBACK_FIELDS' );

		$this->assertContains( 'taxonomy_location_selection', $fallback );
		$this->assertSame( array(), array_diff( $fallback, $this->declared_fields() ) );
	}

	public function test_failed_flow_creation_rolls_back_created_pipeline(): void {
		$before = $this->pipeline_count();
		$result = $this->add_city(
			array(
				'city'     => 'Queens, NY',
				'interval' => 'every_other_blue_moon',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'flow_creation_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['rolled_back'], $result->get_error_message() );
		$this->assertNull( ( new Pipelines() )->get_pipeline( $result->get_error_data()['pipeline_id'] ) );
		$this->assertSame( array(), ( new Flows() )->get_flows_for_pipeline( $result->get_error_data()['pipeline_id'] ) );
		$this->assertSame( $before, $this->pipeline_count() );
	}

	public function test_manhattan_resolves_to_existing_nyc_pipeline(): void {
		$before = $this->pipeline_count();
		$result = $this->add_city( array( 'city' => 'Manhattan, NY' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'city_exists', $result->get_error_code() );
		$this->assertSame( $this->nyc_pipeline_id, $result->get_error_data()['pipeline_id'] );
		$this->assertSame( $before, $this->pipeline_count() );
	}

	public function test_manhattan_dry_run_previews_nyc_pipeline(): void {
		$city   = ( new ReflectionClass( CityAbilities::class ) )->newInstanceWithoutConstructor();
		$result = $city->executeAddCity(
			array(
				'city'    => 'Manhattan, NY',
				'dry_run' => true,
			)
		);

		$this->assertSame( 'New York City Events', $result['pipeline'] );
		$this->assertStringContainsString( 'ID: ' . $this->nyc_pipeline_id, $result['warning'] );
	}
}
