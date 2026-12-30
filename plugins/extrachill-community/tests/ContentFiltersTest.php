<?php
/**
 * Cached Twitter and forum video oEmbed content filters.
 *
 * @package ExtraChillCommunity\Tests
 */

/** Answers oEmbed lookups at the HTTP edge. */
class ContentFiltersTest extends WP_UnitTestCase {
	/** @var array<int,array{url:string,args:array}> Requests stopped at the HTTP edge. */
	private array $requests = array();

	/** @var array|WP_Error|Closure Next oEmbed response or response factory. */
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
				return is_callable( $this->response ) ? ( $this->response )( $url ) : $this->response;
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
		$this->response = $this->http_response( $body );
	}

	/** Build a successful mock HTTP response. */
	private function http_response( string $body ): array {
		return array(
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

	/** Use core oEmbed end to end, with synthetic player HTML instead of provider requests. */
	private function mock_video_players(): void {
		update_option( '_bbp_use_autoembed', true );
		$this->response = function ( string $endpoint ): array {
			wp_parse_str( wp_parse_url( $endpoint, PHP_URL_QUERY ), $args );
			$url = $args['url'];
			$key = extrachill_community_video_key( $url );
			$this->assertNotNull( $key );
			list( $provider, $id ) = explode( ':', $key );
			$src = 'youtube' === $provider ? 'https://www.youtube.com/embed/' . $id : 'https://player.vimeo.com/video/' . $id;
			return $this->http_response(
				wp_json_encode(
					array(
						'type' => 'video',
						'html' => '<iframe src="' . $src . '" width="560" height="315"></iframe>',
					)
				)
			);
		};
	}

	/** Create a forum post and use the public bbPress content getter. */
	private function forum_post( string $type, string $content ): int {
		return self::factory()->post->create( array( 'post_type' => $type, 'post_content' => $content ) );
	}

	/** Replace a URL-only link at display time and cache against the actual topic ID. */
	public function test_standalone_topic_video_uses_core_per_post_cache(): void {
		$this->mock_video_players();
		$url     = 'https://youtu.be/A1b2C3d4E5F';
		$content = '<p><a href="' . $url . '">' . $url . '</a></p>';
		$id      = $this->forum_post( bbp_get_topic_post_type(), $content );
		$other   = $this->forum_post( bbp_get_topic_post_type(), 'Another topic' );
		// The global post may be a different topic, or the page containing a forum shortcode.
		$GLOBALS['post'] = get_post( $other );

		$result = bbp_get_topic_content( $id );
		$this->assertStringContainsString( '<iframe', $result );
		$this->assertStringNotContainsString( '<a ', $result );
		$this->assertSame( $content, get_post_field( 'post_content', $id, 'raw' ) );
		$key = '_oembed_' . md5( $url . serialize( wp_embed_defaults( $url ) ) );
		$this->assertStringContainsString( '<iframe', get_post_meta( $id, $key, true ) );
		$this->assertSame( '', get_post_meta( $other, $key, true ) );
		$this->assertSame( $result, bbp_get_topic_content( $id ) );
		$this->assertCount( 1, $this->requests );
	}

	/** Preserve linked and previously bare URLs inside a sentence. */
	public function test_inline_reply_players_follow_the_paragraph(): void {
		$this->mock_video_players();
		$url     = 'https://www.youtube.com/watch?v=A1b2C3d4E5F&amp;t=20';
		$content = '<p>Try <a href="' . $url . '">' . $url . '</a> or https://vimeo.com/12345678 for more.</p><p>Thanks!</p>';
		$id      = $this->forum_post( bbp_get_reply_post_type(), $content );
		$result  = bbp_get_reply_content( $id );

		$this->assertMatchesRegularExpression( '~<p>Try <a [^>]*>' . preg_quote( wp_specialchars_decode( $url ), '~' ) . '</a> or <a [^>]*>https://vimeo\.com/12345678</a> for more\.</p>\s*<iframe~', wp_specialchars_decode( $result ) );
		$this->assertMatchesRegularExpression( '~</iframe>\s*<p>Thanks!</p>~', $result );
		$this->assertSame( 2, substr_count( $result, '<iframe' ) );
	}

	/** Treat links after a BR as standalone; deduplicate provider URL variants. */
	public function test_break_separated_links_and_duplicates(): void {
		$this->mock_video_players();
		$url       = 'https://youtube.com/shorts/A1b2C3d4E5F';
		$vimeo     = 'https://vimeo.com/12345678';
		$duplicate = 'https://youtu.be/A1b2C3d4E5F?t=10';
		$content   = '<p>Two videos:<br><a href="' . $url . '">' . $url . '</a><br /><a href="' . $vimeo . '">' . $vimeo . '</a></p><p><a href="' . $duplicate . '">' . $duplicate . '</a></p>';
		$id        = $this->forum_post( bbp_get_topic_post_type(), $content );
		$result    = bbp_get_topic_content( $id );

		$this->assertMatchesRegularExpression( '~Two videos:<br[^>]*>\s*<iframe[^>]*youtube[^>]*></iframe>\s*<br[^>]*>\s*<iframe[^>]*vimeo~', $result );
		$this->assertStringContainsString( '>' . $duplicate . '</a>', $result );
		$this->assertCount( 2, $this->requests );
	}

	/** A later embed block prevents the earlier shared link from creating another player. */
	public function test_rendered_embed_block_is_not_duplicated(): void {
		$this->mock_video_players();
		$url     = 'https://youtu.be/A1b2C3d4E5F';
		$content = '<!-- wp:paragraph --><p><a href="' . $url . '">' . $url . '</a></p><!-- /wp:paragraph -->';
		$content .= "\n<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=A1b2C3d4E5F\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n";
		$content .= "<figure class=\"wp-block-embed is-type-video\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=A1b2C3d4E5F\n</div></figure>\n<!-- /wp:embed -->";
		$id       = $this->forum_post( bbp_get_reply_post_type(), $content );
		// Mirror the Blocks Everywhere display stage without needing its editor runtime.
		add_filter( 'bbp_get_reply_content', static fn ( $html ) => $GLOBALS['wp_embed']->autoembed( do_blocks( $html ) ), 8 );
		$result = bbp_get_reply_content( $id );

		$this->assertSame( 1, substr_count( $result, '<iframe' ) );
		$this->assertStringContainsString( '>' . $url . '</a>', $result );
		$this->assertCount( 1, $this->requests );
	}

	/** Keep custom labels, non-video URLs, quotes and code unchanged. */
	public function test_excluded_links_are_untouched(): void {
		$this->mock_video_players();
		$id      = $this->forum_post( bbp_get_reply_post_type(), '' );
		$url     = 'https://youtu.be/A1b2C3d4E5F';
		$channel = 'https://www.youtube.com/channel/UC01234567890';
		$profile = 'https://vimeo.com/someartist';
		$link    = '<a href="' . $url . '">' . $url . '</a>';
		$content = '<p><a href="' . $url . '">Watch this</a> <a href="' . $channel . '">' . $channel . '</a> <a href="' . $profile . '">' . $profile . '</a></p>';
		$content .= '<blockquote><p>' . $link . '</p></blockquote><pre>' . $link . '</pre><p><code>' . $link . '</code></p>';

		$this->assertSame( $content, extrachill_community_embed_shared_videos( $content, $id ) );
		$this->assertCount( 0, $this->requests );
	}

	/** A non-player response never replaces even a standalone URL link. */
	public function test_video_oembed_failure_leaves_content_unchanged(): void {
		update_option( '_bbp_use_autoembed', true );
		$this->respond( '{"type":"link","title":"No video"}' );
		$url     = 'https://vimeo.com/12345678';
		$content = '<p class="video"><a href="' . $url . '">' . $url . '</a></p>';
		$id      = $this->forum_post( bbp_get_topic_post_type(), $content );

		$this->assertSame( $content, extrachill_community_embed_shared_videos( $content, $id ) );
		$this->assertCount( 1, $this->requests );
	}

	/** Bound cold-cache work to three distinct new videos per post. */
	public function test_video_lookup_cap(): void {
		$this->mock_video_players();
		$content = '';
		foreach ( range( 10001, 10004 ) as $number ) {
			$url      = 'https://vimeo.com/' . $number;
			$content .= '<p><a href="' . $url . '">' . $url . '</a></p>';
		}
		$id     = $this->forum_post( bbp_get_topic_post_type(), $content );
		$result = bbp_get_topic_content( $id );

		$this->assertSame( 3, substr_count( $result, '<iframe' ) );
		$this->assertStringContainsString( '>https://vimeo.com/10004</a>', $result );
		$this->assertCount( 3, $this->requests );
	}

	/** A response without embed markup counts as a failure. */
	public function test_malformed_response_keeps_the_link(): void {
		$this->respond( '{"not_html":"nope"}' );
		$this->assertStringContainsString( 'twitter.com/x/status/1', embed_tweets( '<p>see https://twitter.com/x/status/1</p>' ) );
	}
}
