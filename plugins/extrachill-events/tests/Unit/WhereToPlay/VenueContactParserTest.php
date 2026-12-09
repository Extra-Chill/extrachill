<?php
/**
 * Booking-contact extraction from venue HTML (extrachill#2420).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/VenueContactParser.php';

/** Pure parser rules: booking emails, booking pages, follow-up links. */
final class VenueContactParserTest extends \BookingTestCase {

	private const PAGE = 'https://www.venue.com/';

	private function page( string $body ): string {
		return '<html><head><title>The Venue</title><style>.x{}</style></head><body>' . $body . '</body></html>';
	}

	public function test_booking_mailto_is_an_email(): void {
		$html = $this->page( '<footer><p>Questions? <a href="mailto:booking@venue.com">Email us</a></p></footer>' );
		$this->assertSame( 'booking@venue.com', VenueContactParser::parse( $html, self::PAGE )['email'] );
	}

	public function test_mailto_with_query_string_keeps_only_the_address(): void {
		$html = $this->page( '<a href="mailto:Talent@Venue.com?subject=Show%20request">Talent buying</a>' );
		$this->assertSame( 'talent@venue.com', VenueContactParser::booking_email( $html ) );
	}

	public function test_plain_email_with_booking_text_is_an_email(): void {
		$html = $this->page( '<p>For booking, email shows@venue.com and include links.</p>' );
		$this->assertSame( 'shows@venue.com', VenueContactParser::parse( $html, self::PAGE )['email'] );
	}

	public function test_booking_label_on_the_previous_line_counts(): void {
		$html = $this->page( '<h3>Booking:</h3><p>info@venue.com</p>' );
		$this->assertSame( 'info@venue.com', VenueContactParser::booking_email( $html ) );
	}

	public function test_generic_inbox_without_booking_context_does_not_match(): void {
		$html = $this->page( '<nav><ul><li><a href="/">Home</a></li><li><a href="/calendar">Calendar</a></li><li>Booking</li></ul></nav><p>info@venue.com</p><p>Say hi: hello@venue.com</p>' );
		$this->assertSame( '', VenueContactParser::booking_email( $html ) );
		$this->assertSame( array( 'email' => '', 'url' => '' ), VenueContactParser::parse( $this->page( '<p>Contact us at info@venue.com</p>' ), self::PAGE ) );
	}

	public function test_private_events_and_shows_alone_are_not_booking(): void {
		$this->assertSame( '', VenueContactParser::booking_email( $this->page( '<p>Private events: events@venue.com</p>' ) ) );
		$this->assertSame( '', VenueContactParser::booking_email( $this->page( '<p>Private event booking: parties@venue.com</p>' ) ) );
		$this->assertSame( '', VenueContactParser::booking_email( $this->page( '<p>Upcoming shows! Questions: shows@venue.com</p>' ) ) );
		$this->assertSame( '', VenueContactParser::booking_email( $this->page( '<p>Accounts: bookkeeping@venue.com</p>' ) ) );
	}

	public function test_booking_inbox_beats_context_match(): void {
		$html = $this->page( '<p>For booking, email shows@venue.com</p><p>Or <a href="mailto:booking@venue.com">booking@venue.com</a></p>' );
		$this->assertSame( 'booking@venue.com', VenueContactParser::booking_email( $html ) );
	}

	public function test_asset_names_are_not_emails(): void {
		$this->assertSame( '', VenueContactParser::booking_email( $this->page( '<p>Booking</p><img src="logo@2x.png" alt="booking@2x.png">' ) ) );
	}

	public function test_book_a_show_page_link_is_a_url(): void {
		$html   = $this->page( '<nav><a href="/calendar/">Calendar</a> <a href="/play-here/">Book a show</a> <a href="/tickets/">Buy tickets</a></nav>' );
		$result = VenueContactParser::parse( $html, self::PAGE );
		$this->assertSame( '', $result['email'] );
		$this->assertSame( 'https://www.venue.com/play-here/', $result['url'] );
	}

	public function test_booking_path_is_a_url_when_text_is_generic(): void {
		$html = $this->page( '<a href="https://venue.com/booking">Work with us</a>' );
		$this->assertSame( 'https://venue.com/booking', VenueContactParser::booking_url( $html, self::PAGE ), 'www and bare host are the same site.' );
	}

	public function test_ticket_table_and_private_event_links_are_not_booking_pages(): void {
		$html = $this->page( '<a href="/book-a-table">Book a table</a><a href="/private-events">Booking private events</a><a href="/tickets">Book tickets</a>' );
		$this->assertSame( '', VenueContactParser::booking_url( $html, self::PAGE ) );
	}

	public function test_external_booking_links_are_ignored_except_booking_forms(): void {
		$external = $this->page( '<a href="https://agency.example/booking">Booking</a><a href="https://www.eventbrite.com/e/123">Book now</a>' );
		$this->assertSame( '', VenueContactParser::booking_url( $external, self::PAGE ), 'A third-party site is not the venue booking page.' );
		$this->assertSame( array(), VenueContactParser::follow_links( $external, self::PAGE ), 'External links are never fetched.' );

		$form = $this->page( '<a href="https://docs.google.com/forms/d/e/abc/viewform">Booking request form</a>' );
		$this->assertSame( 'https://docs.google.com/forms/d/e/abc/viewform', VenueContactParser::booking_url( $form, self::PAGE ) );

		$doc = $this->page( '<a href="https://docs.google.com/document/d/abc">Booking info</a>' );
		$this->assertSame( '', VenueContactParser::booking_url( $doc, self::PAGE ), 'Only form URLs on docs.google.com count.' );
	}

	public function test_external_booking_email_published_by_the_venue_counts(): void {
		$html = $this->page( '<p>Booking inquiries: <a href="mailto:venue.booking@gmail.com">venue.booking@gmail.com</a></p>' );
		$this->assertSame( 'venue.booking@gmail.com', VenueContactParser::booking_email( $html ) );
	}

	public function test_follow_links_prefer_booking_then_contact_and_stay_on_site(): void {
		$html  = $this->page( '<a href="/contact">Contact</a><a href="/about">About</a><a href="/booking/">Booking</a><a href="https://other.example/contact">Contact</a><a href="/">Home</a><a href="/contact-us#map">Find us</a><a href="/talent.pdf">Talent</a>' );
		$links = VenueContactParser::follow_links( $html, self::PAGE );
		$this->assertSame( array( 'https://www.venue.com/booking', 'https://www.venue.com/contact' ), $links );
		$this->assertCount( 1, VenueContactParser::follow_links( $html, self::PAGE, 1 ) );
	}

	public function test_relative_urls_resolve_against_the_page(): void {
		$this->assertSame( 'https://www.venue.com/info/booking', VenueContactParser::resolve( 'booking', 'https://www.venue.com/info/contact' ) );
		$this->assertSame( 'https://cdn.venue.com/x', VenueContactParser::resolve( '//cdn.venue.com/x', self::PAGE ) );
		$this->assertSame( '', VenueContactParser::resolve( 'mailto:booking@venue.com', self::PAGE ) );
		$this->assertSame( '', VenueContactParser::resolve( 'javascript:void(0)', self::PAGE ) );
	}

	public function test_scripts_and_comments_are_ignored(): void {
		$html = $this->page( '<script>var e = "booking@venue.com";</script><!-- booking@venue.com --><p>Hi</p>' );
		$this->assertSame( '', VenueContactParser::booking_email( $html ) );
	}
}
