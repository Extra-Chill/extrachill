<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** A member's comments from articles and events on their Community profile. */
class NetworkCommentsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		tear_down as tear_down_community_site;
	}

	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events' );
	}

	/** Leave a comment on a new post of one site. */
	private function comment( string $site, int $user_id, array $comment = array(), string $title = 'An Article' ): array {
		return ec_with_blog(
			(int) ec_get_blog_id( $site ),
			static function () use ( $site, $user_id, $comment, $title ): array {
				$post_id    = self::factory()->post->create(
					array(
						'post_type'   => 'events' === $site ? 'data_machine_events' : 'post',
						'post_title'  => $title,
						'post_author' => $user_id,
					)
				);
				$comment_id = self::factory()->comment->create(
					$comment + array(
						'comment_post_ID'  => $post_id,
						'user_id'          => $user_id,
						'comment_approved' => '1',
					)
				);
				return array( (string) $comment_id, (string) get_permalink( $post_id ), $post_id );
			}
		);
	}

	/** Register the Events post type the way it exists on that site. */
	private function register_events(): void {
		register_post_type( 'data_machine_events', array( 'public' => true ) );
	}

	public function tear_down(): void {
		if ( post_type_exists( 'data_machine_events' ) ) {
			unregister_post_type( 'data_machine_events' );
		}
		$this->tear_down_community_site();
	}

	public function test_profile_lists_approved_comments_from_every_site(): void {
		$this->register_events();
		$user    = $this->create_member();
		$main    = ec_get_blog_id( 'main' );
		$events  = ec_get_blog_id( 'events' );
		$article = $this->comment( 'main', $user, array( 'comment_date_gmt' => '2026-03-10 15:00:00', 'comment_date' => '2026-03-10 15:00:00' ) );
		$event   = $this->comment( 'events', $user, array( 'comment_date_gmt' => '2026-03-12 20:00:00', 'comment_date' => '2026-03-12 20:00:00' ), 'Amanda Russell Live' );
		$this->comment( 'events', $user, array( 'comment_approved' => '0' ) );
		$this->comment( 'events', $user, array( 'comment_type' => 'pingback' ) );
		$this->comment( 'events', $this->create_member() );
		$orphan = $this->comment( 'main', $user );
		ec_with_blog(
			$main,
			static function () use ( $orphan ): void {
				global $wpdb;
				$wpdb->delete( $wpdb->posts, array( 'ID' => $orphan[2] ) );
				clean_post_cache( $orphan[2] );
			}
		);

		$this->assertSame( array( $main, $events ), extrachill_community_get_comment_activity_blog_ids() );
		$comments = extrachill_community_get_user_network_comments( $user );
		$this->assertSame( array( $event[0], $article[0] ), array_column( $comments, 'comment_ID' ) );
		$this->assertSame( ec_get_blog_id( 'community' ), get_current_blog_id() );
		$this->assertSame( array( $event[1], $event[1] . '#comment-' . $event[0], 'Amanda Russell Live' ), array( $comments[0]['post_permalink'], $comments[0]['comment_permalink'], $comments[0]['post_title'] ) );
		$this->assertStringStartsWith( 'https://events.extrachill.com/', $event[1] );
		$this->assertSame( $article[1] . '#comment-' . $article[0], $comments[1]['comment_permalink'] );
		$this->assertStringStartsWith( 'https://extrachill.com/', $article[1] );
		$this->assertSame( array( $events, 'data_machine_events', $main ), array( $comments[0]['blog_id'], $comments[0]['post_type'], $comments[1]['blog_id'] ) );
		$this->assertSame( array( $event[0] ), array_column( extrachill_community_get_user_network_comments( $user, array( $events ) ), 'comment_ID' ) );
		$this->assertSame( array(), extrachill_community_get_user_network_comments( 0 ) );
	}

	public function test_profile_renders_a_card_for_each_comment(): void {
		$this->register_events();
		$user    = $this->create_member();
		$article = $this->comment( 'main', $user, array( 'comment_date_gmt' => '2026-03-10 15:00:00' ) );
		$event   = $this->comment( 'events', $user, array( 'comment_date_gmt' => '2026-03-12 20:00:00' ), 'Amanda Russell Live' );
		$html    = display_main_site_comments_for_user( $user );
		$this->assertStringContainsString( 'Comments Feed for', $html );
		$this->assertMatchesRegularExpression( '/id="blog-comment-' . $event[0] . '".*Amanda Russell Live.*id="blog-comment-' . $article[0] . '"/s', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $event[1] . '#comment-' . $event[0] ) . '"', $html );
		$this->assertStringNotContainsString( 'View on Main Site', $html );
	}

	public function test_profile_counts_read_the_main_site(): void {
		$this->register_events();
		$user = $this->create_member();
		$this->comment( 'main', $user );
		$this->comment( 'main', $user, array( 'comment_type' => 'pingback' ) );
		$this->comment( 'main', $user, array( 'comment_approved' => '0' ) );
		$this->comment( 'events', $user );
		ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => self::factory()->post->create( array( 'post_author' => $user, 'post_status' => 'private' ) ) );
		$this->assertSame( 2, get_user_main_site_comment_count( $user ) );
		$this->assertSame( 3, extrachill_get_main_site_post_count( $user ) );
		$this->assertSame( ec_get_blog_id( 'community' ), get_current_blog_id() );
	}

	public function test_no_comment_sites_reports_configuration(): void {
		add_filter( 'ec_comment_activity_blog_ids', '__return_empty_array' );
		$this->assertStringContainsString( 'Comment sites not configured.', extrachill_community_display_network_comments_for_user( $this->create_member() ) );
	}

	public function test_blog_comments_page_picks_whose_comments_to_show(): void {
		$user    = $this->create_member();
		$comment = $this->comment( 'main', $user );
		$card    = 'id="blog-comment-' . $comment[0] . '"';
		$feed    = 'https://community.extrachill.com/blog-comments';
		$this->assertStringContainsString( $card, extrachill_community_render_blog_comments_feed( (string) $user ) );

		$prompt = extrachill_community_render_blog_comments_feed( 0, $feed );
		$this->assertStringNotContainsString( 'User ID not provided', $prompt );
		$this->assertStringContainsString( 'Log in to see the comments', $prompt );
		$this->assertStringContainsString( 'href="https://community.extrachill.com/login?redirect_to=' . rawurlencode( $feed ) . '"', $prompt );

		wp_set_current_user( $user );
		$this->assertStringContainsString( $card, extrachill_community_render_blog_comments_feed( 0, $feed ) );
	}

	public function test_blog_comments_template_prints_the_login_prompt(): void {
		self::load_theme_file( 'core/site-title.php' );
		self::load_theme_file( 'core/templates/breadcrumbs.php' );
		$this->allow_core_header_and_footer();
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'blog-comments' ) ) ) );
		$page = self::render(
			static function (): void {
				include EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'page-templates/main-blog-comments-feed.php';
			}
		);
		$this->assertStringContainsString( 'Log in to see the comments', $page );
		$this->assertStringNotContainsString( 'User ID not provided', $page );
	}
}
