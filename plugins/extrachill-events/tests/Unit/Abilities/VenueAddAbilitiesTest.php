<?php
/**
 * Behavioral tests for extrachill/add-venue: events-team gate and city resolution by location.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachine\Abilities\AuthAbilities;
use DataMachine\Core\Database\Flows\Flows;
use ExtraChillEvents\Abilities\VenueAddAbilities;
use ExtraChillEvents\Core\EventSourceHandler;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Runs add-venue against real pipelines, flows, terms and Data Machine permissions.
 *
 * @covers \ExtraChillEvents\Abilities\VenueAddAbilities
 */
final class VenueAddAbilitiesTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,int> Location term IDs by slug. */
	private array $locations = array();

	/** @var array<string,int> Pipeline IDs by name. */
	private array $pipelines = array();

	/** Canonical venue without an address. */
	private int $venue_id;

	private VenueAddAbilities $abilities;

	/** Build the city pipelines as an events staff member, with the network blocked. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->bind_workflow_abilities();
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'http_blocked', 'Network disabled.' ) );

		foreach ( array( 'charleston' => 'Charleston', 'austin' => 'Austin', 'boise' => 'Boise' ) as $slug => $name ) {
			$this->locations[ $slug ] = $this->create_term( 'location', $name );
		}
		foreach ( array( 'or' => 'Oregon', 'me' => 'Maine' ) as $abbr => $state ) {
			$this->locations[ "portland-$abbr" ] = self::factory()->term->create(
				array(
					'taxonomy' => 'location',
					'name'     => 'Portland',
					'slug'     => "portland-$abbr",
					'parent'   => $this->create_term( 'location', $state ),
				)
			);
		}
		$this->venue_id = $this->create_term( 'venue', 'Hed Hi Studio' );

		// Charleston: one city pipeline storing the binding as an integer and a string.
		$charleston = $this->locations['charleston'];
		$this->city_pipeline( 'Charleston Events', array( $charleston, (string) $charleston ) );
		// Austin: two pipelines bound to the same location.
		$this->city_pipeline( 'Austin Events', array( $this->locations['austin'] ) );
		$this->city_pipeline( 'Austin TX Events', array( 'Austin' ) );
		// A non-event pipeline whose config mentions the Charleston ID must not match.
		$this->create_flow( $this->create_pipeline( 'Newsletter' ), array( 'publish' => array( 'taxonomy_location_selection' => $charleston ) ) );

		$this->abilities = ( new ReflectionClass( VenueAddAbilities::class ) )->newInstanceWithoutConstructor();
		wp_set_current_user( $this->events_staff() );
	}

	/** Create a pipeline with one configured flow per location binding. */
	private function city_pipeline( string $name, array $locations ): void {
		$this->pipelines[ $name ] = $this->create_pipeline(
			$name,
			array(
				'p_import' => array(
					'pipeline_step_id' => 'p_import',
					'step_type'        => 'event_import',
					'execution_order'  => 0,
				),
				'p_ai'     => array(
					'pipeline_step_id' => 'p_ai',
					'step_type'        => 'ai',
					'execution_order'  => 1,
				),
				'p_upsert' => array(
					'pipeline_step_id' => 'p_upsert',
					'step_type'        => 'upsert',
					'execution_order'  => 2,
				),
			)
		);
		foreach ( $locations as $location ) {
			$this->create_flow(
				$this->pipelines[ $name ],
				array(
					'import' => array(
						'step_type'     => 'event_import',
						'handler_slugs' => array( 'universal_web_scraper' ),
					),
					'upsert' => array(
						'step_type'       => 'upsert',
						'handler_configs' => array( 'upsert_event' => array( 'taxonomy_location_selection' => $location ) ),
					),
				)
			);
		}
	}

	/** Create an events team member who holds no Data Machine capability. */
	private function events_staff(): int {
		$user_id = $this->create_user( 'contributor' );
		get_user_by( 'id', $user_id )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		return $user_id;
	}

	/** Run the ability. */
	private function add_venue( array $input ) {
		return wp_get_ability( 'extrachill/add-venue' )->execute(
			$input + array(
				'name' => 'Hed Hi Studio',
				'url'  => 'https://hedhi.test/events',
			)
		);
	}

	/** Assert that the ability refused with one error code. */
	private function assert_refused( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );
	}

	public function test_events_team_member_passes_add_venue_gate(): void {
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertTrue( TeamAuthorization::current_user_is_events_staff() );
		$this->assertTrue( wp_get_ability( 'extrachill/add-venue' )->check_permissions( array() ) );
	}

	public function test_administrator_passes_add_venue_gate(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->assertTrue( wp_get_ability( 'extrachill/add-venue' )->check_permissions( array() ) );
	}

	public function test_users_without_events_capability_are_denied(): void {
		foreach ( array( $this->create_user( 'contributor' ), $this->create_user( 'subscriber' ), 0 ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assert_refused( 'ability_invalid_permissions', $this->add_venue( array( 'location' => 'Charleston' ) ) );
		}
		$this->assertCount( 2, ( new Flows() )->get_flows_for_pipeline( $this->pipelines['Charleston Events'] ) );
	}

	public function test_schema_requires_name_and_url_and_accepts_location(): void {
		$schema = wp_get_ability( 'extrachill/add-venue' )->get_input_schema();

		$this->assertSame( array( 'name', 'url' ), $schema['required'] );
		$this->assertArrayHasKey( 'location', $schema['properties'] );
		$this->assertArrayHasKey( 'pipeline_id', $schema['properties'] );
	}

	public function test_missing_pipeline_and_location_is_rejected(): void {
		$this->assert_refused( 'missing_pipeline', $this->add_venue( array() ) );
	}

	public function test_location_resolves_city_pipeline(): void {
		$charleston = $this->locations['charleston'];
		foreach ( array( $charleston, (string) $charleston, 'charleston', 'Charleston' ) as $location ) {
			$result = $this->abilities->executeAddVenue(
				array(
					'location' => $location,
					'name'     => 'Hed Hi Studio',
					'url'      => 'https://hedhi.test/events',
					'dry_run'  => true,
				)
			);

			$this->assertIsArray( $result );
			$this->assertSame( $this->pipelines['Charleston Events'], $result['pipeline_id'] );
			$this->assertSame( (string) $charleston, $result['location_term'] );
		}
	}

	public function test_city_pipeline_with_scaffold_still_resolves(): void {
		$pipeline_id = $this->pipelines['Charleston Events'];
		$this->create_flow(
			$pipeline_id,
			array(
				'import' => array( 'step_type' => 'event_import' ),
				'ai'     => array( 'step_type' => 'ai' ),
				'upsert' => array(
					'step_type'       => 'upsert',
					'handler_slugs'   => array(),
					'handler_configs' => array(),
				),
			)
		);

		$location = get_term( $this->locations['charleston'], 'location' );
		$this->assertSame(
			array(
				'pipeline_id'      => $pipeline_id,
				'location_term_id' => $location->term_id,
			),
			$this->abilities->findCityPipelineForLocation( $location )
		);
		$context = $this->abilities->validateCityPipeline( $pipeline_id );
		$this->assertIsArray( $context );
		$this->assertSame( $location->term_id, $context['location']->term_id );
	}

	/**
	 * A flow that imports or upserts, but not both, disqualifies its pipeline.
	 *
	 * @dataProvider partially_configured_flows
	 */
	public function test_city_pipeline_rejects_partially_configured_flow( array $import, array $upsert ): void {
		if ( $upsert ) {
			$upsert['handler_config']['taxonomy_location_selection'] = $this->locations['charleston'];
		}
		$this->create_flow(
			$this->pipelines['Charleston Events'],
			array(
				'import' => array( 'step_type' => 'event_import' ) + $import,
				'upsert' => array( 'step_type' => 'upsert' ) + $upsert,
			)
		);

		$this->assert_refused( 'invalid_city_pipeline', $this->abilities->validateCityPipeline( $this->pipelines['Charleston Events'] ) );
	}

	/** Flow step fragments with only one side configured. */
	public static function partially_configured_flows(): array {
		return array(
			'import only' => array( array( 'handler_slugs' => array( 'universal_web_scraper' ) ), array() ),
			'upsert only' => array( array(), array( 'handler_config' => array() ) ),
		);
	}

	public function test_events_staff_without_data_machine_caps_completes_add_venue_end_to_end(): void {
		$pipeline_id = $this->pipelines['Charleston Events'];
		// Data Machine denies this user when called directly.
		$direct = array(
			'pipeline_id' => $pipeline_id,
			'flow_name'   => 'Direct',
		);
		$this->assertWPError( wp_get_ability( 'datamachine/create-flow' )->execute( $direct ) );

		$result = $this->add_venue(
			array(
				'location'      => 'Charleston',
				'venue_term_id' => $this->venue_id,
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $pipeline_id, $result['pipeline_id'] );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertCount( 3, ( new Flows() )->get_flows_for_pipeline( $pipeline_id ) );
		$steps  = $this->flow_steps( $result['flow_id'] );
		$import = $steps['event_import']['handler_configs']['universal_web_scraper'];
		$upsert = $steps['upsert']['handler_configs']['upsert_event'];
		$this->assertSame( array( 'universal_web_scraper' ), $steps['event_import']['handler_slugs'] );
		$this->assertSame( 'https://hedhi.test/events', $import['source_url'] );
		$this->assertSame( 'Charleston', $import['venue_city'] );
		$this->assertSame( $this->venue_id, (int) $import['venue'] );
		$this->assertTrue( $steps['event_import']['enabled'] );
		$this->assertSame( array( 'upsert_event' ), $steps['upsert']['handler_slugs'] );
		$this->assertSame( (string) $this->locations['charleston'], (string) $upsert['taxonomy_location_selection'] );
		$this->assertSame( 'publish', $upsert['post_status'] );
		$this->assertTrue( $steps['upsert']['enabled'] );
		$this->assertSame( array(), array_column( $steps['ai']['prompt_queue'] ?? array(), 'prompt' ) );
		$this->assertWPError( wp_get_ability( 'datamachine/create-flow' )->execute( $direct ), 'Elevation is scoped to each Data Machine call.' );
	}

	public function test_add_without_term_reuses_same_name_same_city_venue(): void {
		// A same-name venue in another city must not be picked up by name alone.
		$portland_room = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'Hed Hi Studio',
				'slug'     => 'hed-hi-studio-portland',
			)
		);
		update_term_meta( $portland_room, '_venue_city', 'Portland' );
		update_term_meta( $portland_room, '_venue_address', '99 Congress St' );
		update_term_meta( $this->venue_id, '_venue_city', 'Charleston' );
		update_term_meta( $this->venue_id, '_venue_address', '1 Hed Hi Way' );

		$result = $this->add_venue(
			array(
				'location' => 'Charleston',
				'address'  => '1 Hed Hi Way',
				'zip'      => '29401',
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertCount( 2, get_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) ), 'No near-duplicate venue term is minted.' );
		$import = $this->flow_steps( $result['flow_id'] )['event_import']['handler_configs']['universal_web_scraper'];
		$this->assertSame( $this->venue_id, (int) $import['venue'] );
		$this->assertSame( '1 Hed Hi Way', $import['venue_address'] );
		$this->assertSame( '29401', $import['venue_zip'] );
	}

	public function test_add_with_canonical_term_keeps_its_profile(): void {
		$result = $this->add_venue(
			array(
				'location'      => 'Charleston',
				'name'          => 'Hed Hi',
				'address'       => '1 Hed Hi Way',
				'venue_term_id' => $this->venue_id,
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertCount( 1, get_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) ) );
		$this->assertSame( '', get_term_meta( $this->venue_id, '_venue_address', true ) );
	}

	public function test_events_staff_can_create_daily_instagram_publishing_flow(): void {
		// The standalone Data Machine Socials release has no URL claim; the monorepo release declares this one.
		add_filter(
			'datamachine_handlers',
			static function ( array $handlers ): array {
				if ( isset( $handlers['instagram_account'] ) ) {
					$handlers['instagram_account']['meta']['url_claim'] = static fn( string $url ): ?array => 'https://www.instagram.com/hedhi/' === $url ? array( 'username' => 'hedhi' ) : null;
				}
				return $handlers;
			},
			999
		);
		$result = $this->add_venue(
			array(
				'location'      => 'Charleston',
				'venue_term_id' => $this->venue_id,
				'url'           => 'https://www.instagram.com/hedhi/',
				'interval'      => 'hourly',
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'daily', $result['interval'] );
		$this->assertSame( 'hedhi', get_term_meta( $this->venue_id, '_venue_instagram', true ) );
		$steps = $this->flow_steps( $result['flow_id'] );
		$this->assertSame( 'hedhi', $steps['event_import']['handler_configs']['instagram_account']['username'] );
		$upsert = $steps['upsert']['handler_configs']['upsert_event'];
		$this->assertSame( 'publish', $upsert['post_status'] );
		$this->assertArrayNotHasKey( 'taxonomy_venue_selection', $upsert );
		// Data Machine stores a step's message as its one static prompt.
		$this->assertSame( 'static', $steps['ai']['queue_mode'] );
		$this->assertSame( array( EventSourceHandler::EVENT_POLICY ), array_column( $steps['ai']['prompt_queue'], 'prompt' ) );
	}

	public function test_unreadable_instagram_has_clear_verdict(): void {
		$provider = ( new AuthAbilities() )->getProvider( 'instagram' );
		$this->assertNotNull( $provider );
		$provider->save_account(
			array(
				'user_id'           => '17841400000000000',
				'username'          => 'extrachill',
				'access_token'      => 'user-token',
				'page_access_token' => 'page-token',
			)
		);
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $response, array $args, string $url ) use ( &$requests ): array {
				$requests[] = $url;
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode(
						array(
							'error' => array(
								'code'    => 110,
								'message' => 'Invalid user id',
							),
						)
					),
					'response' => array(
						'code'    => 400,
						'message' => 'Bad Request',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			20,
			3
		);

		$result = EventSourceHandler::preflight(
			array(
				'handler_slug'   => 'instagram_account',
				'handler_config' => array( 'username' => 'private' ),
			)
		);

		$this->assert_refused( 'instagram_account_unavailable', $result );
		$this->assertSame( 'Only public Business/Creator accounts can be read.', $result->get_error_message() );
		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'business_discovery.username(private)', rawurldecode( $requests[0] ) );
	}

	public function test_flow_configuration_failure_is_reported(): void {
		$result = $this->add_venue(
			array(
				'location'       => 'Charleston',
				'venue_term_id'  => $this->venue_id,
				'handler_slug'   => 'ticketmaster',
				'handler_config' => array( 'not_a_field' => 'x' ),
			)
		);

		$this->assert_refused( 'flow_creation_failed', $result );
		$this->assertStringStartsWith( 'Failed to create flow: ', $result->get_error_message() );
		$this->assertStringContainsString( 'not_a_field', $result->get_error_message() );
		$this->assertCount( 2, ( new Flows() )->get_flows_for_pipeline( $this->pipelines['Charleston Events'] ), 'A rejected flow is not left behind.' );
	}

	public function test_pipeline_id_still_works_without_location(): void {
		$result = $this->abilities->executeAddVenue(
			array(
				'pipeline_id' => $this->pipelines['Austin Events'],
				'name'        => 'Mohawk',
				'url'         => 'https://mohawk.test/events',
				'dry_run'     => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $this->pipelines['Austin Events'], $result['pipeline_id'] );
		$this->assertSame( (string) $this->locations['austin'], $result['location_term'] );
	}

	public function test_unknown_location_is_rejected(): void {
		foreach ( array( 'Atlantis', '99999999' ) as $location ) {
			$this->assert_refused( 'location_not_found', $this->add_venue( array( 'location' => $location ) ) );
		}
	}

	public function test_location_without_city_pipeline_is_rejected(): void {
		$this->assert_refused( 'no_city_pipeline', $this->add_venue( array( 'location' => 'boise' ) ) );
	}

	public function test_ambiguous_location_name_is_rejected_but_slug_resolves_term(): void {
		$this->assert_refused( 'ambiguous_location', $this->add_venue( array( 'location' => 'Portland' ) ) );

		$result = $this->add_venue( array( 'location' => 'portland-me' ) );
		$this->assert_refused( 'no_city_pipeline', $result );
		$this->assertStringContainsString( 'location ' . $this->locations['portland-me'], $result->get_error_message() );
	}

	public function test_location_with_multiple_city_pipelines_requires_pipeline_id(): void {
		$input  = array(
			'location' => 'Austin',
			'name'     => 'Mohawk',
			'url'      => 'https://mohawk.test/events',
			'dry_run'  => true,
		);
		$result = $this->abilities->executeAddVenue( $input );

		$this->assert_refused( 'ambiguous_city_pipeline', $result );
		$this->assertSame( array( $this->pipelines['Austin Events'], $this->pipelines['Austin TX Events'] ), $result->get_error_data()['pipeline_ids'] );

		$result = $this->abilities->executeAddVenue( $input + array( 'pipeline_id' => $this->pipelines['Austin TX Events'] ) );
		$this->assertIsArray( $result );
		$this->assertSame( $this->pipelines['Austin TX Events'], $result['pipeline_id'] );
	}

	public function test_pipeline_id_must_match_location(): void {
		$result = $this->add_venue(
			array(
				'pipeline_id' => $this->pipelines['Austin Events'],
				'location'    => 'Charleston',
			)
		);
		$this->assert_refused( 'pipeline_location_mismatch', $result );
	}
}
