<?php
/**
 * Offer URLs never expose affiliate wrappers.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;

use function ExtraChill\SEO\Schema\ec_seo_compute_offer_url;
use function ExtraChill\SEO\Schema\ec_seo_resolve_offer_url;

use const ExtraChill\SEO\Schema\RESOLUTION_FALLBACK_HELPERS_UNAVAILABLE;
use const ExtraChill\SEO\Schema\RESOLUTION_FALLBACK_UNPARSEABLE;
use const ExtraChill\SEO\Schema\RESOLUTION_PASSTHROUGH;
use const ExtraChill\SEO\Schema\RESOLUTION_VENDOR_URL;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

/**
 * Data Machine Events recognizes and unwraps the wrapper URLs. A neutral wrapper
 * host is registered with it, so no affiliate or vendor names appear here.
 */
final class SchemaEventOfferUrlTest extends SchemaTestCase {

	private const WRAPPER_URL     = 'https://go.affiliate-wrapper.test/c/9999999/264167/4272?u=https%3A%2F%2Fwww.vendor.example%2Fevent%2Fabc123&utm_medium=affiliate';
	private const UNPARSEABLE_URL = 'https://go.affiliate-wrapper.test/c/9999999/264167/4272?utm_medium=affiliate';
	private const VENDOR_URL      = 'https://www.vendor.example/event/abc123';
	private const PERMALINK       = 'https://events.example.com/events/test-event';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'data_machine_events_affiliate_ticket_hosts', static fn( $hosts ) => array_merge( $hosts, array( 'go.affiliate-wrapper.test' ) ) );
	}

	private function make_attrs( string $ticket_url ): array {
		return array(
			'startDate'     => '2026-04-20',
			'price'         => '$15',
			'priceCurrency' => 'USD',
			'ticketUrl'     => $ticket_url,
		);
	}

	// ---- pure resolution step ----

	public function test_affiliate_url_resolves_to_de_affiliated_vendor_url(): void {
		$resolved = ec_seo_compute_offer_url(
			self::WRAPPER_URL,
			self::PERMALINK,
			'data_machine_events_is_affiliate_ticket_url',
			'datamachine_unwrap_affiliate_url'
		);

		$this->assertSame( self::VENDOR_URL, $resolved['url'] );
		$this->assertSame( RESOLUTION_VENDOR_URL, $resolved['resolution'] );
	}

	public function test_unparseable_affiliate_url_resolves_to_permalink(): void {
		// The unwrapper returns its input unchanged when it cannot parse.
		$this->assertSame( self::UNPARSEABLE_URL, datamachine_unwrap_affiliate_url( self::UNPARSEABLE_URL ) );
		$resolved = ec_seo_compute_offer_url(
			self::UNPARSEABLE_URL,
			self::PERMALINK,
			'data_machine_events_is_affiliate_ticket_url',
			'datamachine_unwrap_affiliate_url'
		);

		$this->assertSame( self::PERMALINK, $resolved['url'] );
		$this->assertSame( RESOLUTION_FALLBACK_UNPARSEABLE, $resolved['resolution'] );
	}

	public function test_helpers_absent_resolves_to_permalink(): void {
		$resolved = ec_seo_compute_offer_url( self::WRAPPER_URL, self::PERMALINK, null, null );

		$this->assertSame( self::PERMALINK, $resolved['url'] );
		$this->assertSame( RESOLUTION_FALLBACK_HELPERS_UNAVAILABLE, $resolved['resolution'] );
	}

	public function test_unwrapper_absent_resolves_to_permalink_for_affiliate_url(): void {
		$resolved = ec_seo_compute_offer_url(
			self::WRAPPER_URL,
			self::PERMALINK,
			'data_machine_events_is_affiliate_ticket_url',
			null
		);

		$this->assertSame( self::PERMALINK, $resolved['url'] );
		$this->assertSame( RESOLUTION_FALLBACK_HELPERS_UNAVAILABLE, $resolved['resolution'] );
	}

	public function test_non_affiliate_url_passes_through_unchanged(): void {
		$direct   = 'https://tickets.example.com/buy/1';
		$resolved = ec_seo_compute_offer_url(
			$direct,
			self::PERMALINK,
			'data_machine_events_is_affiliate_ticket_url',
			fn( $url ) => self::fail( 'Unwrapper must not be consulted for non-affiliate URLs' )
		);

		$this->assertSame( $direct, $resolved['url'] );
		$this->assertSame( RESOLUTION_PASSTHROUGH, $resolved['resolution'] );
	}

	public function test_resolution_states_distinguish_fallback_reasons(): void {
		// Both permalink fallbacks emit the same URL, so the state must tell them apart.
		$states = array( RESOLUTION_FALLBACK_UNPARSEABLE, RESOLUTION_FALLBACK_HELPERS_UNAVAILABLE, RESOLUTION_VENDOR_URL, RESOLUTION_PASSTHROUGH );
		$this->assertSame( $states, array_unique( $states ) );
	}

	// ---- production resolver, which finds the helpers by their global names ----

	public function test_resolver_resolves_both_helpers_at_their_global_names(): void {
		$this->assertTrue( function_exists( 'data_machine_events_is_affiliate_ticket_url' ) );
		$this->assertTrue( function_exists( 'datamachine_unwrap_affiliate_url' ) );

		$this->assertSame( self::VENDOR_URL, ec_seo_resolve_offer_url( self::WRAPPER_URL, self::PERMALINK ) );
	}

	public function test_resolver_degrades_to_permalink_for_unparseable_wrapper(): void {
		$this->assertSame( self::PERMALINK, ec_seo_resolve_offer_url( self::UNPARSEABLE_URL, self::PERMALINK ) );
	}

	public function test_resolver_passes_non_affiliate_url_through(): void {
		$direct = 'https://tickets.example.com/buy/1';

		$this->assertSame( $direct, ec_seo_resolve_offer_url( $direct, self::PERMALINK ) );
	}

	// ---- end-to-end through the schema builder ----

	public function test_build_emits_de_affiliated_vendor_url_in_offers(): void {
		$schema = $this->schema( $this->make_attrs( self::WRAPPER_URL ) );

		$this->assertArrayHasKey( 'offers', $schema );
		$this->assertSame( self::VENDOR_URL, $schema['offers']['url'] );

		// The offers node stays intact for Google Event rich results.
		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( '15.00', $schema['offers']['price'] );
		$this->assertSame( 'USD', $schema['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/InStock', $schema['offers']['availability'] );
	}

	public function test_build_emits_permalink_when_affiliate_url_cannot_be_unwrapped(): void {
		$post   = $this->event( $this->make_attrs( self::UNPARSEABLE_URL ) );
		$schema = $this->build( $post );

		$this->assertArrayHasKey( 'offers', $schema );
		$this->assertSame( get_permalink( $post ), $schema['offers']['url'] );
		$this->assertSame( 'Offer', $schema['offers']['@type'] );
		$this->assertSame( '15.00', $schema['offers']['price'] );
	}

	public function test_build_passes_non_affiliate_url_through_unchanged(): void {
		$direct = 'https://tickets.example.com/buy/1';
		$schema = $this->schema( $this->make_attrs( $direct ) );

		$this->assertArrayHasKey( 'offers', $schema );
		$this->assertSame( $direct, $schema['offers']['url'] );
	}
}
