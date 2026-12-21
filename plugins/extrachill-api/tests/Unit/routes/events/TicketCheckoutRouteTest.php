<?php
/**
 * Ticket checkout REST admission tests.
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises name validation before checkout permission or dispatch. */
class TicketCheckoutRouteTest extends WP_UnitTestCase {
	/** Test admission on the route owner without cross-site HTTP. */
	public function set_up() {
		parent::set_up();
		remove_filter( 'rest_pre_dispatch', 'extrachill_api_route_affinity_dispatch', 10 );
	}

	/** Restore normal routing. */
	public function tear_down() {
		add_filter( 'rest_pre_dispatch', 'extrachill_api_route_affinity_dispatch', 10, 3 );
		parent::tear_down();
	}

	/** Both the character and byte limits reject the request at the route. */
	public function test_rejects_names_over_100_bytes() {
		foreach ( array( str_repeat( 'A', 150 ), str_repeat( '山', 34 ) ) as $name ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/events/tickets/checkout' );
			$request->set_body_params( array(
				'event'          => 101,
				'quantity'       => 1,
				'name'           => $name,
				'email'          => 'buyer@example.com',
				'terms_accepted' => true,
			) );

			$response = rest_do_request( $request );
			$data     = $response->get_data();
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $data['code'] );
			$this->assertArrayHasKey( 'name', $data['data']['params'] );
		}
	}
}
