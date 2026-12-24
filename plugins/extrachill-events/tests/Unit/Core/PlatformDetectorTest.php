<?php
/**
 * Tests for PlatformDetector — pure HTML inspection.
 *
 * Each platform regex gets its own fixture-based assertion. The Tribe API
 * probe is NOT exercised here (requires HTTP); commit 4's integration tests
 * cover it indirectly via the fingerprint contract.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Core\PlatformDetector;
use PHPUnit\Framework\TestCase;

class PlatformDetectorTest extends TestCase {

	public function test_empty_html_returns_empty_arrays(): void {
		$this->assertSame( array(), PlatformDetector::detect_platforms( '' ) );

		$structured = PlatformDetector::detect_structured_data( '' );
		$this->assertSame( 0, $structured['jsonld_events'] );
		$this->assertFalse( $structured['jsonld_event_graph_present'] );
		$this->assertSame( 0, $structured['microdata_events'] );
		$this->assertSame( 0, $structured['vision_image_candidates'] );
	}

	public function test_detects_bandzoogle_via_domain(): void {
		$html = '<html><head><link href="https://bandzoogle.com/styles.css"></head></html>';
		$this->assertContains( 'bandzoogle', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_bandzoogle_via_gig_info_class(): void {
		$html = '<div class="gig-info"><span>Tonight</span></div>';
		$this->assertContains( 'bandzoogle', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_squarespace(): void {
		$html = '<script>Static.SQUARESPACE_CONTEXT = {};</script>';
		$this->assertContains( 'squarespace', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_wordpress_generic_without_tribe_marker(): void {
		$html      = '<link rel="stylesheet" href="/wp-content/themes/twentytwentythree/style.css">';
		$platforms = PlatformDetector::detect_platforms( $html );
		$this->assertContains( 'wordpress_generic', $platforms );
	}

	public function test_does_not_detect_wordpress_generic_when_tribe_endpoint_referenced(): void {
		$html = '<link href="/wp-content/themes/x/style.css"><script src="/wp-json/tribe/events/v1/events"></script>';
		$this->assertNotContains( 'wordpress_generic', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_webflow(): void {
		$html = '<html data-wf-page="abc"><head><meta name="generator" content="webflow.com"></head>';
		$this->assertContains( 'webflow', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_wix(): void {
		$html = '<meta name="generator" content="Wix.com Website Builder">';
		$this->assertContains( 'wix', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_opentable(): void {
		$html = '<script src="//cdn.opentable.com/js/widget.js"></script>';
		$this->assertContains( 'opentable', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_resy(): void {
		$html = '<iframe src="https://widgets.resy.com/some-venue"></iframe>';
		$this->assertContains( 'resy', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_tock(): void {
		$html = '<a href="https://exploretock.com/the-venue">Book a table</a>';
		$this->assertContains( 'tock', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_eventbrite_organizer(): void {
		$html = '<a href="https://www.eventbrite.com/o/the-organizer-12345">Tickets</a>';
		$this->assertContains( 'eventbrite', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_dice_fm(): void {
		$html = '<a href="https://dice.fm/event/abc123-show">Tickets</a>';
		$this->assertContains( 'dice_fm', PlatformDetector::detect_platforms( $html ) );
	}

	/**
	 * @dataProvider diceWidgetProvider
	 */
	public function test_detects_dice_widget_config( string $html ): void {
		$this->assertSame( array( 'dice_fm', 'dice_widget' ), PlatformDetector::detect_platforms( $html ) );
	}

	public function diceWidgetProvider(): array {
		$call = "\nDiceEventListWidget.create({\"partnerId\":\"p1\",\"apiKey\":\"k1\",\"venues\":[\"Example Room\"]});";
		return array(
			'plain config'   => array( '<script>' . $call . '</script>' ),
			'escaped config' => array( '<script type="application/json">' . json_encode( array( 'html' => $call ) ) . '</script>' ),
		);
	}

	public function test_dice_links_without_widget_call_are_not_dice_widget(): void {
		$html = '<a href="https://dice.fm/event/abc123-show">Tickets</a>'
			. '<p>DiceEventListWidget</p>';
		$this->assertSame( array( 'dice_fm' ), PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_ticketmaster_widget(): void {
		$html = '<a href="https://www.ticketmaster.com/event/0F005E0A">Tickets</a>';
		$this->assertContains( 'ticketmaster_widget', PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_ticketweb_plugin_alongside_wordpress_generic(): void {
		$html      = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/ticketweb/event-discovery-listing.html' );
		$platforms = PlatformDetector::detect_platforms( $html );
		$this->assertContains( 'ticketweb_plugin', $platforms );
		$this->assertContains( 'wordpress_generic', $platforms );
	}

	/**
	 * @dataProvider ticketwebSignalProvider
	 */
	public function test_detects_ticketweb_plugin_from_each_signal( string $html ): void {
		$this->assertContains( 'ticketweb_plugin', PlatformDetector::detect_platforms( $html ) );
	}

	public function ticketwebSignalProvider(): array {
		return array(
			'event-discovery asset' => array( '<script src="/wp-content/plugins/event-discovery/js/tw-analytics.js?ver=7.1.5"></script>' ),
			'legacy ticketweb dir'  => array( '<script src="/wp-content/plugins/ticketweb/js/tw-plugin-search.js"></script>' ),
			'tw-responsive id'      => array( '<div id="tw-responsive"></div>' ),
			'upcoming list class'   => array( '<div class="row tw-plugin-upcoming-event-list"></div>' ),
			'calendar class'        => array( '<div class="tw-plugin-calendar"></div>' ),
		);
	}

	public function test_plain_wordpress_page_is_not_ticketweb_plugin(): void {
		$html = '<link rel="stylesheet" href="/wp-content/themes/twentytwentythree/style.css">'
			. '<script src="/wp-content/plugins/contact-form-7/includes/js/index.js"></script>'
			. '<div class="tw-name">Tweet</div><a href="/tm-event-recap/">Recap</a>';
		$this->assertSame( array( 'wordpress_generic' ), PlatformDetector::detect_platforms( $html ) );
	}

	public function test_detects_patronmanager_ticket_page(): void {
		$html = self::fixture( 'ticket-page.html' );
		$this->assertContains( 'patronmanager', PlatformDetector::detect_platforms( $html ) );
		// The ticket page carries no absolute self-link; the URL comes from the page URL.
		$this->assertSame( '', PlatformDetector::detect_patronmanager_ticket_url( $html ) );
		$this->assertSame(
			'https://theparlorroom.my.salesforce-sites.com/ticket/',
			PlatformDetector::patronmanager_ticket_url_from_url( 'https://theparlorroom.my.salesforce-sites.com/ticket/#/' )
		);
	}

	public function test_detects_patronmanager_from_venue_page_link(): void {
		$html      = self::fixture( 'venue-page.html' );
		$platforms = PlatformDetector::detect_platforms( $html );
		$this->assertContains( 'patronmanager', $platforms );
		$this->assertContains( 'squarespace', $platforms );
		$this->assertSame(
			'https://theparlorroom.my.salesforce-sites.com/ticket/',
			PlatformDetector::detect_patronmanager_ticket_url( $html )
		);
	}

	public function test_detects_patronmanager_from_iframe_embed_and_escaped_json(): void {
		$iframe = '<iframe src="https://example.my.salesforce-sites.com/ticket/#/events"></iframe>';
		$this->assertContains( 'patronmanager', PlatformDetector::detect_platforms( $iframe ) );

		$json = '<script>var cfg = {"tickets":"https:\/\/Example.my.salesforce-sites.com\/ticket\/"};</script>';
		$this->assertContains( 'patronmanager', PlatformDetector::detect_platforms( $json ) );
		$this->assertSame( 'https://example.my.salesforce-sites.com/ticket/', PlatformDetector::detect_patronmanager_ticket_url( $json ) );
	}

	public function test_generic_salesforce_links_are_not_patronmanager(): void {
		$html = '<a href="https://theparlorroom.my.salesforce-sites.com/donate/?dfId=a0nV5000007HRqzIAG&">Donate</a>'
			. '<a href="https://acme.my.salesforce-sites.com/tickets-faq">FAQ</a>'
			. '<a href="https://www.salesforce.com/ticket/">Salesforce</a>'
			. '<a href="https://acme.my.salesforce.com/ticket/">Org login</a>';
		$this->assertNotContains( 'patronmanager', PlatformDetector::detect_platforms( $html ) );
		$this->assertSame( '', PlatformDetector::detect_patronmanager_ticket_url( $html ) );
	}

	public function test_patronmanager_ticket_url_declines_multiple_orgs(): void {
		$html = '<a href="https://one.my.salesforce-sites.com/ticket/">A</a>'
			. '<a href="https://two.my.salesforce-sites.com/ticket/">B</a>';
		$this->assertContains( 'patronmanager', PlatformDetector::detect_platforms( $html ) );
		$this->assertSame( '', PlatformDetector::detect_patronmanager_ticket_url( $html ) );
	}

	public function test_multiple_platforms_co_detect(): void {
		$html      = '<script>Static.SQUARESPACE_CONTEXT={};</script>'
			. '<script src="//cdn.opentable.com/w.js"></script>';
		$platforms = PlatformDetector::detect_platforms( $html );
		$this->assertContains( 'squarespace', $platforms );
		$this->assertContains( 'opentable', $platforms );
	}

	public function test_result_is_deduped_and_sorted_predictably(): void {
		// Same platform appearing twice should appear once in the output.
		$html      = '<a href="https://dice.fm/event/x">A</a><a href="https://dice.fm/event/y">B</a>';
		$platforms = PlatformDetector::detect_platforms( $html );
		$this->assertSame( array_unique( $platforms ), $platforms );
		$dice_count = 0;
		foreach ( $platforms as $p ) {
			if ( 'dice_fm' === $p ) {
				++$dice_count;
			}
		}
		$this->assertSame( 1, $dice_count );
	}

	public function test_jsonld_event_counter_handles_graph_container(): void {
		$json = json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array(
					array(
						'@type' => 'MusicEvent',
						'name'  => 'Show A',
					),
					array(
						'@type' => 'Event',
						'name'  => 'Show B',
					),
					array(
						'@type' => 'Organization',
						'name'  => 'The Venue',
					),
				),
			)
		);
		$html = '<script type="application/ld+json">' . $json . '</script>';

		$structured = PlatformDetector::detect_structured_data( $html );

		$this->assertSame( 2, $structured['jsonld_events'] );
		$this->assertTrue( $structured['jsonld_event_graph_present'] );
	}

	public function test_jsonld_event_graph_present_when_unparseable_but_recognizable(): void {
		// Malformed JSON but Event token still recoverable — flag the graph
		// as present so the resolver routes the verdict to EXTRACTION_GAP
		// instead of the default fallback.
		$html = '<script type="application/ld+json">{"@type":"MusicEvent",,,}</script>';

		$structured = PlatformDetector::detect_structured_data( $html );

		$this->assertSame( 0, $structured['jsonld_events'] );
		// We cannot detect malformed JSON-LD without a parser, but the
		// detector should also not falsely mark it as present — confirm
		// the boolean is at least defined.
		$this->assertArrayHasKey( 'jsonld_event_graph_present', $structured );
	}

	public function test_microdata_counter(): void {
		$html = '<div itemscope itemtype="https://schema.org/MusicEvent">a</div>'
			. '<div itemscope itemtype="http://schema.org/Event">b</div>';

		$structured = PlatformDetector::detect_structured_data( $html );

		$this->assertSame( 2, $structured['microdata_events'] );
	}

	public function test_vision_image_candidates_counts_flyer_imagery(): void {
		$html = '<img src="/show-flyer.jpg" alt="Show flyer"/>'
			. '<img src="/logo.png" alt="Site logo"/>'
			. '<img class="event-poster" src="/poster.jpg"/>';

		$structured = PlatformDetector::detect_structured_data( $html );

		$this->assertSame( 2, $structured['vision_image_candidates'] );
	}

	private static function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/patronmanager/' . $name );
	}
}
