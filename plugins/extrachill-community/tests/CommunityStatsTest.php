<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Community totals are the same from the ability and from another site. */
class CommunityStatsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}

	public function set_up(): void {
		$this->set_up_community_site();
	}

	public function test_another_site_reads_what_the_ability_returns(): void {
		$ability = wp_get_ability( 'extrachill/community-get-stats' );
		$before  = $ability->execute();
		$member  = $this->create_member();
		$forum   = $this->create_forum();
		$topic   = $this->create_topic( $forum, array( 'post_author' => $member ) );
		$closed  = $this->create_topic( $forum, array( 'post_author' => $member ) );
		$reply   = $this->create_reply( $topic, array( 'post_author' => $member ) );
		wp_update_post( array( 'ID' => $closed, 'post_status' => bbp_get_closed_status_id() ) );
		update_user_meta( $member, 'extrachill_total_points', 5 );
		update_post_meta( $topic, 'upvote_count', 3 );
		update_post_meta( $reply, 'upvote_count', 4 );

		$stats = $ability->execute();
		$this->assertSame( array( 'forums', 'topics', 'replies', 'active_users', 'total_upvotes' ), array_keys( $stats ) );
		$this->assertSame( (int) wp_count_posts( bbp_get_forum_post_type() )->publish, $stats['forums'] );
		$this->assertSame( (int) wp_count_posts( bbp_get_topic_post_type() )->publish, $stats['topics'] );
		$this->assertSame( (int) wp_count_posts( bbp_get_reply_post_type() )->publish, $stats['replies'] );
		$this->assertSame( $before['topics'] + 1, $stats['topics'], 'A closed topic is not a published one.' );
		$this->assertSame( $before['total_upvotes'] + 7, $stats['total_upvotes'] );
		$this->assertGreaterThan( 0, $stats['active_users'] );

		$main = (int) ec_get_blog_id( 'main' );
		$this->assertSame( $stats, ec_with_blog( $main, 'extrachill_community_stats' ) );
		$this->assertSame( (int) ec_get_blog_id( 'community' ), get_current_blog_id() );
	}
}
