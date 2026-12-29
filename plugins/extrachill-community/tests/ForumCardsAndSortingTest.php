<?php
/**
 * Forum cards and topic sorting regressions.
 *
 * @package ExtraChillCommunity
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Forum discussions render without reactions and keep their reading controls. */
class ForumCardsAndSortingTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	public function test_topic_card_keeps_its_title_and_permalink_without_a_reaction_control(): void {
		$topic_id = $this->create_topic( $this->create_forum(), array( 'post_title' => 'A forum discussion' ) );
		update_post_meta( $topic_id, 'upvote_count', 3 );
		$html = self::render(
			static function () use ( $topic_id ): void {
				require EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'bbpress/loop-single-topic-card.php';
			}
		);

		$this->assertStringContainsString( '<a class="bbp-topic-title" href="' . esc_url( bbp_get_topic_permalink( $topic_id ) ) . '">A forum discussion</a>', $html );
		$this->assertStringNotContainsString( 'upvote-icon', $html );
	}

	public function test_legacy_sort_uses_recent_query_and_dropdown_selection(): void {
		$this->go_to( get_permalink( $this->create_forum() ) );
		$_GET['sort'] = 'default';
		$recent       = ec_get_topics_loop_args();

		$_GET['sort'] = 'upvotes';
		$items        = extrachill_community_filter_bar_items( array() );
		$this->assertSame( array( 'default', 'popular' ), array_keys( $items[0]['options'] ) );
		$this->assertSame( 'default', $items[0]['current'] );
		$this->assertSame( $recent, ec_get_topics_loop_args() );
	}

	public function test_forum_points_omit_legacy_votes(): void {
		$member = $this->create_member();
		update_user_meta( $member, 'extrachill_upvotes_received', 10 );
		set_transient( 'user_topic_count_' . $member, 1, HOUR_IN_SECONDS );
		set_transient( 'user_reply_count_' . $member, 2, HOUR_IN_SECONDS );

		$sources = extrachill_community_forum_points_sources( array(), $member );
		$this->assertSame( array( 'forum_topics' => 2.0, 'forum_replies' => 4.0 ), $sources );
		$this->assertSame( 10, (int) get_user_meta( $member, 'extrachill_upvotes_received', true ) );
	}
}
