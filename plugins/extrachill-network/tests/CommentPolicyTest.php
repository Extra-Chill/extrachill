<?php
/**
 * Tests for the network-wide comment policy.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );


require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * Reads real posts through core's comments_open(), pings_open() and wp_new_comment().
 *
 * @group comments
 */
class CommentPolicyTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	protected static function network_site_keys(): array {
		return array( 'community', 'artist', 'events', 'newsletter', 'docs', 'auth' );
	}

	/**
	 * @dataProvider discussion_by_site_and_type
	 *
	 * @param string $site     Canonical site key.
	 * @param string $type     Post type.
	 * @param bool   $expected Whether an open post accepts discussion.
	 */
	public function test_site_and_post_type_decide_discussion( string $site, string $type, bool $expected ): void {
		$this->on_site(
			$site,
			function () use ( $type, $expected ): void {
				$post_id = $this->create_open_post( $type );
				$this->assertSame( 'open', get_post( $post_id )->comment_status );
				$this->assertSame( $expected, comments_open( $post_id ) );
				$this->assertSame( $expected, pings_open( $post_id ) );
			}
		);
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function discussion_by_site_and_type(): array {
		return array(
			'main blog post'       => array( 'main', 'post', true ),
			'event'                => array( 'events', 'data_machine_events', true ),
			'newsletter'           => array( 'newsletter', 'newsletter', true ),
			'main attachment'      => array( 'main', 'attachment', false ),
			'community attachment' => array( 'community', 'attachment', false ),
			'auth attachment'      => array( 'auth', 'attachment', false ),
			'auth post'            => array( 'auth', 'post', false ),
			'docs page'            => array( 'docs', 'page', false ),
			'main product'         => array( 'main', 'product', false ),
			'artist profile'       => array( 'artist', 'artist_profile', false ),
		);
	}

	public function test_policy_runs_late_and_never_opens_a_post(): void {
		$this->assertSame( 20, has_filter( 'comments_open', 'extrachill_network_filter_discussion_open' ) );
		$this->assertSame( 20, has_filter( 'pings_open', 'extrachill_network_filter_discussion_open' ) );

		$closed = self::factory()->post->create( array( 'comment_status' => 'closed' ) );
		$this->assertFalse( comments_open( $closed ) );
		$this->assertFalse( comments_open( PHP_INT_MAX ), 'A missing post is closed.' );
	}

	public function test_feature_plugins_opt_post_types_in_but_never_attachments(): void {
		add_filter(
			'extrachill_network_commentable_post_types',
			static fn( $types, $blog_id ) => (int) ec_get_blog_id( 'docs' ) === $blog_id ? array_merge( $types, array( 'page', 'attachment' ) ) : $types,
			10,
			2
		);
		$this->on_site(
			'docs',
			function (): void {
				$this->assertTrue( comments_open( $this->create_open_post( 'page' ) ) );
				$this->assertFalse( comments_open( $this->create_open_post( 'attachment' ) ) );
			}
		);
	}

	public function test_guest_cannot_comment_with_a_registered_email(): void {
		self::factory()->user->create( array( 'user_email' => 'chubes@extrachill.com' ) );
		$comment = array(
			'comment_post_ID'      => self::factory()->post->create(),
			'comment_author'       => 'Guest',
			'comment_author_email' => 'Chubes@ExtraChill.com',
			'comment_author_url'   => '',
			'comment_author_IP'    => '192.0.2.1',
			'comment_agent'        => 'test',
			'comment_content'      => 'Great show.',
			'comment_type'         => 'comment',
			'user_id'              => 0,
		);

		$error = wp_new_comment( $comment, true );
		$this->assertWPError( $error );
		$this->assertSame( 'comment_registered_email', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data() );

		$comment['comment_author_email'] = 'stranger@example.com';
		$this->assertIsInt( wp_new_comment( $comment, true ) );
	}

	public function test_other_commenters_pass_through_unchanged(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'chubes@extrachill.com' ) );
		$guest   = array(
			'user_id'              => 0,
			'comment_type'         => 'comment',
			'comment_author_email' => 'chubes@extrachill.com',
		);
		$this->assertSame( 20, has_filter( 'pre_comment_approved', 'extrachill_network_reject_guest_registered_email' ) );

		$this->assertSame( 0, extrachill_network_reject_guest_registered_email( 0, array_merge( $guest, array( 'comment_author_email' => '' ) ) ) );
		$this->assertSame( 1, extrachill_network_reject_guest_registered_email( 1, array_merge( $guest, array( 'user_id' => $user_id ) ) ) );
		$this->assertSame( 0, extrachill_network_reject_guest_registered_email( 0, array_merge( $guest, array( 'comment_type' => 'pingback' ) ) ) );

		$earlier = new WP_Error( 'comment_flood' );
		$this->assertSame( $earlier, extrachill_network_reject_guest_registered_email( $earlier, $guest ) );

		wp_set_current_user( $user_id );
		$this->assertSame( 0, extrachill_network_reject_guest_registered_email( 0, $guest ) );
	}

	/**
	 * Create a post that stores open comments and pings on the current site.
	 *
	 * @param string $type Post type.
	 */
	private function create_open_post( string $type ): int {
		return self::factory()->post->create(
			array(
				'post_type'      => $type,
				'comment_status' => 'open',
				'ping_status'    => 'open',
			)
		);
	}
}
