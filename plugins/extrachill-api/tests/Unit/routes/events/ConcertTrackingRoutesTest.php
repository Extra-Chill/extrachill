<?php
/**
 * Tests for bounded public concert tracking REST routes.
 *
 * @package ExtraChill\API\Tests
 */

require_once dirname( __DIR__, 3 ) . '/support/RestoresAbilities.php';

/**
 * Exercises the registered Extra Chill transport, including REST validation.
 */
class Concert_Tracking_RoutesTest extends WP_UnitTestCase {

	use ExtraChill_API_Restores_Abilities;

	/**
	 * History ability inputs.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $history_inputs = array();

	/**
	 * Attendance ability inputs.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $attendance_inputs = array();

	/**
	 * Stats ability inputs.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $stats_inputs = array();

	/**
	 * Search ability inputs.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $search_inputs = array();

	/**
	 * Whether the test registered its ability category.
	 *
	 * @var bool
	 */
	private $registered_category = false;

	/**
	 * Ability names registered by the test.
	 *
	 * @var string[]
	 */
	private $registered_abilities = array();

	/**
	 * Register controlled abilities behind the real REST adapters.
	 */
	public function set_up() {
		parent::set_up();

		$category_registry = WP_Ability_Categories_Registry::get_instance();
		if ( ! wp_has_ability_category( 'extrachill-api-tests' ) ) {
			$category_registry->register(
				'extrachill-api-tests',
				array(
					'label'       => 'Extra Chill API Tests',
					'description' => 'Controlled abilities for REST adapter tests.',
				)
			);
			$this->registered_category = true;
		}

		$this->register_test_ability(
			'extrachill/get-user-shows',
			array(
				'user_id'   => array( 'type' => 'integer' ),
				'period'    => array( 'type' => 'string' ),
				'year'      => array( 'type' => 'integer' ),
				'date_from' => array( 'type' => 'string' ),
				'date_to'   => array( 'type' => 'string' ),
				'page'      => array( 'type' => 'integer' ),
				'per_page'  => array( 'type' => 'integer' ),
			),
			array( $this, 'execute_history' )
		);
		$this->register_test_ability(
			'extrachill/get-event-attendance',
			array(
				'event_id'          => array( 'type' => 'integer' ),
				'include_attendees' => array( 'type' => 'boolean' ),
				'limit'             => array( 'type' => 'integer' ),
			),
			array( $this, 'execute_attendance' )
		);
		$this->register_test_ability(
			'extrachill/get-user-concert-stats',
			array(
				'user_id'   => array( 'type' => 'integer' ),
				'year'      => array( 'type' => 'integer' ),
				'date_from' => array( 'type' => 'string' ),
				'date_to'   => array( 'type' => 'string' ),
			),
			array( $this, 'execute_stats' )
		);
		$this->register_test_ability(
			'extrachill/search-events-for-marking',
			array(
				'query'    => array( 'type' => 'string' ),
				'period'   => array( 'type' => 'string' ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
			),
			array( $this, 'execute_search' )
		);

		do_action( 'rest_api_init' );
	}

	/**
	 * Remove test registry entries.
	 */
	public function tear_down() {
		foreach ( $this->registered_abilities as $ability_name ) {
			wp_unregister_ability( $ability_name );
		}
		if ( $this->registered_category ) {
			wp_unregister_ability_category( 'extrachill-api-tests' );
		}

		parent::tear_down();
	}

	/**
	 * Route schemas mirror the canonical Users bounds without coercive sanitizers.
	 */
	public function test_route_schemas_mirror_canonical_bounds() {
		$routes          = rest_get_server()->get_routes();
		$history_schema  = $routes['/extrachill/v1/concert-tracking/user/(?P<user_id>\d+)/shows'][0]['args']['per_page'];
		$attendee_schema = $routes['/extrachill/v1/concert-tracking/event/(?P<event_id>\d+)'][0]['args']['limit'];

		$this->assertSame( array( 1, 20, 100 ), array( $history_schema['minimum'], $history_schema['default'], $history_schema['maximum'] ) );
		$this->assertSame( array( 1, 10, 100 ), array( $attendee_schema['minimum'], $attendee_schema['default'], $attendee_schema['maximum'] ) );
		$this->assertArrayNotHasKey( 'sanitize_callback', $history_schema );
		$this->assertArrayNotHasKey( 'sanitize_callback', $attendee_schema );
	}

	/**
	 * Defaults and both valid boundaries reach the canonical history ability unchanged.
	 */
	public function test_history_route_forwards_default_minimum_and_maximum() {
		foreach ( array( null, 1, 100 ) as $per_page ) {
			$params   = null === $per_page ? array() : array( 'per_page' => $per_page );
			$response = $this->dispatch( '/extrachill/v1/concert-tracking/user/7/shows', $params );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $per_page ?? 20, $response->get_data()['per_page'] );
		}
	}

