<?php
/**
 * WordPress integration tests for search result hydration.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

class HydrateSearchResultTest extends WP_UnitTestCase {

	/**
	 * Site details shaped like get_blog_details(); the suite runs single-site.
	 *
	 * @return object
	 */
	private function site_details() {
		return (object) array(
			'blogname' => 'Extra Chill',
			'siteurl'  => home_url(),
		);
	}

	public function test_hydrates_title_permalink_and_content_without_global_post() {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Phish at the Gorge',
				'post_content' => 'A long night of improvisation under the stars.',
				'post_excerpt' => '',
				'post_status'  => 'publish',
			)
		);

		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reproduces a loop with no global post.

		$post = get_post( $post_id );
		setup_postdata( $post );
		$result = extrachill_hydrate_search_result( $post, get_current_blog_id(), $this->site_details() );
		wp_reset_postdata();

		$this->assertSame( 'Phish at the Gorge', $result['post_title'] );
		$this->assertSame( get_permalink( $post_id ), $result['permalink'] );
		$this->assertNotEmpty( $result['permalink'] );
		$this->assertStringContainsString( 'improvisation', $result['post_content'] );
		$this->assertStringContainsString( 'improvisation', $result['post_excerpt'] );
	}

	/**
	 * Page one omits pagination; page five matches the native bbPress URL.
	 */
	public function test_reply_links_match_bbpress_pagination() {
		global $wp_rewrite;

		$this->set_permalink_structure( '/blog/%postname%/' );
		update_option( '_bbp_topic_slug', 't' );
		update_option( '_bbp_include_root', false );
		update_option( '_bbp_allow_threaded_replies', false );
		update_option( '_bbp_replies_per_page', 10 );
		update_option( '_bbp_show_lead_topic', false );

		$original_permastructs = $wp_rewrite->extra_permastructs;
		if ( function_exists( 'bbp_get_reply_url' ) ) {
			// bbPress registers its permastruct at init, before these test options.
			$wp_rewrite->add_permastruct( 'topic', 't/%topic%', array( 'with_front' => false ) );
		}

		try {
			$topic = self::factory()->post->create_and_get(
				array(
					'post_type'  => 'topic',
					'post_title' => 'Developer Log',
					'post_name'  => 'developer-log',
				)
			);
			$paths = array(
				9  => 't/developer-log/',
				40 => 't/developer-log/page/5/',
			);
			foreach ( $paths as $position => $path ) {
				$reply    = $this->create_reply( $topic->ID, $position );
				$result   = extrachill_hydrate_search_result( $reply, get_current_blog_id(), $this->site_details() );
				$expected = home_url( $path ) . '#post-' . $reply->ID;

				$this->assertSame( 'Re: Developer Log', $result['post_title'] );
				$this->assertSame( $expected, $result['permalink'] );
				$this->assertSame( $result['permalink'], extrachill_get_search_reply_url_fallback( $reply, $topic ) );
			}

			if ( function_exists( 'bbp_get_reply_url' ) ) {
				$filter = static function ( $url ) {
					return str_replace( '#post-', '?native=1#post-', $url );
				};
				add_filter( 'bbp_get_reply_url', $filter );
				try {
					$result = extrachill_hydrate_search_result( $reply, get_current_blog_id(), $this->site_details() );
					$this->assertSame( $filter( $expected ), $result['permalink'] );
				} finally {
					remove_filter( 'bbp_get_reply_url', $filter );
				}
			}
		} finally {
			$wp_rewrite->extra_permastructs = $original_permastructs;
		}
	}

	/**
	 * Legacy positions count earlier public replies and respect a separate lead topic.
	 */
	public function test_reply_without_a_position_counts_only_earlier_published_replies_in_its_topic() {
		$this->set_permalink_structure( '/%postname%' );
		update_option( '_bbp_topic_slug', 't' );
		update_option( '_bbp_include_root', false );
		update_option( '_bbp_allow_threaded_replies', false );
		update_option( '_bbp_replies_per_page', 3 );
		update_option( '_bbp_show_lead_topic', false );

		$topic = self::factory()->post->create_and_get( array( 'post_name' => 'developer-log' ) );
		$reply = $this->create_reply( $topic->ID, 0, '2020-01-02 00:00:00' );
		$this->create_reply( $topic->ID, 0, '2020-01-01 00:00:00' );
		$this->create_reply( $topic->ID, 0, '2020-01-03 00:00:00' );
		$this->create_reply( $topic->ID, 0, '2020-01-02 00:00:00' );
		$this->create_reply( $topic->ID, 0, '2020-01-01 00:00:00', 'draft' );
		$this->create_reply( 0, 0, '2020-01-01 00:00:00' );
		$this->assertSame( home_url( 't/developer-log' ) . '#post-' . $reply->ID, extrachill_get_search_reply_url_fallback( $reply, $topic ) );

		$this->create_reply( $topic->ID, 0, '2020-01-01 00:00:01' );
		$this->assertSame( home_url( 't/developer-log/page/2' ) . '#post-' . $reply->ID, extrachill_get_search_reply_url_fallback( $reply, $topic ) );

		update_option( '_bbp_show_lead_topic', true );
		$this->assertSame( home_url( 't/developer-log' ) . '#post-' . $reply->ID, extrachill_get_search_reply_url_fallback( $reply, $topic ) );
	}

	/**
	 * Create a reply without requiring bbPress's post type to be registered.
	 *
	 * @param int    $topic_id Parent topic ID.
	 * @param int    $position Stored bbPress position, or zero if missing.
	 * @param string $date Post date.
	 * @param string $status Post status.
	 * @return WP_Post Reply fixture.
	 */
	private function create_reply( $topic_id, $position, $date = '2020-01-02 00:00:00', $status = 'publish' ) {
		return self::factory()->post->create_and_get(
			array(
				'post_type'   => 'reply',
				'post_parent' => $topic_id,
				'menu_order'  => $position,
				'post_date'   => $date,
				'post_status' => $status,
			)
		);
	}

	public function test_hydration_ignores_an_unrelated_global_post() {
		$other_id = self::factory()->post->create( array( 'post_title' => 'Unrelated Page' ) );
		$post_id  = self::factory()->post->create( array( 'post_title' => 'Grateful Dead Setlists' ) );

		$GLOBALS['post'] = get_post( $other_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reproduces a stale global post.

		$result = extrachill_hydrate_search_result( get_post( $post_id ), get_current_blog_id(), $this->site_details() );

		$this->assertSame( 'Grateful Dead Setlists', $result['post_title'] );
		$this->assertSame( get_permalink( $post_id ), $result['permalink'] );
	}
}
