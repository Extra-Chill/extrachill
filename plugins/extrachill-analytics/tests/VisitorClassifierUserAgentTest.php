<?php
/**
 * User-agent policy for analytics requests and pageview beacons.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

final class VisitorClassifierUserAgentTest extends Extrachill_Analytics_TestCase {

	/**
	 * @dataProvider bot_user_agents
	 */
	public function test_bot_ua_is_classified_and_pageview_is_not_recorded( string $user_agent ): void {
		$this->assertSame( 'bot', extrachill_analytics_classify_user_agent( $user_agent ) );

		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		$this->assertSame( array( 'recorded' => false ), extrachill_analytics_ability_track_page_view( array() ) );
	}

	public static function bot_user_agents(): array {
		return array(
			'Meta web indexer'             => array( 'meta-webindexer/1.1' ),
			'Meta external agent'          => array( 'meta-externalagent/1.1' ),
			'Facebook link preview'        => array( 'facebookexternalhit/1.1' ),
			'Facebook catalog'             => array( 'facebookcatalog/1.0' ),
			'Chrome above ceiling'         => array( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/163.0.0.0 Safari/537.36' ),
			'Chromium above ceiling'       => array( 'Chromium/163.0.0.0' ),
			'Edge above its Chrome token'  => array( 'Chrome/159.0.0.0 Safari/537.36 Edg/163.0.0.0' ),
		);
	}

	/**
	 * @dataProvider browser_user_agents
	 */
	public function test_plausible_ua_can_be_human( string $user_agent ): void {
		$verdict = extrachill_analytics_classify_request(
			array(
				'user_agent'         => $user_agent,
				'has_visitor_cookie' => true,
				'request_origin'     => 'web',
				'is_authenticated'   => false,
				'is_browser_fetch'   => false,
			)
		);

		$this->assertSame( 'browser', $verdict['signals']['ua_class'] );
		$this->assertTrue( $verdict['is_human'] );
	}

	public static function browser_user_agents(): array {
		return array(
			'recent Chrome'        => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/149.0.0.0 Safari/537.36' ),
			'reduced Linux Chrome' => array( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36' ),
			'at the ceiling'       => array( 'Chrome/162.0.0.0' ),
		);
	}

	public function test_chromium_ceiling_is_filterable(): void {
		$raise_ceiling = static function ( $ceiling ) {
			return $ceiling + 1;
		};

		add_filter( 'extrachill_analytics_chromium_major_ceiling', $raise_ceiling );
		try {
			$this->assertSame( 'browser', extrachill_analytics_classify_user_agent( 'Chrome/163.0.0.0' ) );
		} finally {
			remove_filter( 'extrachill_analytics_chromium_major_ceiling', $raise_ceiling );
		}
	}
}
