<?php
/**
 * Outbound clicks over the real Analytics classifier and writer.
 *
 * @package ExtraChill\API\Tests
 */

/** The stored outbound row carries the category Analytics assigns to its host. */
class OutboundClickRouteTest extends WP_UnitTestCase {

	/** @var array<string,mixed> */
	private $original_server;

	/** Send a same-origin click. Admissions are counted here; the default store needs an object cache. */
	public function set_up() {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['HTTP_ORIGIN'] = home_url();
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn() => 1 );
	}

	/** Drop the browser origin. */
	public function tear_down() {
		$_SERVER = $this->original_server;
		parent::tear_down();
	}

	/** A click to a ticket seller is stored with the classifier's verdict. */
	public function test_outbound_click_is_stored_with_its_category() {
		$response = extrachill_api_click_handler( $this->click( 'https://www.ticketmaster.com/event/1' ) );

		$this->assertNotWPError( $response );
		$this->assertSame( array( 'recorded' => true ), $response->get_data() );

		$event = extrachill_get_analytics_events( array( 'event_type' => 'outbound_click', 'limit' => 1 ) )[0];
		$this->assertSame( 'www.ticketmaster.com', $event->event_data['dest_host'] );
		$this->assertNotSame( 'other', $event->event_data['category'] );
		$this->assertSame( extrachill_analytics_classify_outbound_host( 'www.ticketmaster.com' ), $event->event_data['category'] );
	}

	/** The network's own domains are never outbound destinations. */
	public function test_network_destination_is_refused() {
		$result = extrachill_api_click_handler( $this->click( 'https://community.extrachill.com/t/topic/' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_outbound_destination', $result->get_error_code() );
	}

	/** Build a same-origin outbound click. */
	private function click( string $destination ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/click' );
		$request->set_header( 'origin', home_url() );
		$request->set_param( 'click_type', 'outbound' );
		$request->set_param( 'source_url', home_url( '/story/' ) );
		$request->set_param( 'destination_url', $destination );
		return $request;
	}
}
