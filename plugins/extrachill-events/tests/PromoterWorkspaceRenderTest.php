<?php
/**
 * Promoter workspace block render tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\PromoterLinkPages;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers the minimized browser render and its concrete management route. */
final class PromoterWorkspaceRenderTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private const PRIVATE_KEYS = array( 'venues', 'claim_venues', 'selected_venue', 'booking_url', 'support_events', 'booking_id', 'booking_venue_id' );

	private int $promoter;
	private int $venue;
	private int $user;

	/** @var int Times the full venue list was loaded. */
	private int $venue_list_loads = 0;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->promoter = $this->create_promoter( 'X Presents' );
		$this->venue    = $this->create_term( 'venue', 'Private Room' );
		$this->user     = $this->create_promoter_member( $this->promoter );
		$this->add_team_member( 'venue', $this->venue, $this->user, true );
	}

	public function tear_down(): void {
		$_GET = array();
		$this->tear_down_events_site();
	}

	/** Render Venue Settings for the signed-in member and read the context it prints. */
	private function render_context( string $identity ): array {
		wp_set_current_user( $this->user );
		$_GET                   = array( 'identity' => $identity );
		$this->venue_list_loads = 0;
		add_action(
			'pre_get_terms',
			function ( WP_Term_Query $query ): void {
				if ( array( 'venue' ) === (array) $query->query_vars['taxonomy'] && empty( $query->query_vars['include'] ) && empty( $query->query_vars['object_ids'] ) ) {
					++$this->venue_list_loads;
				}
			}
		);
		$html = $this->render_template( 'blocks/venue-settings/render.php' );
		$this->assertSame( 1, preg_match( '#<script id="([^"]+)" type="application/json">(.*?)</script>#s', $html, $match ), $html );
		$this->assertStringContainsString( 'data-context-id="' . $match[1] . '"', $html );
		return json_decode( $match[2], true, 512, JSON_THROW_ON_ERROR );
	}

	/** Browser rendering never adopts the active execution principal. */
	public function test_promoter_render_uses_browser_actor_and_minimizes_private_venue_context(): void {
		$this->as_principal( $this->create_user( 'administrator' ), array() );
		$context = $this->render_context( "promoter:$this->promoter" );

		$this->assertSame( $this->user, $context['user']['id'] );
		$this->assertSame( $this->user, $context['workspace']['actor']['id'] );
		$this->assertSame( 'active', $context['workspace']['selection']['state'] );
		$this->assertSame( $this->promoter, $context['workspace']['promoter']['id'] );
		$this->assertSame( 0, $this->venue_list_loads );
		foreach ( self::PRIVATE_KEYS as $private_key ) {
			$this->assertArrayNotHasKey( $private_key, $context );
		}
	}

	/** Malformed promoter-prefixed selections fail before private venue bootstrap. */
	public function test_malformed_promoter_prefix_emits_denied_minimized_context(): void {
		$context = $this->render_context( 'promoter:not-an-id' );

		$this->assertSame( 'denied', $context['workspace']['selection']['state'] );
		$this->assertSame( 'invalid', $context['workspace']['selection']['reason'] );
		$this->assertSame( 0, $this->venue_list_loads );
		foreach ( self::PRIVATE_KEYS as $private_key ) {
			$this->assertArrayNotHasKey( $private_key, $context );
		}
	}

	/** The same member does get the venue context when a venue is selected. */
	public function test_venue_selection_loads_the_venue_context(): void {
		$context = $this->render_context( "venue:$this->venue" );

		$this->assertSame( $this->venue, $context['selected_venue']['id'] );
		$this->assertTrue( $context['can_manage'] );
		$this->assertGreaterThan( 0, $this->venue_list_loads );
	}

	/** The generated management URL resolves the registered workspace panel. */
	public function test_promoter_management_url_targets_registered_workspace_route_and_panel(): void {
		$parts = wp_parse_url( PromoterLinkPages::management_url( $this->promoter ) );
		wp_parse_str( $parts['query'], $query );

		$this->assertSame( wp_parse_url( get_home_url( null, '/venue-settings' ), PHP_URL_PATH ), $parts['path'] );
		$this->assertSame( "promoter:$this->promoter", $query['identity'] );
		$this->assertSame( 'promoter-link-page', $parts['fragment'] );
		// The rules are added on init, which the sandbox runs on the main site.
		extrachill_events_router_rewrite_rules();
		$this->assertArrayHasKey( '^venue-settings/?$', $GLOBALS['wp_rewrite']->extra_rules_top );
		$panel = file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/venue-settings/src/managed-workspace.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$this->assertStringContainsString( 'id="promoter-link-page"', $panel );
	}
}
