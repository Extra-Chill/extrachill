<?php
/**
 * Tests for ec_seo_build_event_schema() and supporting helpers.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;
use WP_Error;

use function ExtraChill\SEO\Schema\ec_seo_format_event_datetime;
use function ExtraChill\SEO\Schema\ec_seo_parse_event_price;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class SchemaEventBuildTest extends SchemaTestCase {

	public function test_builds_event_with_minimal_attrs(): void {
		$post   = $this->event( array( 'startDate' => '2026-04-20' ), array( 'post_title' => '2nd Annual 420 Festival' ) );
		$schema = $this->build( $post );

		$this->assertNotNull( $schema );
		$this->assertSame( 'Event', $schema['@type'] );
		$this->assertSame( get_permalink( $post ) . '#event', $schema['@id'] );
		$this->assertSame( '2nd Annual 420 Festival', $schema['name'] );
		$this->assertSame( '2026-04-20', $schema['startDate'] );
		$this->assertSame( 'https://schema.org/EventScheduled', $schema['eventStatus'] );
	}


	public function test_default_event_attendance_mode_is_offline(): void {
		$schema = $this->schema( array( 'startDate' => '2026-04-20' ) );

		$this->assertSame( 'https://schema.org/OfflineEventAttendanceMode', $schema['eventAttendanceMode'] );
	}

	public function test_returns_null_without_start_date(): void {
		$schema = $this->schema( array() );

		$this->assertNull( $schema );
	}

	public function test_handles_price_range_as_aggregate_offer(): void {
		$attrs  = array(
			'startDate'     => '2026-04-20',
			'price'         => '$25-$30',
			'priceCurrency' => 'USD',
		);

		$schema = $this->schema( $attrs );

		$this->assertArrayHasKey( 'offers', $schema );
		$this->assertSame( 'AggregateOffer', $schema['offers']['@type'] );
		$this->assertSame( '25.00', $schema['offers']['lowPrice'] );
		$this->assertSame( '30.00', $schema['offers']['highPrice'] );
		$this->assertSame( 'USD', $schema['offers']['priceCurrency'] );
	}

	public function test_handles_single_price_as_offer(): void {
		$attrs  = array(
			'startDate' => '2026-04-20',
			'price'     => '$15',
		);

		$schema = $this->schema( $attrs );

		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( '15.00', $schema['offers']['price'] );
		$this->assertSame( 'USD', $schema['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/InStock', $schema['offers']['availability'] );
	}

	public function test_offer_includes_ticket_url_and_custom_availability(): void {
		$attrs  = array(
			'startDate'         => '2026-04-20',
			'ticketUrl'         => 'https://tickets.example.com/buy/1',
			'offerAvailability' => 'PreOrder',
		);

		$schema = $this->schema( $attrs );

		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( 'https://tickets.example.com/buy/1', $schema['offers']['url'] );
		$this->assertSame( 'https://schema.org/PreOrder', $schema['offers']['availability'] );
		$this->assertArrayNotHasKey( 'price', $schema['offers'] );
	}

	public function test_omits_offers_when_no_ticket_and_no_price(): void {
		$attrs  = array( 'startDate' => '2026-04-20', 'venue' => 'Some Hall' );

		$schema = $this->schema( $attrs );

		$this->assertArrayNotHasKey( 'offers', $schema );
	}

	public function test_includes_location_postal_address_when_venue_term_has_meta(): void {
		$post = $this->event( array( 'startDate' => '2026-04-20', 'venue' => 'The Cabooze' ) );
		$this->assign( $post, 'venue', array(
			'The Cabooze' => array(
				'_venue_address'  => '917 Cedar Ave',
				'_venue_city'     => 'Minneapolis',
				'_venue_state'    => 'MN',
				'_venue_zip'      => '55454',
				'_venue_country'  => 'US',
				'_venue_timezone' => 'America/Chicago',
			),
		) );

		$schema = $this->build( $post );

		$this->assertSame( 'Place', $schema['location']['@type'] );
		$this->assertSame( 'The Cabooze', $schema['location']['name'] );
		$this->assertSame( 'PostalAddress', $schema['location']['address']['@type'] );
		$this->assertSame( '917 Cedar Ave', $schema['location']['address']['streetAddress'] );
		$this->assertSame( 'Minneapolis', $schema['location']['address']['addressLocality'] );
		$this->assertSame( 'MN', $schema['location']['address']['addressRegion'] );
		$this->assertSame( '55454', $schema['location']['address']['postalCode'] );
		$this->assertSame( 'US', $schema['location']['address']['addressCountry'] );
	}

	public function test_location_falls_back_to_block_address_when_no_venue_term(): void {
		$schema = $this->schema( array(
			'startDate' => '2026-04-20',
			'venue'     => 'Some Hall',
			'address'   => '123 Main St',
		) );

		$this->assertSame( 'Some Hall', $schema['location']['name'] );
		$this->assertSame( '123 Main St', $schema['location']['address']['streetAddress'] );
		$this->assertArrayNotHasKey( 'addressLocality', $schema['location']['address'] );
	}

	public function test_performer_uses_block_attrs(): void {
		$schema = $this->schema( array(
			'startDate'     => '2026-04-20',
			'performer'     => 'Various Artists',
			'performerType' => 'MusicGroup',
		) );

		$this->assertSame( 'MusicGroup', $schema['performer']['@type'] );
		$this->assertSame( 'Various Artists', $schema['performer']['name'] );
	}

	public function test_artist_terms_emit_individual_acts_in_billing_hint_order(): void {
		$title = array( 'post_title' => 'Carolina Reefer, Gator Food, Royal Tide, Tales of an Old Soul' );
		$acts  = array_fill_keys( array( 'Tales of an Old Soul', 'Royal Tide', 'Gator Food', 'Carolina Reefer', 'Unlisted Z', 'Unlisted A' ), array() );
		$attrs = array(
			'startDate'     => '2026-04-20',
			'performer'     => 'Carolina Reefer, Royal Tide, Tales of an Old Soul',
			'performerType' => 'InvalidType',
		);
		$post  = $this->event( $attrs, $title );
		$this->assign( $post, 'artist', $acts );

		$schema = $this->build( $post );
		$this->assertSame(
			array( 'Carolina Reefer', 'Royal Tide', 'Tales of an Old Soul', 'Gator Food', 'Unlisted A', 'Unlisted Z' ),
			array_column( $schema['performer'], 'name' )
		);
		foreach ( $schema['performer'] as $entity ) {
			$this->assertSame( 'MusicGroup', $entity['@type'] );
			$this->assertSame( get_term_link( get_term_by( 'name', $entity['name'], 'artist' ) ), $entity['url'] );
		}
		// WordPress returns terms by name; the order must not depend on that.
		add_filter( 'get_the_terms', 'array_reverse' );
		$this->assertSame( $schema['performer'], $this->build( $post )['performer'] );
		remove_filter( 'get_the_terms', 'array_reverse' );

		unset( $attrs['performer'] );
		$post = $this->event( $attrs, $title );
		$this->assign( $post, 'artist', $acts );
		$this->assertSame(
			array( 'Carolina Reefer', 'Gator Food', 'Royal Tide', 'Tales of an Old Soul', 'Unlisted A', 'Unlisted Z' ),
			array_column( $this->build( $post )['performer'], 'name' )
		);
	}


	public function test_terms_without_legacy_text_use_title_order_and_only_exact_case_insensitive_deduplication(): void {
		$post  = $this->event(
			array(
				'startDate'     => '2026-04-20',
				'performerType' => 'Person',
			),
			array( 'post_title' => 'Shoreline Mafia with Capolow 304 and Capolow' )
		);
		$terms = array();
		foreach ( array( 'Capolow', 'capolow', 'Capolow 304', 'Shoreline Mafia' ) as $index => $name ) {
			$terms[] = self::factory()->term->create(
				array(
					'taxonomy' => 'artist',
					'name'     => $name,
					'slug'     => 'act-' . $index,
				)
			);
		}
		$this->assertCount( 4, wp_set_object_terms( $post->ID, $terms, 'artist' ) );

		$schema = $this->build( $post );
		$this->assertSame( array( 'Shoreline Mafia', 'Capolow', 'Capolow 304' ), array_column( $schema['performer'], 'name' ) );
		$this->assertSame( array( 'Person', 'Person', 'Person' ), array_column( $schema['performer'], '@type' ) );
	}


	public function test_single_artist_term_remains_an_array_when_archive_link_fails(): void {
		$post = $this->event();
		$this->assign( $post, 'artist', array( 'Solo Act' => array() ) );
		add_filter( 'term_link', static fn() => new WP_Error( 'invalid_term' ) );

		$this->assertSame( array( array( '@type' => 'MusicGroup', 'name' => 'Solo Act' ) ), $this->build( $post )['performer'] );
	}


	public function test_legacy_comma_separated_text_is_not_split(): void {
		$schema = $this->schema( array(
			'startDate' => '2026-04-20',
			'performer' => '  First Act, Second Act  ',
			'performerType' => 'InvalidType',
		) );
		$this->assertSame( array( '@type' => 'MusicGroup', 'name' => 'First Act, Second Act' ), $schema['performer'] );
	}

	public function test_performer_omitted_when_empty(): void {
		$schema = $this->schema( array( 'startDate' => '2026-04-20' ) );

		$this->assertArrayNotHasKey( 'performer', $schema );
	}

	public function test_organizer_includes_url(): void {
		$schema = $this->schema( array(
			'startDate'     => '2026-04-20',
			'organizer'     => 'DC Foundation Events',
			'organizerType' => 'Organization',
			'organizerUrl'  => 'https://www.dcfoundationevents.com',
		) );

		$this->assertSame( 'Organization', $schema['organizer']['@type'] );
		$this->assertSame( 'DC Foundation Events', $schema['organizer']['name'] );
		$this->assertSame( 'https://www.dcfoundationevents.com', $schema['organizer']['url'] );
	}

	public function test_falls_back_to_post_excerpt_for_description(): void {
		$schema = $this->schema( array( 'startDate' => '2026-04-20' ), array( 'post_excerpt' => 'A sharp little summary.' ) );

		$this->assertSame( 'A sharp little summary.', $schema['description'] );
	}


	public function test_falls_back_to_trimmed_content_when_no_excerpt(): void {
		$attrs  = array( 'startDate' => '2026-04-20' );
		$schema = $this->schema( $attrs, array( 'post_content' => self::event_block( $attrs ) . str_repeat( 'word ', 80 ), 'post_excerpt' => '' ) );

		$this->assertArrayHasKey( 'description', $schema );
		$this->assertStringStartsWith( 'word word', $schema['description'] );
		$this->assertStringEndsWith( '...', $schema['description'] );
	}


	public function test_start_date_includes_timezone_when_venue_provides_one(): void {
		$post = $this->event( array( 'startDate' => '2026-04-20', 'startTime' => '18:00' ) );
		$this->assign( $post, 'venue', array( 'Hall' => array( '_venue_timezone' => 'America/Chicago' ) ) );

		// 18:00 Chicago in April = UTC-5 (CDT).
		$this->assertSame( '2026-04-20T18:00:00-05:00', $this->build( $post )['startDate'] );
	}


	public function test_end_date_emitted_when_present(): void {
		$schema = $this->schema( array(
			'startDate' => '2026-04-20',
			'startTime' => '13:00',
			'endDate'   => '2026-04-20',
			'endTime'   => '23:00',
		) );

		$this->assertArrayHasKey( 'endDate', $schema );
		$this->assertStringStartsWith( '2026-04-20T23:00:00', $schema['endDate'] );
	}

	// ---- price parser unit checks ----

	public function test_price_parser_handles_free_or_tba(): void {
		$this->assertSame( 'none', ec_seo_parse_event_price( '' )['type'] );
		$this->assertSame( 'none', ec_seo_parse_event_price( 'TBA' )['type'] );
		$this->assertSame( 'none', ec_seo_parse_event_price( 'TBD' )['type'] );
	}

	public function test_price_parser_treats_free_as_zero(): void {
		foreach ( array( 'Free', 'free', 'FREE!', 'Free entry', 'Free admission', 'No cover' ) as $free ) {
			$this->assertSame(
				array( 'type' => 'single', 'price' => '0.00' ),
				ec_seo_parse_event_price( $free ),
				"price {$free}"
			);
		}
		// Free mentioned alongside a real price is not a free event.
		$this->assertSame( '10.00', ec_seo_parse_event_price( '$10, free for members' )['price'] );
	}

	public function test_free_event_offer_publishes_price_zero(): void {
		$schema = $this->schema(
			array( 'startDate' => '2026-10-21', 'price' => 'Free', 'ticketUrl' => 'https://www.example.com/rsvp' )
		);

		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( '0.00', $schema['offers']['price'] );
		$this->assertSame( 'USD', $schema['offers']['priceCurrency'] );
	}

	public function test_price_parser_handles_em_dash_range(): void {
		$parsed = ec_seo_parse_event_price( '$25 – $30' );
		$this->assertSame( 'range', $parsed['type'] );
		$this->assertSame( '25.00', $parsed['low'] );
		$this->assertSame( '30.00', $parsed['high'] );
	}

	public function test_price_parser_collapses_equal_bounds_to_single(): void {
		$parsed = ec_seo_parse_event_price( '$25-$25' );
		$this->assertSame( 'single', $parsed['type'] );
		$this->assertSame( '25.00', $parsed['price'] );
	}

	public function test_datetime_formatter_omits_time_when_absent(): void {
		$this->assertSame( '2026-04-20', ec_seo_format_event_datetime( '2026-04-20', '', '' ) );
	}
}
