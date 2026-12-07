<?php
/**
 * Tests for the "Where should my band play?" REST adapter (#2251).
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises the public lookup transport over a controlled ability. */
class WhereToPlayRouteTest extends WP_UnitTestCase {

	private const ABILITY = 'extrachill/booking-intel-query';
	private const ROUTE   = '/extrachill/v1/where-to-play';

	/** @var array[] */
	private $ability_inputs = array();

	/** @var string[] */
	private $clients = array();

	/** @var array|WP_Error */
	private $ability_result = array();

	/** Register a controlled lookup ability. */
	public function set_up() {
		parent::set_up();

		$this->ability_inputs = array();
		$this->clients        = array();
		$this->ability_result = array(
			'venues' => array(),
			'acts'   => array(),
			'cached' => false,
		);

		if ( ! wp_has_ability_category( 'extrachill-api-tests' ) ) {
			WP_Ability_Categories_Registry::get_instance()->register(
				'extrachill-api-tests',
				array(
					'label'       => 'Extra Chill API Tests',
					'description' => 'Controlled abilities for API transport tests.',
				)
			);
		}
		if ( wp_has_ability( self::ABILITY ) ) {
			wp_unregister_ability( self::ABILITY );
		}
		WP_Abilities_Registry::get_instance()->register(
			self::ABILITY,
			array(
				'label'               => 'Test where-to-play lookup',
				'description'         => 'Controlled lookup ability.',
				'category'            => 'extrachill-api-tests',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute_lookup' ),
				'permission_callback' => '__return_true',
			)
		);

		// Keep dispatch local: affinity forwarding to the events site needs HTTP.
		remove_filter( 'rest_pre_dispatch', 'extrachill_api_route_affinity_dispatch', 10 );

		$GLOBALS['wp_rest_server'] = null;
	}

	/** Remove the controlled ability. */
	public function tear_down() {
		if ( wp_has_ability( self::ABILITY ) ) {
			wp_unregister_ability( self::ABILITY );
		}
		$GLOBALS['wp_rest_server'] = null;
		unset( $_SERVER['REMOTE_ADDR'] );
		add_filter( 'rest_pre_dispatch', 'extrachill_api_route_affinity_dispatch', 10, 3 );
		parent::tear_down();
	}

	/**
	 * Controlled ability callback.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public function execute_lookup( $input ) {
		$this->ability_inputs[] = $input;
		$this->clients[]        = (string) apply_filters( 'extrachill_events_where_to_play_client', '' );
		return $this->ability_result;
	}

	/** Public GET route with capped args. */
	public function test_route_is_public_readonly_and_capped() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( self::ROUTE, $routes );

		$endpoint = $routes[ self::ROUTE ][0];
		$this->assertSame( array( 'GET' ), array_keys( array_filter( $endpoint['methods'] ) ) );
		$this->assertSame( '__return_true', $endpoint['permission_callback'] );
		$this->assertSame( array( self::ABILITY ), $endpoint['_extrachill_abilities'] );
		$this->assertSame( 10, $endpoint['args']['venue_limit']['maximum'] );
		$this->assertSame( 10, $endpoint['args']['act_limit']['maximum'] );
	}

	/** The ability is registered on the events site. */
	public function test_route_has_events_affinity() {
		$this->assertSame( 'events', extrachill_api_rest_ability_route_site( self::ROUTE ) );
	}

	/** Anonymous GET maps params onto the ability and hands over the caller IP. */
	public function test_anonymous_lookup_runs_the_ability() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'artist', 'Ref Band' );
		$request->set_param( 'city', 'austin' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'artist'      => 'ref-band',
				'city'        => 'austin',
				'venue_limit' => 8,
				'act_limit'   => 8,
			),
			$this->ability_inputs[0]
		);
		$this->assertSame( '203.0.113.9', $this->clients[0] );
		$this->assertFalse( has_filter( 'extrachill_events_where_to_play_client' ), 'The client override is request-scoped.' );
	}

	/** The city label keeps its state: it is text-sanitized, not slugified. */
	public function test_city_label_is_passed_through_with_its_state() {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'artist', 'susto' );
		$request->set_param( 'city', '  Charleston, SC <b>' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Charleston, SC', $this->ability_inputs[0]['city'] );
		$this->assertSame( 'sanitize_text_field', rest_get_server()->get_routes()[ self::ROUTE ][0]['args']['city']['sanitize_callback'] );
	}

	/** An unknown city surfaces the ability's 404 message. */
	public function test_unknown_city_returns_the_ability_error() {
		$this->ability_result = new WP_Error( 'where_to_play_unknown_city', 'We could not find that city on the calendar.', array( 'status' => 404 ) );

		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'artist', 'susto' );
		$request->set_param( 'city', 'Nowhere, ZZ' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'where_to_play_unknown_city', $response->get_data()['code'] );
	}

	/** Over-cap limits are rejected by the route schema. */
	public function test_over_cap_limits_are_rejected() {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'artist', 'ref-band' );
		$request->set_param( 'city', 'austin' );
		$request->set_param( 'venue_limit', 500 );

		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( array(), $this->ability_inputs );
	}

	/** Rate-limited lookups answer 429 with Retry-After. */
	public function test_rate_limit_sets_retry_after() {
		$this->ability_result = new WP_Error(
			'where_to_play_rate_limited',
			'Slow down.',
			array(
				'status'      => 429,
				'retry_after' => 120,
			)
		);

		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'artist', 'ref-band' );
		$request->set_param( 'city', 'austin' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( '120', $response->get_headers()['Retry-After'] );
	}
}
