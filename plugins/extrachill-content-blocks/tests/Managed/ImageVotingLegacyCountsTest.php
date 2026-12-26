<?php
/**
 * Image Voting legacy vote count tests (issue #1541).
 *
 * Posts that predate image_vote comment storage keep their historical votes
 * in the block's voteCount/voters attributes. The read path must surface
 * those counts, add votes cast since, and reject repeat votes from the
 * recorded voters.
 *
 * @package ExtraChillContentBlocks
 */

require_once dirname( __DIR__ ) . '/support/NetworkSites.php';

/**
 * Legacy attribute counts, read path and dedup.
 */
class ImageVotingLegacyCountsTest extends WP_UnitTestCase {
	use NetworkSites;

	// Real production instance IDs are stored with a mangled "\u002d".
	private const INSTANCE_A = 'blocku002du002d1698522018981-627404';
	private const INSTANCE_B = 'blocku002du002d1729973005667-919648';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// Saving a comment schedules a rebuild of the community site's recent activity.
		self::create_network_site( 'community' );
	}

	public static function tear_down_after_class(): void {
		self::remove_network_sites();
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		// The newsletter ability calls Sendy.
		add_filter(
			'wp_pre_execute_ability',
			static fn( $pre, $name ) => 'extrachill/subscribe' === $name
				? array(
					'success' => true,
					'message' => 'Subscribed.',
				)
				: $pre,
			10,
			2
		);
	}

	/** Create a post with legacy image-voting blocks (one nested in a group). */
	private function createLegacyPost(): int {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Boogieman Costume Contest' ) );
		$this->setBlocks(
			$post_id,
			array( 'voteCount' => 103 ),
			array(
				'voteCount' => 2,
				'voters'    => array( 'Fan@Example.com', 'other@example.com', 'third@example.com' ),
			)
		);
		return $post_id;
	}

	/** Write both blocks into the post with the given legacy attributes. */
	private function setBlocks( int $post_id, array $legacy_a, array $legacy_b ): void {
		$block = static fn( string $instance_id, array $attrs ) => array(
			'blockName'    => 'extrachill/image-voting',
			'attrs'        => array_merge( array( 'uniqueBlockId' => $instance_id ), $attrs ),
			'innerBlocks'  => array(),
			'innerContent' => array(),
		);
		$group = array(
			'blockName'    => 'core/group',
			'attrs'        => array(),
			'innerBlocks'  => array( $block( self::INSTANCE_B, $legacy_b ) ),
			'innerContent' => array( '<div class="wp-block-group">', null, '</div>' ),
		);
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( serialize_blocks( array( $block( self::INSTANCE_A, $legacy_a ), $group ) ) ),
			)
		);
	}

	public function test_legacy_count_uses_larger_of_vote_count_and_voters() {
		$this->assertSame( 103, extrachill_content_blocks_image_vote_legacy_count_from_attrs( array( 'voteCount' => 103 ) ) );
		$this->assertSame(
			2,
			extrachill_content_blocks_image_vote_legacy_count_from_attrs(
				array(
					'voteCount' => 1,
					'voters'    => array( 'a@example.com', 'A@example.com ', 'b@example.com', '' ),
				)
			)
		);
		$this->assertSame( 0, extrachill_content_blocks_image_vote_legacy_count_from_attrs( array() ) );
	}

	public function test_total_falls_back_to_legacy_attributes_without_comments() {
		$post_id = $this->createLegacyPost();

		$this->assertSame( 0, extrachill_content_blocks_image_vote_count( $post_id, self::INSTANCE_A ) );
		$this->assertSame( 103, extrachill_content_blocks_image_vote_total( $post_id, self::INSTANCE_A ) );
		$this->assertSame( 3, extrachill_content_blocks_image_vote_total( $post_id, self::INSTANCE_B ), 'Nested blocks are found.' );
		$this->assertSame( 0, extrachill_content_blocks_image_vote_total( $post_id, 'unknown-instance' ) );
	}

	public function test_list_ability_returns_legacy_count() {
		$post_id = $this->createLegacyPost();

		$result = wp_get_ability( 'extrachill/image-voting-list' )->execute(
			array(
				'post_id'     => $post_id,
				'instance_id' => self::INSTANCE_A,
			)
		);

		$this->assertSame( array( 'vote_count' => 103 ), $result );
	}

	public function test_new_vote_adds_to_legacy_count() {
		$post_id = $this->createLegacyPost();

		$result = extrachill_content_blocks_process_image_vote( $post_id, self::INSTANCE_A, 'new@example.com' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 104, $result['vote_count'] );
		$this->assertSame( 104, extrachill_content_blocks_image_vote_total( $post_id, self::INSTANCE_A ) );
	}

	public function test_legacy_voter_cannot_vote_again() {
		$post_id = $this->createLegacyPost();

		$result = extrachill_content_blocks_process_image_vote( $post_id, self::INSTANCE_B, 'fan@example.com' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'already_voted', $result['code'] );
		$this->assertSame( 0, extrachill_content_blocks_image_vote_count( $post_id, self::INSTANCE_B ) );
	}

	public function test_posts_without_legacy_votes_count_comments_only() {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Fresh' ) );

		extrachill_content_blocks_process_image_vote( $post_id, 'block-1-1', 'a@example.com' );
		extrachill_content_blocks_process_image_vote( $post_id, 'block-1-1', 'b@example.com' );

		$this->assertSame( 2, extrachill_content_blocks_image_vote_total( $post_id, 'block-1-1' ) );
	}
}
