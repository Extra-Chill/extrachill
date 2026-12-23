<?php
/**
 * REST transport tests for the artist claims bridge (extrachill#2334).
 *
 * Sites other than the artist site do not run extrachill-artist-platform, so
 * each test removes `extrachill/submit-artist-claim` and the real
 * extrachill-network helper forwards over the HTTP loopback. The loopback is
 * intercepted with `pre_http_request`.
 *
 * @package ExtraChill\API\Tests
 */

require_once dirname( __DIR__, 3 ) . '/support/RestoresAbilities.php';

/**
 * Exercises registration, the logged-in gate, input mapping and owner-site forwarding.
 */
class Artist_Claims_RouteTest extends WP_UnitTestCase {

	use ExtraChill_API_Restores_Abilities;

	/** @var array<int, array{url: string, args: array}> Loopback requests seen. */
	private $requests = array();

	/** @var array|WP_Error Loopback reply. */
	private $reply;

	/**
	 * Register routes and intercept the loopback.
	 */
	public function set_up() {
		parent::set_up();
		$this->remove_ability( 'extrachill/submit-artist-claim' );
		do_action( 'rest_api_init' );
		$this->requests = array();
		$this->reply    = $this->http_response(
			200,
			array(
				'id'             => 5,
				'artist_term_id' => 314,
				'status'         => 'pending',
			)
		);
		add_filter( 'pre_http_request', array( $this, 'intercept_loopback' ), 10, 3 );
	}

	/**
	 * Reset authentication state and filters.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'intercept_loopback' ), 10 );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_route_lives_in_the_extrachill_v1_namespace() {
		$this->assertArrayHasKey( '/extrachill/v1/artist-claims', rest_get_server()->get_routes() );
	}

	public function test_logged_out_visitors_are_refused_without_forwarding() {
		$response = $this->dispatch( array( 'artist_term_id' => 314 ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_artist_term_id_is_required() {
		wp_set_current_user( self::factory()->user->create() );

		$this->assertSame( 400, $this->dispatch( array( 'evidence_url' => 'https://band.example/' ) )->get_status() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_target_maps_input_to_the_artist_site_submit_ability() {
		$this->assertSame(
			array(
				'site'   => 'artist',
				'method' => 'POST',
				'path'   => '/wp-abilities/v1/abilities/extrachill/submit-artist-claim/run',
				'args'   => array(
					'body' => array(
						'input' => array(
							'artist_term_id' => 314,
							'evidence_url'   => 'https://band.example/',
						),
					),
				),
			),
			extrachill_api_artist_claims_target( 314, 'https://band.example/' )
		);
		$this->assertSame(
			array( 'input' => array( 'artist_term_id' => 9 ) ),
			extrachill_api_artist_claims_target( 9 )['args']['body'],
			'An empty evidence URL is omitted.'
		);
	}

	public function test_claims_forward_to_the_artist_site_as_the_current_user() {
		$this->assertFalse( wp_has_ability( 'extrachill/submit-artist-claim' ), 'Like Events, this site has no artist-platform.' );
		$user = self::factory()->user->create();
		wp_set_current_user( $user );

		$response = $this->dispatch(
			array(
				'artist_term_id' => 314,
				'evidence_url'   => 'https://band.example/',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pending', $response->get_data()['status'] );
		$this->assertCount( 1, $this->requests );
		$request = $this->requests[0];
		$this->assertStringContainsString( '/wp-json/wp-abilities/v1/abilities/extrachill/submit-artist-claim/run', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( (string) $user, $request['args']['headers']['X-EC-Internal-User'] );
		$this->assertSame(
			array(
				'input' => array(
					'artist_term_id' => 314,
					'evidence_url'   => 'https://band.example/',
				),
			),
			json_decode( $request['args']['body'], true )
		);
	}

	public function test_owner_site_errors_keep_their_code_status_and_message() {
		wp_set_current_user( self::factory()->user->create() );
		$this->reply = $this->http_response(
			409,
			array(
				'code'    => 'artist_claim_already_bound',
				'message' => 'This artist is already claimed.',
				'data'    => array( 'status' => 409 ),
			)
		);

		$response = $this->dispatch( array( 'artist_term_id' => 314 ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'artist_claim_already_bound', $response->get_data()['code'] );
		$this->assertSame( 'This artist is already claimed.', $response->get_data()['message'] );
	}

	/**
	 * Answer loopback requests as the artist host.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function intercept_loopback( $pre, $args, $url ) {
		if ( false === strpos( $url, '127.0.0.1' ) ) {
			return $pre;
		}
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return $this->reply;
	}

	/**
	 * Build an HTTP response fixture.
	 *
	 * @param int   $status HTTP status.
	 * @param array $body   JSON body.
	 * @return array
	 */
	private function http_response( $status, $body ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Dispatch one claim submission.
	 *
	 * @param array $body JSON body.
	 * @return WP_REST_Response
	 */
	private function dispatch( array $body ) {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/artist-claims' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	}
}
