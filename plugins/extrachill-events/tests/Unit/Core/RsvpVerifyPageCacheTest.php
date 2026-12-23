<?php
/**
 * RSVP verify page: page-cache exemption (#883) and template routing (#2400).
 *
 * extrachill-cache stores anonymous 200 GET responses keyed by full URL,
 * query string included, for a day. What /rsvp-verify/?code=XYZ shows depends
 * on who is viewing and on the code, so without an opt-out the first
 * signed-out visit would be served to every later visitor of that URL. These
 * tests pin that answering the route defines DONOTCACHEPAGE, the constant
 * extrachill-cache checks before storing a response.
 *
 * The no-cache headers themselves are not asserted: PHPUnit has already sent
 * output, and nocache_headers() does nothing once headers are sent.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

final class RsvpVerifyPageCacheTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Open the verify route as the front end does. */
	private function visit_verify_page(): void {
		add_filter( 'query_vars', static fn( array $vars ) => array_merge( $vars, array( 'ec_rsvp_verify' ) ) );
		$this->go_to( home_url( '/?ec_rsvp_verify=1&code=XYZ' ) );
	}

	public function test_answering_uncached_defines_donotcachepage_and_responds_200(): void {
		$codes = array();
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$codes ) {
				$codes[] = $code;
				return $header;
			},
			10,
			2
		);

		$this->visit_verify_page();

		$this->assertTrue(
			defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE,
			'DONOTCACHEPAGE must be defined and truthy: extrachill-cache checks it before storing a response.'
		);
		$this->assertSame( array( 200 ), $codes, 'The verify route must respond 200, not the 404 it would otherwise preempt to.' );
		$this->assertFalse( is_404() );
	}

	public function test_calling_it_twice_does_not_redefine_the_constant(): void {
		// define() warns on an already-defined constant without the source's own
		// guard. A real request only calls this once, but a persistent test or
		// CLI process must not trip over it.
		extrachill_events_rsvp_verify_answer_uncached();
		$result = extrachill_events_rsvp_verify_answer_uncached();

		$this->assertTrue( $result );
	}

	/**
	 * Pass QR codes open /rsvp-verify/. The route is flagged is_page, so the
	 * theme router applies extrachill_template_page; hooking only the archive
	 * filter rendered a blog post instead of the pass (#2400).
	 */
	public function test_verify_template_hooks_the_page_filter_the_router_applies(): void {
		$this->visit_verify_page();
		$this->assertTrue( is_page() );
		foreach ( array( 'extrachill_template_page', 'extrachill_template_archive' ) as $hook ) {
			$this->assertStringEndsWith( '/inc/templates/rsvp-verify.php', apply_filters( $hook, 'fallback.php' ) );
		}

		$this->go_to( home_url( '/' ) );
		$this->assertStringEndsNotWith( '/inc/templates/rsvp-verify.php', apply_filters( 'extrachill_template_page', 'fallback.php' ) );
	}
}
