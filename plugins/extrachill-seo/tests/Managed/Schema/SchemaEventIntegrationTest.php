<?php
/**
 * End-to-end Event schema for real 420 Festival post content.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;

use function ExtraChill\SEO\Schema\ec_seo_extract_event_details_block;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class SchemaEventIntegrationTest extends SchemaTestCase {

	public function test_real_420_festival_post_emits_valid_schema(): void {
		$content = file_get_contents( dirname( __DIR__, 2 ) . '/Fixtures/event-420-festival-content.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$this->assertNotFalse( $content, 'Fixture file must exist.' );
		$post = $this->event(
			array(),
			array(
				'post_title'   => '2nd Annual 420 Festival at The Cabooze',
				'post_content' => $content,
				'post_excerpt' => 'The Cabooze hosts its 2nd Annual 420 Festival.',
			)
		);

		$attrs = ec_seo_extract_event_details_block( $post->post_content );
		$this->assertSame( '2026-04-20', $attrs['startDate'] );
		$this->assertSame( '18:00', $attrs['startTime'] );
		$this->assertSame( '2026-04-20', $attrs['endDate'] );
		$this->assertSame( 'The Cabooze', $attrs['venue'] );
		$this->assertSame( '913 Cedar Ave', $attrs['address'] );
		$this->assertSame( 'EventScheduled', $attrs['eventStatus'] );
		$this->assertSame( 'PreOrder', $attrs['offerAvailability'] );
		$this->assertStringContainsString( 'etix.com', $attrs['ticketUrl'] );

		$this->assign(
			$post,
			'venue',
			array(
				'The Cabooze' => array(
					'_venue_address'  => '913 Cedar Ave',
					'_venue_city'     => 'Minneapolis',
					'_venue_state'    => 'MN',
					'_venue_zip'      => '55454',
					'_venue_country'  => 'US',
					'_venue_timezone' => 'America/Chicago',
				),
			)
		);
		$this->assign( $post, 'event_type', array( 'Concert' => array( '_schema_type' => 'MusicEvent' ) ) );

		$schema = $this->build( $post );

		$this->assertNotNull( $schema );
		$this->assertSame( 'MusicEvent', $schema['@type'] );
		$this->assertSame( get_permalink( $post ) . '#event', $schema['@id'] );
		$this->assertSame( '2nd Annual 420 Festival at The Cabooze', $schema['name'] );
		$this->assertSame( '2026-04-20T18:00:00-05:00', $schema['startDate'] );
		$this->assertSame( 'https://schema.org/EventScheduled', $schema['eventStatus'] );
		$this->assertSame( 'https://schema.org/OfflineEventAttendanceMode', $schema['eventAttendanceMode'] );

		$this->assertSame( 'Place', $schema['location']['@type'] );
		$this->assertSame( 'The Cabooze', $schema['location']['name'] );
		$this->assertSame( 'PostalAddress', $schema['location']['address']['@type'] );
		$this->assertSame( '913 Cedar Ave', $schema['location']['address']['streetAddress'] );
		$this->assertSame( 'Minneapolis', $schema['location']['address']['addressLocality'] );

		// The fixture has a ticketUrl and PreOrder availability, but no numeric price.
		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( 'https://schema.org/PreOrder', $schema['offers']['availability'] );
		$this->assertSame( 'USD', $schema['offers']['priceCurrency'] );
		$this->assertStringContainsString( 'etix.com', $schema['offers']['url'] );
		$this->assertArrayNotHasKey( 'price', $schema['offers'] );

		$this->assertSame( 'The Cabooze hosts its 2nd Annual 420 Festival.', $schema['description'] );

		$json = wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->assertIsString( $json );
		$this->assertJson( $json );
		$this->assertStringContainsString( '"@type":"MusicEvent"', $json );
	}
}
