<?php
/**
 * Redirect fires are stored by the real Analytics plugin and read back as conversions.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Abilities\execute_get_redirect_conversion_stats;
use function ExtraChill\SEO\Core\extrachill_seo_add_redirect;
use function ExtraChill\SEO\Core\extrachill_seo_record_redirect_fire;
use function ExtraChill\SEO\Core\extrachill_seo_redirects_create_table;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class RedirectConversionTest extends SeoTestCase {

	private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
	private const VISITOR = '3f2b8c1e-7d4a-4e6b-9a1c-5d8e7f6a4b2c';

	private int $rule_id;

	/** Create both tables before the test transaction starts; MySQL DDL commits. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		extrachill_seo_redirects_create_table();
		extrachill_analytics_events_ensure_ready();
	}

	public function set_up(): void {
		parent::set_up();
		$this->rule_id = (int) extrachill_seo_add_redirect( '/old-story', '/new-story/' );
		$this->assertGreaterThan( 0, $this->rule_id );
		$_COOKIE[ EXTRACHILL_ANALYTICS_VISITOR_COOKIE ] = self::VISITOR;
	}

	public function tear_down(): void {
		unset( $_COOKIE[ EXTRACHILL_ANALYTICS_VISITOR_COOKIE ] );
		parent::tear_down();
	}

	/** Fire the rule as this user agent. */
	private function fire( string $user_agent ): void {
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		extrachill_seo_record_redirect_fire(
			(object) array(
				'id'       => $this->rule_id,
				'from_url' => '/old-story',
				'to_url'   => '/new-story/',
			)
		);
	}

	public function test_browser_fire_is_measured_with_the_visitors_later_pageviews(): void {
		$this->fire( self::BROWSER );
		extrachill_track_analytics_event( EC_ANALYTICS_EVENT_PAGEVIEW, array(), home_url( '/new-story/' ), self::VISITOR );

		$result = execute_get_redirect_conversion_stats( array( 'rule_id' => $this->rule_id ) );

		$this->assertCount( 1, $result['rules'] );
		$rule = $result['rules'][0];
		$this->assertSame( array( $this->rule_id, '/old-story' ), array( $rule['rule_id'], $rule['from_url'] ) );
		$this->assertSame( array( 1, 1, 0, 0 ), array( $rule['measured'], $rule['landed'], $rule['engaged'], $rule['onward'] ) );
	}

	public function test_bot_fire_is_not_recorded(): void {
		$this->fire( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' );

		$this->assertSame( array(), execute_get_redirect_conversion_stats( array( 'rule_id' => $this->rule_id ) )['rules'] );
	}
}
