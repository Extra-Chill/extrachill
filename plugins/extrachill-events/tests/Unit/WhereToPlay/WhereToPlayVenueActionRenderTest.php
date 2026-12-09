<?php
/**
 * Rendering of the /where-to-play/ venue action row (extrachill#2420).
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed

if ( ! function_exists( 'esc_url' ) ) {
	/** Test double. */
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	/** Test double. */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	/** Test double. */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	/** Test double. */
	function esc_html_e( $text, $domain = 'default' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped test double.
	}
}

/** The action partial renders inquiry, contact and claim rows. */
final class WhereToPlayVenueActionRenderTest extends BookingTestCase {

	private function render( array $action, int $venue_id = 42 ): DOMXPath {
		$ec_wtp_venue = array(
			'venue_id' => $venue_id,
			'action'   => $action,
		);
		ob_start();
		include dirname( __DIR__, 3 ) . '/inc/templates/partials/where-to-play-venue-action.php';
		$html = (string) ob_get_clean();

		$doc = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $doc );
	}

	public function test_email_contact_renders_a_tracked_mailto_button_and_claim_link(): void {
		$xpath = $this->render(
			array(
				'type'         => 'contact',
				'label'        => 'Contact for booking',
				'url'          => 'mailto:booking@venue.com',
				'claim_url'    => 'https://docs.example/managing-a-venue/',
				'contact_type' => 'email',
			)
		);

		$buttons = $xpath->query( '//a[@data-ec-track="where_to_play_contact_clicked"]' );
		$this->assertSame( 1, $buttons->length );
		$button = $buttons->item( 0 );
		$this->assertSame( 'button-primary button-small', $button->getAttribute( 'class' ) );
		$this->assertSame( 'mailto:booking@venue.com', $button->getAttribute( 'href' ) );
		$this->assertSame( 'Contact for booking', trim( $button->textContent ) );
		$this->assertSame( 'venue:42 type:email', $button->getAttribute( 'data-ec-track-label' ) );
		$this->assertFalse( $button->hasAttribute( 'target' ) );

		$claim = $xpath->query( '//a[@data-ec-track="booking_intel_claim_venue"]' );
		$this->assertSame( 1, $claim->length, 'The claim link stays as the secondary action.' );
		$this->assertSame( 0, $xpath->query( '//a[@data-ec-track="booking_intel_tell_venue"]' )->length );
	}

	public function test_url_contact_opens_the_venue_booking_page(): void {
		$xpath  = $this->render(
			array(
				'type'         => 'contact',
				'label'        => 'Contact for booking',
				'url'          => 'https://venue.com/book-a-show',
				'claim_url'    => '',
				'contact_type' => 'url',
			),
			7
		);
		$button = $xpath->query( '//a[@data-ec-track="where_to_play_contact_clicked"]' )->item( 0 );
		$this->assertSame( 'https://venue.com/book-a-show', $button->getAttribute( 'href' ) );
		$this->assertSame( 'venue:7 type:url', $button->getAttribute( 'data-ec-track-label' ) );
		$this->assertSame( '_blank', $button->getAttribute( 'target' ) );
		$this->assertSame( 0, $xpath->query( '//a[@data-ec-track="booking_intel_claim_venue"]' )->length );
	}

	public function test_inquiry_and_claim_rows_are_unchanged(): void {
		$inquiry = $this->render(
			array(
				'type'      => 'inquiry',
				'label'     => 'Send booking inquiry',
				'url'       => 'https://events.example/venue/x/#booking-inquiry',
				'claim_url' => '',
			)
		);
		$this->assertSame( 1, $inquiry->query( '//a[@data-ec-track="booking_intel_inquiry_start"]' )->length );
		$this->assertSame( 0, $inquiry->query( '//a[@data-ec-track="where_to_play_contact_clicked"]' )->length );

		$claim = $this->render(
			array(
				'type'      => 'claim',
				'label'     => 'Tell this venue about Extra Chill',
				'url'       => 'https://events.example/venue/x/',
				'claim_url' => 'https://docs.example/managing-a-venue/',
			)
		);
		$tell  = $claim->query( '//a[@data-ec-track="booking_intel_tell_venue"]' )->item( 0 );
		$this->assertSame( 'button-secondary button-small', $tell->getAttribute( 'class' ) );
		$this->assertSame( 1, $claim->query( '//a[@data-ec-track="booking_intel_claim_venue"]' )->length );
		$this->assertSame( 0, $claim->query( '//a[@data-ec-track="where_to_play_contact_clicked"]' )->length );
	}
}
