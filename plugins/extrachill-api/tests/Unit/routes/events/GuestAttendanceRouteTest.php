<?php
/**
 * Tests for the guest attendance adapters (Extra-Chill/extrachill#2293).
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises the Turnstile-gated guest attendance transport and the prompt event. */
class GuestAttendanceRouteTest extends WP_UnitTestCase {

	/** @var array<string, array> */
	private $ability_inputs = array();

	/** @var array|WP_Error */
	private $ability_result = array( 'status' => 'check_inbox' );

	/** Abilities this suite controls. */
	private const ABILITIES = array( 'extrachill/guest-mark-event', 'extrachill/record-guest-attendance-prompt' );

	/** Register controlled abilities. */
	public function set_up() {
		parent::set_up();

		$this->ability_inputs = array();
		$this->ability_result = array( 'status' => 'check_inbox' );

		if ( ! wp_has_ability_category( 'extrachill-api-tests' ) ) {
			WP_Ability_Categories_Registry::get_instance()->register(
				'extrachill-api-tests',
				array(
					'label'       => 'Extra Chill API Tests',
					'description' => 'Controlled abilities for API transport tests.',
				)
			);
		}

		foreach ( self::ABILITIES as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
			WP_Abilities_Registry::get_instance()->register(
				$name,
				array(
					'label'               => 'Test ' . $name,
					'description'         => 'Controlled guest attendance ability.',
					'category'            => 'extrachill-api-tests',
					'input_schema'        => array( 'type' => 'object' ),
					'execute_callback'    => function ( array $input ) use ( $name ) {
						$this->ability_inputs[ $name ][] = $input;
						return $this->ability_result;
					},
					'permission_callback' => '__return_true',
				)
			);
		}

		do_action( 'rest_api_init' );
	}

	/** Remove the controlled abilities. */
	public function tear_down() {
		foreach ( self::ABILITIES as $name ) {
			wp_unregister_ability( $name );
		}
		remove_all_filters( 'extrachill_bypass_turnstile_verification' );
		remove_all_filters( 'extrachill_api_guest_attendance_rate_limit' );
		remove_all_filters( 'extrachill_api_guest_attendance_prompt_rate_limit' );
		parent::tear_down();
	}

	/** Both public routes are registered on the events site. */
	public function test_routes_are_registered_with_events_affinity() {
		$routes = rest_get_server()->get_routes();
		foreach ( array( '/extrachill/v1/events/(?P<id>\d+)/guest-attendance', '/extrachill/v1/events/(?P<id>\d+)/guest-attendance/prompt' ) as $route ) {
			$this->assertArrayHasKey( $route, $routes );
			$this->assertSame( 'events', extrachill_api_rest_ability_route_site( $route ) );
		}
	}

	/** The handler maps the path ID and forwards only sanitized fields. */
	public function test_handler_forwards_sanitized_input() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
		$request->set_param( 'id', 42 );
		$request->set_param( 'blog_id', 7 );
		$request->set_param( 'email', ' guest@example.com ' );
		$request->set_param( 'turnstile_response', 'token' );
		$request->set_param( 'analytics_context', 'partner_rsvp' );
		$request->set_param( 'referrer', 'javascript:alert(1)' );
		$request->set_param(
			'utm',
			array(
				'utm_source' => '<b>instagram</b>',
				'evil'       => 'nope',
			)
		);