	/**
	 * Defaults and both valid boundaries reach the canonical attendee ability unchanged.
	 */
	public function test_attendance_route_forwards_default_minimum_and_maximum() {
		foreach ( array( null, 1, 100 ) as $limit ) {
			$params = array( 'include_attendees' => true );
			if ( null !== $limit ) {
				$params['limit'] = $limit;
			}
			$response = $this->dispatch( '/extrachill/v1/concert-tracking/event/42', $params );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $limit ?? 10, $response->get_data()['limit'] );
		}
	}

	/**
	 * Invalid public pagination never reaches the history ability.
	 *
	 * @dataProvider invalid_bound_provider
	 * @param mixed $value Invalid request value.
	 */
	public function test_history_route_rejects_invalid_values_before_ability( $value ) {
		$calls_before = count( $this->history_inputs );
		$response     = $this->dispatch(
			'/extrachill/v1/concert-tracking/user/7/shows',
			array( 'per_page' => $value )
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertCount( $calls_before, $this->history_inputs );
	}

	/**
	 * Invalid public attendee limits never reach the attendance ability.
	 *
	 * @dataProvider invalid_bound_provider
	 * @param mixed $value Invalid request value.
	 */
	public function test_attendance_route_rejects_invalid_values_before_ability( $value ) {
		$calls_before = count( $this->attendance_inputs );
		$response     = $this->dispatch(
			'/extrachill/v1/concert-tracking/event/42',
			array(
				'include_attendees' => true,
				'limit'             => $value,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertCount( $calls_before, $this->attendance_inputs );
	}

	/**
	 * Private-history errors retain the canonical code and HTTP status.
	 *
	 * @dataProvider private_history_route_provider
	 * @param string $route Private history or stats route.
	 */
	public function test_private_history_errors_propagate_unchanged( $route ) {
		$response = $this->dispatch( $route, array() );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'concert_history_private', $response->get_data()['code'] );
	}

	/**
	 * Private-history route paths.
	 *
	 * @return array<string, array{string}>
	 */
	public function private_history_route_provider() {
		return array(
			'history' => array( '/extrachill/v1/concert-tracking/user/99/shows' ),
			'stats'   => array( '/extrachill/v1/concert-tracking/user/99/stats' ),
		);
	}

	/**
	 * Public history remains ability-owned and past-only through the wrapper.
	 */
	public function test_public_history_is_past_only_without_wrapper_policy() {
		$response = $this->dispatch(
			'/extrachill/v1/concert-tracking/user/8/shows',
			array( 'period' => 'all' )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'all', end( $this->history_inputs )['period'] );
		$this->assertSame( array( 'Past Show' ), wp_list_pluck( $response->get_data()['shows'], 'title' ) );
	}

	/**
	 * Public stats remain ability-owned and past-only through the wrapper.
	 */
	public function test_public_stats_are_past_only_without_wrapper_policy() {
		$response = $this->dispatch(
			'/extrachill/v1/concert-tracking/user/8/stats',
			array( 'date_to' => '2099-12-31' )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '2099-12-31', end( $this->stats_inputs )['date_to'] );
		$this->assertSame( 'past', $response->get_data()['latest_show']['timing'] );
	}

	/**
	 * Search route forwards period defaults and explicit values unchanged.
	 */
	public function test_search_route_forwards_period_and_defaults() {
		wp_set_current_user( self::factory()->user->create() );

		foreach ( array( null, 'upcoming', 'all' ) as $period ) {
			$params = array( 'query' => 'Dead' );
			if ( null !== $period ) {
				$params['period'] = $period;
			}
			$response = $this->dispatch( '/extrachill/v1/concert-tracking/search', $params );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $period ?? 'past', end( $this->search_inputs )['period'] );
			$this->assertSame( 'Dead', end( $this->search_inputs )['query'] );
		}
	}

	/**
	 * Invalid period values never reach the search ability.
	 */
	public function test_search_route_rejects_invalid_period_before_ability() {
		wp_set_current_user( self::factory()->user->create() );

		$calls_before = count( $this->search_inputs );
		$response     = $this->dispatch(
			'/extrachill/v1/concert-tracking/search',
			array(
				'query'  => 'Dead',
				'period' => 'bogus',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertCount( $calls_before, $this->search_inputs );
	}

	/**
	 * Filtered attendee identities do not alter aggregate counts or owner state.
	 */
	public function test_attendee_filtering_preserves_count_parity() {
		$response = $this->dispatch(
			'/extrachill/v1/concert-tracking/event/77',
			array( 'include_attendees' => true )
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 3, $data['count'] );
		$this->assertCount( 2, $data['attendees'] );
		$this->assertTrue( $data['user_marked'] );
		$this->assertSame( '3 were there', $data['count_label'] );
	}

	/**
	 * Invalid values shared by both public bounded parameters.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function invalid_bound_provider() {
		return array(
			'negative'       => array( -5 ),
			'zero'           => array( 0 ),
			'nonnumeric'     => array( 'all' ),
			'over limit'     => array( 101 ),
			'realistic huge' => array( PHP_INT_MAX ),
		);
	}

	/**
	 * Controlled history ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public function execute_history( array $input ) {
		$this->history_inputs[] = $input;
		if ( 99 === $input['user_id'] ) {
			return new WP_Error( 'concert_history_private', 'This concert history is private.', array( 'status' => 403 ) );
		}
		if ( 8 === $input['user_id'] ) {
			return array(
				'shows'    => array(
					array(
						'title'  => 'Past Show',
						'timing' => 'past',
					),
				),
				'total'    => 1,
				'pages'    => 1,
				'page'     => $input['page'],
				'per_page' => $input['per_page'],
			);
		}

		return array(
			'shows'    => array(),
			'total'    => 0,
			'pages'    => 0,
			'page'     => $input['page'],
			'per_page' => $input['per_page'],
		);
	}

	/**
	 * Controlled attendance ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute_attendance( array $input ) {
		$this->attendance_inputs[] = $input;
		if ( 77 === $input['event_id'] ) {
			return array(
				'count'       => 3,
				'count_label' => '3 were there',
				'timing'      => 'past',
				'user_marked' => true,
				'attendees'   => array(
					array(
						'user_id'      => 1,
						'display_name' => 'Public One',
					),
					array(
						'user_id'      => 3,
						'display_name' => 'Public Two',
					),
				),
				'limit'       => $input['limit'],
			);
		}

		return array(
			'count'       => 0,
			'count_label' => '0 were there',
			'timing'      => 'past',
			'user_marked' => false,
			'attendees'   => array(),
			'limit'       => $input['limit'],
		);
	}

	/**
	 * Controlled search ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute_search( array $input ) {
		$this->search_inputs[] = $input;

		return array(
			'events'   => array(),
			'total'    => 0,
			'pages'    => 0,
			'page'     => $input['page'],
		);
	}

	/**
	 * Controlled stats ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public function execute_stats( array $input ) {
		$this->stats_inputs[] = $input;
		if ( 99 === $input['user_id'] ) {
			return new WP_Error( 'concert_history_private', 'This concert history is private.', array( 'status' => 403 ) );
		}
		if ( 8 === $input['user_id'] ) {
			return array(
				'total_shows' => 1,
				'latest_show' => array(
					'title'  => 'Past Show',
					'timing' => 'past',
				),
			);
		}

		return array( 'total_shows' => 1 );
	}

	/**
	 * Register a controlled ability directly in the initialized test registry.
	 *
	 * @param string   $name Ability name.
	 * @param array    $properties Input properties.
	 * @param callable $callback Execute callback.
	 */
	private function register_test_ability( $name, array $properties, $callback ) {
		$this->remove_ability( $name );

		$ability = WP_Abilities_Registry::get_instance()->register(
			$name,
			array(
				'label'               => 'Test ' . $name,
				'description'         => 'Controlled ability for API transport tests.',
				'category'            => 'extrachill-api-tests',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => $properties,
				),
				'execute_callback'    => $callback,
				'permission_callback' => '__return_true',
			)
		);

		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->registered_abilities[] = $name;
	}

	/**
	 * Dispatch a GET request through the actual Extra Chill REST namespace.
	 *
	 * @param string $route Route path.
	 * @param array  $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function dispatch( $route, array $params ) {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}
}
