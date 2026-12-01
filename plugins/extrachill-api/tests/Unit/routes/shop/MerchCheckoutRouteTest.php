<?php
/**
 * Tests for the Buy now merch checkout REST adapter (extrachill#2075).
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises the Turnstile-gated Buy now transport. */
class MerchCheckoutRouteTest extends WP_UnitTestCase {

	/** @var array */
	private $ability_inputs = array();

	/** @var array|WP_Error */
	private $ability_result = array();

	/** Register a controlled start-merch-checkout ability. */
	public function set_up() {
		parent::set_up();

		$this->ability_inputs = array();
		$this->ability_result = array(
			'checkout_url' => 'https://checkout.stripe.com/c/pay/cs_test',
			'session_id'   => 'cs_test',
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

		if ( wp_has_ability( 'extrachill/start-merch-checkout' ) ) {
			wp_unregister_ability( 'extrachill/start-merch-checkout' );
		}

		WP_Abilities_Registry::get_instance()->register(
			'extrachill/start-merch-checkout',
			array(
				'label'               => 'Test merch checkout',
				'description'         => 'Controlled Buy now ability.',
				'category'            => 'extrachill-api-tests',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute_checkout' ),
				'permission_callback' => '__return_true',
			)
		);

		do_action( 'rest_api_init' );
	}

	/** Remove the controlled ability. */
	public function tear_down() {
		wp_unregister_ability( 'extrachill/start-merch-checkout' );
		remove_all_filters( 'extrachill_bypass_turnstile_verification' );
		parent::tear_down();
	}

	/** The public route is registered for POST. */
	public function test_route_is_registered() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/extrachill/v1/shop/checkout', $routes );
		$this->assertArrayHasKey( 'POST', $routes['/extrachill/v1/shop/checkout'][0]['methods'] );
	}

	/** The route runs on the Shop site, where the hidden ability lives. */
	public function test_route_has_shop_affinity() {
		$this->assertSame( 'shop', extrachill_api_rest_ability_route_site( '/extrachill/v1/shop/checkout' ) );
	}

	/** The handler passes the request through to the ability and returns its result. */
	public function test_handler_passes_through_to_the_ability() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/shop/checkout' );
		$request->set_param( 'product', '42' );
		$request->set_param( 'size', ' L ' );
		$request->set_param( 'quantity', 2 );
		$request->set_param( 'email', ' buyer@example.com ' );
		$request->set_param( 'return_url', 'https://extrachill.link/band' );
		$request->set_param( 'turnstile_response', 'token' );

		$response = extrachill_api_merch_checkout( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( $this->ability_result, $response->get_data() );
		$this->assertSame(
			array(
				'product'    => 42,
				'quantity'   => 2,
				'size'       => 'L',
				'email'      => 'buyer@example.com',
				'return_url' => 'https://extrachill.link/band',
			),
			$this->ability_inputs[0]
		);
	}

	/** Optional fields stay absent; quantity defaults to one. */
	public function test_handler_omits_absent_optional_fields() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/shop/checkout' );
		$request->set_param( 'product', 7 );
		$request->set_param( 'variation', 8 );

		extrachill_api_merch_checkout( $request );

		$this->assertSame(
			array(
				'product'   => 7,
				'quantity'  => 1,
				'variation' => 8,
			),
			$this->ability_inputs[0]
		);
	}

	/** Ability errors pass through with their status. */
	public function test_ability_error_passes_through() {
		$this->ability_result = new WP_Error( 'size_required', 'Choose a size.', array( 'status' => 400 ) );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/shop/checkout' );
		$request->set_param( 'product', 20 );

		$result = extrachill_api_merch_checkout( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'size_required', $result->get_error_code() );
	}

	/** A missing Turnstile token is refused before the ability runs. */
	public function test_permission_requires_turnstile() {
		if ( ! function_exists( 'ec_turnstile_check_request' ) ) {
			$this->markTestSkipped( 'extrachill-network Turnstile helpers are not loaded.' );
		}
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE ) {
			$this->markTestSkipped( 'Turnstile is bypassed in local environments.' );
		}
		add_filter( 'extrachill_bypass_turnstile_verification', '__return_false', 999 );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/shop/checkout' );
		$request->set_param( 'product', 42 );

		$result = extrachill_api_merch_checkout_permission( $request );

		$this->assertWPError( $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->ability_inputs );
	}

	/** Controlled ability callback. */
	public function execute_checkout( array $input ) {
		$this->ability_inputs[] = $input;
		return $this->ability_result;
	}
}
