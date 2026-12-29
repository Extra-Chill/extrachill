<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** The merged activity feed, its /recent cards and its public ability. */
class ActivityFeedTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		tear_down as tear_down_community_site;
	}

	/** Every query a feed source received, by source. */
	private array $queries = array();

	private int $base;
	private array $ids = array();

	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events' );
	}

	/** Dates for a post or comment made some hours after the feed's start. */
	private function dates( int $hour, string $prefix = 'post' ): array {
		$date = gmdate( 'Y-m-d H:i:s', $this->base + $hour * HOUR_IN_SECONDS );
		return array( $prefix . '_date' => $date, $prefix . '_date_gmt' => $date );
	}

	/** Publish a post on another site, optionally tagged with an artist, with one comment. */
	private function comment_on( string $site, string $title, int $hour, int $user_id, string $artist = '', array $post = array() ): array {
		return ec_with_blog(
			(int) ec_get_blog_id( $site ),
			function () use ( $site, $title, $hour, $user_id, $artist, $post ): array {
				$type    = 'events' === $site ? 'data_machine_events' : 'post';
				$post_id = self::factory()->post->create( $post + array( 'post_type' => $type, 'post_title' => $title ) );
				if ( '' !== $artist ) {
					wp_set_object_terms( $post_id, $artist, 'artist' );
				}
				$comment_id = self::factory()->comment->create(
					$this->dates( $hour, 'comment' ) + array(
						'comment_post_ID'  => $post_id,
						'user_id'          => $user_id,
						'comment_author'   => 'Guest',
						'comment_content'  => 'Nice one',
						'comment_approved' => '0',
					)
				);
				// Approval clears the cached comment list, as it does in production.
				wp_set_comment_status( $comment_id, 'approve' );
				return array( $comment_id, (string) get_permalink( $post_id ) );
			}
		);
	}

	/**
	 * Interleave three forum posts with three comments, and record source queries.
	 */
	private function build_feed(): void {
		$this->base = strtotime( '2026-08-01 00:00:00 UTC' );
		register_post_type( 'data_machine_events', array( 'public' => true ) );
		add_filter(
			'ec_activity_feed_sources',
			function ( array $sources ): array {
				foreach ( $sources as $id => $source ) {
					$sources[ $id ]['query'] = function ( array $query ) use ( $id, $source ): array {
						$this->queries[ $id ][] = $query;
						return ( $source['query'] )( $query );
					};
				}
				$sources['broken'] = array( 'types' => array( 'comment' ) );
				return $sources;
			},
			99
		);

		$ids                  = array();
		$ids['member']        = $this->create_member( 'bbp_participant', array( 'display_name' => 'Forum Fan' ) );
		$ids['other']         = $this->create_member();
		$ids['commenter']     = $this->create_member( 'bbp_participant', array( 'display_name' => 'Commenter' ) );
		$ids['forum']         = $this->create_forum();
		$ids['topic']         = $this->create_topic( $ids['forum'], $this->dates( 4 ) + array( 'post_title' => 'Big Topic', 'post_author' => $ids['member'] ) );
		$ids['reply']         = $this->create_reply( $ids['topic'], $this->dates( 6 ) + array( 'post_author' => $ids['member'] ) );
		$ids['early']         = $this->create_reply( $ids['topic'], $this->dates( 2 ) + array( 'post_author' => $ids['other'] ) );
		wp_set_object_terms( $ids['topic'], 'Band', 'artist' );
		list( $ids['c5'], $ids['c5_post'] ) = $this->comment_on( 'events', 'Band at The Royal', 5, $ids['commenter'], 'Band' );
		list( $ids['c3'], $ids['c3_post'] ) = $this->comment_on( 'main', 'A Review', 3, $ids['commenter'] );
		list( $ids['c1'] )                  = $this->comment_on( 'main', 'An Interview', 1, $ids['member'] );
		$this->ids            = $ids;
	}

	public function tear_down(): void {
		unregister_post_type( 'data_machine_events' );
		$this->tear_down_community_site();
	}

	/** Item names in feed order. */
	private function order( $feed ): array {
		$ids   = $this->ids;
		$names = array(
			'forum:' . $ids['topic']   => 'topic',
			'forum:' . $ids['reply']   => 'reply',
			'forum:' . $ids['early']   => 'early',
			'comments:' . $ids['c5'] . ':Band at The Royal' => 'c5',
			'comments:' . $ids['c3'] . ':A Review'     => 'c3',
			'comments:' . $ids['c1'] . ':An Interview' => 'c1',
		);
		return array_map(
			static fn( array $item ): string => $names[ $item['source'] . ':' . ( 'comment' === $item['type'] ? $item['comment']['comment_id'] . ':' . $item['comment']['post_title'] : $item['post']->ID ) ] ?? 'unknown',
			$feed ? $feed['items'] : array()
		);
	}

	private function last_query( string $source ): array {
		return end( $this->queries[ $source ] );
	}

	public function test_sources_merge_by_date(): void {
		$this->build_feed();
		$this->assertSame( array( 'forum', 'comments' ), array_keys( extrachill_get_activity_feed_sources() ), 'Invalid sources are dropped.' );

		$feed = extrachill_build_activity_feed( 10, 1 );
		$this->assertSame( array( 'reply', 'c5', 'topic', 'c3', 'early', 'c1' ), $this->order( $feed ) );
		$this->assertSame( 6, $feed['pagination']->found_posts );
		$this->assertSame( 1, $feed['pagination']->max_num_pages );
		$this->assertSame( 'Big Topic', $feed['items'][0]['topic_title'] );
		$this->assertSame( 'Forum Fan', $feed['items'][0]['author_name'] );
		$this->assertSame( '', $this->last_query( 'comments' )['artist'] );
	}

	public function test_pages_tile_the_merged_feed(): void {
		$this->build_feed();
		$pages = array();
		foreach ( array( 1, 2, 3 ) as $page ) {
			$feed    = extrachill_build_activity_feed( 2, $page );
			$pages[] = $this->order( $feed );
			$this->assertSame( array( 2 * $page, 2 * $page ), array( $this->last_query( 'forum' )['limit'], $this->last_query( 'comments' )['limit'] ) );
			$this->assertSame( array( 3, 6, $page ), array( $feed['pagination']->max_num_pages, $feed['pagination']->found_posts, $feed['pagination']->get( 'paged' ) ) );
		}
		$this->assertSame( array( array( 'reply', 'c5' ), array( 'topic', 'c3' ), array( 'early', 'c1' ) ), $pages );
		$this->assertFalse( extrachill_build_activity_feed( 2, 4 ) );

		add_filter( 'ec_activity_feed_max_depth', static fn(): int => 4 );
		$this->assertFalse( extrachill_build_activity_feed( 2, 5 ) );
		$this->assertSame( 4, $this->last_query( 'comments' )['limit'] );
		$this->assertSame( 2, extrachill_build_activity_feed( 2, 1 )['pagination']->max_num_pages );
	}

	public function test_author_and_viewer_blocks_reach_every_source(): void {
		$this->build_feed();
		$feed = extrachill_build_activity_feed( 10, 1, $this->ids['member'] );
		$this->assertSame( array( 'reply', 'topic', 'c1' ), $this->order( $feed ) );
		$this->assertSame( 3, $feed['pagination']->found_posts );

		$viewer = $this->create_member();
		extrachill_community_set_member_blocked_ids( $viewer, array( $this->ids['commenter'], $this->ids['other'] ) );
		wp_set_current_user( $viewer );
		$this->assertSame( array( 'reply', 'topic', 'c1' ), $this->order( extrachill_build_activity_feed( 10, 1 ) ) );
		$this->assertEqualsCanonicalizing( array( $this->ids['commenter'], $this->ids['other'] ), $this->last_query( 'comments' )['exclude_authors'] );
	}

	public function test_types_artist_and_audience_narrow_the_feed(): void {
		$this->build_feed();
		$build = static fn( array $args ) => extrachill_build_activity_feed( 10, 1, 0, $args );
		$this->assertSame( array( 'reply', 'topic', 'early' ), $this->order( $build( array( 'types' => array( 'topic', 'reply' ) ) ) ) );
		$this->assertArrayNotHasKey( 'comments', $this->queries, 'Unrequested sources are not queried.' );
		$this->assertSame( array( 'reply', 'early' ), $this->order( $build( array( 'types' => array( 'reply' ) ) ) ) );

		$feed = $build( array( 'artist' => 'band' ) );
		$this->assertSame( array( 'c5', 'topic' ), $this->order( $feed ) );
		$this->assertSame( 2, $feed['pagination']->found_posts );
		$this->assertSame( array( 'comment' ), $this->last_query( 'comments' )['types'] );

		$private = $this->create_topic( $this->ids['forum'], array( 'post_status' => 'private' ) );
		wp_set_current_user( $this->create_member( 'bbp_keymaster' ) );
		$ids = static fn( array $feed ): array => array_map( static fn( array $item ): int => $item['post']->ID, $feed['items'] );
		$this->assertContains( $private, $ids( $build( array( 'types' => array( 'topic' ) ) ) ) );
		$this->assertSame( array( $this->ids['topic'] ), $ids( $build( array( 'types' => array( 'topic' ), 'audience' => 'public' ) ) ) );
	}

	public function test_recent_page_renders_reply_and_comment_cards(): void {
		self::load_theme_file( 'core/icons.php' );
		self::load_theme_file( 'core/templates/pagination.php' );
		$this->build_feed();
		update_post_meta( $this->ids['reply'], 'upvote_count', 3 );
		$html = self::render( static fn() => extrachill_render_recent_feed( extrachill_build_activity_feed( 2, 1 ) ) );
		$this->assertStringContainsString( '<ul class="forums bbp-replies">', $html );
		$this->assertMatchesRegularExpression( '/id="post-' . $this->ids['reply'] . '".*id="blog-comment-' . $this->ids['c5'] . '"\s+class="bbp-reply-card blog-comment-card"/s', $html );
		$this->assertStringContainsString( 'data-reply-id="' . $this->ids['reply'] . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( bbp_get_reply_url( $this->ids['reply'] ) ) . '" class="bbp-reply-post-date"', $html );
		$this->assertStringContainsString( 'Forum Fan', $html );
		$this->assertStringContainsString( 'Reply body', $html );
		$this->assertStringNotContainsString( 'upvote-icon', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $this->ids['c5_post'] . '#comment-' . $this->ids['c5'] ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $this->ids['c5_post'] ) . '">Band at The Royal</a>', $html );
		$this->assertMatchesRegularExpression( '#<a href="[^"]+" class="bbp-author-name">\s*Commenter\s*</a>#', $html );
		$this->assertStringContainsString( 'Nice one', $html );
		$this->assertEmpty( get_query_var( 'comment_data' ), 'Card data does not outlive its card.' );

		$this->comment_on( 'main', 'Guest Post', 9, 0 );
		$html = self::render( static fn() => extrachill_render_recent_feed( extrachill_build_activity_feed( 1, 1 ) ) );
		$this->assertStringContainsString( '<span class="bbp-author-name">Guest</span>', $html );
		$this->assertStringNotContainsString( 'title="View profile"', $html );
	}

	public function test_recent_page_loads_the_comment_card_styles(): void {
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'recent' ) ) ) );
		enqueue_bbpress_global_styles();
		enqueue_blog_comments_feed_styles();
		$this->assertTrue( wp_style_is( 'blog-comments-feed' ) );
		$this->assertTrue( wp_style_is( 'replies-loop' ) );
	}

	/** Run the ability as other sites do, through the registry. */
	private function recent( array $input = array() ): array {
		$result = wp_get_ability( 'extrachill/community-recent-public-activity' )->execute( $input );
		$this->assertNotWPError( $result );
		$this->assertSame( array( 'schema_version', 'items' ), array_keys( $result ) );
		return $result['items'];
	}

	public function test_ability_schema_is_bounded_and_exact(): void {
		$ability = wp_get_ability( 'extrachill/community-recent-public-activity' );
		$input   = $ability->get_input_schema()['properties'];
		$output  = $ability->get_output_schema();
		$items   = $output['properties']['items'];
		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
		$this->assertSame( array( 20, 20 ), array( $input['limit']['maximum'], $items['maxItems'] ) );
		$this->assertArrayNotHasKey( 'include_comments', $input );
		$this->assertSame( array( 'discussion', 'reply', 'comment' ), $input['activity_types']['items']['enum'] );
		$this->assertFalse( $output['additionalProperties'] );

		$this->assertCount( 2, $items['items']['oneOf'] );
		list( $forum, $comment ) = $items['items']['oneOf'];
		$this->assertSame( 'integer', $forum['properties']['actor']['properties']['user_id']['type'] );
		$this->assertContains( 'user_id', $forum['properties']['actor']['required'] );
		$this->assertSame( array( 'discussion', 'reply' ), $forum['properties']['activity_type']['enum'] );
		$this->assertSame( array( 'forum', 'artists' ), $forum['properties']['relationships']['required'] );
		$this->assertSame( array( 'comment' ), $comment['properties']['activity_type']['enum'] );
		$this->assertFalse( $comment['additionalProperties'] );
	}

	public function test_ability_returns_only_public_forum_activity(): void {
		$member  = $this->create_member();
		$forum   = $this->create_forum();
		$private = $this->create_forum( 'Staff', array( 'post_status' => 'private' ) );
		$nested  = $this->create_forum( 'Nested', array( 'post_parent' => $private ) );
		$author  = array( 'post_author' => $member );
		$public  = $this->create_topic( $forum, $author );
		$closed  = $this->create_topic( $forum, $author + array( 'post_status' => 'closed' ) );
		$reply   = $this->create_reply( $public, $author );
		$hidden  = $this->create_topic( $nested, $author );
		foreach ( array( 'private', 'draft', 'trash' ) as $status ) {
			$this->create_topic( $forum, $author + array( 'post_status' => $status ) );
		}
		$orphan = $this->create_reply( $public, $author + array( 'post_status' => 'publish' ) );
		update_post_meta( $orphan, '_bbp_topic_id', 999999 );
		wp_update_post( array( 'ID' => $orphan, 'post_parent' => 999999 ) );
		wp_set_object_terms( $public, 'Test Artist', 'artist' );

		$items = $this->recent( array( 'limit' => 20 ) );
		$this->assertEqualsCanonicalizing(
			array( get_permalink( $public ), get_permalink( $closed ), bbp_get_reply_url( $reply ) ),
			array_column( $items, 'canonical_url' )
		);
		$this->assertNotContains( get_permalink( $hidden ), array_column( $items, 'canonical_url' ) );
		$this->assertEquals( array( 'discussion' => 2, 'reply' => 1 ), array_intersect_key( array_count_values( array_column( $items, 'activity_type' ) ), array( 'discussion' => 1, 'reply' => 1 ) ) );
		$this->assertSame( array( $member ), array_values( array_unique( array_column( array_column( $items, 'actor' ), 'user_id' ) ) ) );
		$json = (string) wp_json_encode( $items );
		$this->assertStringNotContainsString( 'post_status', $json );
		$this->assertStringNotContainsString( 'topic_id', $json );

		$scoped = $this->recent( array( 'artist_slug' => 'test-artist' ) );
		$this->assertSame( array( get_permalink( $public ) ), array_column( $scoped, 'canonical_url' ) );
		$this->assertSame( 'test-artist', $scoped[0]['relationships']['artists'][0]['slug'] );
		$this->assertSame( array(), $this->recent( array( 'artist_slug' => 'no-matches' ) ) );

		$guest   = $this->create_topic( $forum, array( 'post_author' => 0 ) );
		$unknown = $this->create_topic( $forum, array( 'post_author' => 999999 ) );
		foreach ( array( $guest, $unknown ) as $topic ) {
			$this->assertSame( 0, extrachill_community_recent_activity_actor( get_post( $topic ) )['user_id'] );
		}
	}

	public function test_ability_clamps_direct_callers_to_the_limit(): void {
		$this->build_feed();
		extrachill_community_ability_recent_public_activity( array( 'limit' => 999 ) );
		$this->assertSame( 20, $this->last_query( 'forum' )['limit'] );
		$this->assertSame( 'public', $this->last_query( 'forum' )['audience'] );
		$this->assertSame( array(), $this->last_query( 'forum' )['exclude_authors'], 'Visitors have no member blocks.' );
	}

	public function test_ability_merges_comments_as_portable_items(): void {
		$this->build_feed();
		list( $guest, $guest_post ) = $this->comment_on( 'main', 'Open Thread', 0, 0 );
		$items                      = $this->recent( array( 'limit' => 20 ) );
		$this->assertSame( array( 'reply', 'comment', 'discussion', 'comment', 'reply', 'comment', 'comment' ), array_column( $items, 'activity_type' ) );
		$this->assertSame( array( 'topic', 'reply' ), $this->last_query( 'forum' )['types'] );
		$this->assertSame( array( 'comment' ), $this->last_query( 'comments' )['types'] );

		$event = $items[1];
		$this->assertSame( array( 'canonical_url', 'title', 'timestamp', 'activity_type', 'actor', 'relationships' ), array_keys( $event ) );
		$this->assertSame( $this->ids['c5_post'] . '#comment-' . $this->ids['c5'], $event['canonical_url'] );
		$this->assertSame( 'Comment on Band at The Royal', $event['title'] );
		$this->assertSame(
			array(
				'user_id'      => $this->ids['commenter'],
				'display_name' => 'Commenter',
				'profile_url'  => extrachill_get_user_profile_url( $this->ids['commenter'] ),
			),
			$event['actor']
		);
		$this->assertSame( array( 'post' => array( 'name' => 'Band at The Royal', 'kind' => 'event', 'canonical_url' => $this->ids['c5_post'] ) ), $event['relationships'] );
		$this->assertSame( 'article', $items[3]['relationships']['post']['kind'] );
		$this->assertSame( $guest_post . '#comment-' . $guest, $items[6]['canonical_url'] );
		$this->assertSame( array( 0, null ), array( $items[6]['actor']['user_id'], $items[6]['actor']['profile_url'] ) );
		$json = (string) wp_json_encode( $items );
		$this->assertStringNotContainsString( 'blog_id', $json );
		$this->assertStringNotContainsString( 'comment_id', $json );

		$this->assertSame( array( 'reply', 'comment' ), array_column( $this->recent( array( 'limit' => 2 ) ), 'activity_type' ) );
		$this->assertSame( 2, $this->last_query( 'comments' )['limit'] );
	}

	public function test_ability_narrows_by_type_and_artist(): void {
		$this->build_feed();
		$forum = $this->recent( array( 'limit' => 20, 'activity_types' => array( 'discussion', 'reply' ) ) );
		$this->assertSame( array( 'reply', 'discussion', 'reply' ), array_column( $forum, 'activity_type' ) );
		$this->assertArrayNotHasKey( 'comments', $this->queries );
		$this->assertSame( array(), $this->recent( array( 'artist_slug' => 'band', 'activity_types' => array( 'reply' ) ) ) );
		$this->assertArrayNotHasKey( 'comments', $this->queries );
		$this->assertSame( array(), extrachill_community_ability_recent_public_activity( array( 'activity_types' => array( 'bogus' ) ) )['items'] );
		$this->assertSame( array( 'comment', 'comment', 'comment' ), array_column( $this->recent( array( 'activity_types' => array( 'comment' ) ) ), 'activity_type' ) );

		$this->comment_on( 'main', 'Band Review', 0, $this->ids['other'], 'Band' );
		$scoped = $this->recent( array( 'artist_slug' => 'band', 'limit' => 4 ) );
		$this->assertSame( array( 'comment', 'discussion', 'comment' ), array_column( $scoped, 'activity_type' ) );
		$this->assertNotContains( 'Comment on A Review', array_column( $scoped, 'title' ), 'Untagged articles are out of scope.' );
		foreach ( $scoped as $item ) {
			$this->assertSame( 'comment' === $item['activity_type'] ? array( 'post' ) : array( 'forum', 'artists' ), array_keys( $item['relationships'] ) );
		}
	}

	public function test_ability_hides_members_the_viewer_blocked(): void {
		$this->build_feed();
		$viewer = $this->create_member();
		extrachill_community_set_member_blocked_ids( $viewer, array( $this->ids['member'], $this->ids['commenter'] ) );
		wp_set_current_user( $viewer );
		$items = $this->recent( array( 'limit' => 20 ) );
		$this->assertSame( array( $this->ids['other'] ), array_column( array_column( $items, 'actor' ), 'user_id' ) );
	}
}
