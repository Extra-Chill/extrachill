<?php
/**
 * Ticket setup save feedback regressions.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

/** Exercise the failed POST and the ticket form it redirects to. */
final class TicketSetupSaveTest extends TestCase {
	/** Payout failures preserve the form and link to the submitted seller. */
	public function test_payout_failure_restores_form_and_links_to_payments(): void {
		$result = $this->submit( 'ticket_seller_payments_unavailable' );
		$this->assertSame( 303, $result['status'] );
		$this->assertSame( 'https://events.extrachill.com/events/31/guest-list/tickets/?ec_ticket_error=ticket_seller_payments_unavailable#ec-ticket-setup', $result['url'] );
		$this->assertStringContainsString( 'class="notice notice-error"', $result['html'] );
		$this->assertStringContainsString( 'class="button-1 button-small"', $result['html'] );
		$this->assertStringContainsString( '>Set up payouts</a>', $result['html'] );
		$this->assertStringContainsString( 'name="tickets_enabled" value="1" checked', $result['html'] );
		$this->assertStringContainsString( 'value="80"', $result['html'] );
		$this->assertStringContainsString( 'value="Balcony"', $result['html'] );
		$this->assertStringContainsString( 'value="12.50"', $result['html'] );
		$this->assertStringContainsString( 'value="EARLY"', $result['html'] );
		$this->assertStringContainsString( 'value="venue:24" selected', $result['html'] );
		parse_str( wp_parse_url( $result['feedback']['payments_url'], PHP_URL_QUERY ), $params );
		$this->assertSame(
			array(
				'seller'    => 'venue:24',
				'tab'       => 'payments',
				'return_to' => $result['url'],
			),
			$params
		);
		$this->assertArrayNotHasKey( 'input', $result['other_user'] );
		$this->assertArrayNotHasKey( 'input', $result['other_show'] );
	}

	/** The picker includes only artist sellers whose payouts the actor may manage. */
	public function test_ticket_picker_includes_authorized_artist_sellers(): void {
		$result = $this->submit( 'invalid_ticket_offer' );
		$this->assertStringContainsString( 'value="artist:52"', $result['html'] );
		$this->assertStringContainsString( 'Far Signal Tour', $result['html'] );
		$this->assertStringNotContainsString( 'value="artist:53"', $result['html'] );
	}

	/** Other ability errors also redirect and render their own message. */
	public function test_other_errors_render_inline_without_payments_cta(): void {
		$result = $this->submit( 'invalid_ticket_offer' );
		$this->assertSame( 303, $result['status'] );
		$this->assertStringContainsString( 'ec_ticket_error=invalid_ticket_offer', $result['url'] );
		$this->assertStringContainsString( 'class="notice notice-error"', $result['html'] );
		$this->assertStringContainsString( 'The submitted ticket settings are invalid.', $result['html'] );
		$this->assertStringContainsString( 'value="Balcony"', $result['html'] );
		$this->assertStringNotContainsString( 'Set up payouts', $result['html'] );
	}

	/** Prices are typed in the show's currency: dollars become cents, yen stay yen. */
	public function test_prices_round_trip_in_the_show_currency(): void {
		$usd = $this->submit( 'invalid_ticket_offer' );
		$this->assertSame( 1250, $usd['input']['ticket_types'][0]['price_minor'] );
		$this->assertStringContainsString( 'Price ($, tax included)', $usd['html'] );

		$jpy = $this->submit( 'invalid_ticket_offer', 'jpy' );
		$this->assertSame( 2000, $jpy['input']['ticket_types'][0]['price_minor'], '¥2,000 is 2000 minor units, not 200000.' );
		$this->assertStringContainsString( 'value="2000"', $jpy['html'] );
		$this->assertStringContainsString( 'step="1"', $jpy['html'] );
		$this->assertStringContainsString( 'Price (JPY, tax included)', $jpy['html'] );
		$this->assertStringNotContainsString( 'value="2000.00"', $jpy['html'] );
	}

	/**
	 * Run the render fixture in isolation from other WordPress doubles.
	 *
	 * @param string $code     Ability error code.
	 * @param string $currency The show's ticket currency.
	 */
	private function submit( string $code, string $currency = 'usd' ): array {
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/ticket-setup-save.php' ) . ' ' . escapeshellarg( $code ) . ' ' . escapeshellarg( $currency );
		exec( $command, $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Isolated PHP render fixture.
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true );
		$this->assertIsArray( $result );
		return $result;
	}
}