		$response = extrachill_api_handle_guest_attendance( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'status' => 'check_inbox' ), $response->get_data() );
		$this->assertSame(
			array(
				'event_id'          => 42,
				'blog_id'           => 7,
				'analytics_context' => 'partner_rsvp',
				'email'             => 'guest@example.com',
				'digest_opt_in'     => false,
				'utm'               => array( 'utm_source' => 'instagram' ),
			),
			$this->ability_inputs['extrachill/guest-mark-event'][0]
		);
	}

	/** Both endpoints accept and forward ticket-click attribution. */
	public function test_ticket_click_context_is_accepted_and_forwarded() {
		$routes = rest_get_server()->get_routes();
		foreach ( self::ABILITIES as $index => $ability ) {
			$suffix  = $index ? '/prompt' : '';
			$handler = $routes[ '/extrachill/v1/events/(?P<id>\d+)/guest-attendance' . $suffix ][0];
			$this->assertContains( 'ticket_click', $handler['args']['analytics_context']['enum'] );

			$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' . $suffix );
			$request->set_param( 'id', 42 );
			$request->set_param( 'email', 'guest@example.com' );
			$request->set_param( 'analytics_context', 'ticket_click' );
			call_user_func( $handler['callback'], $request );

			$this->assertSame( 'ticket_click', $this->ability_inputs[ $ability ][0]['analytics_context'] );
		}
	}

	/** Only an explicit truthy opt-in reaches the ability as true. */
	public function test_digest_opt_in_is_forwarded_only_when_checked() {
		foreach ( array( true, 'true', '1' ) as $value ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
			$request->set_param( 'id', 42 );
			$request->set_param( 'email', 'guest@example.com' );
			$request->set_param( 'digest_opt_in', $value );
			extrachill_api_handle_guest_attendance( $request );
		}
		foreach ( array( false, 'false', '0', null ) as $value ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
			$request->set_param( 'id', 42 );
			$request->set_param( 'email', 'guest@example.com' );
			$request->set_param( 'digest_opt_in', $value );
			extrachill_api_handle_guest_attendance( $request );
		}

		$opt_ins = array_column( $this->ability_inputs['extrachill/guest-mark-event'], 'digest_opt_in' );
		$this->assertSame( array( true, true, true, false, false, false, false ), $opt_ins );
	}

	/** Success is opaque even if the ability returns more. */
	public function test_success_response_is_opaque() {
		$this->ability_result = array(
			'status'  => 'check_inbox',
			'user_id' => 99,
		);

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
		$request->set_param( 'id', 42 );
		$request->set_param( 'email', 'guest@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), extrachill_api_handle_guest_attendance( $request )->get_data() );
	}

	/** Ability errors pass through. */
	public function test_ability_error_passes_through() {
		$this->ability_result = new WP_Error( 'invalid_email', 'Enter a valid email address.', array( 'status' => 400 ) );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
		$request->set_param( 'id', 42 );
		$request->set_param( 'email', 'nope' );

		$result = extrachill_api_handle_guest_attendance( $request );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
	}

	/** The prompt route forwards only the event fields. */
	public function test_prompt_forwards_event_only() {
		$this->ability_result = array( 'status' => 'recorded' );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance/prompt' );
		$request->set_param( 'id', 42 );
		$request->set_param( 'analytics_context', 'other' );

		$response = extrachill_api_handle_guest_attendance_prompt( $request );

		$this->assertSame( array( 'status' => 'recorded' ), $response->get_data() );
		$this->assertSame(
			array(
				'event_id' => 42,
				'blog_id'  => 0,
			),
			$this->ability_inputs['extrachill/record-guest-attendance-prompt'][0]
		);
	}

	/** A known step reaches the ability; an unknown one is refused by the route. */
	public function test_prompt_step_is_forwarded_and_closed() {
		$this->ability_result = array( 'status' => 'recorded' );
		$args                 = rest_get_server()->get_routes()['/extrachill/v1/events/(?P<id>\d+)/guest-attendance/prompt'][0]['args'];

		foreach ( array( 'viewed', 'started', 'failed' ) as $step ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance/prompt' );
			$request->set_attributes( array( 'args' => $args ) );
			$request->set_param( 'id', 42 );
			$request->set_param( 'step', $step );

			$this->assertTrue( $request->sanitize_params() );
			extrachill_api_handle_guest_attendance_prompt( $request );
		}
		$this->assertSame(
			array( 'viewed', 'started', 'failed' ),
			array_column( $this->ability_inputs['extrachill/record-guest-attendance-prompt'], 'step' )
		);

		$request->set_param( 'step', 'finished' );
		// Enum is enforced by core's default rest_parse_request_arg sanitizer.
		$invalid = $request->sanitize_params();
		$this->assertWPError( $invalid );
		$this->assertArrayHasKey( 'step', $invalid->get_error_data()['params'] );
	}

	/** One client can open ten email steps a minute and send every event. */
	public function test_prompt_default_budget_covers_every_step_event() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		add_filter( 'extrachill_rate_limit_store', array( $this, 'use_test_rate_limit_store' ) );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance/prompt' );

		for ( $sent = 0; $sent < 40; $sent++ ) {
			$this->assertTrue( extrachill_api_guest_attendance_prompt_permission( $request ) );
		}
		$this->assertWPError( extrachill_api_guest_attendance_prompt_permission( $request ) );
		remove_filter( 'extrachill_rate_limit_store', array( $this, 'use_test_rate_limit_store' ) );
	}

	/** A missing Turnstile token is refused before the ability runs. */
	public function test_permission_requires_turnstile() {
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE ) {
			$this->markTestSkipped( 'Turnstile is bypassed in local environments.' );
		}
		add_filter( 'extrachill_bypass_turnstile_verification', '__return_false', 999 );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance' );
		$request->set_param( 'email', 'guest@example.com' );

		$result = extrachill_api_guest_attendance_permission( $request );

		$this->assertWPError( $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->ability_inputs );
	}

	/** The prompt route is rate limited, without Turnstile. */
	public function test_prompt_permission_is_rate_limited() {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int( 1, 250 );
		add_filter( 'extrachill_rate_limit_store', array( $this, 'use_test_rate_limit_store' ) );
		add_filter( 'extrachill_api_guest_attendance_prompt_rate_limit', static fn() => 1 );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/42/guest-attendance/prompt' );

		$this->assertTrue( extrachill_api_guest_attendance_prompt_permission( $request ) );
		$second = extrachill_api_guest_attendance_prompt_permission( $request );
		$this->assertWPError( $second );
		$this->assertSame( 429, $second->get_error_data()['status'] );
		remove_filter( 'extrachill_rate_limit_store', array( $this, 'use_test_rate_limit_store' ) );
	}

	/** @var array<string, int> Deterministic rate-limit counters. */
	private $rate_counts = array();

	/** Return the deterministic test counter. */
	public function use_test_rate_limit_store() {
		return array( $this, 'increment_test_rate_limit' );
	}

	/** Increment one deterministic counter. */
	public function increment_test_rate_limit( $key ) {
		$this->rate_counts[ $key ] = ( $this->rate_counts[ $key ] ?? 0 ) + 1;
		return $this->rate_counts[ $key ];
	}
}
