<?php
/**
 * Tests for the public and non-public robots.txt rules.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;

final class RobotsTxtTest extends TestCase {

	private const BLOCKED_CRAWLERS_FILTER      = 'extrachill_seo_robots_blocked_crawlers';
	private const EXTRA_DISALLOW_PATHS_FILTER = 'extrachill_seo_robots_extra_disallow_paths';
	private const PUBLIC_ROBOTS               = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";

	private array $saved_filters;

	protected function setUp(): void {
		$this->saved_filters = $GLOBALS['ec_seo_test_filters'];
		unset( $GLOBALS['ec_seo_test_filters'][ self::BLOCKED_CRAWLERS_FILTER ], $GLOBALS['ec_seo_test_filters'][ self::EXTRA_DISALLOW_PATHS_FILTER ] );
	}

	protected function tearDown(): void {
		$GLOBALS['ec_seo_test_filters'] = $this->saved_filters;
	}

	public function test_public_output_keeps_existing_rules_without_crawler_blocks(): void {
		$this->assertSame(
			self::PUBLIC_ROBOTS . "\n# Block junk query parameter URLs\n"
			. "User-agent: *\n"
			. "Disallow: /*?replytocom=\n"
			. "Disallow: /*?s=\n"
			. "Disallow: /wp-json/\n"
			. "Disallow: /wp-login.php\n"
			. "Disallow: /login\n"
			. "Disallow: /*?ec_events_intent_request=\n"
			. "Disallow: /*?p=\n"
			. "Disallow: /events/*/feed\n"
			. "\n# Allow assets\n"
			. "Allow: /wp-content/uploads/\n"
			. "Allow: /wp-content/themes/\n"
			. "Allow: /wp-content/plugins/\n",
			apply_filters( 'robots_txt', self::PUBLIC_ROBOTS, '1' )
		);
	}

	public function test_filter_can_block_a_crawler_on_public_sites(): void {
		add_filter(
			self::BLOCKED_CRAWLERS_FILTER,
			static function ( array $blocked_crawlers ): array {
				self::assertSame( array(), $blocked_crawlers );
				$blocked_crawlers[] = 'GPTBot';
				return $blocked_crawlers;
			}
		);

		$this->assertStringContainsString(
			"User-agent: GPTBot\nDisallow: /\n\n# Block junk query parameter URLs\nUser-agent: *\n",
			apply_filters( 'robots_txt', self::PUBLIC_ROBOTS, '1' )
		);
	}

	public function test_extra_disallow_paths_are_added_to_the_wildcard_group(): void {
		add_filter(
			self::EXTRA_DISALLOW_PATHS_FILTER,
			static function ( array $paths ): array {
				self::assertSame( array(), $paths );
				return array( '/example-private/', '/*?example=' );
			}
		);

		$this->assertStringContainsString(
			"# Block junk query parameter URLs\nUser-agent: *\nDisallow: /*?replytocom=\nDisallow: /*?s=\nDisallow: /wp-json/\nDisallow: /wp-login.php\nDisallow: /login\nDisallow: /*?ec_events_intent_request=\nDisallow: /*?p=\nDisallow: /events/*/feed\nDisallow: /example-private/\nDisallow: /*?example=\n\n# Allow assets\n",
			apply_filters( 'robots_txt', self::PUBLIC_ROBOTS, '1' )
		);
	}

	public function test_non_public_output_is_unchanged_without_consulting_config(): void {
		foreach ( array( self::BLOCKED_CRAWLERS_FILTER, self::EXTRA_DISALLOW_PATHS_FILTER ) as $hook ) {
			add_filter(
				$hook,
				static function () use ( $hook ): void {
					self::fail( "Non-public sites should bypass {$hook}." );
				}
			);
		}

		$output = "User-agent: *\nDisallow: /\n";
		$this->assertSame( $output, apply_filters( 'robots_txt', $output, '0' ) );
	}
}
