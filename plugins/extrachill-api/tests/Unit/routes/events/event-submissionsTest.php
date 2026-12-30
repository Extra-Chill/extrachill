<?php
/**
 * Tests for the event submission REST adapter.
 *
 * @package ExtraChill\API\Tests
 */

require_once dirname( __DIR__, 3 ) . '/support/RestoresAbilities.php';

/** Exercises the current ability-backed event submission contract. */
class Event_SubmissionsTest extends WP_UnitTestCase {

	use ExtraChill_API_Restores_Abilities;

	/** @var array */
	private $ability_inputs = array();

	/** @var array<string,int> */
	private $rate_counts = array();

	/** @var WP_Error|null Error the controlled ability returns, if set. */
	private $ability_error = null;

	/** Register a controlled submit-event ability. */
	public function set_up() {
		parent::set_up();
		add_filter( 'extrachill_rate_limit_store', array( $this, 'counter_store' ) );

		if ( ! wp_has_ability_category( 'extrachill-api-tests' ) ) {
			WP_Ability_Categories_Registry::get_instance()->register(
				'extrachill-api-tests',
				array(
					'label'       => 'Extra Chill API Tests',
					'description' => 'Controlled abilities for API transport tests.',
				)
			);
		}

		$this->remove_ability( 'extrachill/submit-event' );
		WP_Abilities_Registry::get_instance()->register(
			'extrachill/submit-event',
			array(
				'label'               => 'Test event submission',
				'description'         => 'Controlled event submission ability.',
				'category'            => 'extrachill-api-tests',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute_submission' ),
				'permission_callback' => '__return_true',
			)
		);

		do_action( 'rest_api_init' );
	}

	/** Remove the controlled ability. */
	public function tear_down() {
		wp_unregister_ability( 'extrachill/submit-event' );
		remove_filter( 'extrachill_rate_limit_store', array( $this, 'counter_store' ) );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** The public route remains registered at the compatibility boundary. */
	public function test_route_is_registered() {
		$this->assertArrayHasKey( '/extrachill/v1/event-submissions', rest_get_server()->get_routes() );
	}

	/** The member branch requires a nonce, not a Turnstile token, and caps actual writes. */
	public function test_member_nonce_and_rate_limit() {
		wp_set_current_user( self::factory()->user->create() );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_header( 'X-WP-Nonce', 'invalid' );
		$this->assertSame( 'rest_cookie_invalid_nonce', extrachill_api_event_submission_permission( $request )->get_error_code() );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$this->assertTrue( extrachill_api_event_submission_permission( $request ) );
		for ( $i = 0; $i < 10; ++$i ) {
			$this->assertInstanceOf( WP_REST_Response::class, extrachill_api_handle_event_submission( $request ) );
		}
		$this->assertSame( 'event_submission_rate_limited', extrachill_api_handle_event_submission( $request )->get_error_code() );
		$this->assertCount( 10, $this->ability_inputs );
	}

	/** A guest cannot use the normal endpoint without the original security check. */
	public function test_guest_without_token_is_rejected() {
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE ) {
			$this->markTestSkipped( 'The network intentionally bypasses Turnstile on local WordPress.' );
		}
		add_filter( 'extrachill_bypass_turnstile_verification', '__return_false', 999 );
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$result  = extrachill_api_event_submission_permission( $request );
		remove_filter( 'extrachill_bypass_turnstile_verification', '__return_false', 999 );
		$this->assertWPError( $result );
		$this->assertSame( 'turnstile_missing_token', $result->get_error_code() );
		$this->assertSame( array(), $this->ability_inputs );
	}

