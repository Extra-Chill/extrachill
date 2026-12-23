<?php
/**
 * Virtual agent discovery document coverage.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_maybe_serve_llms_txt;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

/**
 * Calls the responder directly: its parse_request hook exits after serving.
 */
final class LlmsTxtTest extends SeoTestCase {

	/** Serve one request on a site, returning [served, body]. */
	private function request( string $site_key, string $method, string $uri ): array {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = $uri;
		$this->statuses            = array();
		$this->headers             = array();
		return ec_with_blog(
			(int) ec_get_blog_id( $site_key ),
			static function (): array {
				ob_start();
				$served = ec_seo_maybe_serve_llms_txt();
				return array( $served, ob_get_clean() );
			}
		);
	}

	public function test_document_is_served_before_core_resolves_the_request(): void {
		$files = array();
		foreach ( $GLOBALS['wp_filter']['parse_request']->callbacks[0] ?? array() as $callback ) {
			if ( $callback['function'] instanceof \Closure ) {
				$files[] = basename( ( new \ReflectionFunction( $callback['function'] ) )->getFileName() );
			}
		}
		$this->assertContains( 'llms-txt.php', $files );
	}

	public function test_main_and_link_pages_return_plain_text_with_mcp_discovery(): void {
		foreach ( array( 'main' => 'independent music platform', 'link_pages' => 'lets artists share' ) as $site_key => $summary ) {
			list( $served, $body ) = $this->request( $site_key, 'GET', '/llms.txt?source=test' );

			$this->assertTrue( $served );
			$this->assertSame( array( 200 ), $this->statuses );
			$this->assertSame( array( 'Content-Type: text/plain; charset=utf-8' ), $this->headers );
			$name = get_blog_option( (int) ec_get_blog_id( $site_key ), 'blogname' );
			$this->assertStringStartsWith( '# ' . $name . "\n\n> ", $body );
			$this->assertStringContainsString( $summary, $body );
			$this->assertStringContainsString( '## Agents', $body );
			$this->assertStringContainsString( '](https://extrachill.com/mcp/)', $body );
			$this->assertStringContainsString( '](https://auth.extrachill.com/wp-json/extrachill-mcp/v1/mcp)', $body );
			$this->assertStringContainsString( '](https://extrachill.com/.well-known/mcp.json)', $body );
		}
	}

	public function test_head_sends_headers_without_body(): void {
		$this->assertSame( array( true, '' ), $this->request( 'main', 'HEAD', '/llms.txt' ) );
		$this->assertSame( array( 200 ), $this->statuses );
		$this->assertSame( array( 'Content-Type: text/plain; charset=utf-8' ), $this->headers );
	}

	public function test_events_document_explains_both_submission_paths_and_accepts_contributions(): void {
		add_filter( 'extrachill_seo_llms_txt', static fn( $body, $key ) => $body . "\nContribution for {$key}\n", 10, 2 );
		list( $served, $body ) = $this->request( 'events', 'GET', '/llms.txt' );

		$this->assertTrue( $served );
		$this->assertStringContainsString( '](https://events.extrachill.com/submit/)', $body );
		$this->assertStringContainsString( 'Listing a show is free', $body );
		$this->assertStringContainsString( 'venue calendar or artist tour page URL', $body );
		$this->assertStringContainsString( 'single-show form', $body );
		$this->assertStringContainsString( 'appear on the public calendar', $body );
		$this->assertStringEndsWith( "Contribution for events\n", $body );
	}

	/** The artist site stands for every site without a document. */
	public function test_nonmatching_requests_are_left_untouched(): void {
		$requests = array( array( 'artist', 'GET', '/llms.txt' ) );
		foreach ( array( 'main', 'link_pages' ) as $site_key ) {
			foreach ( array( '/', '/robots.txt?file=/llms.txt', '/artist/llms.txt', '/llms.txt/', '/llms.txt.bak' ) as $path ) {
				$requests[] = array( $site_key, 'GET', $path );
			}
			$requests[] = array( $site_key, 'POST', '/llms.txt' );
		}
		foreach ( $requests as $request ) {
			$this->assertSame( array( false, '' ), $this->request( ...$request ), implode( ' ', $request ) );
			$this->assertSame( array(), $this->statuses );
			$this->assertSame( array(), $this->headers );
		}
	}
}
