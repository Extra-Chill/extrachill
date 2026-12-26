<?php
/**
 * GET /auth/me over the real Users and Network helpers.
 *
 * @package ExtraChill\API\Tests
 */

/** The signed-in member's profile, artist and shop fields come from their owners. */
class MeRouteTest extends WP_UnitTestCase {

	/** Anonymous requests are refused before any sibling is asked. */
	public function test_anonymous_request_is_refused() {
		wp_set_current_user( 0 );
		$result = extrachill_api_auth_me_handler( new WP_REST_Request( 'GET', '/extrachill/v1/auth/me' ) );

		$this->assertWPError( $result );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	/** Every sibling-owned field is present and matches its owner. */
	public function test_member_fields_match_their_owners() {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$data = extrachill_api_auth_me_handler( new WP_REST_Request( 'GET', '/extrachill/v1/auth/me' ) )->get_data();

		$this->assertSame( $user_id, $data['id'] );
		$this->assertSame( ec_is_onboarding_complete( $user_id ), $data['onboarding_completed'] );
		$this->assertSame( extrachill_get_user_profile_url( $user_id, wp_get_current_user()->user_email ), $data['profile_url'] );
		$this->assertSame( array(), $data['artist_ids'] );
		$this->assertSame( 0, $data['latest_artist_id'] );
		$this->assertSame( 0, $data['link_page_count'] );
		$this->assertSame( ec_can_create_artist_profiles( $user_id ), $data['can_create_artists'] );
		$this->assertSame( ec_can_manage_shop( $user_id ), $data['can_manage_shop'] );
		$this->assertSame( 0, $data['shop_product_count'] );
	}
}
