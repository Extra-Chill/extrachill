<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/Support/CommunitySiteFixtures.php';

/** Subscribe and favorite actions on the single topic page. */
class TopicActionsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	/** Render the topic page's action navigation for the current user. */
	private function actions( int $topic_id ): string {
		$this->go_to( get_permalink( $topic_id ) );
		$page = self::render( static fn() => bbp_get_template_part( 'content', 'single-topic' ) );
		$this->assertStringContainsString( 'topic-views', $page );
		return preg_match( '#<nav class="topic-actions".*?</nav>#s', $page, $nav ) ? $nav[0] : '';
	}

	public function test_topic_page_separates_the_available_actions(): void {
		$topic = $this->create_topic( $this->create_forum(), array( 'post_password' => 'secret' ) );
		$user  = $this->create_member();
		wp_set_current_user( $user );

		$nav = $this->actions( $topic );
		$this->assertStringContainsString( 'class="topic-actions" aria-label="Topic actions"', $nav );
		$this->assertSame( 2, substr_count( $nav, 'class="topic-actions__item"' ) );
		$this->assertSame( 1, substr_count( $nav, 'class="topic-actions__separator"' ) );
		$this->assertStringContainsString( 'class="topic-actions__separator" aria-hidden="true"', $nav );
		$this->assertMatchesRegularExpression( '/>Subscribe<.*topic-actions__separator.*>Favorite</s', $nav );
		$this->assertStringNotContainsString( '&nbsp;', $nav, 'bbPress adds no affixes of its own.' );
		$this->assertStringContainsString( 'class="subscription-toggle button-tertiary button-small"', $nav );
		$this->assertStringContainsString( 'class="favorite-toggle button-tertiary button-small"', $nav );

		bbp_add_user_subscription( $user, $topic );
		bbp_add_user_favorite( $user, $topic );
		$nav = $this->actions( $topic );
		$this->assertStringContainsString( '>Unsubscribe<', $nav );
		$this->assertStringContainsString( '>Unfavorite<', $nav );
		$this->assertSame( 1, substr_count( $nav, 'topic-actions__separator' ) );
	}

	public function test_a_single_action_has_no_separator_and_none_has_no_wrapper(): void {
		$topic = $this->create_topic( $this->create_forum(), array( 'post_password' => 'secret' ) );
		wp_set_current_user( $this->create_member() );

		update_option( '_bbp_enable_subscriptions', 0 );
		$nav = $this->actions( $topic );
		$this->assertStringContainsString( '>Favorite<', $nav );
		$this->assertStringNotContainsString( 'topic-actions__separator', $nav );

		update_option( '_bbp_enable_subscriptions', 1 );
		update_option( '_bbp_enable_favorites', 0 );
		$nav = $this->actions( $topic );
		$this->assertStringContainsString( '>Subscribe<', $nav );
		$this->assertStringNotContainsString( 'topic-actions__separator', $nav );

		wp_set_current_user( 0 );
		$this->assertSame( '', $this->actions( $topic ) );
	}

	public function test_only_topic_links_lose_the_prefix_and_gain_button_classes(): void {
		$forum = $this->create_forum();
		$topic = $this->create_topic( $forum );
		$user  = $this->create_member();
		wp_set_current_user( $user );
		$link = static fn( int $id ): string => bbp_get_user_subscribe_link( array( 'object_id' => $id, 'before' => '&nbsp;|&nbsp;' ), $user );

		$this->assertStringNotContainsString( '&nbsp;|&nbsp;', $link( $topic ) );
		$this->assertStringContainsString( 'button-tertiary', $link( $topic ) );
		$this->assertStringContainsString( '&nbsp;|&nbsp;', $link( $forum ) );
		$this->assertStringContainsString( 'class="subscription-toggle"', $link( $forum ) );
	}
}
