<?php
/**
 * Campaign tagging of the network links in a newsletter email.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class NewsletterLinkTaggingTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const SLUG  = 'learn-how-to-use-ai-well';
	private const QUERY = 'utm_source=newsletter&utm_medium=email&utm_campaign=' . self::SLUG;

	private const HTML = '<a href="https://extrachill.com" style="x"><img src="https://extrachill.com/logo.png"></a>'
		. '<a href="https://shop.extrachill.com/?a=1&#038;b=2">Shop</a>'
		. '<a href="https://automattic.com/">A8C</a>'
		. "<a class='c' href='https://events.extrachill.com/'>Events</a>"
		. '<unsubscribe>Unsubscribe</unsubscribe>';

	private WP_Post $newsletter;

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->enter_newsletter_site();
		$this->newsletter = get_post(
			$this->create_newsletter(
				array(
					'post_name'    => self::SLUG,
					'post_content' => '<p><a href="https://events.extrachill.com/events/x/">Event</a> <a href="https://automattic.com/">A8C</a></p>',
				)
			)
		);
	}

	private function params(): array {
		return extrachill_newsletter_campaign_utm_params( $this->newsletter );
	}

	public function test_campaign_is_the_post_slug(): void {
		$this->assertSame(
			array(
				'utm_source'   => 'newsletter',
				'utm_medium'   => 'email',
				'utm_campaign' => self::SLUG,
			),
			$this->params()
		);
	}

	public function test_campaign_falls_back_to_the_post_id_without_a_slug(): void {
		// WordPress leaves a draft's slug empty until it is published.
		$draft = get_post( $this->create_newsletter( array( 'post_status' => 'draft' ) ) );

		$this->assertSame( '', $draft->post_name );
		$this->assertSame( "newsletter-{$draft->ID}", extrachill_newsletter_campaign_utm_params( $draft )['utm_campaign'] );
	}

	/** @dataProvider urls */
	public function test_only_untagged_network_urls_are_tagged( string $url, string $expected ): void {
		$this->assertSame( $expected, extrachill_newsletter_tag_url( $url, $this->params() ) );
	}

	public static function urls(): array {
		$query     = self::QUERY;
		$untouched = static fn ( string $url ): array => array( $url, $url );
		return array(
			'main site'             => array( 'https://extrachill.com', "https://extrachill.com/?{$query}" ),
			'subdomain path'        => array( 'https://events.extrachill.com/events/x/', "https://events.extrachill.com/events/x/?{$query}" ),
			'existing query'        => array( 'https://shop.extrachill.com/?p=1', "https://shop.extrachill.com/?p=1&{$query}" ),
			'fragment kept last'    => array( 'https://extrachill.com/a/#rsvp', "https://extrachill.com/a/?{$query}#rsvp" ),
			'link pages'            => array( 'https://extrachill.link/band', "https://extrachill.link/band?{$query}" ),
			'external untouched'    => $untouched( 'https://automattic.com/' ),
			'lookalike untouched'   => $untouched( 'https://notextrachill.com/' ),
			'meetup untouched'      => $untouched( 'https://www.meetup.com/wordpress-charleston/' ),
			'mailto untouched'      => $untouched( 'mailto:chubes@extrachill.com' ),
			'hand-tagged untouched' => $untouched( 'https://extrachill.com/?utm_source=ig' ),
		);
	}

	public function test_html_tags_only_network_hrefs(): void {
		$tagged = extrachill_newsletter_tag_email_links( self::HTML, $this->params() );
		$query  = str_replace( '&', '&amp;', self::QUERY );

		$this->assertStringContainsString( "href=\"https://extrachill.com/?{$query}\" style=\"x\"", $tagged );
		$this->assertStringContainsString( 'src="https://extrachill.com/logo.png"', $tagged );
		$this->assertStringContainsString( "href=\"https://shop.extrachill.com/?a=1&amp;b=2&amp;{$query}\"", $tagged );
		$this->assertStringContainsString( 'href="https://automattic.com/"', $tagged );
		$this->assertStringContainsString( "href='https://events.extrachill.com/?{$query}'", $tagged );
		$this->assertStringContainsString( '<unsubscribe>Unsubscribe</unsubscribe>', $tagged );
	}

	public function test_html_tagging_is_idempotent(): void {
		$tagged = extrachill_newsletter_tag_email_links( self::HTML, $this->params() );
		$this->assertSame( $tagged, extrachill_newsletter_tag_email_links( $tagged, $this->params() ) );
	}

	public function test_filter_can_disable_tagging(): void {
		add_filter( 'extrachill_newsletter_campaign_utm_params', '__return_empty_array' );
		$this->assertSame( self::HTML, extrachill_newsletter_tag_email_links( self::HTML, $this->params() ) );
	}

	public function test_prepared_campaign_email_is_tagged(): void {
		$html = prepare_newsletter_email_content( $this->newsletter )['html_template'];

		$this->assertStringContainsString( 'href="https://events.extrachill.com/events/x/?' . str_replace( '&', '&amp;', self::QUERY ) . '"', $html );
		$this->assertStringContainsString( 'href="https://automattic.com/"', $html );
	}
}
