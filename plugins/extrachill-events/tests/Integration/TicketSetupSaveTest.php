<?php
/**
 * Saving the ticket setup form: the posted form, its redirect, and the form the
 * seller comes back to.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/GuestListFixtures.php';
require_once dirname( __DIR__ ) . '/Support/RenderedPageFixtures.php';

/**
 * @covers ::extrachill_events_save_guest_list_management
 * @covers ::extrachill_events_save_ticket_setup
 * @covers ::extrachill_events_ticket_setup_feedback
 */
final class TicketSetupSaveTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use GuestListFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** Owns the venue and manages one artist's money. */
	private int $seller;

	/** The venue. */
	private int $venue;

	/** The show. */
	private int $event;

	/** Superglobals to put back. */
	private array $request = array();

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		$this->request = array( $_POST, $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore.
		$this->use_event_permalinks();
		$this->assertNotWPError( ec_feature_set_tier( 'shop', 'public' ) );

		$this->seller = $this->create_user();
		$this->venue  = $this->create_term( 'venue', 'Lo-Fi' );
		$this->add_team_member( 'venue', $this->venue, $this->seller, true );
		$this->event = $this->create_event( array( 'post_title' => 'Test show' ), '+3 days', array( 'venue' => $this->venue ) );
		$this->capture_queued_mail();
		$this->record_ability( 'extrachill/set-event-perk' );
		$this->answer_site_requests( static fn() => array( 'can_receive_payments' => false ) );
		wp_set_current_user( $this->seller );
	}

	public function tear_down(): void {
		list( $_POST, $_REQUEST ) = $this->request;
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Give events pretty URLs; the sandbox registers them under plain permalinks. */
	private function use_event_permalinks(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		( new WP_Post_Type( 'data_machine_events', get_object_vars( get_post_type_object( 'data_machine_events' ) ) ) )->add_rewrite_rules();
	}

	/**
	 * Post the ticket form as the browser does, then open the page it redirects to.
	 *
	 * @param array $changes Fields to change; null leaves one out.
	 * @return array{url:string,status:int,html:string}
	 */
	private function submit( array $changes = array() ): array {
		$_POST    = array_filter(
			$changes + array(
				'event_id'         => (string) $this->event,
				'_wpnonce'         => wp_create_nonce( 'ec_guest_list_settings_' . $this->event ),
				'ec_settings_form' => 'tickets',
				'tickets_enabled'  => '1',
				'ticket_quantity'  => '80',
				'ticket_seller'    => 'venue:' . $this->venue,
				'ticket_types'     => $this->balcony( '12.50' ),
				'ticket_codes'     => array(
					array(
						'code'  => 'EARLY',
						'kind'  => 'percent',
						'value' => '10',
					),
				),
			),
			static fn( $value ) => null !== $value
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Builds the request.
		$_GET     = array();
		$redirect = null;
		$stop     = static function ( $url, $status ): void {
			throw new RuntimeException( $url, $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stops where production exits.
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );
		try {
			do_action( 'admin_post_ec_guest_list_settings' );
		} catch ( RuntimeException $redirect ) {
			parse_str( (string) wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
		} finally {
			remove_filter( 'wp_redirect', $stop, 10 );
		}
		$this->assertNotNull( $redirect, 'The form redirects.' );
		$_POST    = array();
		$_REQUEST = $_GET;
		return array(
			'url'    => $redirect->getMessage(),
			'status' => $redirect->getCode(),
			'html'   => $this->capture( fn() => extrachill_events_render_ticket_setup( $this->event ) ),
		);
	}

	/** Posted ticket type rows with one type. */
	private function balcony( string $price ): array {
		return array(
			array(
				'name'  => 'Balcony',
				'price' => $price,
			),
		);
	}

	/** Assert the save was refused with a code, and where it returned. */
	private function assert_refused( string $code, array $result ): void {
		$this->assertSame( 303, $result['status'] );
		$this->assertSame( trailingslashit( get_permalink( $this->event ) ) . "guest-list/tickets/?ec_ticket_error={$code}#ec-ticket-setup", $result['url'] );
		$this->assertStringContainsString( 'class="notice notice-error"', $result['html'] );
		$this->assertStringContainsString( 'value="Balcony"', $result['html'] );
	}

	/** Input the ability received last. */
	private function last_input(): array {
		return end( $this->ability_inputs );
	}

	public function test_payout_failure_restores_form_and_links_to_payments(): void {
		$result = $this->submit();
		$this->assert_refused( 'ticket_seller_payments_unavailable', $result );
		foreach (
			array(
				'class="button-1 button-small"',
				'>Set up payouts</a>',
				'value="80"',
				'value="12.50"',
				'value="EARLY"',
			) as $expected
		) {
			$this->assertStringContainsString( $expected, $result['html'] );
		}
		$this->assertMatchesRegularExpression( '/name="tickets_enabled" value="1"\s+checked/', $result['html'] );
		$this->assertMatchesRegularExpression( '/value="venue:' . $this->venue . '"\s+selected/', $result['html'] );
		$this->assertFalse( TicketAbilities::settings( $this->event )['tickets_enabled'], 'Nothing was saved.' );

		$payments = extrachill_events_ticket_setup_feedback( $this->event )['payments_url'];
		$this->assertStringContainsString( 'href="' . esc_url( $payments ) . '"', $result['html'] );
		$this->assertStringStartsWith( ec_get_site_url( 'shop' ), $payments );
		parse_str( (string) wp_parse_url( $payments, PHP_URL_QUERY ), $params );
		$this->assertSame(
			array(
				'seller'    => 'venue:' . $this->venue,
				'tab'       => 'payments',
				'return_to' => $result['url'],
			),
			$params
		);

		$other_show = $this->create_event( array(), '+3 days', array( 'venue' => $this->venue ) );
		$this->assertArrayNotHasKey( 'input', extrachill_events_ticket_setup_feedback( $other_show ) );
		wp_set_current_user( $this->create_user() );
		$this->assertArrayNotHasKey( 'input', extrachill_events_ticket_setup_feedback( $this->event ) );
	}

	public function test_ticket_picker_includes_only_artists_whose_payouts_the_seller_manages(): void {
		$managed = $this->create_artist( 'Far Signal Tour', $this->seller );
		$member  = $this->create_artist( 'Bandmates' );
		$this->add_team_member( 'artist', $member, $this->seller, false );
		$this->assertContains( $member, array_map( 'intval', ec_get_artists_for_user( $this->seller, true ) ) );

		$html = $this->submit( array( 'ticket_seller' => '' ) )['html'];
		$this->assertStringContainsString( 'value="artist:' . $managed . '"', $html );
		$this->assertStringContainsString( 'Far Signal Tour', $html );
		$this->assertStringNotContainsString( 'value="artist:' . $member . '"', $html );
	}

	public function test_other_errors_render_inline_without_payments_cta(): void {
		$result = $this->submit( array( 'ticket_seller' => '' ) );
		$this->assert_refused( 'invalid_ticket_offer', $result );
		$this->assertStringContainsString( 'Choose who sells the tickets before turning them on.', $result['html'] );
		$this->assertStringNotContainsString( 'Set up payouts', $result['html'] );
	}

	/** Turning sales off with paid tickets explains what happens and keeps the values (extrachill#2613). */
	public function test_stopping_sales_with_paid_tickets_explains_and_confirms(): void {
		update_post_meta(
			$this->event,
			TicketAbilities::META_KEY,
			array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => 1250,
				'ticket_seller'      => array(
					'type' => 'venue',
					'id'   => $this->venue,
				),
			)
		);
		$this->assertNotWPError( RsvpPassesTable::issue_tickets( $this->event, 2, 0, 0, 'Guest', 'key', 'cs_123', 'pi_123' ) );

		$result = $this->submit( array( 'tickets_enabled' => null ) );
		$this->assert_refused( 'ticket_sales_outstanding', $result );
		$this->assertArrayNotHasKey( 'stop_sales_with_orders', $this->last_input(), 'No confirmation unless the seller ticks it.' );
		$this->assertFalse( $this->last_input()['tickets_enabled'] );
		$html = $result['html'];
		foreach ( array( 'This show has 2 paid tickets. If you turn sales off:', 'Tickets already sold stay valid', 'Nobody is refunded automatically.', 'No new tickets are sold.' ) as $copy ) {
			$this->assertStringContainsString( $copy, $html );
		}
		$cancel_url = ec_events_get_venue_settings_url( $this->venue ) . '#tab-tickets';
		$this->assertStringContainsString( '<a class="button-2 button-small" href="' . esc_url( $cancel_url ) . '">Cancel the show and refund buyers</a>', $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" name="stop_sales_with_orders" value="1">/', $html, 'Confirmation starts unticked.' );
		$this->assertDoesNotMatchRegularExpression( '/name="tickets_enabled" value="1"\s+checked/', $html, 'The seller\'s choice is kept.' );
		$this->assertStringNotContainsString( 'To only stop sales, confirm and save again.', $html, 'The plain explanation replaces the ability\'s message.' );
		$this->assertStringNotContainsString( 'type="submit" class="button-1 button-small" name=', $html, 'Enter must never confirm.' );

		// A confirmed save refused for something else keeps a draft that is not confirmed.
		$confirmed = array(
			'tickets_enabled'        => null,
			'stop_sales_with_orders' => '1',
		);
		$this->assert_refused( 'invalid_ticket_types', $this->submit( $confirmed + array( 'ticket_types' => $this->balcony( '0' ) ) ) );
		$this->assertTrue( $this->last_input()['stop_sales_with_orders'] );
		$this->assertArrayNotHasKey( 'stop_sales_with_orders', extrachill_events_ticket_setup_feedback( $this->event )['input'], 'A kept draft never pre-confirms.' );

		$result = $this->submit( $confirmed );
		$this->assertStringContainsString( 'ec_tickets_saved=1', $result['url'] );
		$this->assertStringContainsString( 'Tickets saved.', $result['html'] );
		$this->assertFalse( TicketAbilities::settings( $this->event )['tickets_enabled'] );
		$this->assertSame( 2, RsvpPassesTable::paid_ticket_count( $this->event ), 'Sold tickets stay valid.' );
	}

	/** A $0 price comes back inline exactly as typed, never as a blank or a white page (extrachill#2602). */
	public function test_zero_price_refusal_keeps_the_typed_price(): void {
		$result = $this->submit( array( 'ticket_types' => $this->balcony( '0' ) ) );
		$this->assert_refused( 'invalid_ticket_types', $result );
		$this->assertSame( 0, $this->last_input()['ticket_types'][0]['price_minor'] );
		$this->assertSame( array( '0' ), extrachill_events_ticket_setup_feedback( $this->event )['typed_prices'] );
		$this->assertStringContainsString( 'Give Balcony a price above zero.', $result['html'] );
		$this->assertMatchesRegularExpression( '/name="ticket_types\[0\]\[price\]"[^>]* value="0"/', $result['html'] );
		$this->assertMatchesRegularExpression( '/name="tickets_enabled" value="1"\s+checked/', $result['html'] );
	}

	/** Prices are typed in the show's currency: dollars become cents, yen stay yen. */
	public function test_prices_round_trip_in_the_show_currency(): void {
		$usd = $this->submit( array( 'ticket_seller' => '' ) );
		$this->assertSame( 1250, $this->last_input()['ticket_types'][0]['price_minor'] );
		$this->assertStringContainsString( 'Price ($, tax included)', $usd['html'] );

		update_post_meta( $this->event, TicketAbilities::META_KEY, array( 'ticket_currency' => 'jpy' ) );
		$jpy = $this->submit(
			array(
				'ticket_seller' => '',
				'ticket_types'  => $this->balcony( '2000' ),
			)
		);
		$this->assert_refused( 'invalid_ticket_offer', $jpy );
		$this->assertSame( 2000, $this->last_input()['ticket_types'][0]['price_minor'], '¥2,000 is 2000 minor units, not 200000.' );
		$this->assertStringContainsString( 'value="2000"', $jpy['html'] );
		$this->assertStringContainsString( 'step="1"', $jpy['html'] );
		$this->assertStringContainsString( 'Price (JPY, tax included)', $jpy['html'] );
		$this->assertStringNotContainsString( 'value="2000.00"', $jpy['html'] );
	}
}
