<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** What each viewer can read through the forum abilities' REST routes. */
class ForumReadAbilitiesTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private array $forums  = array();
	private array $topics  = array();
	private int $author    = 0;
	private int $reply     = 0;

	/** Build public, private and hidden forums, each with one author's topics. */
	private function build_forums(): void {
		$this->author           = $this->create_member();
		$this->forums['public'] = $this->create_forum( 'Public' );
		$this->forums['private'] = $this->create_forum( 'Private', array( 'post_status' => 'private' ) );
		$this->forums['hidden'] = $this->create_forum( 'Hidden', array( 'post_status' => 'hidden' ) );
		$this->forums['nested'] = $this->create_forum( 'Nested', array( 'post_parent' => $this->forums['private'] ) );
		foreach ( array(
			'open'    => array( 'public', 'publish', '03' ),
			'closed'  => array( 'public', 'closed', '02' ),
			'draft'   => array( 'public', 'draft', '09' ),
			'trash'   => array( 'public', 'trash', '09' ),
			'spam'    => array( 'public', 'spam', '09' ),
			'private' => array( 'private', 'publish', '05' ),
			'hidden'  => array( 'hidden', 'publish', '06' ),
			'nested'  => array( 'nested', 'publish', '07' ),
		) as $key => list( $forum, $status, $day ) ) {
			$this->topics[ $key ] = $this->create_topic(
				$this->forums[ $forum ],
				array(
					'post_title'    => ucfirst( $key ),
					'post_author'   => $this->author,
					'post_status'   => $status,
					'post_date'     => "2026-08-$day 12:00:00",
					'post_date_gmt' => "2026-08-$day 12:00:00",
				)
			);
		}
		$this->reply = $this->create_reply( $this->topics['open'], array( 'post_author' => $this->author ) );
		$this->create_reply( $this->topics['open'], array( 'post_author' => $this->author, 'post_status' => 'draft' ) );
		$this->create_reply( $this->topics['private'], array( 'post_author' => $this->author ) );
	}

	/** Run a read ability through its REST route as a user. */
	private function read( int $user_id, string $name, array $input = array() ): WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/extrachill/community-' . $name . '/run' );
		$request->set_query_params( array( 'input' => $input ) );
		return rest_do_request( $request );
	}

	/** IDs of the listed forums, topics or replies. */
	private function ids( int $user_id, string $name, array $input = array(), string $type = 'topic' ): array {
		$response = $this->read( $user_id, $name, $input );
		$this->assertSame( 200, $response->get_status() );
		return array_column( $response->get_data()[ 'reply' === $type ? 'replies' : $type . 's' ], $type . '_id' );
	}

	public function test_read_abilities_are_exact_read_only_rest_routes(): void {
		foreach ( array( 'list-forums', 'list-topics', 'get-topic', 'list-replies' ) as $name ) {
			$ability = wp_get_ability( 'extrachill/community-' . $name );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ), $name );
			$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'], $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
			$this->assertFalse( $ability->get_output_schema()['additionalProperties'], $name );
		}
		$topics = wp_get_ability( 'extrachill/community-list-topics' );
		$this->assertWPError( $topics->validate_input( array( 'unknown' => true ) ) );
		$this->assertWPError( $topics->validate_input( array( 'author_id' => 0 ) ) );
		$this->assertFalse( $topics->get_output_schema()['properties']['topics']['items']['additionalProperties'] );
		$this->assertFalse( wp_get_ability( 'extrachill/community-list-replies' )->get_output_schema()['properties']['replies']['items']['additionalProperties'] );
	}

	public function test_visitors_and_spectators_read_only_public_forums(): void {
		$this->build_forums();
		foreach ( array( 0, $this->create_member( 'bbp_spectator' ) ) as $user_id ) {
			$this->assertSame( array( $this->forums['public'] ), $this->ids( $user_id, 'list-forums', array(), 'forum' ) );
			$this->assertSame( array( $this->topics['open'], $this->topics['closed'] ), $this->ids( $user_id, 'list-topics' ) );
			$this->assertSame( 2, $this->read( $user_id, 'list-topics' )->get_data()['total'] );
			$this->assertSame( 404, $this->read( $user_id, 'get-topic', array( 'topic_id' => $this->topics['private'] ) )->get_status() );
			$this->assertSame( 404, $this->read( $user_id, 'list-replies', array( 'topic_id' => $this->topics['private'] ) )->get_status() );
		}
	}

	public function test_participants_read_private_but_not_hidden_forums(): void {
		$this->build_forums();
		$member = $this->create_member();
		$this->assertEqualsCanonicalizing(
			array( $this->forums['public'], $this->forums['private'], $this->forums['nested'] ),
			$this->ids( $member, 'list-forums', array(), 'forum' )
		);
		$this->assertSame( 404, $this->read( $member, 'get-topic', array( 'topic_id' => $this->topics['hidden'] ) )->get_status() );
	}

	public function test_moderators_read_private_and_hidden_forums(): void {
		$this->build_forums();
		$moderator = $this->create_member( 'bbp_moderator' );
		$this->assertEqualsCanonicalizing( array_values( $this->forums ), $this->ids( $moderator, 'list-forums', array(), 'forum' ) );
		$this->assertSame(
			array( $this->topics['nested'], $this->topics['hidden'], $this->topics['private'], $this->topics['open'], $this->topics['closed'] ),
			$this->ids( $moderator, 'list-topics' )
		);
		$this->assertSame( 5, $this->read( $moderator, 'list-topics' )->get_data()['total'] );
		$private = $this->read( $moderator, 'get-topic', array( 'topic_id' => $this->topics['private'] ) );
		$this->assertSame( 200, $private->get_status() );
		$this->assertSame( $this->topics['private'], $private->get_data()['topic']['topic_id'] );
		$this->assertSame( array( $this->reply ), $this->ids( $moderator, 'list-replies', array( 'topic_id' => $this->topics['open'] ), 'reply' ) );
	}

	public function test_blocked_authors_are_hidden_from_the_member_who_blocked(): void {
		$this->build_forums();
		$blocked = array( 'post_author' => $this->create_member() );
		$topic   = $this->create_topic( $this->forums['public'], $blocked );
		$reply   = $this->create_reply( $this->topics['open'], $blocked );
		$viewer  = $this->create_member();
		extrachill_community_set_member_blocked_ids( $viewer, $blocked );
		$open = array( 'topic_id' => $this->topics['open'] );

		$this->assertSame( array( $this->topics['open'], $this->topics['closed'] ), $this->ids( $viewer, 'list-topics', array( 'forum_id' => $this->forums['public'] ) ) );
		$this->assertSame( array( $this->reply ), $this->ids( $viewer, 'list-replies', $open, 'reply' ) );
		$this->assertSame( array( $this->reply ), $this->ids( $viewer, 'get-topic', $open, 'reply' ) );

		$other = $this->create_member();
		$this->assertEqualsCanonicalizing( array( $this->reply, $reply ), $this->ids( $other, 'list-replies', $open, 'reply' ) );
		$this->assertContains( $topic, $this->ids( $other, 'list-topics' ) );
	}

	public function test_member_topic_lists_stay_public_and_newest_first(): void {
		$this->build_forums();
		$second = $this->create_topic(
			$this->create_forum( 'Second' ),
			array( 'post_title' => 'Newest', 'post_author' => $this->author, 'post_date' => '2026-08-04 12:00:00', 'post_date_gmt' => '2026-08-04 12:00:00' )
		);
		$this->create_topic( $this->forums['public'], array( 'post_author' => $this->create_member() ) );
		bbp_stick_topic( $this->topics['closed'], true );
		$moderator = $this->create_member( 'bbp_moderator' );
		$input     = array( 'author_id' => $this->author, 'orderby' => 'title', 'order' => 'ASC', 'per_page' => 2 );

		$this->assertSame( array( $second, $this->topics['open'] ), $this->ids( $moderator, 'list-topics', $input ) );
		$this->assertSame( 3, $this->read( $moderator, 'list-topics', $input )->get_data()['total'] );
		$this->assertSame( array( $this->topics['closed'] ), $this->ids( $moderator, 'list-topics', array( 'page' => 2 ) + $input ) );
		$private = array( 'author_id' => $this->author, 'forum_id' => $this->forums['private'] );
		$this->assertSame( 404, $this->read( $moderator, 'list-topics', $private )->get_status() );

		extrachill_community_set_member_blocked_ids( $moderator, array( $this->author ) );
		$this->assertSame( array(), $this->ids( $moderator, 'list-topics', array( 'author_id' => $this->author ) ) );
	}
}
