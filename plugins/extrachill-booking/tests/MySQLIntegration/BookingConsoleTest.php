<?php
/**
 * Booking console routes and navigation on the real Events site.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

require_once __DIR__ . '/BookingStateTestCase.php';

/**
 * Proves workspace links, their visibility and their login continuation.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingConsoleTest extends BookingStateTestCase {
	private const SETTINGS_BLOCK = 'extrachill/venue-settings';

	private bool $registered_block = false;
	private array $original_get    = array();

	public function set_up(): void {
		// The workspace exists only on the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		$this->original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Restored after each test.
		parent::set_up();
	}

	public function tear_down(): void {
		$_GET = $this->original_get;
		if ( $this->registered_block ) {
			unregister_block_type( self::SETTINGS_BLOCK );
		}
		parent::tear_down();
	}

	public function test_booking_route_is_deterministic_and_calendar_first(): void {
		$this->assertSame(
			get_home_url( 7, '/venue-settings' ) . '?venue_id=44&booking_id=91#tab-calendar',
			ec_events_get_booking_console_url( 44, 91 )
		);
	}

	public function test_manage_venue_route_does_not_emit_placeholder_ids(): void {
		$this->assertSame( get_home_url( 7, '/venue-settings' ) . '#tab-calendar', ec_events_get_booking_console_url( 0 ) );
	}

	/** Administrators keep one canonical Events workspace link. */
	public function test_administrator_receives_one_manage_events_header_action(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( $this->header_item() ), ec_events_add_events_workspace_header_item( array() ) );
	}

	/** Existing menu items make both navigation callbacks idempotent before discovery. */
	public function test_navigation_composition_does_not_duplicate_existing_events_destination(): void {
		$avatar        = array( $this->avatar_item() );
		$header        = array( $this->header_item() );
		$this->queries = array();
		$this->assertSame( $avatar, ec_events_add_manage_events_avatar_item( $avatar, $this->actor_id ) );
		$this->assertSame( $header, ec_events_add_events_workspace_header_item( $header ) );
		$this->assertSame( 0, $this->sent( '/AS membership/' ), 'An existing link must not trigger discovery.' );
	}

	/** Only a current venue or promoter relationship with feature access is a managed identity. */
	public function test_managed_identity_requires_feature_access_and_an_active_relationship(): void {
		$this->assertSame( array( $this->avatar_item() ), ec_events_add_manage_events_avatar_item( array(), $this->actor_id ) );

		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertSame( array(), ec_events_add_manage_events_avatar_item( array(), $this->actor_id ) );

		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertNotWPError(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $this->venue_id,
					'user_id'            => $reader,
					'is_owner'           => true,
					'status'             => TeamAuthorization::STATUS_ACTIVE,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
		$this->assertTrue( ( new VenueMembershipRepository() )->has_active_venue_for_user( $reader ) );
		$this->assertSame( array(), ec_events_add_manage_events_avatar_item( array(), $reader ), 'A relationship alone does not open the workspace.' );

		if ( ! taxonomy_exists( 'promoter' ) ) {
			register_taxonomy( 'promoter', 'post' );
		}
		$promoter = self::factory()->term->create( array( 'taxonomy' => 'promoter' ) );
		$this->assertNotWPError( ( new PromoterAuthorityRepository() )->verify( $promoter, $this->actor_id, $this->actor_id ) );
		$this->assertSame( array( $this->avatar_item() ), ec_events_add_manage_events_avatar_item( array(), $this->actor_id ) );
	}

	/** Other sites ask Events, never their own tables, and only about the current user. */
	public function test_other_sites_ask_events_for_the_current_user_only(): void {
		$requests = array();
		$answer   = true;
		add_filter(
			'pre_http_request',
			static function ( $pre, array $args, string $url ) use ( &$requests, &$answer ): array {
				$requests[] = $url;
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'allowed' => $answer ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
		$item = $this->avatar_item();
		switch_to_blog( 1 );
		try {
			$this->assertSame( array( $item ), ec_events_add_manage_events_avatar_item( array(), $this->actor_id ) );
			$answer = false;
			$this->assertSame( array(), ec_events_add_manage_events_avatar_item( array(), $this->actor_id ) );
			$this->assertCount( 2, $requests );
			$this->assertStringEndsWith( '/wp-json/extrachill/v1/events/booking-workspace-access', $requests[0] );

			$answer = true;
			$this->assertSame( array(), ec_events_add_manage_events_avatar_item( array(), $this->actor_id + 1 ) );
			$this->assertCount( 2, $requests, 'Another user is refused without a request.' );
			$this->assertSame( 1, get_current_blog_id() );
		} finally {
			restore_current_blog();
		}
	}

	/** The route extrachill-api registers for other sites answers for the signed-in user. */
	public function test_workspace_access_route_answers_for_the_signed_in_user(): void {
		$GLOBALS['wp_rest_server'] = null;
		$route                     = '/extrachill/v1/events/booking-workspace-access';
		$request                   = new WP_REST_Request( 'GET', $route );
		$handlers                  = rest_get_server()->get_routes( 'extrachill/v1' )[ $route ];
		$this->assertCount( 1, $handlers );
		$this->assertSame( array( 'GET' => true ), $handlers[0]['methods'] );
		$this->assertSame( array(), $handlers[0]['args'] );
		$this->assertSame( array( 'allowed' => true ), rest_do_request( $request )->get_data() );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertSame( array( 'allowed' => false ), rest_do_request( $request )->get_data() );
		wp_set_current_user( 0 );
		$response = rest_do_request( $request );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );

		$GLOBALS['wp_rest_server'] = null;
		switch_to_blog( 1 );
		try {
			$this->assertArrayNotHasKey( $route, rest_get_server()->get_routes( 'extrachill/v1' ), 'Only Events can answer.' );
		} finally {
			restore_current_blog();
			$GLOBALS['wp_rest_server'] = null;
		}
	}

	/**
	 * Verify each authorization state resolves its intended action.
	 *
	 * @dataProvider venue_workspace_states
	 */
	public function test_venue_workspace_action_matches_authorization_state( string $state, string $label, string $tab ): void {
		$workspace = get_home_url( 7, '/venue-settings' ) . '?venue_id=44#tab-' . $tab;
		$action    = ec_events_get_venue_workspace_action_for_state( 44, $state );
		$this->assertSame(
			array(
				'url'   => 'logged_out' === $state ? wp_login_url( $workspace ) : $workspace,
				'label' => $label,
			),
			$action
		);
		if ( 'logged_out' === $state ) {
			$this->assertSame( $workspace, $this->login_destination( $action['url'] ) );
		}
	}

	/** Member, non-member, logged-out, and administrator states. */
	public static function venue_workspace_states(): array {
		return array(
			'active member' => array( 'member', 'Manage Venue', 'calendar' ),
			'non-member'    => array( 'non_member', 'Claim or request access', 'calendar' ),
			'logged out'    => array( 'logged_out', 'Sign in to claim or manage', 'calendar' ),
			'administrator' => array( 'administrator', 'Review venue claims', 'claims' ),
		);
	}

	/** Venue archives show the action below the description, and only venue archives do. */
	public function test_archive_action_is_rendered_below_the_venue_description(): void {
		$this->assertSame( 8, has_action( 'extrachill_archive_below_description', 'ec_events_render_venue_archive_workspace_action' ) );
		register_taxonomy( 'venue', 'post', array( 'public' => true ) );

		$this->go_to( add_query_arg( 'venue', get_term( $this->venue_id )->slug, home_url( '/' ) ) );
		$this->assertTrue( is_tax( 'venue' ) );
		$html = $this->rendered( 'extrachill_archive_below_description' );
		$this->assertSame( 1, substr_count( $html, 'data-venue-workspace-action' ) );
		$this->assertStringContainsString( esc_url( ec_events_get_venue_claim_review_url( $this->venue_id ) ), $html );
		$this->assertStringContainsString( 'Review venue claims', $html );

		$this->go_to( home_url( '/' ) );
		$this->assertStringNotContainsString( 'data-venue-workspace-action', $this->rendered( 'extrachill_archive_below_description' ) );
	}

	/** Expired sessions rebuild login continuation with exact venue context. */
	public function test_signed_out_workspace_preserves_requested_venue_for_login(): void {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( self::SETTINGS_BLOCK ) ) {
			// Production registers the built copy, which a source checkout does not have.
			$this->assertInstanceOf( WP_Block_Type::class, register_block_type( EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/venue-settings' ) );
			$this->registered_block = true;
		}
		wp_set_current_user( 0 );
		$_GET = array(
			'venue_id'   => (string) $this->venue_id,
			'booking_id' => '91',
		);
		$html = do_blocks( '<!-- wp:' . self::SETTINGS_BLOCK . ' /-->' );
		$this->assertStringContainsString( 'Sign in to manage a venue', $html );
		$this->assertSame( 1, preg_match( '/<a class="button-primary" href="([^"]+)"/', $html, $match ) );
		$this->assertSame( ec_events_get_booking_console_url( $this->venue_id, 91 ), $this->login_destination( html_entity_decode( $match[1], ENT_QUOTES ) ) );
	}

	/** The shared avatar and header menus link to the workspace; the home page card needs a membership. */
	public function test_navigation_surfaces_keep_existing_avatar_link_and_condition_homepage_card(): void {
		$this->assertContains( $this->avatar_item(), apply_filters( 'ec_avatar_menu_items', array(), $this->actor_id ) );
		$this->assertContains( $this->header_item(), apply_filters( 'extrachill_secondary_header_items', array() ) );

		$card = 'Review inquiries, manage holds, and keep your venue calendar up to date.';
		$this->assertStringContainsString( $card, $this->feature_cards() );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertStringNotContainsString( $card, $this->feature_cards() );
	}

	private function avatar_item(): array {
		return array(
			'id'       => 'manage_events',
			'label'    => 'Manage Events',
			'url'      => ec_events_get_booking_console_url( 0 ),
			'priority' => 45,
		);
	}

	private function header_item(): array {
		return array(
			'url'      => ec_events_get_booking_console_url( 0 ),
			'label'    => 'Manage Events',
			'priority' => 8,
		);
	}

	/** Where a login URL sends the user afterwards. */
	private function login_destination( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query['redirect_to'] ?? '';
	}

	private function rendered( string $hook ): string {
		ob_start();
		do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Fires the theme hook under test.
		return (string) ob_get_clean();
	}

	private function feature_cards(): string {
		ob_start();
		extrachill_events_home_feature_cards();
		return (string) ob_get_clean();
	}
}
