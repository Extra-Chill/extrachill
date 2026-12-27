<?php
/**
 * Routes whose owning plugin runs only on some sites.
 *
 * @package ExtraChill\API\Tests
 */

/** API is active everywhere, so it must not offer a route its owner is not there to answer. */
class OwnerScopedRoutesTest extends WP_UnitTestCase {

	/** This suite loads none of these owners, as on most of the network's sites. */
	public function test_routes_are_absent_without_their_owner(): void {
		$this->assertFalse( function_exists( 'ec_blog_read_studio_review' ) );
		$this->assertFalse( function_exists( 'ec_events_user_has_managed_identity' ) );
		$this->assertFalse( function_exists( 'extrachill_ai_adventure_handle_request' ) );
		$this->assertFalse( function_exists( 'ec_studio_compose_permission_check' ) );
		$this->assertFalse( function_exists( 'ec_studio_transcription_handle_callback' ) );

		$GLOBALS['wp_rest_server'] = null;
		$paths                     = implode( "\n", array_keys( rest_get_server()->get_routes( 'extrachill/v1' ) ) );
		$GLOBALS['wp_rest_server'] = null;

		$this->assertStringContainsString( '/extrachill/v1/notifications/read', $paths );
		$this->assertStringNotContainsString( '/blog/studio-review/', $paths );
		$this->assertStringNotContainsString( '/events/booking-workspace-access', $paths );
		$this->assertStringNotContainsString( '/ai-adventure', $paths );
		$this->assertStringNotContainsString( '/studio/compose/', $paths );
		$this->assertStringNotContainsString( '/studio/my-articles', $paths );
		$this->assertStringNotContainsString( '/blog/studio-my-articles', $paths );
		$this->assertStringNotContainsString( '/transcribe/', $paths );
	}
}
