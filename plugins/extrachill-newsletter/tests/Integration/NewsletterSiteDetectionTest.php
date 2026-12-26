<?php
/**
 * Newsletter site detection and the code that depends on it.
 *
 * `is_newsletter_site()` has fataled in production as an undefined function, so
 * its callers run here on the newsletter site and on another site.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class NewsletterSiteDetectionTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures;

	public function test_only_the_newsletter_site_is_detected(): void {
		$this->assertFalse( is_newsletter_site() );
		$this->assertTrue( $this->on_site( 'newsletter', 'is_newsletter_site' ) );
		$this->assertFalse( $this->on_site( 'events', 'is_newsletter_site' ) );
		$this->assertFalse( $this->on_site( 'community', 'is_newsletter_site' ) );
	}

	public function test_post_type_is_registered_on_the_newsletter_site_only(): void {
		$this->assertNotFalse( has_action( 'init', 'create_newsletter_post_type' ) );

		create_newsletter_post_type();
		$this->assertFalse( post_type_exists( 'newsletter' ) );

		$this->enter_newsletter_site();
		$this->assertTrue( post_type_exists( 'newsletter' ) );
	}

	public function test_delegated_campaign_route_is_registered_on_the_newsletter_site_only(): void {
		$this->assertArrayNotHasKey( EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE, $this->fresh_routes() );

		$routes = $this->on_site( 'newsletter', fn (): array => $this->fresh_routes() );
		$this->assertArrayHasKey( EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE, $routes );
		$this->assertCount( 1, $routes[ EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE ] );
		$this->assertSame( array( 'POST' => true ), $routes[ EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE ][0]['methods'] );
	}

	/** Routes that a new request to the current site would register. */
	private function fresh_routes(): array {
		$server                    = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes();
		$GLOBALS['wp_rest_server'] = $server;
		return $routes;
	}
}
