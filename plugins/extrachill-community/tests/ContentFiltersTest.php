<?php
/**
 * Cached Twitter oEmbed content filter.
 *
 * @package ExtraChillCommunity\Tests
 */

/** Answers oEmbed lookups at the HTTP edge; each case uses its own tweet because the filter memoizes content. */
class ContentFiltersTest extends WP_UnitTestCase {
	/** @var array<int,array{url:string,args:array}> Requests stopped at the HTTP edge. */
	private array $requests = array();

	/** @var array|WP_Error Next oEmbed response. */
	private $response;

	/** @var bool Whether the sandbox left WordPress in its installing state. */
	private bool $installing;

	/** Answer HTTP requests locally and store transients the way a live request does. */
	public function set_up(): void {
		parent::set_up();
		$this->installing = wp_installing( false );
		$this->respond( '{"html":"<blockquote>Tweet!<\/blockquote>"}' );
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return $this->response;
			},
			10,
			3
		);
	}

	/** Return to the sandbox's state. */
	public function tear_down(): void {
		wp_installing( $this->installing );
		parent::tear_down();
	}

	/**
	 * Set the oEmbed response body.
	 *
	 * @param string $body JSON body.
	 */
	private function respond( string $body ): void {
		$this->response = array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Seconds until a tweet's cached lookup expires.
	 *
	 * @param string $url Tweet URL.
	 * @return int
	 */
	private function cache_ttl( string $url ): int {
		return (int) get_option( '_transient_timeout_ec_tweet_oembed_' . md5( $url ) ) - time();
	}

	/** The filter covers posts, topics and replies. */
	public function test_embeds_run_on_every_content_surface(): void {
		foreach ( array( 'the_content', 'bbp_get_topic_content', 'bbp_get_reply_content' ) as $hook ) {
			$this->assertSame( 9, has_filter( $hook, 'embed_tweets' ), $hook );
		}
	}

	/** Content without a tweet is returned as is, without a request. */
	public function test_content_without_a_tweet_is_untouched(): void {
		$content = '<p>Just a normal post about music.</p>';
		$this->assertSame( $content, embed_tweets( $content ) );
		$this->assertSame( array(), $this->requests );
	}

	/** A resolved tweet is embedded, fetched once and cached for 30 days. */
	public function test_successful_lookup_is_embedded_and_cached(): void {
		$url     = 'https://twitter.com/ec/status/123';
		$content = "<p>see {$url}</p>";
		$first   = embed_tweets( $content );

		$this->assertStringContainsString( '<div class="twitter-embed"><blockquote>Tweet!</blockquote></div>', $first );
		$this->assertSame( $first, embed_tweets( $content ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 5, $this->requests[0]['args']['timeout'] );
		$this->assertEqualsWithDelta( 30 * DAY_IN_SECONDS, $this->cache_ttl( $url ), 60 );
	}

	/** Two posts sharing a tweet share one request. */
	public function test_same_tweet_in_two_posts_is_fetched_once(): void {
		embed_tweets( '<p>one https://twitter.com/ec/status/999</p>' );
		$second = embed_tweets( '<p>two https://twitter.com/ec/status/999</p>' );
		$this->assertStringContainsString( 'twitter-embed', $second );
		$this->assertCount( 1, $this->requests );
	}

	/** A failed lookup leaves the link and is remembered for five minutes. */
	public function test_failed_lookup_keeps_the_link_and_is_cached_briefly(): void {
		$url            = 'https://x.com/EC/status/555';
		$this->response = new WP_Error( 'http_request_failed', 'Timed out.' );

		$this->assertStringContainsString( $url, embed_tweets( "<p>{$url}</p>" ) );
		$this->assertSame( '', get_transient( 'ec_tweet_oembed_' . md5( $url ) ) );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, EXTRACHILL_COMMUNITY_TWEET_OEMBED_FAIL_TTL );
		$this->assertEqualsWithDelta( EXTRACHILL_COMMUNITY_TWEET_OEMBED_FAIL_TTL, $this->cache_ttl( $url ), 60 );

		embed_tweets( "<p>again {$url}</p>" );
		$this->assertCount( 1, $this->requests );
	}

	/** A response without embed markup counts as a failure. */
	public function test_malformed_response_keeps_the_link(): void {
		$this->respond( '{"not_html":"nope"}' );
		$this->assertStringContainsString( 'twitter.com/x/status/1', embed_tweets( '<p>see https://twitter.com/x/status/1</p>' ) );
	}
}
