<?php
/**
 * Booking's contributions to the Events venue settings block.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

/** Renders the real venue settings block on the Events site with Booking active. */
final class VenueSettingsRenderTest extends WP_UnitTestCase {
	private const EVENTS_BLOG_ID = 7;
	private const BLOCK          = 'extrachill/venue-settings';
	private const BOOKING_ID     = 42;
	private const EDITOR_SCRIPT  = 'extrachill-link-page-editor-view-script';

	private int $venue_id;
	private int $admin_id;
	private bool $registered_block = false;

	/** Create a claimed venue and a site administrator who can manage it. */
	public function set_up(): void {
		// Venue settings and booking tables exist only on the Events site; core's tear_down() switches back.
		switch_to_blog( self::EVENTS_BLOG_ID );
		parent::set_up();
		$this->assertTrue( BookingSchema::install() );
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			// Production registers the built copy, which a source checkout does not have.
			$this->assertInstanceOf( WP_Block_Type::class, register_block_type( EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/venue-settings' ) );
			$this->registered_block = true;
		}
		$this->venue_id = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'The Royal American ' . wp_generate_uuid4(),
			)
		);
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->join_venue( $this->admin_id, true );
	}

	public function tear_down(): void {
		$_GET = array();
		wp_deregister_script( self::EDITOR_SCRIPT );
		if ( $this->registered_block ) {
			unregister_block_type( self::BLOCK );
		}
		parent::tear_down();
	}

	/**
	 * Requests that select a venue, a booking, both or neither.
	 *
	 * Each case lists whether the venue is requested directly, whether it is
	 * requested as the booking's venue, whether a booking is requested, and the
	 * booking venue and booking the page should then select.
	 */
	public function selections(): array {
		return array(
			'nothing selected'            => array( false, false, false, false, false ),
			'venue'                       => array( true, false, false, true, false ),
			'booking with its own venue'  => array( false, true, true, true, true ),
			'booking on a selected venue' => array( true, false, true, true, true ),
		);
	}

	/**
	 * Signing in must return to the requested booking.
	 *
	 * @dataProvider selections
	 */
	public function test_signed_out_visitors_return_to_the_requested_booking( bool $venue, bool $booking_venue, bool $booking ): void {
		$html = $this->render( $this->query( $venue, $booking_venue, $booking ) );
		$this->assertStringNotContainsString( 'application/json', $html );
		$this->assert_sign_in_returns_to( $this->console_url( $venue || $booking_venue ? $this->venue_id : 0, $booking ), $html );
	}

	/**
	 * The page receives the booking selection and booking URL for a venue the user can access.
	 *
	 * @dataProvider selections
	 */
	public function test_venue_team_gets_the_requested_booking( bool $venue, bool $booking_venue, bool $booking, bool $selects_venue, bool $selects_booking ): void {
		wp_set_current_user( $this->admin_id );
		$data        = $this->boot_data( $this->query( $venue, $booking_venue, $booking ) );
		$booking_url = get_term_link( $this->venue_id, 'venue' ) . '#booking-inquiry';

		$this->assertSame( $selects_booking ? self::BOOKING_ID : 0, $data['booking_id'] );
		$this->assertSame( $selects_venue ? $this->venue_id : 0, $data['booking_venue_id'] );
		$this->assertSame( $venue ? $booking_url : '', $data['booking_url'] );
		$this->assertSame( $venue ? $this->venue_id : null, $data['selected_venue']['id'] ?? null );
		$this->assertSame( $venue, $data['can_access'] );
		$this->assertTrue( $data['user']['is_admin'] );

		$managed = $this->managed_venue( $data );
		$this->assertTrue( $managed['can_access'] );
		$this->assertSame( $booking_url, $managed['booking_url'] );

		// Booking fields keep their place in the page data.
		$venue_keys = array_keys( $managed );
		$position   = array_search( 'booking_url', $venue_keys, true );
		$this->assertSame( array( 'archive_url', 'booking_url', 'timezone', 'link_page' ), array_slice( $venue_keys, $position - 1, 4 ) );
		$keys     = array_keys( $data );
		$position = array_search( 'booking_id', $keys, true );
		$this->assertSame( array( 'requested_venue_id', 'booking_id', 'booking_venue_id', 'booking_url', 'link_page_editor_available' ), array_slice( $keys, $position - 1, 5 ) );
	}

	/** The Link Page tab follows the editor's availability and never breaks the page (#899). */
	public function test_link_page_tab_follows_the_editor(): void {
		wp_set_current_user( $this->admin_id );
		wp_deregister_script( self::EDITOR_SCRIPT );
		$data = $this->boot_data( $this->query( true, false, true ) );
		$this->assertSame( array( 'status' => 'unavailable' ), $this->managed_venue( $data )['link_page'] );
		$this->assertFalse( $data['link_page_editor_available'] );

		wp_register_script( self::EDITOR_SCRIPT, 'https://example.org/editor.js', array(), '1', true );
		$this->assertTrue( ec_link_page_editor_is_available() );
		$data = $this->boot_data( $this->query( true, false, true ) );
		$this->assertSame( array( 'status' => 'not_provisioned' ), $this->managed_venue( $data )['link_page'] );
		$this->assertTrue( $data['link_page_editor_available'] );
		$this->assertSame( self::BOOKING_ID, $data['booking_id'] );
	}

	/** A promoter workspace has no venue, so Booking adds nothing to it. */
	public function test_promoter_workspace_carries_no_booking_selection(): void {
		$query = array(
			'identity'   => 'promoter:5',
			'booking_id' => self::BOOKING_ID,
		);
		$this->assert_sign_in_returns_to( $this->console_url( 0, true ), $this->render( $query ) );

		wp_set_current_user( $this->admin_id );
		$data = $this->boot_data( $query );
		$this->assertSame( 'promoter:5', $data['workspace']['selection']['reference'] );
		$this->assertSame( array(), array_intersect( array( 'venues', 'booking_id', 'booking_venue_id', 'booking_url' ), array_keys( $data ) ) );
	}

	/** Someone whose membership is not active gets neither the booking nor its URL. */
	public function test_booking_is_withheld_without_venue_access(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->join_venue( $user_id, false );
		wp_set_current_user( $user_id );

		foreach ( array( $this->query( true, false, true ), $this->query( false, true, true ) ) as $query ) {
			$data = $this->boot_data( $query );
			$this->assertFalse( $this->managed_venue( $data )['can_access'] );
			$this->assertSame( '', $this->managed_venue( $data )['booking_url'] );
			$this->assertSame( array( 0, 0, '' ), array( $data['booking_id'], $data['booking_venue_id'], $data['booking_url'] ) );
		}
	}

	private function join_venue( int $user_id, bool $active ): void {
		$this->assertIsArray(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $this->venue_id,
					'user_id'            => $user_id,
					'is_owner'           => $active,
					'status'             => $active ? TeamAuthorization::STATUS_ACTIVE : TeamAuthorization::STATUS_PAUSED,
					'created_by_user_id' => $this->admin_id,
				)
			)
		);
	}

	private function query( bool $venue, bool $booking_venue, bool $booking ): array {
		return array_filter(
			array(
				'venue_id'         => $venue ? (string) $this->venue_id : null,
				'booking_venue_id' => $booking_venue ? (string) $this->venue_id : null,
				'booking_id'       => $booking ? (string) self::BOOKING_ID : null,
			)
		);
	}

	private function console_url( int $venue_id, bool $booking ): string {
		$args = array_filter(
			array(
				'venue_id'   => $venue_id,
				'booking_id' => $booking ? self::BOOKING_ID : 0,
			)
		);
		return get_home_url( self::EVENTS_BLOG_ID, '/venue-settings' ) . ( $args ? '?' . http_build_query( $args ) : '' ) . '#tab-calendar';
	}

	private function render( array $query ): string {
		$_GET = $query;
		return do_blocks( '<!-- wp:' . self::BLOCK . ' /-->' );
	}

	private function boot_data( array $query ): array {
		$this->assertSame( 1, preg_match( '#<script[^>]*type="application/json">(.*?)</script>#s', $this->render( $query ), $matches ) );
		return json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
	}

	private function managed_venue( array $data ): array {
		$venues = array_values( array_filter( $data['venues'], fn( array $venue ): bool => $this->venue_id === $venue['id'] ) );
		$this->assertCount( 1, $venues );
		return $venues[0];
	}

	private function assert_sign_in_returns_to( string $destination, string $html ): void {
		$this->assertStringContainsString( 'Sign in to manage a venue', $html );
		$this->assertStringContainsString( 'href="' . esc_url( wp_login_url( $destination ) ) . '"', $html );
	}
}
