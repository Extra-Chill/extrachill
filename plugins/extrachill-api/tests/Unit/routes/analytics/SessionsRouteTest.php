<?php
/**
 * Daily sessions REST adapter contract.
 *
 * @package ExtraChill\API\Tests
 */

require_once dirname( __DIR__, 3 ) . '/support/RestoresAbilities.php';

/** Dispatches the real route with a controlled GA ability. */
final class SessionsRouteTest extends WP_UnitTestCase {

	use ExtraChill_API_Restores_Abilities;

	private const ABILITY  = 'datamachine/google-analytics';
	private const CATEGORY = 'analytics-sessions-tests';
	private const DATES    = array(
		'start_date' => '2024-02-29',
		'end_date'   => '2024-03-03',
	);

	/** @var array Captured input. */
	private $input;

	/** @var array|WP_Error Controlled ability result. */
	private $result;

	/** Install a controlled GA ability. */
	public function set_up() {
		parent::set_up();
		$this->input  = array();
		$this->result = array(
			'success'  => true,
			'results'  => array( array( 'date' => '20240229', 'sessions' => '42', 'users' => 37 ) ),
			'property' => 'not part of this report',
		);
		$this->remove_ability( self::ABILITY );
		WP_Ability_Categories_Registry::get_instance()->register(
			self::CATEGORY,
			array(
				'label'       => 'Analytics sessions tests',
				'description' => 'Controlled daily sessions report.',
			)
		);
		WP_Abilities_Registry::get_instance()->register(
			self::ABILITY,
			array(
				'label'               => 'Capture GA input',
				'description'         => 'Records exact GA adapter input.',
				'category'            => self::CATEGORY,
				'input_schema'        => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => function ( $input ) {
					$this->input = $input;
					return $this->result;
				},
			)
		);
	}

	/** Clear test-owned state. */
	public function tear_down() {
		wp_set_current_user( 0 );
		wp_unregister_ability( self::ABILITY );
		wp_unregister_ability_category( self::CATEGORY );
		parent::tear_down();
	}

	/** Active team members can read only the daily sessions projection. */
	public function test_team_member_gets_only_sessions_and_only_allowed_input_is_forwarded() {
		$this->sign_in_team_member();

		$response = $this->request(
			self::DATES + array(
				'hostname' => 'community.extrachill.com',
				'action'   => 'page_stats',
				'limit'    => 1,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( 'action' => 'date_stats' ) + self::DATES + array( 'hostname' => 'community.extrachill.com' ),
			$this->input
		);
		$this->assertSame(
			array( 'success' => true, 'results' => array( array( 'date' => '20240229', 'sessions' => 42 ) ) ),
			$response->get_data()
		);
	}

	/** A signed-in non-team user cannot execute the ability via this route. */
	public function test_refuses_non_team_user() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->request( self::DATES )->get_status() );
		$this->assertSame( array(), $this->input );
	}

	/** An arbitrary property hostname cannot be requested. */
	public function test_rejects_foreign_hostname() {
		$this->sign_in_team_member();

		$response = $this->request( self::DATES + array( 'hostname' => 'foreign.example' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'hostname', $response->get_data()['data']['params'] );
		$this->assertSame( array(), $this->input );
	}

	/** Both dates are required, real calendar dates, and in order. */
	public function test_rejects_bad_dates() {
		$this->sign_in_team_member();

		foreach ( array( array(), array( 'start_date' => '2024-02-29' ), array( 'end_date' => '2024-03-03' ) ) as $incomplete ) {
			$this->assertSame( 'rest_missing_callback_param', $this->request( $incomplete )->get_data()['code'] );
		}

		foreach ( array( 'start_date', 'end_date' ) as $param ) {
			foreach ( array( '2024-2-29', '2025-02-29', 'today' ) as $date ) {
				$response = $this->request( array( $param => $date ) + self::DATES );
				$this->assertSame( 400, $response->get_status() );
				$this->assertArrayHasKey( $param, $response->get_data()['data']['params'] );
			}
		}

		$this->assertSame( 400, $this->request( array( 'end_date' => '2024-02-28' ) + self::DATES )->get_status() );
		$this->assertSame( array(), $this->input );
	}

	/** Structured failures remain data responses; no hostname is added. */
	public function test_preserves_structured_failure() {
		$this->sign_in_team_member();
		$this->result = array( 'success' => false, 'error' => 'GA is not configured.', 'property' => 'private' );

		$response = $this->request( self::DATES );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'action' => 'date_stats' ) + self::DATES, $this->input );
		$this->assertSame( array( 'success' => false, 'results' => array(), 'error' => 'GA is not configured.' ), $response->get_data() );
	}

	/** An ability error keeps its REST status and error code. */
	public function test_propagates_wp_error() {
		$this->sign_in_team_member();
		$this->result = new WP_Error( 'ga_unavailable', 'GA is unavailable.', array( 'status' => 503 ) );

		$response = $this->request( self::DATES );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'ga_unavailable', $response->get_data()['code'] );
	}

	/** Set the active team role on the main site, not an admin capability. */
	private function sign_in_team_member() {
		$user = self::factory()->user->create_and_get();
		$on_main_site = ! is_multisite() || is_main_site();
		if ( ! $on_main_site ) {
			switch_to_blog( get_main_site_id() );
		}
		ec_users_register_team_role();
		$user->for_site( get_current_blog_id() );
		$user->set_role( EC_USERS_TEAM_ROLE );
		if ( ! $on_main_site ) {
			restore_current_blog();
		}
		wp_set_current_user( $user->ID );
		$this->assertTrue( ec_is_team_member() );
		$this->assertFalse( current_user_can( 'manage_options' ) );
	}

	/** Dispatch through the WordPress permission and argument checks. */
	private function request( array $params ) {
		$request = new WP_REST_Request( 'GET', '/extrachill/v1/analytics/sessions' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}
}
