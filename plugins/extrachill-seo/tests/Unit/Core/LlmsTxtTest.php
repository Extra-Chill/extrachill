<?php
/**
 * Virtual agent discovery document coverage.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Core {
	// Capture the actual response calls from the emitter without sending CLI headers.
	function status_header( int $status ): void {
		$GLOBALS['ec_seo_llms_test_status'] = $status;
	}

	// Matches core's signature: other files in this namespace call header( $h, true ).
	function header( string $header, bool $replace = true, int $response_code = 0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$GLOBALS['ec_seo_llms_test_headers'][] = $header;
	}

	function wp_unslash( string $value ): string {
		return stripslashes( $value );
	}
}

namespace ExtraChill\SEO\Tests\Unit\Core {
	use PHPUnit\Framework\TestCase;

	use function ExtraChill\SEO\Core\ec_seo_maybe_serve_llms_txt;

	require_once dirname( __DIR__, 3 ) . '/inc/core/llms-txt.php';

	final class LlmsTxtTest extends TestCase {
		private array $saved_server;
		private ?int $saved_blog;

		protected function setUp(): void {
			$this->saved_server = $_SERVER;
			$this->saved_blog   = $GLOBALS['ec_seo_test_blog_id'] ?? null;
		}

		protected function tearDown(): void {
			$_SERVER = $this->saved_server;
			if ( null === $this->saved_blog ) {
				unset( $GLOBALS['ec_seo_test_blog_id'] );
			} else {
				$GLOBALS['ec_seo_test_blog_id'] = $this->saved_blog;
			}
			unset( $GLOBALS['ec_seo_llms_test_status'], $GLOBALS['ec_seo_llms_test_headers'], $GLOBALS['ec_seo_test_filters']['extrachill_seo_llms_txt'] );
		}

		public function test_main_and_link_pages_return_plain_text_with_mcp_discovery(): void {
			$_SERVER['REQUEST_URI']    = '/llms.txt?source=test';
			$_SERVER['REQUEST_METHOD'] = 'GET';
			foreach ( array( 'main' => 'independent music platform', 'link_pages' => 'lets artists share' ) as $site_key => $summary ) {
				$GLOBALS['ec_seo_test_blog_id']      = ec_get_blog_id( $site_key );
				$GLOBALS['ec_seo_llms_test_headers'] = array();
				unset( $GLOBALS['ec_seo_llms_test_status'] );
				ob_start();
				$served = ec_seo_maybe_serve_llms_txt();
				$body   = ob_get_clean();

				$this->assertTrue( $served );
				$this->assertSame( 200, $GLOBALS['ec_seo_llms_test_status'] );
				$this->assertSame( array( 'Content-Type: text/plain; charset=utf-8' ), $GLOBALS['ec_seo_llms_test_headers'] );
				$this->assertStringStartsWith( '# ' . get_bloginfo( 'name' ) . "\n\n> ", $body );
				$this->assertStringContainsString( $summary, $body );
				$this->assertStringContainsString( '## Agents', $body );
				$this->assertStringContainsString( '](https://extrachill.com/mcp/)', $body );
				$this->assertStringContainsString( '](https://auth.extrachill.com/wp-json/extrachill-mcp/v1/mcp)', $body );
				$this->assertStringContainsString( '](https://extrachill.com/.well-known/mcp.json)', $body );
			}
		}

		public function test_head_sends_headers_without_body(): void {
			$GLOBALS['ec_seo_test_blog_id'] = ec_get_blog_id( 'main' );
			$_SERVER['REQUEST_URI']         = '/llms.txt';
			$_SERVER['REQUEST_METHOD']      = 'HEAD';
			$this->expectOutputString( '' );
			$this->assertTrue( ec_seo_maybe_serve_llms_txt() );
			$this->assertSame( 200, $GLOBALS['ec_seo_llms_test_status'] );
			$this->assertSame( array( 'Content-Type: text/plain; charset=utf-8' ), $GLOBALS['ec_seo_llms_test_headers'] );
		}

		public function test_events_document_explains_both_submission_paths_and_accepts_contributions(): void {
			add_filter( 'extrachill_seo_llms_txt', static fn( $body, $key ) => $body . "\nContribution for {$key}\n", 10, 2 );
			$GLOBALS['ec_seo_test_blog_id'] = ec_get_blog_id( 'events' );
			$_SERVER['REQUEST_URI']         = '/llms.txt';
			$_SERVER['REQUEST_METHOD']      = 'GET';
			ob_start();
			$served = ec_seo_maybe_serve_llms_txt();
			$body   = ob_get_clean();

			$this->assertTrue( $served );
			$this->assertStringContainsString( '](https://events.extrachill.com/submit/)', $body );
			$this->assertStringContainsString( 'Listing a show is free', $body );
			$this->assertStringContainsString( 'venue calendar or artist tour page URL', $body );
			$this->assertStringContainsString( 'single-show form', $body );
			$this->assertStringContainsString( 'appear on the public calendar', $body );
			$this->assertStringEndsWith( "Contribution for events\n", $body );
		}

		public function test_nonmatching_requests_are_left_untouched(): void {
			$this->expectOutputString( '' );
			foreach ( array( 'main', 'link_pages' ) as $site_key ) {
				$GLOBALS['ec_seo_test_blog_id'] = ec_get_blog_id( $site_key );
				$_SERVER['REQUEST_METHOD']      = 'GET';
				foreach ( array( '/', '/robots.txt?file=/llms.txt', '/artist/llms.txt', '/llms.txt/', '/llms.txt.bak' ) as $path ) {
					$_SERVER['REQUEST_URI'] = $path;
					$this->assertFalse( ec_seo_maybe_serve_llms_txt(), $path );
				}

				$_SERVER['REQUEST_URI']    = '/llms.txt';
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$this->assertFalse( ec_seo_maybe_serve_llms_txt() );
			}

			$GLOBALS['ec_seo_test_blog_id'] = ec_get_blog_id( 'auth' );
			$_SERVER['REQUEST_METHOD']      = 'GET';
			$this->assertFalse( ec_seo_maybe_serve_llms_txt() );

			$this->assertArrayNotHasKey( 'ec_seo_llms_test_status', $GLOBALS );
			$this->assertArrayNotHasKey( 'ec_seo_llms_test_headers', $GLOBALS );
		}
	}
}
