<?php
/**
 * REST transport tests for the team claims bridge (extrachill#2291).
 *
 * @package ExtraChill\API\Tests
 */

// The managed API runtime does not load extrachill-users. Mirror its
// review_team_claims permission so the route's authority wiring is exercised.
if ( ! function_exists( 'ec_users_team_claims_permission' ) ) {
	/**
	 * Test stand-in for the extrachill-users claim review permission.
	 *
	 * @return true|WP_Error
	 */
	function ec_users_team_claims_permission() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stand-in for the extrachill-users global.
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Granted by the team role.
		if ( current_user_can( 'review_team_claims' ) ) {
			return true;
		}
		return new WP_Error( 'team_claims_review_forbidden', 'Team claim review access is required.', array( 'status' => get_current_user_id() > 0 ? 403 : 401 ) );
	}
}

/**
 * Exercises route registration, the review_team_claims gate, and owner-site targeting.
 */
class Team_Claims_RouteTest extends WP_UnitTestCase {

	/**
	 * Register routes.
	 */
	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
	}

	/**
	 * Reset authentication state.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_route_lives_in_the_extrachill_v1_namespace() {
		$this->assertArrayHasKey( '/extrachill/v1/team-claims/run', rest_get_server()->get_routes() );
	}

	public function test_anonymous_and_non_reviewers_are_refused() {
		$this->assertSame( 401, $this->dispatch( 'artist', 'list' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->dispatch( 'artist', 'list' )->get_status(), 'Editors without review_team_claims are refused.' );
	}

	public function test_unknown_types_and_actions_are_rejected_by_schema() {
		$this->grant_reviewer();
		$this->assertSame( 400, $this->dispatch( 'shop', 'list' )->get_status() );
		$this->assertSame( 400, $this->dispatch( 'artist', 'cancel' )->get_status() );
	}

	public function test_claims_forward_to_the_owner_site_abilities() {
		$this->assertSame(
			array(
				'site'   => 'artist',
				'method' => 'GET',
				'path'   => '/wp-abilities/v1/abilities/extrachill/list-artist-claims/run',
				'args'   => array( 'query' => array( 'input' => array( 'status' => 'pending' ) ) ),
			),
			extrachill_api_team_claims_target( 'artist', 'list', array( 'status' => 'pending' ) )
		);

		$review = array(
			'claim_id'         => 9,
			'decision'         => 'rejected',
			'expected_version' => 2,
			'reason'           => 'No proof.',
		);
		$this->assertSame(
			array(
				'site'   => 'events',
				'method' => 'DELETE',
				'path'   => '/wp-abilities/v1/abilities/extrachill/review-venue-claim/run',
				'args'   => array( 'query' => array( 'input' => $review ) ),
			),
			extrachill_api_team_claims_target( 'venue', 'review', $review )
		);

		$this->assertWPError( extrachill_api_team_claims_target( 'artist', 'cancel' ) );
		$this->assertWPError( extrachill_api_team_claims_target( 'shop', 'list' ) );
	}

	/**
	 * Log in a user holding review_team_claims.
	 */
	private function grant_reviewer() {
		$user = self::factory()->user->create_and_get();
		$user->add_cap( 'review_team_claims' );
		wp_set_current_user( $user->ID );
	}

	/**
	 * Dispatch one bridge call.
	 *
	 * @param string $type   Claim type.
	 * @param string $action Ability action.
	 * @return WP_REST_Response
	 */
	private function dispatch( $type, $action ) {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/team-claims/run' );
		$request->set_body_params(
			array(
				'type'   => $type,
				'action' => $action,
			)
		);
		return rest_do_request( $request );
	}
}
