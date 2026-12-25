<?php
/**
 * Ticket checkout on the event page: prices, availability, Shop failures,
 * Stripe returns, codes, ads and the advertised offer.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/GuestListFixtures.php';

/**
 * Sells one real show and answers Shop's HTTP requests.
 *
 * @covers ::extrachill_events_render_ticket_checkout
 * @covers ::extrachill_events_handle_ticket_cancel_return
 * @covers ::extrachill_events_ticket_return_state
 * @covers ::extrachill_events_ticket_offer_schema
 * @covers ::extrachill_events_hide_external_ticket_button
 * @covers ::extrachill_events_is_ad_free_page
 */
final class TicketCheckoutTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const EXTERNAL = 'https://external.example/tickets';
	private const RUN      = '/wp-abilities/v1/abilities/extrachill/';
	private const RELEASED = 'Your checkout timed out and expired, so the tickets you were holding were released. ';

	/** The venue selling the show. */
	private int $venue;

	/** The show on sale: three days out, $25, room for three. */
	private int $event;

	/** @var array|WP_Error Shop's answer about checkout holds. */
	private $holds = array( 'held' => 0 );

	/** @var array|WP_Error Shop's answer about prices. */
	private $prices;

	/** @var array|WP_Error Shop's answer to a cancellation. */
	private $cancel = array( 'cancelled' => true );

	/** @var string[] Host each cross-site request was sent to. */
	private array $hosts = array();

	/** @var array Server values and query to put back. */
	private array $request = array();

	public function set_up(): void {
		$this->enter_events_site();
		$this->request = array( $_GET, $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REQUEST_URI'] ?? null ); // phpcs:ignore WordPress.Security -- Put back unchanged.
		update_site_option( 'ec_turnstile_site_key', 'test-site-key' );
		update_site_option( 'ec_turnstile_secret_key', 'test-secret-key' );
		$this->venue = $this->create_term( 'venue', 'Lo-Fi' );
		$this->event = $this->create_event(
			array(
				'post_title'   => 'Test show',
				'post_name'    => 'test-show',
				'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode(
					array(
						'startDate' => current_datetime()->modify( '+3 days' )->format( 'Y-m-d' ),
						'startTime' => '18:00',
					)
				) . ' /-->',
			),
			'+3 days'
		);
		update_post_meta(
			$this->event,
			TicketAbilities::META_KEY,
			array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => 2500,
				'ticket_seller'      => array(
					'type' => 'venue',
					'id'   => $this->venue,
				),
			)
		);
		$this->set_capacity( 3 );
		$this->prices = array(
			'currency' => 'usd',
			'prices'   => array(
				$this->price( 'general', 1, 2500, 205 ),
				$this->price( 'general', 2, 5000, 386 ),
			),
		);
		$this->capture_queued_mail();
		$this->answer_site_requests(
			function ( string $path ) {
				if ( str_contains( $path, 'get-ticket-checkout-prices' ) ) {
					return $this->prices;
				}
				return str_contains( $path, 'cancel-ticket-checkout' ) ? $this->cancel : $this->holds;
			}
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) {
				$this->hosts[] = $args['headers']['Host'] ?? '';
				return $pre;
			},
			5,
			2
		);
		wp_set_current_user( 0 );
		$this->visit();
	}

	public function tear_down(): void {
		list( $_GET, $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) = $this->request;
		$this->leave_events_site();
	}

	/** One of Shop's price rows. */
	private function price( string $type, int $quantity, int $subtotal, int $fee ): array {
		return array(
			'ticket_type'       => $type,
			'quantity'          => $quantity,
			'subtotal_minor'    => $subtotal,
			'service_fee_minor' => $fee,
			'total_minor'       => $subtotal + $fee,
			'price_key'         => "usd:{$subtotal}:{$fee}",
		);
	}

	/** Open the event page with a query. */
	private function visit( array $query = array() ): void {
		$this->go_to(
			home_url(
				'/?' . http_build_query(
					array(
						'post_type' => 'data_machine_events',
						'p'         => $this->event,
					) + $query
				)
			)
		);
		$this->assertTrue( is_singular( 'data_machine_events' ) );
		$this->assertSame( $this->event, get_queried_object_id() );
	}

	/**
	 * Open the event page from Stripe's signed Back link and handle the return as template_redirect does.
	 *
	 * @param string   $token  Token in the link.
	 * @param int|null $cached Held tickets cached when the page opens, or null for none.
	 */
	private function return_from_checkout( string $token, ?int $cached = null ): void {
		$this->visit(
			array(
				'tickets'      => 'cancelled',
				'cancel_token' => $token,
			)
		);
		if ( null !== $cached ) {
			set_transient( $this->holds_key(), array( 'held' => $cached ), 60 );
			$this->assertSame( array( 'held' => $cached ), get_transient( $this->holds_key() ) );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		// PHPUnit already sent output, so PHP warns about the Referrer-Policy header.
		@extrachill_events_handle_ticket_cancel_return(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/** A token with the signed shape. Shop checks the signature. */
	private function token(): string {
		return 'claims.' . str_repeat( 'a', 64 );
	}

	private function render( string $timing = 'upcoming' ): string {
		ob_start();
		extrachill_events_render_ticket_checkout( $this->event, self::EXTERNAL, $timing );
		return (string) ob_get_clean();
	}

	/** Change stored offer settings. */
	private function update_offer( array $changes ): void {
		update_post_meta( $this->event, TicketAbilities::META_KEY, array_merge( TicketAbilities::settings( $this->event ), $changes ) );
	}

	/** Room for this many people, or 0 for no limit. */
	private function set_capacity( int $capacity ): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_CAPACITY_META, $capacity );
	}

	/** Sell tickets through the real pass table. */
	private function sell( int $quantity ): void {
		$this->assertCount( $quantity, RsvpPassesTable::issue_tickets( $this->event, $quantity, $quantity, 0, 'Guest', 'key', 'cs_123', 'pi_123' ) );
	}

	/** Move the show into the past, which closes sales. */
	private function end_show(): void {
		$this->assertTrue( EventDatesTable::upsert( $this->event, $this->event_start( '-3 days' ) ) );
		$this->assertSame( 'past', datamachine_get_event_timing( $this->event ) );
	}

	/** Unpublish the show, so its public offer is an error. */
	private function unpublish(): void {
		wp_update_post(
			array(
				'ID'          => $this->event,
				'post_status' => 'draft',
			)
		);
		$this->assertWPError( $this->offer() );
	}

	/** The show's public offer. */
	private function offer() {
		return wp_get_ability( 'extrachill/get-event-ticket-offer' )->execute( array( 'event' => $this->event ) );
	}

	private function holds_key(): string {
		return 'extrachill_events_ticket_holds_v2_' . $this->event;
	}

	/** Change Shop's holds and forget the cached ones. */
	private function set_holds( $holds ): void {
		$this->holds = $holds;
		delete_transient( $this->holds_key() );
	}

	/** Requests Shop received for one ability, or for holds and cancellations together. */
	private function shop_calls( string $ability = '' ): array {
		return array_values(
			array_filter(
				$this->site_requests,
				static fn( $request ) => '' === $ability ? ! str_contains( $request['path'], 'get-ticket-checkout-prices' ) : self::RUN . $ability . '/run' === $request['path']
			)
		);
	}

	/** The request Shop should receive, without a user. */
	private function shop_call( string $ability, string $method, array $input = array() ): array {
		return array(
			'path'   => self::RUN . $ability . '/run',
			'method' => $method,
			'user'   => 0,
			'input'  => array( 'event' => (string) $this->event ) + $input,
		);
	}

	private function lost_tickets_link(): string {
		return '<p><a class="button-secondary button-small" href="' . esc_url( add_query_arg( 'recover-tickets', '1', trailingslashit( ec_get_site_url( 'shop' ) ) ) ) . '">Lost your tickets?</a></p>';
	}

	public function test_open_offer_shows_the_form_and_shop_prices(): void {
		wp_set_current_user( $this->create_user() );
		$html = $this->render();

		$terms = trailingslashit( ec_get_site_url( 'main' ) ) . 'terms-of-service/';
		foreach ( array( 'id="buy-tickets"', 'Buy tickets', 'USD 25.00', '3 remaining', 'max="3"', 'name="quantity"', 'name="name"', 'name="email"', 'cf-turnstile', 'class="button-primary"', 'class="ec-checkbox-row"', 'name="terms_accepted" type="checkbox" value="1" required', 'I agree to the <a href="' . $terms . '"', 'Terms of Service</a>', 'data-event="' . $this->event . '"' ) as $expected ) {
			$this->assertStringContainsString( $expected, $html );
		}
		$this->assertStringContainsString( 'action="' . esc_url( get_permalink( $this->event ) ) . '"', $html );
		$this->assertStringContainsString( 'Ticket subtotal: <span data-ticket-subtotal>USD 25.00</span>', $html );
		$this->assertStringContainsString( 'Service fee: <span data-ticket-fee>USD 2.05</span>', $html );
		$this->assertStringContainsString( 'Total: <span data-ticket-total>USD 27.05</span>', $html );
		$this->assertStringContainsString( 'usd:5000:386', $html, 'Another quantity is ready for instant updates.' );
		$this->assertSame( 1, substr_count( $html, 'class="button-primary"' ), 'Checkout has one primary action.' );
		$this->assertStringContainsString( '<summary class="button-secondary">', $html );
		$this->assertStringContainsString( '<button class="button-primary" type="submit" disabled>Buy tickets', $html, 'Purchase stays disabled until the script is ready.' );
		$this->assertStringContainsString( 'You’ll pay on Stripe.', $html );

		$this->assertSame( array( $this->shop_call( 'get-event-ticket-holds', 'GET' ) ), $this->shop_calls(), 'Holds come from Shop, without the buyer.' );
		$this->assertSame( array( $this->shop_call( 'get-ticket-checkout-prices', 'GET' ) ), $this->shop_calls( 'get-ticket-checkout-prices' ), 'Prices come from Shop, without the buyer.' );
		$this->assertSame( array( wp_parse_url( ec_get_site_url( 'shop' ), PHP_URL_HOST ) ), array_values( array_unique( $this->hosts ) ) );
	}

	public function test_holds_are_cached_for_a_minute_even_when_zero(): void {
		$lifetime = null;
		add_filter(
			'expiration_of_transient_' . $this->holds_key(),
			static function ( $seconds ) use ( &$lifetime ) {
				$lifetime = $seconds;
				return $seconds;
			}
		);
		$this->render();
		$this->assertSame( 60, $lifetime );
		$this->render();
		$this->assertCount( 1, $this->shop_calls() );
	}

	public function test_button_emphasis_follows_attendance(): void {
		$this->assertContains( 'button-primary', extrachill_events_add_ticket_button_classes( array(), $this->event, 'upcoming' ), 'The external ticket link is primary when shown.' );
		$this->assertContains( 'button-tertiary', extrachill_events_add_calendar_toggle_button_classes( array() ) );
		$this->assertContains( 'button-tertiary', extrachill_events_add_more_info_button_classes( array() ) );

		$html = $this->render( 'past' );
		$this->assertStringContainsString( '<button class="button-secondary" type="submit" disabled>Buy tickets', $html );
		$this->assertStringNotContainsString( 'class="button-primary"', $html, 'Past attendance comes before checkout.' );
		$this->assertNotContains( 'button-primary', extrachill_events_add_ticket_button_classes( array(), $this->event, 'past' ) );

		$this->visit( array( 'ec_rsvp' => '1' ) );
		$html = $this->render();
		$this->assertStringContainsString( '<button class="button-secondary" type="submit" disabled>Buy tickets', $html );
		$this->assertStringNotContainsString( 'class="button-primary"', $html, 'Partner RSVP comes before checkout.' );
		$this->assertNotContains( 'button-primary', extrachill_events_add_ticket_button_classes( array(), $this->event, 'upcoming' ) );
	}

	public function test_partial_holds_reduce_what_a_buyer_can_pick(): void {
		$this->holds = array( 'held' => 2 );
		$html        = $this->render();
		$this->assertStringContainsString( '1 remaining', $html );
		$this->assertStringContainsString( 'max="1"', $html );
		$this->assertStringContainsString( 'usd:2500:205', $html );
		$this->assertStringNotContainsString( 'usd:5000:386', $html, 'Prices above the remaining quantity cannot be picked.' );
		$offer = $this->offer();
		$this->assertSame( 3, $offer['remaining'], 'Holds do not change the offer itself.' );
		$this->assertTrue( $offer['sale_open'] );
	}

	public function test_fully_held_show_is_not_sold_out(): void {
		$this->holds = array( 'held' => 3 );
		$html        = $this->render();
		$this->assertStringContainsString( '<p class="notice notice-info">All remaining tickets are being held in checkout. Check back in a few minutes.</p>', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'Sold out', $html );

		$this->set_holds( array( 'held' => 8 ) );
		$html = $this->render();
		$this->assertStringContainsString( 'All remaining tickets are being held', $html );
		$this->assertStringNotContainsString( '<form', $html, 'Excess holds clamp availability to zero.' );
	}

	public function test_holds_failure_falls_back_to_zero_holds(): void {
		$this->holds = new WP_Error( 'shop_down', 'Shop is down.' );
		$html        = $this->render();
		$this->assertCount( 1, $this->shop_calls() );
		$this->assertStringContainsString( '3 remaining', $html );
		$this->assertStringContainsString( 'max="3"', $html );
	}

	public function test_unlimited_show_uses_the_checkout_limit_without_asking_for_holds(): void {
		$this->set_capacity( 0 );
		$this->assertNull( $this->offer()['remaining'] );
		$html = $this->render();
		$this->assertStringContainsString( 'max="10"', $html );
		$this->assertStringNotContainsString( ' remaining', $html );
		$this->assertSame( array(), $this->shop_calls() );
	}

	public function test_past_show_with_room_left_is_not_called_sold_out(): void {
		$this->end_show();
		$this->assertSame( $this->lost_tickets_link(), $this->render(), 'Only the link to recover tickets stays.' );
		$this->set_capacity( 0 );
		$this->assertNull( $this->offer()['remaining'] );
		$this->assertSame( $this->lost_tickets_link(), $this->render() );
		$this->assertSame( array(), $this->site_requests );
	}

	public function test_sold_out_show_has_no_form(): void {
		$this->sell( 3 );
		$this->assertSame( 0, $this->offer()['remaining'] );
		$html = $this->render();
		$this->assertStringContainsString( 'Sold out', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertSame( array(), $this->site_requests );
	}

	public function test_disabled_and_missing_offers_are_hidden(): void {
		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertSame( '', $this->render() );

		$this->update_offer( array( 'tickets_enabled' => true ) );
		$this->unpublish();
		$this->assertSame( '', $this->render() );
		$this->assertSame( array(), $this->site_requests );
	}

	public function test_paid_return_confirms_without_an_offer(): void {
		$this->assertFalse( extrachill_events_is_ad_free_page(), 'An ordinary ticket page has ads.' );
		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->visit(
			array(
				'tickets'    => 'success',
				'session_id' => 'cs_test_example',
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Your tickets are on the way', $html );
		$this->assertStringContainsString( 'passes arrive by email', $html );
		$this->assertTrue( extrachill_events_is_ad_free_page() );
	}

	public function test_unsigned_cancelled_return_is_neutral_and_can_retry(): void {
		$this->visit( array( 'tickets' => 'cancelled' ) );
		$this->assertTrue( extrachill_events_is_ad_free_page() );
		$html = $this->render();
		$this->assertStringContainsString( 'Checkout was cancelled', $html );
		$this->assertStringContainsString( '<form', $html );

		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertStringContainsString( 'Checkout was cancelled', $this->render(), 'The notice does not depend on the offer.' );
	}

	public function test_malformed_token_is_not_sent_and_claims_nothing(): void {
		$this->return_from_checkout( 'malformed' );
		$this->assertSame( array(), $this->shop_calls( 'cancel-ticket-checkout' ) );
		$html = $this->render();
		$this->assertStringContainsString( 'confirm that checkout was cancelled', $html );
		$this->assertStringNotContainsString( 'Checkout was cancelled', $html );
		$this->assertSame( array(), $this->shop_calls( 'cancel-ticket-checkout' ) );
	}

	public function test_unconfirmed_cancellation_claims_nothing(): void {
		$this->cancel = new WP_Error( 'shop_down', 'Shop is down.' );
		$this->return_from_checkout( $this->token(), 2 );
		$this->assertCount( 1, $this->shop_calls( 'cancel-ticket-checkout' ) );
		$this->assertIsArray( get_transient( $this->holds_key() ), 'Holds stay until Shop confirms.' );
		$this->assertStringContainsString( 'confirm that checkout was cancelled', $this->render() );
	}

	public function test_signed_return_cancels_at_shop_and_releases_the_tickets(): void {
		$this->set_capacity( 5 );
		$no_cache = 0;
		add_filter(
			'nocache_headers',
			static function ( $headers ) use ( &$no_cache ) {
				++$no_cache;
				return $headers;
			}
		);
		$this->assertSame( 0, has_action( 'template_redirect', 'extrachill_events_handle_ticket_cancel_return' ), 'The return is handled before anything renders.' );
		$this->return_from_checkout( $this->token(), 5 );

		// Core skips no-cache headers once output was sent, as PHPUnit usually has.
		if ( ! headers_sent() ) {
			$this->assertSame( 1, $no_cache );
		}
		$this->assertFalse( extrachill_cache_query_is_tracking_only( (string) wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY ) ), 'The page cache never stores the signed return.' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Set by go_to().
		$this->assertSame( array( $this->shop_call( 'cancel-ticket-checkout', 'DELETE', array( 'token' => $this->token() ) ) ), $this->shop_calls() );
		$this->assertFalse( get_transient( $this->holds_key() ), 'Cancelling clears cached availability.' );

		$html = $this->render();
		$this->assertStringContainsString( 'Checkout was cancelled', $html );
		$this->assertStringContainsString( 'max="5"', $html, 'Every remaining ticket is available again.' );
		$this->assertSame( array( self::RUN . 'cancel-ticket-checkout/run', self::RUN . 'get-event-ticket-holds/run' ), array_column( $this->shop_calls(), 'path' ), 'Rendering only fetches fresh holds.' );
	}

	public function test_expired_checkout_says_so_and_offers_the_released_tickets(): void {
		$this->set_capacity( 5 );
		$this->cancel = array(
			'cancelled' => true,
			'expired'   => true,
		);
		$this->return_from_checkout( $this->token(), 5 );
		$this->assertFalse( get_transient( $this->holds_key() ), 'Expiry clears cached availability.' );

		$html = $this->render();
		$this->assertStringContainsString( self::RELEASED . 'You can try again now.', $html );
		$this->assertStringContainsString( 'max="5"', $html );
		$this->assertStringContainsString( 'data-ticket-checkout', $html );
		$this->assertStringNotContainsString( 'Checkout was cancelled', $html );
		$this->assertStringNotContainsString( 'confirm that checkout was cancelled', $html );
	}

	/** Ways a show can have nothing to buy when a checkout expired. */
	public static function unavailable_shows(): array {
		return array(
			'sold out'   => array( 'sold out' ),
			'closed'     => array( 'closed' ),
			'missing'    => array( 'missing' ),
			'disabled'   => array( 'disabled' ),
			'fully held' => array( 'fully held' ),
			'type held'  => array( 'type held' ),
		);
	}

	/**
	 * @dataProvider unavailable_shows
	 */
	public function test_expired_checkout_does_not_invite_a_retry_without_tickets( string $reason ): void {
		$this->set_capacity( 5 );
		$this->cancel = array(
			'cancelled' => true,
			'expired'   => true,
		);
		$this->return_from_checkout( $this->token() );
		switch ( $reason ) {
			case 'sold out':
				$this->sell( 5 );
				break;
			case 'closed':
				$this->end_show();
				break;
			case 'missing':
				$this->unpublish();
				break;
			case 'disabled':
				$this->update_offer( array( 'tickets_enabled' => false ) );
				break;
			case 'fully held':
				$this->holds = array( 'held' => 5 );
				break;
			case 'type held':
				$this->update_offer( array( 'ticket_types' => array( $this->type( 'general', 'General', 1000, 2 ) ) ) );
				$this->holds = array(
					'held'    => 2,
					'by_type' => array( 'general' => 2 ),
				);
				break;
		}
		$html = $this->render();
		$this->assertStringContainsString( self::RELEASED . 'No tickets are available to buy right now.', $html );
		$this->assertStringNotContainsString( 'try again', $html );
	}

	public function test_back_cancellation_reported_as_not_expired_keeps_its_copy(): void {
		$this->cancel = array(
			'cancelled' => true,
			'expired'   => false,
		);
		$this->return_from_checkout( $this->token() );
		$html = $this->render();
		$this->assertStringContainsString( 'Checkout was cancelled', $html );
		$this->assertStringNotContainsString( 'timed out', $html );
	}

	public function test_cancelled_show_comes_before_stock_and_checkout_messages(): void {
		$this->cancel = array(
			'cancelled' => true,
			'expired'   => true,
		);
		$this->return_from_checkout( $this->token() );
		$this->sell( 3 );
		update_post_meta( $this->event, TicketAbilities::CANCELLED_META, '1' );
		$calls = count( $this->site_requests );
		$html  = $this->render();
		$this->assertStringContainsString( 'This show has been cancelled.', $html );
		foreach ( array( '<form', 'Buy tickets', 'Sold out', 'try again', 'timed out' ) as $text ) {
			$this->assertStringNotContainsString( $text, $html );
		}
		$this->assertCount( $calls, $this->site_requests, 'A cancelled show asks Shop for nothing.' );
	}

	public function test_malformed_return_states_are_ignored(): void {
		foreach (
			array(
				'success without a session' => array( 'tickets' => 'success' ),
				'a list of states'          => array( 'tickets' => array( 'success' ) ),
				'a list of sessions'        => array(
					'tickets'    => 'success',
					'session_id' => array( 'cs_test' ),
				),
			) as $label => $query
		) {
			$this->visit( $query );
			$this->assertSame( '', extrachill_events_ticket_return_state(), $label );
		}
	}

	public function test_return_state_only_affects_event_pages(): void {
		$this->go_to( home_url( '/?tickets=cancelled' ) );
		$this->assertSame( '', extrachill_events_ticket_return_state() );
		$this->assertFalse( extrachill_events_is_ad_free_page() );
	}

	public function test_only_managers_see_no_ads_on_their_event_pages(): void {
		wp_set_object_terms( $this->event, array( $this->venue ), 'venue' );
		$manager = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $manager, true );
		$this->assertFalse( extrachill_events_is_ad_free_page(), 'Logged-out visitors see ads.' );
		wp_set_current_user( $this->create_user() );
		$this->assertFalse( extrachill_events_is_ad_free_page(), 'Other accounts see ads.' );
		wp_set_current_user( $manager );
		$this->assertTrue( extrachill_events_is_ad_free_page(), 'Managers see none on shows they manage.' );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( extrachill_events_is_ad_free_page(), 'The exemption stops at the event page.' );
	}

	/** A stored public ticket type. */
	private function type( string $id, string $name, int $price, int $quantity = 0 ): array {
		return array(
			'id'          => $id,
			'name'        => $name,
			'price_minor' => $price,
			'quantity'    => $quantity,
			'hidden'      => false,
		);
	}

	/** Sell two types, with VIP fully held in checkout and a code for GA (extrachill#1716). */
	private function sell_types(): void {
		$this->set_capacity( 20 );
		$this->update_offer(
			array(
				'ticket_price_minor' => 1500,
				'ticket_types'       => array( $this->type( 'ga', 'GA', 1500 ), $this->type( 'vip', 'VIP', 4000, 2 ) ),
				'ticket_codes'       => array(
					array(
						'code'             => 'FRIENDS',
						'percent_off'      => 20,
						'amount_off_minor' => 0,
						'max_uses'         => 0,
						'ticket_types'     => array( 'ga' ),
					),
				),
			)
		);
		$this->holds = array(
			'held'    => 2,
			'by_type' => array( 'vip' => 2 ),
		);
		$this->record_ability( 'extrachill/get-event-ticket-offer' );
	}

	public function test_code_discounts_its_type_and_reaches_the_form(): void {
		$this->sell_types();
		// Shop answered with the price before the code, and with a type nobody can buy now.
		$this->prices['prices'] = array( $this->price( 'ga', 1, 1500, 150 ), $this->price( 'vip', 1, 4000, 300 ) );
		$this->visit( array( 'ticket_code' => ' friends ' ) );
		$html = $this->render();

		$this->assertSame( 'FRIENDS', end( $this->ability_inputs )['code'], 'The code is trimmed and upper-cased for the offer.' );
		$this->assertSame( 'FRIENDS', $this->shop_calls( 'get-ticket-checkout-prices' )[0]['input']['code'], 'Shop prices the applied code.' );
		$this->assertStringContainsString( 'data-ticket-prices hidden', $html, 'Mismatched prices are not shown.' );
		$this->assertStringNotContainsString( 'usd:1500:150', $html );
		$this->assertStringNotContainsString( 'usd:4000:300', $html );
		$this->assertStringContainsString( 'Code FRIENDS applied.', $html );
		$this->assertStringContainsString( 'name="code" value="FRIENDS"', $html );
		$this->assertStringContainsString( 'GA · USD 12.00', $html );
		$this->assertStringContainsString( '(was USD 15.00)', $html );
		$this->assertStringContainsString( 'VIP · USD 40.00', $html );
		$this->assertStringContainsString( 'Sold out', $html, 'A type fully held in checkout reads as sold out.' );
		$this->assertMatchesRegularExpression( '/value="vip" required\s+disabled=[\'"]disabled[\'"]/', $html );
		$this->assertMatchesRegularExpression( '/value="ga" required\s+checked=[\'"]checked[\'"]/', $html, 'The first open type is picked.' );
		$this->assertStringContainsString( 'max="10"', $html, 'The checkout limit still caps quantity.' );

		$this->prices['prices'] = array( $this->price( 'ga', 1, 1200, 130 ) );
		$html                   = $this->render();
		$this->assertStringContainsString( '<span data-ticket-total>USD 13.30</span>', $html, 'Matching prices show.' );
	}

	public function test_price_failure_shows_no_incomplete_price(): void {
		$this->prices = new WP_Error( 'shop_down', 'Shop is down.' );
		$html         = $this->render();
		$this->assertStringContainsString( 'data-ticket-prices hidden', $html );
		$this->assertMatchesRegularExpression( '/data-ticket-no-price\s*>No price is available for this selection\./', $html );
		$this->assertStringContainsString( '<span data-ticket-total></span>', $html );
	}

	public function test_unknown_code_is_reported_and_no_code_sends_none(): void {
		$this->sell_types();
		$this->visit( array( 'ticket_code' => 'nope' ) );
		$html = $this->render();
		$this->assertStringContainsString( 'That code does not work for this show.', $html );
		$this->assertStringNotContainsString( 'name="code"', $html );

		$this->visit();
		$this->render();
		$this->assertSame( array( 'event' => $this->event ), end( $this->ability_inputs ) );
	}

	public function test_first_party_tickets_replace_the_external_link(): void {
		$this->assertFalse( apply_filters( 'data_machine_events_show_ticket_button', true, $this->event ) );
		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertTrue( apply_filters( 'data_machine_events_show_ticket_button', true, $this->event ) );
		$this->assertFalse( apply_filters( 'data_machine_events_show_ticket_button', false, $this->event ), 'A link hidden for a past show stays hidden.' );
	}

	public function test_schema_advertises_the_first_party_offer(): void {
		$external = array(
			'@type'     => 'Offer',
			'url'       => self::EXTERNAL,
			'price'     => 99,
			'validFrom' => '2026-06-01T12:00:00Z',
		);
		$schema   = fn( array $offers ) => apply_filters( 'data_machine_events_offer_schema', $offers, $this->event, array() );
		$this->assertSame( 10, has_filter( 'data_machine_events_offer_schema', 'extrachill_events_ticket_offer_schema' ) );
		$this->assertSame( 3, $GLOBALS['wp_filter']['data_machine_events_offer_schema']->callbacks[10]['extrachill_events_ticket_offer_schema']['accepted_args'] );

		$this->update_offer( array( 'tickets_enabled' => false ) );
		$this->assertSame( $external, $schema( $external ), 'A show without native tickets keeps its schema.' );

		$this->update_offer(
			array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => 2550,
			)
		);
		$this->holds = array( 'held' => 3 );
		$this->assertSame(
			array(
				'@type'         => 'Offer',
				'url'           => get_permalink( $this->event ),
				'price'         => 25.5,
				'priceCurrency' => 'USD',
				'availability'  => 'https://schema.org/InStock',
				'validFrom'     => '2026-06-01T12:00:00Z',
			),
			$schema( $external ),
			'Checkout holds do not change the advertised offer.'
		);

		$this->set_capacity( 0 );
		$this->assertSame( 'https://schema.org/InStock', $schema( array() )['availability'], 'Unlimited tickets are in stock.' );

		$this->set_capacity( 3 );
		$this->sell( 3 );
		$sold_out = $schema( array() );
		$this->assertSame( 'https://schema.org/SoldOut', $sold_out['availability'] );
		$this->assertArrayNotHasKey( 'validFrom', $sold_out, 'No validFrom is invented.' );

		update_post_meta( $this->event, TicketAbilities::CANCELLED_META, '1' );
		$this->assertSame( array(), $schema( $external ), 'A cancelled show advertises no tickets.' );
		delete_post_meta( $this->event, TicketAbilities::CANCELLED_META );

		$this->unpublish();
		$this->assertSame( $external, $schema( $external ), 'Without a public offer the schema stays.' );
	}
}