	/** The email route caps requests from one client across recipient addresses. */
	public function test_email_fallback_client_limit() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions/email' );
		extrachill_api_set_route_affinity_context( $request, array(
			'client'      => str_repeat( 'a', 64 ),
			'remote_addr' => '198.51.100.12',
		) );
		for ( $i = 0; $i < 3; ++$i ) {
			$request->set_param( 'contact_email', "person{$i}@example.test" );
			$this->assertSame( 'missing_contact', extrachill_api_email_event_submission( $request )->get_error_code() );
		}
		$this->assertSame( 'public_write_rate_limited', extrachill_api_email_event_submission( $request )->get_error_code() );
		$this->assertSame( array(), $this->ability_inputs );
	}

	/** Install a deterministic counter store for admission tests. */
	public function counter_store() {
		return function ( $key ) {
			$this->rate_counts[ $key ] = ( $this->rate_counts[ $key ] ?? 0 ) + 1;
			return $this->rate_counts[ $key ];
		};
	}

	/** Sanitized request fields are forwarded to the canonical ability. */
	public function test_handler_forwards_sanitized_input() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_param( 'event_title', '<b>Live</b> at The Royal American' );
		$request->set_param( 'event_date', '2026-08-01' );
		$request->set_param( 'event_link', 'javascript:alert(1)' );
		$request->set_param( 'notes', 'Doors <script>alert(1)</script> at 8' );

		$response = extrachill_api_handle_event_submission( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'accepted' => true ), $response->get_data() );
		$this->assertSame( 'Live at The Royal American', $this->ability_inputs[0]['event_title'] );
		$this->assertSame( '', $this->ability_inputs[0]['event_link'] );
		$this->assertSame( 'Doors  at 8', $this->ability_inputs[0]['notes'] );
	}

	/** Correction intake uses the same ability without passing through new-event fields. */
	public function test_handler_forwards_only_correction_fields_to_the_existing_ability() {
		$request = $this->validated_request(
			array(
				'correction_event_id' => '822129',
				'correction_problem'  => 'Wrong ticket link',
				'correction_detail'   => 'Use the venue link',
				'event_title'         => 'Not a new event',
				'turnstile_response'  => 'checked at the permission boundary',
			)
		);
		$this->assertInstanceOf( WP_REST_Response::class, extrachill_api_handle_event_submission( $request ) );
		$this->assertSame(
			array(
				'correction_event_id' => 822129,
				'correction_problem'  => 'Wrong ticket link',
				'correction_detail'   => 'Use the venue link',
				'correction_source'   => '',
			),
			$this->ability_inputs[0]
		);
	}

	/** A venue picked from suggestions is forwarded as an integer term ID (extrachill-events#965). */
	public function test_handler_forwards_chosen_venue_term_id() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_param( 'event_title', 'A Nightmare on King Street' );
		$request->set_param( 'event_date', '2026-10-18' );
		$request->set_param( 'venue_name', 'Recovery Room Tavern' );
		$request->set_param( 'venue_term_id', '104506' );

		extrachill_api_handle_event_submission( $request );

		$this->assertSame( 104506, $this->ability_inputs[0]['venue_term_id'] );
		$this->assertSame( 'Recovery Room Tavern', $this->ability_inputs[0]['venue_name'] );
	}

	/** A free-text venue with no pick forwards a zero term ID. */
	public function test_handler_forwards_zero_venue_term_id_for_free_text_venue() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_param( 'event_title', 'Basement Show' );
		$request->set_param( 'event_date', '2026-10-18' );
		$request->set_param( 'venue_name', 'Brand New Room' );

		extrachill_api_handle_event_submission( $request );

		$this->assertSame( 0, $this->ability_inputs[0]['venue_term_id'] );
		$this->assertSame( 'Brand New Room', $this->ability_inputs[0]['venue_name'] );
	}

	/**
	 * Run a request through the route's own argument validation and sanitization.
	 *
	 * @param array $params Request params.
	 * @return WP_REST_Request|WP_Error Request on success, error on invalid params.
	 */
	private function validated_request( array $params ) {
		$routes  = rest_get_server()->get_routes();
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_attributes( array( 'args' => $routes['/extrachill/v1/event-submissions'][0]['args'] ) );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$valid = $request->has_valid_params();
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$sanitized = $request->sanitize_params();
		return is_wp_error( $sanitized ) ? $sanitized : $request;
	}

	/** The form posts venue_term_id="" for a typed venue; it must not 400 (#201). */
	public function test_route_accepts_empty_venue_term_id() {
		$request = $this->validated_request(
			array(
				'event_title'   => 'Basement Show',
				'event_date'    => '2026-10-18',
				'venue_name'    => 'Brand New Room',
				'venue_term_id' => '',
			)
		);

		$this->assertInstanceOf( WP_REST_Request::class, $request );
		extrachill_api_handle_event_submission( $request );
		$this->assertSame( 0, $this->ability_inputs[0]['venue_term_id'] );
	}

	/** A picked venue still validates and forwards as an integer. */
	public function test_route_accepts_numeric_venue_term_id() {
		$request = $this->validated_request(
			array(
				'event_title'   => 'A Nightmare on King Street',
				'event_date'    => '2026-10-18',
				'venue_name'    => 'Recovery Room Tavern',
				'venue_term_id' => '104506',
			)
		);

		$this->assertInstanceOf( WP_REST_Request::class, $request );
		extrachill_api_handle_event_submission( $request );
		$this->assertSame( 104506, $this->ability_inputs[0]['venue_term_id'] );
	}

	/** Garbage term IDs are still rejected. */
	public function test_route_rejects_non_numeric_venue_term_id() {
		$result = $this->validated_request(
			array(
				'event_title'   => 'Basement Show',
				'event_date'    => '2026-10-18',
				'venue_name'    => 'Brand New Room',
				'venue_term_id' => 'abc',
			)
		);

		$this->assertWPError( $result );
	}

	/** A flyer-only request (no title, no date) passes route validation (#203). */
	public function test_route_does_not_require_title_or_date() {
		$routes  = rest_get_server()->get_routes();
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$request->set_attributes( array( 'args' => $routes['/extrachill/v1/event-submissions'][0]['args'] ) );
		$request->set_param( 'venue_name', 'Lo-Fi Brewing' );

		$this->assertTrue( $request->has_valid_params() );
	}

	/** The ability's own missing_fields error passes through unchanged. */
	public function test_handler_passes_through_ability_error() {
		$this->ability_error = new WP_Error( 'missing_fields', 'Event title and date are required.', array( 'status' => 400 ) );
		$request             = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );

		$response = extrachill_api_handle_event_submission( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'missing_fields', $response->get_error_code() );
	}

	/** A submission refused before the ability runs is recorded by the real Analytics writer. */
	public function test_early_rejection_is_recorded_as_an_analytics_event() {
		$count   = array( 'event_type' => 'event_submission_result' );
		$before  = extrachill_count_analytics_events( $count );
		$handler = array( 'callback' => 'extrachill_api_handle_event_submission' );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions' );
		$error   = new WP_Error( 'turnstile_missing_token', 'Complete the check.', array( 'status' => 400 ) );

		$this->assertSame( $error, extrachill_api_track_event_submission_rejection( $error, $handler, $request ) );
		$this->assertSame( $before + 1, extrachill_count_analytics_events( $count ) );

		// The ability records its own outcomes, so its errors are not counted twice.
		extrachill_api_track_event_submission_rejection( new WP_Error( 'missing_fields' ), $handler, $request );
		$this->assertSame( $before + 1, extrachill_count_analytics_events( $count ) );
	}

	/** Controlled ability callback. */
	public function execute_submission( array $input ) {
		$this->ability_inputs[] = $input;
		if ( $this->ability_error ) {
			return $this->ability_error;
		}
		return array( 'accepted' => true );
	}
}
