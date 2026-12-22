<?php
/** @package ExtraChillCommunity */

use AgentsAPI\AI\WP_Agent_Execution_Principal;

require_once __DIR__ . '/Support/CommunitySiteFixtures.php';

/** Whose authority a topic or reply write runs with, and whom it names as author. */
class TopicReplyAuthorizationTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private int $author = 0;
	private int $other  = 0;

	/** Inputs that create and update a topic and a reply, by ability. */
	private array $inputs = array();

	/** Publish one member's topic and reply, and prepare a write of each kind. */
	private function build_content( string $role = 'bbp_participant' ): void {
		$this->author = $this->create_member( $role );
		$this->other  = $this->create_member();
		$forum        = $this->create_forum();
		$topic        = $this->create_topic( $forum, array( 'post_author' => $this->author ) );
		$reply        = $this->create_reply( $topic, array( 'post_author' => $this->author ) );
		$this->inputs = array(
			'create_topic' => array( 'forum_id' => $forum, 'title' => 'Title', 'content' => 'Content' ),
			'create_reply' => array( 'topic_id' => $topic, 'content' => 'Reply' ),
			'update_topic' => array( 'topic_id' => $topic, 'content' => 'Updated topic' ),
			'update_reply' => array( 'reply_id' => $reply, 'content' => 'Updated reply' ),
		);
	}

	/** Resolve every request to one agent principal, optionally below a capability ceiling. */
	private function run_as_agent( int $user_id, ?WP_Agent_Capability_Ceiling $ceiling = null ): void {
		remove_all_filters( 'agents_api_execution_principal' );
		$principal = new WP_Agent_Execution_Principal(
			$user_id,
			'roadie',
			WP_Agent_Execution_Principal::AUTH_SOURCE_USER,
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
			capability_ceiling: $ceiling
		);
		add_filter( 'agents_api_execution_principal', static fn() => $principal );
	}

	/** Whether the ability's permission callback allows the write. */
	private function permits( string $write, array $extra = array() ): bool {
		return true === ( 'extrachill_community_ability_' . $write . '_permission' )( $extra + $this->inputs[ $write ] );
	}

	/** Run the write. */
	private function write( string $write, array $extra = array() ) {
		return ( 'extrachill_community_ability_' . $write )( $extra + $this->inputs[ $write ] );
	}

	/** Assert that a write is refused before and during execution, and changes nothing. */
	private function assert_refused( string $code, string $write, array $extra = array() ): void {
		$content = static fn(): array => array_map(
			static fn( WP_Post $post ): array => array( $post->ID, $post->post_author, $post->post_content ),
			get_posts( array( 'post_type' => array( 'topic', 'reply' ), 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'ID' ) )
		);
		$before  = $content();
		$this->assertFalse( $this->permits( $write, $extra ), $write );
		$result = $this->write( $write, $extra );
		$this->assertWPError( $result, $write );
		$this->assertSame( $code, $result->get_error_code(), $write );
		$this->assertSame( $before, $content(), $write );
	}

	public function test_visitors_cannot_create_or_choose_an_author(): void {
		$this->build_content();
		$this->assertFalse( extrachill_community_is_wp_cli_request() );
		foreach ( array( 'create_topic', 'create_reply' ) as $write ) {
			$this->assert_refused( 'missing_user', $write );
			$this->assert_refused( 'missing_user', $write, array( 'user_id' => $this->author ) );
		}
	}

	public function test_members_create_only_as_themselves(): void {
		$this->build_content();
		wp_set_current_user( $this->author );
		$notified = array();
		add_action(
			'bbp_new_topic',
			static function ( $topic_id, $forum_id, $anonymous, $author_id ) use ( &$notified ): void {
				$notified[] = $author_id;
			},
			10,
			4
		);
		add_action(
			'bbp_new_reply',
			static function ( $reply_id, $topic_id, $forum_id, $anonymous, $author_id ) use ( &$notified ): void {
				$notified[] = $author_id;
			},
			10,
			5
		);
		foreach ( array( 'create_topic' => 'topic_id', 'create_reply' => 'reply_id' ) as $write => $key ) {
			$this->assert_refused( 'author_mismatch', $write, array( 'user_id' => $this->other ) );
			$result = $this->write( $write, array( 'user_id' => $this->author ) );
			$this->assertNotWPError( $result );
			$this->assertSame( $this->author, $result['author_id'] );
			$this->assertSame( $this->author, (int) get_post( $result[ $key ] )->post_author );
		}
		$this->assertSame( array( $this->author, $this->author ), $notified );
	}

	public function test_community_role_applies_on_other_sites(): void {
		$this->build_content();
		wp_set_current_user( $this->author );
		switch_to_blog( ec_get_blog_id( 'main' ) );
		$this->assertTrue( $this->permits( 'create_topic' ) );
		$this->assertTrue( $this->permits( 'create_reply' ) );
		$this->assertSame( $this->author, get_current_user_id() );
		$this->assertSame( ec_get_blog_id( 'main' ), get_current_blog_id() );
	}

	public function test_members_without_the_publish_capability_cannot_create(): void {
		$this->build_content();
		wp_set_current_user( $this->create_member( 'bbp_spectator' ) );
		$this->assert_refused( 'cannot_publish', 'create_topic' );
		$this->assert_refused( 'cannot_publish', 'create_reply' );
	}

	public function test_agents_create_as_their_acting_user(): void {
		$this->build_content();
		$this->run_as_agent( $this->author );
		foreach ( array( 'create_topic', 'create_reply' ) as $write ) {
			$result = $this->write( $write );
			$this->assertNotWPError( $result );
			$this->assertSame( $this->author, $result['author_id'] );
		}
	}

	public function test_mismatched_identities_cannot_write(): void {
		$this->build_content( 'bbp_moderator' );
		$reassign = array( 'user_id' => $this->create_member() );

		wp_set_current_user( $this->author );
		$this->run_as_agent( $this->other );
		foreach ( array( 'create_topic', 'create_reply' ) as $write ) {
			$this->assert_refused( 'execution_principal_mismatch', $write );
		}
		foreach ( array( 'update_topic', 'update_reply' ) as $write ) {
			$this->assert_refused( 'execution_principal_mismatch', $write, $reassign );
		}

		wp_set_current_user( 0 );
		$this->run_as_agent( $this->other, new WP_Agent_Capability_Ceiling( $this->author, array( 'publish_topics', 'publish_replies' ) ) );
		foreach ( array( 'create_topic', 'create_reply' ) as $write ) {
			$this->assert_refused( 'execution_principal_mismatch', $write );
		}
	}

	public function test_authors_update_their_own_posts(): void {
		$this->build_content();
		wp_set_current_user( $this->author );
		foreach ( array( 'update_topic' => 'topic_id', 'update_reply' => 'reply_id' ) as $write => $key ) {
			$this->assertTrue( $this->permits( $write ) );
			$this->assertNotWPError( $this->write( $write ) );
			$this->assertSame( $this->inputs[ $write ]['content'], get_post( $this->inputs[ $write ][ $key ] )->post_content );
			$this->assert_refused( 'cannot_change_author', $write, array( 'user_id' => $this->other ) );
		}
	}

	public function test_moderators_reassign_authors(): void {
		$this->build_content( 'bbp_moderator' );
		wp_set_current_user( $this->author );
		$reassign = array( 'user_id' => $this->other );
		foreach ( array( 'update_topic' => 'topic_id', 'update_reply' => 'reply_id' ) as $write => $key ) {
			$this->assertTrue( $this->permits( $write, $reassign ) );
			$this->assertNotWPError( $this->write( $write, $reassign ) );
			$this->assertSame( $this->other, (int) get_post( $this->inputs[ $write ][ $key ] )->post_author );
		}
	}

	public function test_a_capability_ceiling_limits_updates_and_reassignment(): void {
		$this->build_content( 'bbp_moderator' );
		wp_set_current_user( $this->author );
		$this->run_as_agent( $this->author, new WP_Agent_Capability_Ceiling( $this->author, array( 'edit_topic', 'edit_reply' ) ) );
		foreach ( array( 'update_topic', 'update_reply' ) as $write ) {
			$this->assertTrue( $this->permits( $write ) );
			$this->assert_refused( 'cannot_change_author', $write, array( 'user_id' => $this->other ) );
		}
		$this->run_as_agent( $this->author, new WP_Agent_Capability_Ceiling( $this->author, array( 'edit_topic' ) ) );
		$this->assert_refused( 'cannot_edit', 'update_reply' );
	}
}
