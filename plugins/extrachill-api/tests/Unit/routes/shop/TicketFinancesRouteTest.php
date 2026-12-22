<?php
/**
 * Tests for the seller ticket finances REST adapter (extrachill#2829).
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises the one request behind the Tickets tab's payout status and totals. */
class TicketFinancesRouteTest extends WP_UnitTestCase {

	private const ABILITY = 'extrachill/get-seller-ticket-finances';
	private const ROUTE   = '/extrachill/v1/shop/tickets/finances';

	/** @var array */
	private $inputs = array();

	/** @var true|WP_Error */
	private $allowed = true;

	/** Register a controlled finances ability. */
	public function set_up() {
		parent::set_up();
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
				'label'               => 'Test ticket finances',
				'description'         => 'Controlled finances ability.',
				'category'            => 'extrachill-api-tests',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute_finances' ),
				'permission_callback' => array( $this, 'allow_finances' ),
			)
		);
		do_action( 'rest_api_init' );
	}

	/** Remove the controlled ability. */
	public function tear_down() {
		wp_unregister_ability( self::ABILITY );
		parent::tear_down();
	}

	/** The route is a Shop GET that requires a seller. */
	public function test_route_is_a_shop_read_with_seller_args() {
		$endpoint = $this->endpoint();
		$this->assertSame( array( 'GET' => true ), $endpoint['methods'] );
		$this->assertSame( array( 'seller_type', 'seller_id' ), array_keys( $endpoint['args'] ) );
		$this->assertTrue( $endpoint['args']['seller_type']['required'] );
		$this->assertTrue( $endpoint['args']['seller_id']['required'] );
		$this->assertSame( 'shop', extrachill_api_rest_ability_route_site( self::ROUTE ) );
	}

	/** The seller goes in and the ability's answer comes back unchanged. */
	public function test_passes_the_seller_through() {
		$response = call_user_func( $this->endpoint()['callback'], $this->request() );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( $this->execute_finances( array() ), $response->get_data() );
		$this->assertSame(
			array(
				'seller' => array(
					'type' => 'venue',
					'id'   => 12,
				),
			),
			$this->inputs[0]
		);
	}

	/** The ability's own refusal reaches the client. */
	public function test_refusal_keeps_its_code_and_status() {
		$this->allowed = new WP_Error( 'cannot_manage_seller', 'No access.', array( 'status' => 403 ) );
		$result        = call_user_func( $this->endpoint()['permission_callback'], $this->request() );
		$this->assertWPError( $result );
		$this->assertSame( 'cannot_manage_seller', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->inputs );
	}

	/** Controlled ability callback. */
	public function execute_finances( array $input ) {
		$this->inputs[] = $input;
		return array(
			'payout_status' => array( 'connected' => false ),
			'sales_totals'  => array( 'events' => array() ),
		);
	}

	/** Controlled permission callback. */
	public function allow_finances() {
		return $this->allowed;
	}

	/** The registered endpoint. */
	private function endpoint(): array {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( self::ROUTE, $routes );
		return $routes[ self::ROUTE ][0];
	}

	/** A request naming a venue seller. */
	private function request(): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_param( 'seller_type', 'venue' );
		$request->set_param( 'seller_id', '12' );
		return $request;
	}
}
