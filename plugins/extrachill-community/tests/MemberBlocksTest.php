<?php
/**
 * Member-to-member block abilities and centralized read filtering.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Blocks real members and reads real bbPress loops. */
class MemberBlocksTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	private const BLOCK   = 'extrachill/community-block-user';
	private const UNBLOCK = 'extrachill/community-unblock-user';
	private const LISTING = 'extrachill/community-list-blocked-users';

	/** @var int Blocking member. */
	private int $alice;

	/** @var int Blocked member. */
	private int $bob;

	/** @var int Another member. */
	private int $carol;

	/** Create the members. */
	public function set_up(): void {
		$this->set_up_community_site();
		$this->alice = $this->member( 'Alice' );
		$this->bob   = $this->member( 'Bob' );
		$this->carol = $this->member( 'Carol' );
		wp_set_current_user( $this->alice );
	}

	/** The abilities are exact, REST exposed and self-scoped. */
	public function test_ability_contracts(): void {
		foreach ( array( self::BLOCK, self::UNBLOCK, self::LISTING ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertTrue( $ability->get_meta()['show_in_rest'], $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
		}
		$listing = wp_get_ability( self::LISTING );
		$this->assertSame( array(), $listing->get_input_schema()['properties'], 'Listing accepts no user_id.' );
		$this->assertTrue( $listing->get_meta()['annotations']['readonly'] );
	}

	/** Anonymous visitors cannot use any block ability. */
	public function test_anonymous_visitors_are_refused(): void {
		wp_set_current_user( 0 );
		foreach ( array( self::BLOCK, self::UNBLOCK ) as $name ) {
			$this->assertErrorCode( 'ability_invalid_permissions', $this->run_ability( $name, $this->bob ) );
		}
		$this->assertErrorCode( 'ability_invalid_permissions', $this->blocked_users() );
	}

	/** Self blocks, unknown members and a missing ID are refused. */
	public function test_invalid_targets_are_refused(): void {
		$self = $this->run_ability( self::BLOCK, $this->alice );
		$this->assertErrorCode( 'cannot_block_self', $self );
		$this->assertSame( 400, $self->get_error_data()['status'] );
		$this->assertErrorCode( 'user_not_found', $this->run_ability( self::BLOCK, 999999 ) );
		$this->assertWPError( $this->run_ability( self::UNBLOCK, $this->alice ) );

		// The schema requires user_id; the callback also refuses direct callers without one.
		$this->assertErrorCode( 'ability_invalid_input', wp_get_ability( self::BLOCK )->execute( array() ) );
		$this->assertErrorCode( 'missing_user_id', extrachill_community_ability_block_user( array() ) );
	}

	/** Blocking is idempotent, private to the blocker, and reversible. */
	public function test_block_and_unblock(): void {
		$fired   = did_action( 'extrachill_community_member_blocked' );
		$blocked = $this->run_ability( self::BLOCK, $this->bob );
		$this->assertSame(
			array(
				'user_id' => $this->bob,
				'blocked' => true,
				'total'   => 1,
			),
			$blocked
		);
		$this->assertSame( 1, $this->run_ability( self::BLOCK, $this->bob )['total'] );
		$this->assertSame( $fired + 1, did_action( 'extrachill_community_member_blocked' ) );
		$this->assertSame( array( $this->bob ), get_user_meta( $this->alice, EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_META, true ) );
		$this->assertFalse( metadata_exists( 'user', $this->bob, EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_META ) );

		$list = $this->blocked_users();
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'Bob', $list['users'][0]['display_name'] );
		$this->assertSame( $this->bob, $list['users'][0]['user_id'] );

		wp_set_current_user( $this->bob );
		$this->assertSame( 0, $this->blocked_users()['total'], 'The blocked member never sees who blocked them.' );

		wp_set_current_user( $this->alice );
		$this->assertSame(
			array(
				'user_id' => $this->bob,
				'blocked' => false,
				'total'   => 0,
			),
			$this->run_ability( self::UNBLOCK, $this->bob )
		);
		$this->assertFalse( metadata_exists( 'user', $this->alice, EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_META ) );
	}

	/** The list is capped, and dirty stored lists are normalized. */
	public function test_cap_and_normalization(): void {
		update_user_meta( $this->alice, EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_META, range( 100000, 100000 + EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_MAX - 1 ) );
		$this->assertErrorCode( 'block_limit_reached', $this->run_ability( self::BLOCK, $this->carol ) );

		update_user_meta( $this->alice, EXTRACHILL_COMMUNITY_MEMBER_BLOCKS_META, array( $this->bob, (string) $this->carol, $this->bob, 0, -4, 'x' ) );
		$this->assertSame( array( $this->bob, $this->carol ), extrachill_community_get_member_blocked_ids( $this->alice ) );
	}

	/** Query arguments exclude blocked authors without overriding an author filter. */
	public function test_query_arguments(): void {
		$dave = $this->member( 'Dave' );
		extrachill_community_set_member_blocked_ids( $this->alice, array( $this->bob, $this->carol ) );

		$args = extrachill_community_exclude_member_blocked_authors( array( 'author__not_in' => array( 9 ) ) );
		$this->assertSame( array( 9, $this->bob, $this->carol ), $args['author__not_in'] );

		// WP_Query ignores author filters once author__not_in is set.
		$args = extrachill_community_exclude_member_blocked_authors( array( 'author' => $dave ) );
		$this->assertSame( array( 'author' => $dave ), $args );
		$args = extrachill_community_exclude_member_blocked_authors( array( 'author' => $this->bob ) );
		$this->assertSame( array( 0 ), $args['post__in'] );
		$this->assertArrayNotHasKey( 'author__not_in', $args );
		$args = extrachill_community_exclude_member_blocked_authors( array( 'author' => $this->bob . ',' . $dave ) );
		$this->assertSame( array( 'author__in' => array( $dave ) ), $args );

		foreach ( array( 0, $this->carol ) as $viewer ) {
			wp_set_current_user( $viewer );
			$this->assertSame( array(), extrachill_community_exclude_member_blocked_authors( array() ) );
		}
	}

	/** bbPress loops hide blocked topics and replies but keep a topic the viewer opened. */
	public function test_bbpress_loops(): void {
		$forum = $this->create_forum();
		$bobs  = $this->create_topic( $forum, array( 'post_author' => $this->bob ) );
		$other = $this->create_topic( $forum, array( 'post_author' => $this->carol ) );
		$hers  = $this->create_reply( $bobs, array( 'post_author' => $this->carol ) );
		$his   = $this->create_reply( $bobs, array( 'post_author' => $this->bob ) );
		$topics = array(
			'post_parent' => $forum,
			'post_type'   => bbp_get_topic_post_type(),
		);
		$replies = array(
			'post_type'      => array( bbp_get_topic_post_type(), bbp_get_reply_post_type() ),
			'posts_per_page' => 50,
			'post_parent'    => 'any',
		);

		bbp_has_topics( $topics );
		$this->assertEqualsCanonicalizing( array( $bobs, $other ), wp_list_pluck( bbpress()->topic_query->posts, 'ID' ) );

		$this->run_ability( self::BLOCK, $this->bob );
		bbp_has_topics( $topics );
		$this->assertSame( array( $other ), wp_list_pluck( bbpress()->topic_query->posts, 'ID' ) );

		bbp_has_replies( $replies );
		$ids = wp_list_pluck( bbpress()->reply_query->posts, 'ID' );
		$this->assertContains( $bobs, $ids, 'The lead topic stays visible.' );
		$this->assertContains( $hers, $ids );
		$this->assertNotContains( $his, $ids );

		$plain = new WP_Query(
			array(
				'post_type' => bbp_get_reply_post_type(),
				'fields'    => 'ids',
			)
		);
		$this->assertContains( $his, $plain->posts, 'Queries outside the bbPress loop are untouched.' );
	}

	/**
	 * Run a block ability against a member.
	 *
	 * @param string $name    Ability name.
	 * @param int    $user_id Target member.
	 * @return mixed
	 */
	private function run_ability( string $name, int $user_id ) {
		return wp_get_ability( $name )->execute( array( 'user_id' => $user_id ) );
	}

	/** @return mixed The current member's block list. */
	private function blocked_users() {
		return wp_get_ability( self::LISTING )->execute( array() );
	}

	/**
	 * Assert a WP_Error code.
	 *
	 * @param string $code   Expected code.
	 * @param mixed  $result Result.
	 */
	private function assertErrorCode( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}
}
